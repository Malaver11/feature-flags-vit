<?php

namespace App\Models;

use App\Services\FlagEvaluator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Una aplicación conectada al portal (la tienda, un almacén, ...).
 *
 * El "manifest" es lo que se sabe de la aplicación: los flags y roles que usa.
 * Se va completando solo: el cliente (paquete flags-portal/client) informa cada
 * flag o rol nuevo que ve en el código (POST /api/sync). Nunca se borra nada.
 *   [
 *     'roles' => [['value' => 'seller', 'label' => 'Vendedor'], ...],
 *     'flags' => [['key' => 'module-orders', 'name' => 'Módulo Pedidos',
 *                  'description' => '...', 'default' => true], ...],
 *   ]
 * Mientras está pendiente solo se guarda; al aprobarla se crean sus flags.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $status
 * @property array{roles?: list<array{value: string, label: string}>, flags?: list<array{key: string, name: string, description: string|null, default: bool, parent?: string|null}>}|null $manifest
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $deleted_at
 */
class Application extends Model
{
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    /** Ajuste (tabla settings): días que una aplicación eliminada sigue en los filtros. */
    public const DELETED_VISIBLE_DAYS_SETTING = 'deleted_apps_visible_days';

    public const DELETED_VISIBLE_DAYS_DEFAULT = 90;

