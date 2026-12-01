<?php

namespace App\Console\Commands;

use App\Exceptions\RolloutOrderException;
use App\Models\AuditLog;
use App\Models\ScheduledChange;
use App\Services\ChangeNotifier;
use App\Services\FlagChanger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Aplica los cambios programados cuya hora ya llegó. Lo corre el scheduler cada
 * minuto (routes/console.php); en local lo arranca "composer run dev".
 *
 * Cada cambio se aplica a nombre de quien lo programó y con SUS permisos de ahora:
 * si ya no puede cambiar ese ambiente (le cambiaron el rol o lo desactivaron),
 * falla y queda en el historial como rechazado. Si enciende algo que todavía no está
 * encendido en los ambientes anteriores (App\Services\RolloutOrder), también falla.
 */
class RunScheduledChanges extends Command
{
    protected $signature = 'flags:run-scheduled';

    protected $description = 'Aplica los cambios de flags programados cuya hora ya llegó';

    public function handle(FlagChanger $changer, ChangeNotifier $notifier): int
    {
        $ids = ScheduledChange::due()->orderBy('run_at')->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $changer) {
                // Bloqueada y releída: si la cancelaron mientras tanto, no se aplica.
                $change = ScheduledChange::with('user', 'state.environment', 'state.feature.application')
                    ->lockForUpdate()
                    ->whereKey($id)
                    ->first();

                if ($change?->status === ScheduledChange::STATUS_PENDING) {
                    $this->applyChange($change, $changer);
                }
            });
        }

        // Los avisos por correo (un resumen por aplicación y ambiente).
        $notifier->flush();

        return self::SUCCESS;
    }

    private function applyChange(ScheduledChange $change, FlagChanger $changer): void
    {
        $state = $change->state;
        $user = $change->user;
        $reason = 'Programado: '.$change->reason;

        // Al archivar se exige que no queden programados, pero por si acaso: no se reintenta.
        if ($state->feature === null || $state->feature->isArchived()) {
            $this->finish($change, ScheduledChange::STATUS_FAILED, 'El flag está archivado o eliminado.');

            return;
        }

        if ($state->feature->application->trashed()) {
            $this->finish($change, ScheduledChange::STATUS_FAILED, 'La aplicación fue eliminada.');

            return;
        }

        if ($user->deactivated_at !== null || $user->cannot('update', $state)) {
            $oldValue = $state->snapshot($state->feature->application);
            $log = AuditLog::recordAs($user, $change->ip_address, $state, AuditLog::RESULT_DENIED,
                oldValue: $oldValue,
                newValue: $change->targetValue($oldValue),
                reason: $reason,
            );
            $this->finish($change, ScheduledChange::STATUS_FAILED,
                "{$user->name} ya no tiene permiso para cambiar {$state->environment->name}.", $log);

            return;
        }

        try {
            $log = $changer->apply($state, fn (array $current) => $change->targetValue($current),
                $user, $change->ip_address, $reason);
        } catch (RolloutOrderException $e) {
            // Encendido por pasos: no se reintenta (se encendería solo, más tarde, sin que nadie lo vea).
            $this->finish($change, ScheduledChange::STATUS_FAILED, $e->getMessage());

            return;
        } catch (RuntimeException $e) {
            // Alguien lo está editando: se queda pendiente y se reintenta el próximo minuto
            // (una reserva dura como mucho 5).
            $change->forceFill(['result' => $e->getMessage().' Se reintentará.'])->save();

            return;
        }

        $log === null
            ? $this->finish($change, ScheduledChange::STATUS_SKIPPED, 'Ya estaba así.')
            : $this->finish($change, ScheduledChange::STATUS_APPLIED, null, $log);

        $this->line("#{$change->id} {$state->feature->key} ({$state->environment->key}): {$change->status}");
    }

    private function finish(ScheduledChange $change, string $status, ?string $result, ?AuditLog $log = null): void
    {
        $change->forceFill(['status' => $status, 'result' => $result, 'audit_log_id' => $log?->id])->save();
    }
}
