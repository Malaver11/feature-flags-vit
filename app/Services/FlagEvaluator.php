<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\ScheduledChange;
use Illuminate\Support\Facades\Cache;

/**
 * Fase 5: decide si un flag está activo para un usuario concreto.
 *
 * Separado en un "servicio" porque lo usan dos lugares:
 *  - el endpoint de la API (para leer y evaluar)
 *  - el controlador de flags (para limpiar la caché al guardar)
 */
class FlagEvaluator
{
    /**
     * Devuelve ['new-checkout' => true, 'dark-mode' => false, ...]
     * con los flags de UNA aplicación, para un ambiente y un usuario.
     *
     * $role es el rol del usuario en la aplicación cliente (ej. "seller").
     * Un flag limitado a ciertos roles queda apagado para los demás,
     * y también si la aplicación no envía rol.
     *
     * Interruptor por usuario (por ID o email):
     *  - los de "users_off" NO lo reciben nunca: mandan sobre todo lo demás;
     *  - los de "users" lo reciben siempre que esté activo, sin importar el porcentaje
     *    ni el rol: activo al 0 % + lista = solo ellos.
     *
     * @return array<string, bool>
     */
    public function evaluate(Application $application, Environment $environment, string $userId, ?string $role = null, ?string $email = null): array
    {
        $config = $this->config($application, $environment);

        $result = [];
        foreach ($config as $key => $state) {
            $result[$key] = $state['enabled']
                && ! $this->isListed($state['users_off'] ?? [], $userId, $email)
                && (
                    $this->isListed($state['users'] ?? [], $userId, $email) // ?? []: caché guardada antes de existir la lista
                    || ($this->allowsRole($state['roles'] ?? [], $role) && $this->inRollout($key, $userId, $state['percentage']))
                );
        }

        // Submódulos: el padre manda. Si el módulo está apagado (para este usuario),
        // todo lo que está dentro también, aunque su propio interruptor esté encendido.
        // En cadena: una función dentro de un controller dentro de una carpeta apagada.
        $own = $result;
        foreach ($config as $key => $state) {
            $parent = $state['parent'] ?? null;
            $seen = [$key => true];
            while ($parent !== null && isset($own[$parent]) && ! isset($seen[$parent])) {
                if (! $own[$parent]) {
                    $result[$key] = false;
                    break;
                }
                $seen[$parent] = true;
                $parent = $config[$parent]['parent'] ?? null;
            }
        }

        return $result;
    }

    /**
     * ¿Está el usuario en la lista? Los emails se comparan sin mayúsculas.
     *
     * @param  list<string>  $users
     */
    public function isListed(array $users, string $userId, ?string $email): bool
    {
        if ($users === []) {
            return false;
        }

        return in_array($userId, $users, true)
            || ($email !== null && $email !== '' && in_array(mb_strtolower(trim($email)), $users, true));
    }

    /**
     * Lista vacía = el flag no está limitado por rol.
     *
     * @param  list<string>  $roles
     */
    public function allowsRole(array $roles, ?string $role): bool
    {
        return $roles === [] || in_array($role, $roles, true);
    }

    /**
     * Rollout gradual DETERMINISTA:
     *
     *   crc32("new-checkout:42") % 100  ->  un número fijo entre 0 y 99
     *
     * - El mismo usuario + el mismo flag dan SIEMPRE el mismo número, así que
     *   un usuario no ve el flag aparecer y desaparecer en cada petición.
     * - Incluir la key del flag hace que cada flag reparta distinto: el usuario
     *   42 puede estar en el 25% de "new-checkout" pero no en el de "dark-mode".
     * - Si subes de 25% a 50%, los que ya lo tenían lo siguen teniendo
     *   (su número sigue siendo < 25, y por tanto < 50).
     */
    public function inRollout(string $flagKey, string $userId, int $percentage): bool
    {
        return crc32($flagKey.':'.$userId) % 100 < $percentage;
    }

