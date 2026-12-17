<?php

namespace App\Models;

use App\Services\ChangeNotifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use LogicException;

/**
 * Registro de auditoría (Fase 3). Es INMUTABLE: se crea y nunca se modifica.
 *
 * Tres capas protegen el historial:
 *  1. No hay rutas para editar/borrar (solo index).
 *  2. Este modelo lanza una excepción si intentas update() o delete().
 *  3. Triggers en la base de datos (ver la migración).
 *
 * @property int $id
 * @property int $user_id
 * @property int $feature_id
 * @property int $environment_id
 * @property int|null $reverts_id
 * @property string $result
 * @property array<string, mixed>|null $old_value
 * @property array<string, mixed>|null $new_value
 * @property string|null $reason
 * @property string $ip_address
 */
class AuditLog extends Model
{
    public const RESULT_APPLIED = 'applied';

    public const RESULT_DENIED = 'denied';

    // La tabla no tiene updated_at, así que se lo decimos a Eloquent.
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'feature_id', 'environment_id', 'reverts_id', 'result',
        'old_value', 'new_value', 'reason', 'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'old_value' => 'array',   // JSON <-> array de PHP automáticamente
            'new_value' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * "booted" se ejecuta una vez al cargar el modelo. Aquí registramos
     * eventos de Eloquent que bloquean modificaciones.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Los registros de auditoría no se pueden modificar.');
        });

        static::deleting(function () {
            throw new LogicException('Los registros de auditoría no se pueden borrar.');
        });

        // Avisos por correo de los cambios en producción (ver ChangeNotifier).
        static::created(fn (self $log) => app(ChangeNotifier::class)->add($log));
    }

    /**
     * Atajo para crear un registro desde el controlador.
     * Toma el usuario y la IP directamente del Request.
     *
     * @param  array<string, mixed>|null  $oldValue
     * @param  array<string, mixed>|null  $newValue
     */
    public static function record(
        Request $request,
        EnvironmentFeature $state,
        string $result,
        ?array $oldValue,
        ?array $newValue,
        ?string $reason,
    ): self {
        return self::recordAs($request->user(), (string) $request->ip(), $state, $result, $oldValue, $newValue, $reason);
    }

    /**
     * Igual que record(), pero sin Request: para los cambios programados, que
     * aplica el scheduler a nombre de quien los programó (y con su IP de entonces).
     *
     * @param  array<string, mixed>|null  $oldValue
     * @param  array<string, mixed>|null  $newValue
     */
    public static function recordAs(
        User $user,
        string $ip,
        EnvironmentFeature $state,
        string $result,
        ?array $oldValue,
        ?array $newValue,
        ?string $reason,
        ?int $revertsId = null,
    ): self {
        return self::create([
            'user_id' => $user->id,
            'feature_id' => $state->feature_id,
            'environment_id' => $state->environment_id,
            'reverts_id' => $revertsId,
            'result' => $result,
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'reason' => $reason,
            'ip_address' => $ip,
        ]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Feature, $this> */
    public function feature(): BelongsTo
    {
        // withTrashed: el historial sigue mostrando los flags eliminados.
        return $this->belongsTo(Feature::class)->withTrashed();
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * El cambio que esta entrada deshace ("Volver atrás").
     *
     * @return BelongsTo<self, $this>
     */
    public function reverts(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverts_id');
    }

    /**
     * El estado al que se vuelve con "Volver atrás" (el "antes" de este registro), o null si
     * no se puede: intentos rechazados, flags archivados o eliminados y de aplicaciones
     * eliminadas. Lo usan el Historial y el Tablero. Necesita cargado feature.application.
     *
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}|null
     */
    public function revertTarget(): ?array
    {
        $application = $this->feature->application;

        if ($this->result !== self::RESULT_APPLIED || $this->old_value === null || $application->trashed()
            || $this->feature->trashed() || $this->feature->isArchived()) {
            return null;
        }

        return EnvironmentFeature::normalizeValue($this->old_value, $application);
    }
}
