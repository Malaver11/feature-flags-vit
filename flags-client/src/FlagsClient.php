<?php

namespace FlagsPortal\Client;

use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Consulta los flags de esta aplicación en el portal.
 *
 *   Flags::enabled('nuevo-reporte')         // false si el portal no lo tiene encendido
 *   Flags::enabled('nuevo-reporte', true)   // true mientras el portal no diga otra cosa
 *
 * - Pregunta GET /api/flags/{ambiente}?user=ID&role=ROL&email=EMAIL&name=NOMBRE con el token de la aplicación
 *   y guarda la respuesta unos segundos en caché.
 * - Al terminar cada petición informa al portal (POST /api/sync) de lo que aún no
 *   conoce: los módulos detectados en las rutas, los flags que pidió el código y
 *   los roles de los usuarios. Así el portal descubre solo qué tiene cada sistema.
 * - También le dice qué flags consultó el código (enabled/disabled, @flag, flag:x),
 *   como mucho una vez por hora cada uno: así el portal sabe cuáles no usa nadie.
 *   all() no cuenta, porque devuelve todos aunque no se usen.
 * - Si el portal no responde, no hay token o la aplicación no está aprobada,
 *   cada flag vale su valor por defecto.
 * - Los cortes programados con aviso llegan en "notices": upcoming() dice cuáles
 *   anunciar ya (el banner de AnnounceUpcoming) y backAt() cuándo vuelve uno apagado.
 */
class FlagsClient
{
    private ?Closure $roleResolver = null;

    /** Respuestas ya pedidas en esta petición, por usuario y rol. */
    private array $results = [];

    /** Flags y roles que el portal no conoce, para informarle al terminar. */
    private array $pending = ['flags' => [], 'roles' => []];

    /** Flags consultados en esta petición que no se informaron en la última hora. */
    private array $used = [];

    /** false si en esta petición el portal no respondió o rechazó el token: no se le informa nada. */
    private bool $canReport = true;

    public function __construct(
        private readonly Application $app,
        private readonly RouteModules $modules,
    ) {}

    /**
     * ¿Está activo el flag para el usuario actual?
     *
     * @param  bool|null  $default  valor si el portal no responde o aún no tiene el flag
     */
    public function enabled(string $key, ?bool $default = null): bool
    {
        $flags = $this->status()['flags'];

        if (! isset($this->used[$key]) && ! Cache::has($this->usedKey($key))) {
            $this->used[$key] = true;
        }

        if (array_key_exists($key, $flags)) {
            return $flags[$key];
        }

        // El portal no lo conoce (o no respondió): se le informará al terminar.
        $this->remember('flags', $key, ['key' => $key, 'default' => $this->defaultFor($key, $default)]);

        return $this->defaultFor($key, $default);
    }

    public function disabled(string $key, ?bool $default = null): bool
    {
        return ! $this->enabled($key, $default);
    }

    /**
     * Todos los flags conocidos para el usuario actual: ['nuevo-reporte' => true, ...]
     *
     * @return array<string, bool>
     */
    public function all(): array
    {
        return [...$this->defaults(), ...$this->status()['flags']];
    }

    /**
     * Valor por defecto de los flags declarados en config('flags.flags').
     *
     * @return array<string, bool>
     */
    public function defaults(): array
    {
        return array_map(fn (array $flag) => (bool) ($flag['default'] ?? false), (array) $this->config('flags', []));
    }

    /**
     * Respuesta del portal para el usuario actual, útil para diagnosticar.
     *
     * @return array{ok: bool, error: string|null, status: string|null, environment: string, user: string, role: string|null, flags: array<string, bool>, notices: array<string, array<string, string|null>>}
     */
    public function status(): array
    {
        $user = $this->userId();
        $role = $this->role();

        return $this->results["{$user}|{$role}"] ??= $this->fetch($user, $role);
    }

