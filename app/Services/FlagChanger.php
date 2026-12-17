<?php

namespace App\Services;

use App\Exceptions\RolloutOrderException;
use App\Models\AuditLog;
use App\Models\EnvironmentFeature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cambia una fila flag+ambiente SIN pasar por el diálogo de edición:
 * "Volver atrás" desde el Historial y los cambios programados.
 *
 * Las mismas garantías que FeatureFlagController::update(): la fila se bloquea
 * mientras dura la transacción, la versión sube, se libera la reserva y el cambio
 * y su historial se guardan juntos. Los permisos los comprueba quien lo llama.
 */
class FlagChanger
{
    public function __construct(private FlagEvaluator $evaluator) {}

    /**
     * $target calcula el estado nuevo a partir del actual (leído ya bloqueado).
     *
     * @param  callable(array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}): array<string, mixed>  $target
     * @return AuditLog|null la entrada del historial, o null si ya estaba así
     *
     * @throws RuntimeException si otra persona tiene la fila reservada (la está editando) o el flag está archivado
     * @throws RolloutOrderException si enciende sin estar encendido en los ambientes anteriores
     */
    public function apply(EnvironmentFeature $state, callable $target, User $user, string $ip, string $reason, ?int $revertsId = null): ?AuditLog
    {
        $state->loadMissing('feature.application', 'environment');
        $application = $state->feature->application;

        $log = DB::transaction(function () use ($state, $target, $user, $ip, $reason, $revertsId, $application) {
            $current = EnvironmentFeature::with('lockedBy:id,name')->lockForUpdate()->findOrFail($state->id);

            if ($state->feature->isArchived()) {
                throw new RuntimeException("\"{$state->feature->name}\" está archivado: restáuralo para cambiarlo.");
            }

            if ($current->isLocked() && ! $current->isLockedBy($user)) {
                throw new RuntimeException("{$current->lockedBy?->name} está editando este flag.");
            }

            $oldValue = $current->snapshot($application);
            // Misma forma que snapshot(): las propuestas guardadas antes de existir la
            // lista de usuarios no la traen.
            $newValue = EnvironmentFeature::normalizeValue($target($oldValue), $application);

            if ($oldValue === $newValue) {
                return null;
            }

            // Encendido por pasos: no se enciende saltándose ambientes.
            RolloutOrder::ensure($current, $oldValue, $newValue);

            EnvironmentFeature::query()->whereKey($current->id)->update([
                'enabled' => $newValue['enabled'],
                'percentage' => $newValue['percentage'],
                // UPDATE directo: aquí no actúa el cast "array" del modelo.
                'roles' => json_encode($newValue['roles']),
                'users' => json_encode($newValue['users']),
                'users_off' => json_encode($newValue['users_off']),
                'version' => DB::raw('version + 1'),
                'locked_by' => null,
                'locked_until' => null,
            ]);

            return AuditLog::recordAs($user, $ip, $current, AuditLog::RESULT_APPLIED,
                oldValue: $oldValue,
                newValue: $newValue,
                reason: $reason,
                revertsId: $revertsId,
            );
        });

        // Fase 5: que la API responda con el valor nuevo desde ya. Si esto va dentro de
        // otra transacción (aprobar varios cambios, el comando de programados), cuando
        // esta termine: si no, una consulta en medio guardaría en caché el valor viejo.
        DB::afterCommit(fn () => $this->evaluator->forget($application->id, $state->environment->key));

        return $log;
    }
}
