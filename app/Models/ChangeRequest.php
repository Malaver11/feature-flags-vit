<?php

namespace App\Models;

use App\Notifications\ProposalSubmitted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Cambio propuesto en un ambiente que necesita aprobación (producción, para un
 * Developer). Lo aprueba quien puede editar ese ambiente (Release Manager o Admin).
 *
 * @property int $id
 * @property int $application_id
 * @property int $environment_id
 * @property int|null $source_environment_id
 * @property int $requested_by
 * @property string $reason
 * @property string $ip_address
 * @property string $status
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon $created_at
 */
class ChangeRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'application_id', 'environment_id', 'source_environment_id', 'requested_by', 'reason', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Crea la propuesta con sus flags. $changes: [[EnvironmentFeature, valor nuevo], ...]
     *
     * @param  array<int, array{0: EnvironmentFeature, 1: array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}}>  $changes
     */
    public static function propose(User $user, string $ip, Application $application, Environment $environment, string $reason, array $changes, ?Environment $source = null): self
    {
        return DB::transaction(function () use ($user, $ip, $application, $environment, $reason, $changes, $source) {
            $request = self::create([
                'application_id' => $application->id,
                'environment_id' => $environment->id,
                'source_environment_id' => $source?->id,
                'requested_by' => $user->id,
                'reason' => $reason,
                'ip_address' => $ip,
            ]);

            foreach ($changes as [$state, $newValue]) {
                $request->items()->create([
                    'environment_feature_id' => $state->id,
                    'old_value' => $state->snapshot($application),
                    'new_value' => $newValue,
                ]);
            }

            // A quienes pueden aprobarla (cuando la propuesta ya está guardada).
            DB::afterCommit(function () use ($request, $environment) {
                $approvers = User::whereNull('deactivated_at')->whereNotNull('email_verified_at')->get()
                    ->filter(fn (User $user) => $user->role->canEditEnvironment($environment->key));
                Notification::send($approvers, new ProposalSubmitted($request));
            });

            return $request;
        });
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** @return HasMany<ChangeRequestItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ChangeRequestItem::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withTrashed();
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function sourceEnvironment(): BelongsTo
    {
        return $this->belongsTo(Environment::class, 'source_environment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