    /**
     * Cortes programados que hay que anunciar ya a este usuario: el aviso empezó,
     * el corte aún no, y el flag le llega (a quien no lo tiene, no le afecta).
     *
     * @return list<array{key: string, name: string, off_from: CarbonInterface, back_at: CarbonInterface|null}>
     */
    public function upcoming(): array
    {
        $status = $this->status();
        $now = Carbon::now();
        $upcoming = [];

        foreach ($status['notices'] as $key => $notice) {
            if (empty($notice['notice_from']) || empty($notice['off_from'])) {
                continue;
            }

            $off = Carbon::parse($notice['off_from']);
            if ($now->lt(Carbon::parse($notice['notice_from'])) || $now->gte($off) || ! ($status['flags'][$key] ?? true)) {
                continue;
            }

            $upcoming[] = [
                'key' => (string) $key,
                'name' => (string) ($notice['name'] ?? $key),
                'off_from' => $off,
                'back_at' => empty($notice['back_at']) ? null : Carbon::parse($notice['back_at']),
            ];
        }

        return $upcoming;
    }

    /**
     * Cuándo vuelve un flag apagado por un corte programado con aviso, o null si no se sabe.
     */
    public function backAt(string $key): ?CarbonInterface
    {
        $back = $this->status()['notices'][$key]['back_at'] ?? null;
        $back = $back ? Carbon::parse($back) : null;

        return $back?->isFuture() ? $back : null;
    }

    /**
     * ¿Ya se le preguntó al portal en esta petición? (El banner solo se añade
     * entonces, para no sumar una consulta a páginas que no usan flags.)
     */
    public function asked(): bool
    {
        return $this->results !== [];
    }

    /**
     * Olvida la respuesta guardada del usuario actual para volver a preguntar.
     */
    public function refresh(): void
    {
        Cache::forget($this->cacheKey($this->userId(), $this->role()));
        $this->results = [];
    }

    /**
     * Rol del usuario con una función propia, por ejemplo en AppServiceProvider::boot():
     *   Flags::resolveRoleUsing(fn ($user) => $user->perfil->codigo);
     */
    public function resolveRoleUsing(Closure $resolver): void
    {
        $this->roleResolver = $resolver;
        $this->results = [];
    }

    /**
     * Envía al portal los módulos detectados en las rutas, los flags y roles
     * declarados en la configuración y los descubiertos en esta petición.
     *
     * @return array{ok: bool, message: string, status: string|null, created: array<int, string>}
     */
    public function sync(): array
    {
        $flags = $this->modules->enabled() ? $this->modules->detect() : [];

        foreach ((array) $this->config('flags', []) as $key => $flag) {
            $flags[$key] = [
                'key' => $key,
                'name' => $flag['name'] ?? null,
                'description' => $flag['description'] ?? null,
                'default' => (bool) ($flag['default'] ?? false),
                // Flag dentro de un módulo (p. ej. 'modulo-pedidos'): si el módulo se apaga, el flag también.
                'parent' => $flag['parent'] ?? null,
            ];
        }

        $roles = [];
        foreach ((array) $this->config('roles', []) as $value => $label) {
            $roles[$value] = ['value' => (string) $value, 'label' => $label];
        }

        return $this->send(
            array_values([...$this->pending['flags'], ...$flags]),
            array_values([...$this->pending['roles'], ...$roles]),
        );
    }

    /**
     * Se llama al terminar cada petición: informa al portal de lo nuevo que vio.
     * Cada flag o rol se informa una sola vez al día como máximo, y el uso de cada
     * flag una vez por hora.
     */
    public function reportDiscoveries(): void
    {
        if (! $this->canReport || ! $this->configured()) {
            return;
        }

        $declaredChanged = $this->declaredChanged();

        if (! $this->pending['flags'] && ! $this->pending['roles'] && ! $this->used && ! $declaredChanged) {
            return;
        }

        $result = $declaredChanged
            ? $this->sync()
            : $this->send(array_values($this->pending['flags']), array_values($this->pending['roles']));

        if ($result['ok']) {
            foreach (['flags', 'roles'] as $type) {
                foreach (array_keys($this->pending[$type]) as $key) {
                    Cache::put($this->reportedKey($type, $key), true, now()->addDay());
                }
            }
            foreach (array_keys($this->used) as $key) {
                Cache::put($this->usedKey($key), true, now()->addHour());
            }
            Cache::forever($this->declaredKey(), true);
        }

        $this->pending = ['flags' => [], 'roles' => []];
        $this->used = [];
    }