    protected $fillable = ['key', 'name'];

    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'approved_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return HasMany<Feature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(Feature::class);
    }

    /**
     * Sus tokens: como mucho uno por ambiente.
     *
     * @return HasMany<ApplicationToken, $this>
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(ApplicationToken::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Nombre para el historial: "Almacén (eliminada)" si ya no existe. */
    public function displayName(): string
    {
        return $this->trashed() ? "{$this->name} (eliminada)" : $this->name;
    }

    /**
     * Días que una aplicación eliminada sigue en los filtros (Tablero, Historial,
     * Problemas). Su historial se conserva siempre: pasado el plazo solo deja de
     * ofrecerse en las listas. Lo cambia el Admin en Aplicaciones.
     */
    public static function deletedVisibleDays(): int
    {
        return (int) Setting::get(self::DELETED_VISIBLE_DAYS_SETTING, (string) self::DELETED_VISIBLE_DAYS_DEFAULT);
    }

    /**
     * Las activas y las eliminadas hace menos de deletedVisibleDays() días.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleInFilters(Builder $query): void
    {
        $query->withTrashed()->where(fn (Builder $q) => $q->whereNull('deleted_at')
            ->orWhere('deleted_at', '>=', now()->subDays(self::deletedVisibleDays())));
    }

    /**
     * Opciones del filtro "Aplicación": primero las activas y al final las eliminadas
     * que aún se muestran, como ['key' => ..., 'name' => 'POS (eliminada)'].
     *
     * @return Collection<int, static>
     */
    public static function forFilters(): Collection
    {
        return static::query()->visibleInFilters()->orderByRaw('deleted_at is not null')->orderBy('name')->get();
    }

    /**
     * Suma una consulta de flags al contador de hoy (tabla application_requests).
     * Un solo INSERT ... ON CONFLICT: no hay que leer antes ni se pierden
     * consultas simultáneas.
     */
    public function recordRequest(Environment $environment): void
    {
        DB::table('application_requests')->upsert(
            [['application_id' => $this->id, 'environment_id' => $environment->id, 'day' => today()->toDateString(), 'count' => 1]],
            ['application_id', 'environment_id', 'day'],
            ['count' => DB::raw('application_requests.count + 1')],
        );
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * Genera el token de un ambiente y devuelve el texto plano: es la ÚNICA vez que se ve.
     * Si ese ambiente ya tenía token, el anterior deja de valer al momento; los de los
     * otros ambientes no cambian. La aprobación de la aplicación tampoco.
     */
    public function issueToken(Environment $environment, ?User $by = null): string
    {
        $token = Str::random(48);

        $this->tokens()->updateOrCreate(
            ['environment_id' => $environment->id],
            ['token_hash' => hash('sha256', $token), 'created_by' => $by?->id, 'last_used_at' => null],
        );

        return $token;
    }

    public function approve(User $by): void
    {
        DB::transaction(function () use ($by) {
            $this->forceFill([
                'status' => self::STATUS_APPROVED,
                'approved_by' => $by->id,
                'approved_at' => now(),
            ])->save();

            $this->applyManifest();
        });
    }

    /**
     * Elimina la aplicación. Devuelve true si se borró por completo.
     *
     * - Sin historial: se borra con sus flags (cascade).
     * - Con historial: el historial es de solo lectura y apunta a sus flags, así que
     *   no se puede borrar. Se marca como eliminada (deleted_at), sus tokens dejan de
     *   valer y su key queda libre para otra aplicación. El historial sigue mostrándola.
     */
    public function remove(): bool
    {
        app(FlagEvaluator::class)->forgetApplication($this);

        $hasHistory = AuditLog::whereIn('feature_id', $this->features()->withTrashed()->select('id'))->exists();

        if (! $hasHistory) {
            $this->forceDelete();

            return true;
        }

        $this->tokens()->delete();
        $this->forceFill([
            'key' => "{$this->key}--eliminada-{$this->id}",
            'status' => self::STATUS_PENDING,
            'approved_by' => null,
            'approved_at' => null,
        ])->save();
        $this->delete();

        return false;
    }

    /**
     * Revocar: deja de recibir flags hasta que se vuelva a aprobar. Sus flags se conservan.
     */
    public function revoke(): void
    {
        $this->forceFill(['status' => self::STATUS_PENDING, 'approved_by' => null, 'approved_at' => null])->save();
    }

    /**
     * Añade al manifest los flags y roles que informa la aplicación y, si ya está
     * aprobada, crea los flags nuevos. Nunca quita nada: un sistema puede usar
     * un flag solo en una pantalla que hoy nadie abrió.
     *
     * Un nombre o descripción que llega vacío no pisa el que ya había. El padre
     * (submódulos) sí: lo decide el sistema, salvo que ni lo mencione (flags
     * descubiertos al usarse), que se queda el que había.
     *
     * @param  list<array{key: string, name?: string|null, description?: string|null, default?: bool, parent?: string|null}>  $flags
     * @param  list<array{value: string, label?: string|null}>  $roles
     * @return list<string> keys de los flags creados
     */
    public function mergeManifest(array $flags, array $roles): array
    {
        $current = collect($this->manifest['flags'] ?? [])->keyBy('key');
        foreach ($flags as $flag) {
            $old = $current->get($flag['key']);
            $current->put($flag['key'], [
                'key' => $flag['key'],
                'name' => ($flag['name'] ?? null) ?: ($old['name'] ?? Str::of($flag['key'])->replace(['-', '_'], ' ')->ucfirst()->toString()),
                'description' => ($flag['description'] ?? null) ?: ($old['description'] ?? null),
                // El default solo sirve para crear el flag: se respeta el primero que llegó.
                'default' => $old['default'] ?? (bool) ($flag['default'] ?? false),
                'parent' => array_key_exists('parent', $flag) ? $flag['parent'] : ($old['parent'] ?? null),
            ]);
        }

        $currentRoles = collect($this->manifest['roles'] ?? [])->keyBy('value');
        foreach ($roles as $role) {
            $old = $currentRoles->get($role['value']);
            $currentRoles->put($role['value'], [
                'value' => $role['value'],
                'label' => ($role['label'] ?? null) ?: ($old['label'] ?? $role['value']),
            ]);
        }

        $this->forceFill(['manifest' => [
            'roles' => $currentRoles->values()->all(),
            'flags' => $current->values()->all(),
        ]])->save();

        return $this->isApproved() ? $this->applyManifest() : [];
    }

    /**
     * Crea los flags declarados que todavía no existen, con su valor por defecto
     * en todos los ambientes (encendido al 100 % o apagado). A los que ya existen
     * solo les actualiza nombre y descripción: su estado lo decide el portal.
     *
     * @return list<string> keys de los flags creados
     */
    public function applyManifest(): array
    {
        $created = [];

        foreach ($this->manifest['flags'] ?? [] as $flag) {
            // withTrashed: un flag eliminado no vuelve aunque el sistema lo siga declarando
            // (y crearlo de nuevo chocaría con su key, que sigue ocupada).
            $feature = $this->features()->withTrashed()->firstOrNew(['key' => $flag['key']]);
            if ($feature->trashed()) {
                continue;
            }
            // Lo que una persona acomodó en el portal (editor del mapa) manda sobre lo
            // que detecta el sistema: nombre y módulo padre se dejan como están.
            if ($feature->name_edited_at === null) {
                $feature->fill(['name' => $flag['name']]);
            }

            // Un flag no puede estar dentro de sí mismo.
            if ($feature->parent_edited_at === null) {
                $parent = $flag['parent'] ?? null;
                $feature->parent_key = $parent !== $flag['key'] ? $parent : null;
            }

            // La descripción escrita en el portal manda sobre la del sistema.
            if ($feature->description_edited_at === null) {
                $feature->description = $flag['description'] ?? null;
            }

            if (! $feature->exists) {
                $feature->save();
                $created[] = $feature->key;

                foreach (Environment::all() as $environment) {
                    EnvironmentFeature::create([
                        'feature_id' => $feature->id,
                        'environment_id' => $environment->id,
                        'enabled' => $flag['default'],
                        'percentage' => $flag['default'] ? 100 : 0,
                    ]);
                }
            } else {
                $feature->save();
            }
        }

        app(FlagEvaluator::class)->forgetApplication($this);

        return $created;
    }

    /**
     * Deja solo roles que declara la aplicación, sin repetir y en su orden,
     * para que ["seller", "admin"] y ["admin", "seller"] cuenten como lo mismo.
     *
     * @param  array<mixed>  $roles  lo que llegó del formulario o de la base de datos
     * @return list<string>
     */
    public function normalizeRoles(array $roles): array
    {
        return array_values(array_intersect(
            array_keys($this->roles()),
            array_filter($roles, 'is_string'),
        ));
    }

    /**
     * Roles que reciben el flag según el formulario de Feature Flags:
     *  - "all"    (Todos los roles): ninguno en la lista;
     *  - "only"   (Solo estos roles): los marcados;
     *  - "except" (Apagar para estos roles): todos los demás. Así, con una sola copia
     *    del sistema, un módulo se puede apagar para los usuarios mientras el equipo
     *    sigue trabajando en él. Se guarda igual que "only", y los sistemas no cambian.
     * Lista vacía = todos los roles. Con "except" y todos marcados no quedaría ninguno,
     * y la lista vacía significaría "todos": se rechaza (para eso se apaga el flag).
     *
     * @param  array<mixed>  $roles
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function rolesFromForm(array $roles, string $mode = 'only'): array
    {
        if ($mode === 'all') {
            return [];
        }

        $marked = $this->normalizeRoles($roles);

        if ($mode !== 'except') {
            return $marked;
        }

        if ($marked === []) {
            throw ValidationException::withMessages(['roles' => 'Marca los roles a los que se les apaga.']);
        }

        $others = array_values(array_diff(array_keys($this->roles()), $marked));

        if ($others === []) {
            throw ValidationException::withMessages([
                'roles' => 'Marcaste todos los roles: para apagarlo a todos, desactiva el interruptor de arriba.',
            ]);
        }

        return $others;
    }

    /**
     * Roles que declara la aplicación: ['admin' => 'Admin', 'seller' => 'Vendedor', ...]
     *
     * @return array<string, string>
     */
    public function roles(): array
    {
        return array_column($this->manifest['roles'] ?? [], 'label', 'value');
    }

    /**
     * Keys de los flags que la aplicación ha informado hasta ahora.
     *
     * @return list<string>
     */
    public function declaredFlagKeys(): array
    {
        return array_column($this->manifest['flags'] ?? [], 'key');
    }
}
