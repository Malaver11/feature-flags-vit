<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Encender o apagar un flag en un ambiente a una fecha y hora.
 * Lo aplica el comando flags:run-scheduled (ver RunScheduledChanges).
 *
 * @property int $id
 * @property int $environment_feature_id
 * @property int $user_id
 * @property bool $enabled
 * @property int|null $percentage
 * @property Carbon $run_at
 * @property int|null $notice_hours
 * @property int|null $paired_id
 * @property string|null $batch_id
 * @property string $reason
 * @property string $ip_address
 * @property string $status
 * @property string|null $result
 * @property int|null $audit_log_id
 * @property int|null $cancelled_by
 */
class ScheduledChange extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_SKIPPED = 'skipped';   // ya estaba así

    public const STATUS_FAILED = 'failed';     // sin permiso o aplicación eliminada

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'environment_feature_id', 'user_id', 'enabled', 'percentage', 'run_at', 'notice_hours', 'paired_id', 'batch_id', 'reason', 'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'percentage' => 'integer',
            'run_at' => 'datetime',
            'notice_hours' => 'integer',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Pendientes cuya hora ya llegó.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->pending()->where('run_at', '<=', now());
    }

    /** @return BelongsTo<EnvironmentFeature, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(EnvironmentFeature::class, 'environment_feature_id');
    }

    /**
     * El otro cambio de un horario ("apagar de 9:00 a 13:00").
     *
     * @return BelongsTo<self, $this>
     */
    public function paired(): BelongsTo
    {
        return $this->belongsTo(self::class, 'paired_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * El estado que deja: al encender, un flag al 0 % pasa al 100 % (si no, no le
     * llegaría a nadie), igual que en los cambios masivos; con usuarios en la lista se
     * queda al 0 % (solo para ellos). Los roles y la lista no se tocan.
     *
     * @param  array{enabled: bool, percentage: int, roles: list<string>, users?: list<string>}  $current
     * @return array{enabled: bool, percentage: int, roles: list<string>, users?: list<string>}
     */
    public function targetValue(array $current): array
    {
        $percentage = $this->percentage ?? $current['percentage'];

        return [
            ...$current,
            'enabled' => $this->enabled,
            'percentage' => $this->enabled && $percentage === 0 && ($current['users'] ?? []) === [] ? 100 : $percentage,
        ];
    }
}