    /**
     * Ambiente del portal que se consulta. Si no se indica, se deduce de APP_ENV.
     */
    public function environment(): string
    {
        return $this->config('environment') ?: match ($this->app->environment()) {
            'production' => 'production',
            'staging' => 'staging',
            default => 'development',
        };
    }

    private function fetch(string $user, ?string $role): array
    {
        $result = [
            'ok' => false,
            'error' => null,
            'status' => null,
            'environment' => $this->environment(),
            'user' => $user,
            'role' => $role,
            'flags' => [],
            'notices' => [],
        ];

        if (! $this->configured()) {
            return [...$result, 'error' => 'Faltan FLAGS_URL o FLAGS_TOKEN en el .env.'];
        }

        if ($role !== null) {
            $this->remember('roles', $role, ['value' => $role]);
        }

        $cached = Cache::get($this->cacheKey($user, $role));
        if (is_array($cached)) {
            return [...$result, 'ok' => true, 'status' => 'approved', ...$cached];
        }

        try {
            $response = $this->portal()->get('api/flags/'.$this->environment(), array_filter(
                ['user' => $user, 'role' => $role, 'email' => $this->userAttribute('email'), 'name' => $this->userAttribute('name')],
                fn ($value) => $value !== null,
            ));
        } catch (ConnectionException $e) {
            $this->canReport = false; // no sumar otra espera a cada petición

            return [...$result, 'error' => $this->unreachable($e)];
        }

        // 403 = pendiente de aprobación: el portal sí acepta que le informe sus flags.
        $this->canReport = in_array($response->status(), [200, 403], true);

        if (! $response->successful()) {
            $this->logWrongEnvironment($response);

            return [...$result, 'error' => $this->failure($response), 'status' => $response->json('status')];
        }

        $data = [
            'flags' => array_map('boolval', (array) $response->json('flags', [])),
            // Portales anteriores a los avisos no lo mandan.
            'notices' => array_filter((array) $response->json('notices', []), 'is_array'),
        ];
        Cache::put($this->cacheKey($user, $role), $data, (int) $this->config('cache_ttl', 30));

        return [...$result, 'ok' => true, 'status' => 'approved', ...$data];
    }