    /**
     * Configuración de una aplicación en un ambiente: ['new-checkout' => ['enabled' => true, 'percentage' => 25, 'roles' => [], 'users' => [], 'users_off' => [], 'parent' => null], ...]
     * Los flags archivados siguen (con el valor que tenían); los eliminados no.
     *
     * roles, users, users_off y parent pueden faltar en una caché guardada antes de que existieran.
     *
     * @return array<string, array{enabled: bool, percentage: int, roles?: list<string>, users?: list<string>, users_off?: list<string>, parent?: string|null}>
     *
     * Cache::remember: si la clave existe en caché la devuelve; si no, ejecuta
     * la función (consulta a la BD), guarda el resultado y lo devuelve.
     * Así, 1000 peticiones seguidas hacen UNA sola consulta a la base de datos.
     */
    public function config(Application $application, Environment $environment): array
    {
        return Cache::remember(
            $this->cacheKey($application->id, $environment->key),
            config('flags.cache_ttl'),
            fn () => EnvironmentFeature::query()
                ->where('environment_id', $environment->id)
                ->whereRelation('feature', 'application_id', $application->id)
                ->with('feature:id,key,parent_key')
                ->get()
                ->mapWithKeys(fn (EnvironmentFeature $state) => [
                    $state->feature->key => [
                        'enabled' => $state->enabled,
                        'percentage' => $state->percentage,
                        'roles' => $state->roles ?? [],
                        'users' => $state->users ?? [],
                        'users_off' => $state->users_off ?? [],
                        'parent' => $state->feature->parent_key,
                    ],
                ])
                ->all(),
        );
    }

    /**
     * Avisos para los usuarios del sistema conectado, sacados de los cambios
     * programados CON aviso (notice_hours). Uno por flag:
     *
     *   'module-orders' => [
     *       'name' => 'Módulo Pedidos',
     *       'notice_from' => '2026-11-02T13:00:00+00:00', // desde cuándo avisar (null si ya está apagado)
     *       'off_from' => '2026-11-03T13:00:00+00:00',    // cuándo se apaga (null si ya está apagado)
     *       'back_at' => '2026-11-03T17:00:00+00:00',     // cuándo vuelve (null si no se sabe)
     *   ]
     *
     * No depende de la hora actual (decide el cliente si ya toca avisar), así que
     * se puede guardar en caché como config(). Las horas van en ISO con zona.
     *
     * @return array<string, array{name: string, notice_from: string|null, off_from: string|null, back_at: string|null}>
     */
    public function notices(Application $application, Environment $environment): array
    {
        return Cache::remember(
            $this->cacheKey($application->id, $environment->key).':notices',
            config('flags.cache_ttl'),
            function () use ($application, $environment) {
                $states = EnvironmentFeature::query()
                    ->where('environment_id', $environment->id)
                    ->whereRelation('feature', 'application_id', $application->id)
                    ->whereHas('scheduledChanges', fn ($query) => $query->pending()->whereNotNull('notice_hours'))
                    ->with([
                        'feature:id,key,name',
                        'scheduledChanges' => fn ($query) => $query->pending()->whereNotNull('notice_hours')->orderBy('run_at'),
                    ])
                    ->get();

                $notices = [];
                foreach ($states as $state) {
                    $changes = $state->scheduledChanges;
                    // Encendido: el próximo apagado. Ya apagado: no hay apagado que anunciar.
                    $off = $state->enabled ? $changes->firstWhere('enabled', false) : null;
                    $back = $changes->first(fn (ScheduledChange $change) => $change->enabled
                        && ($off === null || $change->run_at->greaterThan($off->run_at)));

                    if ($state->enabled && $off === null) {
                        continue; // encendido y sin apagado programado: nada que avisar
                    }

                    $notices[$state->feature->key] = [
                        'name' => $state->feature->name,
                        'notice_from' => $off?->run_at->copy()->subHours((int) $off->notice_hours)->toIso8601String(),
                        'off_from' => $off?->run_at->toIso8601String(),
                        'back_at' => $back?->run_at->toIso8601String(),
                    ];
                }

                return $notices;
            },
        );
    }

    /**
     * Borra la caché de una aplicación en un ambiente. Se llama cada vez que
     * cambia un flag, para que la API nunca responda con datos viejos.
     */
    public function forget(int $applicationId, string $environmentKey): void
    {
        Cache::forget($this->cacheKey($applicationId, $environmentKey));
        Cache::forget($this->cacheKey($applicationId, $environmentKey).':notices');
    }

    /**
     * Borra la caché de una aplicación en todos los ambientes (p. ej. al crearle flags).
     */
    public function forgetApplication(Application $application): void
    {
        Environment::pluck('key')->each(fn (string $key) => $this->forget($application->id, $key));
    }

    public function cacheKey(int $applicationId, string $environmentKey): string
    {
        return "flags:config:{$applicationId}:{$environmentKey}";
    }
}
