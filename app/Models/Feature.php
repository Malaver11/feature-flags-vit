<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Un feature flag, por ejemplo "new-checkout". Pertenece a una aplicación.
 *
 * @property int $id
 * @property int $application_id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property string|null $parent_key
 * @property int|null $description_edited_by
 * @property Carbon|null $description_edited_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $archived_at
 * @property int|null $archived_by
 * @property Carbon|null $expires_on
 * @property Carbon|null $deleted_at
 * @property int|null $deleted_by
 * @property int|null $name_edited_by
 * @property Carbon|null $name_edited_at
 * @property int|null $parent_edited_by
 * @property Carbon|null $parent_edited_at
 * @property bool $created_in_portal
 * @property int|null $created_by
 */
class Feature extends Model
{
    // Eliminar = marcar deleted_at: el historial apunta al flag y no se puede borrar.
    // Las consultas normales ya no lo ven (ni la API, que deja de enviarlo).
    use SoftDeletes;

    /** Días sin que el código lo consulte para considerarlo sin uso. */
    public const UNUSED_AFTER_DAYS = 30;

    /** Desde este día los clientes informan qué flags usan: antes no hay datos. */
    public const USAGE_TRACKED_SINCE = '2026-10-29';

    protected $fillable = ['key', 'name', 'description'];

    protected function casts(): array
    {
        return [
            'description_edited_at' => 'datetime',
            'last_used_at' => 'datetime',
            'archived_at' => 'datetime',
            'expires_on' => 'date',
            'name_edited_at' => 'datetime',
            'parent_edited_at' => 'datetime',
            'created_in_portal' => 'boolean',
        ];
    }

    /**
     * Archivado: no sale en la lista de Feature Flags y no se puede cambiar, pero los
     * sistemas siguen recibiendo el valor que tenía al archivarlo.
     */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** ¿Ya llegó su fecha de caducidad? (el mismo día cuenta como caducado) */
    public function isExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->lte(today());
    }

    /** Nombre para el historial: "Modo oscuro (eliminado)" si ya no existe. */
    public function displayName(): string
    {
        return $this->trashed() ? "{$this->name} (eliminado)" : $this->name;
    }

    /**
     * Los que están en uso en el portal (no archivados).
     *
     * @param  Builder<Feature>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Activos cuya fecha de caducidad ya llegó.
     *
     * @param  Builder<Feature>  $query
     */
    public function scopeExpired(Builder $query): void
    {
        $query->whereNull('archived_at')->whereNotNull('expires_on')->whereDate('expires_on', '<=', today());
    }

    /** ¿Es un submódulo (está dentro de otro módulo)? */
    public function hasParent(): bool
    {
        return $this->parent_key !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    /** @return BelongsTo<User, $this> */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * Valor por defecto que declara el sistema (el que usa si el portal no le envía el flag).
     * null = el sistema no lo declaró.
     */
    public function declaredDefault(): ?bool
    {
        $declared = collect($this->application->manifest['flags'] ?? [])->firstWhere('key', $this->key);

        return isset($declared['default']) ? (bool) $declared['default'] : null;
    }

    /**
     * Flags que el código no consulta desde hace más de UNUSED_AFTER_DAYS días: posibles
     * restos para borrar. Los que nunca se usaron cuentan solo si existen desde antes de
     * ese plazo y ya había datos de uso entonces (si no, aún no se puede saber).
     *
     * @param  Builder<Feature>  $query
     */
    public function scopeUnused(Builder $query): void
    {
        $limit = now()->subDays(self::UNUSED_AFTER_DAYS);

        $neverUsedCounts = $limit->gt(self::USAGE_TRACKED_SINCE);

        // Los grupos creados en el portal no están en el código: nunca se "usan".
        $query->where('created_in_portal', false)->where(fn (Builder $q) => $q
            ->where('last_used_at', '<', $limit)
            ->when($neverUsedCounts, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q
                ->whereNull('last_used_at')
                ->where('created_at', '<', $limit))));
    }

    /**
     * Quien escribió la descripción en el portal (null = la puso el sistema conectado).
     *
     * @return BelongsTo<User, $this>
     */
    public function descriptionEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'description_edited_by');
    }

    /** @return BelongsTo<User, $this> */
    public function nameEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'name_edited_by');
    }

    /** @return BelongsTo<User, $this> */
    public function parentEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_edited_by');
    }

    /**
     * Lo que informa el sistema conectado de este flag (nombre, módulo padre...), o
     * null si no lo declara (grupos creados en el portal).
     *
     * @return array{key: string, name: string, description: string|null, default: bool, parent?: string|null}|null
     */
    public function declared(): ?array
    {
        return collect($this->application->manifest['flags'] ?? [])->firstWhere('key', $this->key);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        // withTrashed: el historial sigue mostrando los flags de aplicaciones eliminadas.
        return $this->belongsTo(Application::class)->withTrashed();
    }

    /**
     * Los ambientes de este flag (relación muchos-a-muchos vía la pivote).
     *
     * @return BelongsToMany<Environment, $this, EnvironmentFeature>
     */
    public function environments(): BelongsToMany
    {
        return $this->belongsToMany(Environment::class)
            ->using(EnvironmentFeature::class)
            ->withPivot(['id', 'enabled', 'percentage'])
            ->withTimestamps();
    }

    /**
     * Acceso directo a las filas de la pivote como modelos propios.
     * Es más cómodo para leer/actualizar el estado de un ambiente concreto.
     *
     * @return HasMany<EnvironmentFeature, $this>
     */
    public function states(): HasMany
    {
        return $this->hasMany(EnvironmentFeature::class);
    }
}