    private function send(array $flags, array $roles): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'message' => 'Faltan FLAGS_URL o FLAGS_TOKEN en el .env.', 'status' => null, 'created' => []];
        }

        try {
            $response = $this->portal()->post('api/sync', [
                'flags' => $flags,
                'roles' => $roles,
                'used' => array_map('strval', array_keys($this->used)),
            ]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => $this->unreachable($e), 'status' => null, 'created' => []];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'message' => $this->failure($response), 'status' => null, 'created' => []];
        }

        return [
            'ok' => true,
            'message' => 'Conectada con el portal.',
            'status' => $response->json('status'),
            'created' => $response->json('created', []),
        ];
    }

    private function portal(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->config('url'), '/'))
            ->withToken($this->config('token'))
            ->acceptJson()
            ->timeout((int) $this->config('timeout', 2));
    }

    /**
     * Anota un flag o rol para informarlo al portal, si no se informó hace poco.
     */
    private function remember(string $type, string $key, array $data): void
    {
        if (! isset($this->pending[$type][$key]) && ! Cache::has($this->reportedKey($type, $key))) {
            $this->pending[$type][$key] = $data;
        }
    }

    private function defaultFor(string $key, ?bool $default): bool
    {
        return $default ?? (bool) $this->config("flags.{$key}.default", false);
    }

    private function user(): ?Authenticatable
    {
        return $this->app['auth']->user();
    }

    private function userId(): string
    {
        // Sin sesión: todos los visitantes cuentan como el mismo usuario.
        return (string) ($this->user()?->getAuthIdentifier() ?? 'guest');
    }

    /**
     * Email o nombre del usuario ('email' / 'name' en la config), o null. Sirven para
     * elegirlo en el portal como usuario concreto. Van con el ID, así que la caché por
     * usuario sigue sirviendo.
     */
    private function userAttribute(string $setting): ?string
    {
        $attribute = $this->config($setting, $setting);
        $value = $attribute ? $this->user()?->{$attribute} : null;

        return is_string($value) && $value !== '' ? mb_substr($value, 0, 255) : null;
    }

    private function role(): ?string
    {
        $user = $this->user();
        $attribute = $this->config('role');

        $role = match (true) {
            $user === null => null,
            $this->roleResolver !== null => ($this->roleResolver)($user),
            (bool) $attribute => $user->{$attribute},
            default => null,
        };

        // Enums (Role::Admin) -> su valor ("admin").
        if ($role instanceof BackedEnum) {
            $role = $role->value;
        }

        return $role === null || $role === '' ? null : (string) $role;
    }

    /**
     * ¿Cambiaron los módulos (rutas nuevas) o lo declarado en la configuración
     * desde el último envío? La primera petición tras instalar el paquete siempre
     * da true: así el portal conoce los módulos del sistema nada más conectarse.
     */
    private function declaredChanged(): bool
    {
        $hasModules = $this->modules->enabled() && $this->modules->detect();

        if (! $hasModules && ! $this->config('flags') && ! $this->config('roles')) {
            return false;
        }

        return ! Cache::has($this->declaredKey());
    }

    private function declaredKey(): string
    {
        return 'flags-client:declared:'.md5(json_encode([
            $this->config('url'), $this->config('token'), $this->config('flags'), $this->config('roles'),
            $this->modules->enabled() ? array_keys($this->modules->detect()) : [],
        ]));
    }

    private function reportedKey(string $type, string $key): string
    {
        return "flags-client:reported:{$this->connectionHash()}:{$type}:{$key}";
    }

    private function usedKey(string $key): string
    {
        return "flags-client:used:{$this->connectionHash()}:{$key}";
    }

    private function cacheKey(string $user, ?string $role): string
    {
        // v2: guarda flags y avisos (antes solo flags).
        return "flags-client:v2:{$this->connectionHash()}:{$this->environment()}:{$user}:{$role}";
    }

    /** Cambia si cambia el portal o el token: la caché anterior deja de usarse. */
    private function connectionHash(): string
    {
        return md5($this->config('url').'|'.$this->config('token'));
    }

    private function configured(): bool
    {
        return $this->config('url') && $this->config('token');
    }

    private function unreachable(ConnectionException $e): string
    {
        Log::warning('Portal de flags inalcanzable', ['error' => $e->getMessage()]);

        return "No se pudo conectar con {$this->config('url')}.";
    }

    /**
     * El token es de otro ambiente (p. ej. el .env de desarrollo copiado al servidor de
     * producción): el sistema sigue con sus valores por defecto, pero queda en el log.
     * Como mucho una vez cada 10 minutos, para no llenarlo.
     */
    private function logWrongEnvironment(Response $response): void
    {
        if ($response->json('status') === 'wrong_environment'
            && Cache::add("flags-client:wrong-environment:{$this->connectionHash()}", true, 600)) {
            Log::error('El token de flags no es de este ambiente: se usan los valores por defecto.', [
                'asked' => $this->environment(),
                'token' => $response->json('token_environment'),
                'message' => $response->json('message'),
            ]);
        }
    }

    private function failure(Response $response): string
    {
        return "El portal respondió {$response->status()}: ".($response->json('message') ?? 'error desconocido');
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return $this->app['config']->get("flags.{$key}", $default);
    }
}
