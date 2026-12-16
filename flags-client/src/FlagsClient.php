<?php

namespace FlagsPortal\Client;

use BackedEnum;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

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

    /** Rol ya leído en esta petición, por usuario (status() lo pide en cada flag). */
    private array $roleCache = [];

    private ?RoleSchema $schema = null;

    /** Roles del sistema ya buscados en este proceso (ver knownRoles()). */
    private ?array $knownRoles = null;

    /** Respuestas ya pedidas en esta petición, por usuario y rol. */
    private array $results = [];

    /** Flags y roles que el portal no conoce, para informarle al terminar. */
    private array $pending = ['flags' => [], 'roles' => []];

    /** Flags consultados en esta petición que no se informaron en la última hora. */
    private array $used = [];

    /** false si en esta petición el portal no respondió o rechazó el token: no se le informa nada. */
    private bool $canReport = true;

    public function __construct(
        private Application $app,
        private RouteModules $modules,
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
        return array_merge($this->defaults(), $this->status()['flags']);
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
        $this->roleCache = [];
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

        // El portal acepta 200 flags por envío: un sistema grande (un submódulo por
        // función de cada controller) los manda en varias partes.
        $chunks = array_chunk(array_values(array_merge($this->pending['flags'], $flags)), 200) ?: [[]];
        $roles = array_values(array_merge($this->pending['roles'], $this->declaredRoles()));
        $created = [];

        foreach ($chunks as $i => $chunk) {
            $result = $this->send($chunk, $i === 0 ? $roles : []);
            if (! $result['ok']) {
                return $result;
            }
            $created = array_merge($created, $result['created']);
        }

        return ['created' => $created] + $result;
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
            return array_merge($result, ['error' => 'Faltan FLAGS_URL o FLAGS_TOKEN en el .env.']);
        }

        if ($role !== null) {
            $this->remember('roles', $role, ['value' => $role]);
        }

        $cached = Cache::get($this->cacheKey($user, $role));
        if (is_array($cached)) {
            return array_merge($result, ['ok' => true, 'status' => 'approved'], $cached);
        }

        try {
            $response = $this->portal()->get('api/flags/'.$this->environment(), array_filter(
                ['user' => $user, 'role' => $role, 'email' => $this->userAttribute('email'), 'name' => $this->userAttribute('name')],
                fn ($value) => $value !== null,
            ));
        } catch (ConnectionException $e) {
            $this->canReport = false; // no sumar otra espera a cada petición

            return array_merge($result, ['error' => $this->unreachable($e)]);
        }

        // 403 = pendiente de aprobación: el portal sí acepta que le informe sus flags.
        $this->canReport = in_array($response->status(), [200, 403], true);

        if (! $response->successful()) {
            $this->logWrongEnvironment($response);

            return array_merge($result, ['error' => $this->failure($response), 'status' => $response->json('status')]);
        }

        $data = [
            'flags' => array_map('boolval', (array) $response->json('flags', [])),
            // Portales anteriores a los avisos no lo mandan.
            'notices' => array_filter((array) $response->json('notices', []), 'is_array'),
        ];
        Cache::put($this->cacheKey($user, $role), $data, (int) $this->config('cache_ttl', 30));

        return array_merge($result, ['ok' => true, 'status' => 'approved'], $data);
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

    /**
     * Atributos del usuario donde se busca el rol si la configuración no dice cuál
     * (FLAGS_ROLE_ATTRIBUTE). Pueden ser una columna, un enum o una relación (Role).
     */
    public const ROLE_ATTRIBUTES = [
        'role', 'rol', 'perfil', 'tipo_usuario', 'user_type', 'tipo', 'roles', 'perfiles', 'cargo', 'nivel',
        'privilegio', 'nivel_acceso', 'usertype',
        // Claves foráneas: el número se traduce al nombre con su relación o su tabla (roleFromId).
        'role_id', 'rol_id', 'id_rol', 'idrol', 'perfil_id', 'id_perfil', 'idperfil', 'tipo_usuario_id',
        'id_tipo_usuario', 'user_type_id', 'cargo_id', 'id_cargo', 'nivel_id', 'id_nivel',
    ];

    /** Tablas donde buscar el nombre de un rol guardado como número (role_id -> roles.name). */
    private const ROLE_TABLES = [
        'role' => ['roles', 'role'], 'rol' => ['roles', 'rols', 'rol'], 'perfil' => ['perfiles', 'perfils', 'perfil'],
        'tipo_usuario' => ['tipos_usuario', 'tipo_usuarios', 'tipos_usuarios', 'tipo_usuario'],
        'user_type' => ['user_types', 'user_type'], 'cargo' => ['cargos', 'cargo'], 'nivel' => ['niveles', 'nivel'],
    ];

    /** Columnas con el nombre del rol en su tabla. */
    private const ROLE_NAME_COLUMNS = ['name', 'nombre', 'descripcion', 'description', 'slug', 'rol', 'perfil', 'titulo', 'title', 'display_name'];

    private function role(): ?string
    {
        $user = $this->user();

        if ($user === null) {
            return null;
        }

        $key = spl_object_id($user).'|'.$user->getAuthIdentifier();
        if (! array_key_exists($key, $this->roleCache)) {
            $this->roleCache[$key] = $this->roleOf($user);
        }

        return $this->roleCache[$key];
    }

    private function roleOf(Authenticatable $user): ?string
    {
        if ($this->roleResolver !== null) {
            return $this->roleValue(($this->roleResolver)($user));
        }

        // spatie/laravel-permission: su primer rol, si no se configuró otro atributo.
        if (! $this->config('role') && method_exists($user, 'getRoleNames')) {
            return $this->roleValue($user->getRoleNames()->first());
        }
        // Bouncer o Laratrust: sus roles por nombre.
        if (! $this->config('role') && method_exists($user, 'getRoles')) {
            return $this->roleValue($user->getRoles());
        }

        $attribute = $this->roleAttribute($user);
        if (! $user instanceof Model) {
            return $attribute === null ? null : $this->roleValue($user->{$attribute});
        }
        // Nada con nombre de rol: la estructura de la base (una columna que apunta a una
        // tabla de roles, una tabla que une usuarios con roles o una columna sí/no).
        if ($attribute === null) {
            return $this->schema()->roleOf($user, $this->schema()->source($user));
        }
        // "tabla.columna" (tabla intermedia) en FLAGS_ROLE_ATTRIBUTE.
        if (str_contains($attribute, '.')) {
            return $this->schema()->roleOf($user, $this->schema()->sourceFor($user, $attribute));
        }
        if (RoleSchema::isAdminFlag($attribute, $user->getAttributes()[$attribute] ?? $user->getAttribute($attribute))) {
            return RoleSchema::booleanRole($attribute, $user->getAttribute($attribute));
        }

        return $this->storesId($user, $attribute)
            ? $this->roleFromId($user, $attribute, $user->getAttribute($attribute))
            : $this->roleValue($user->{$attribute});
    }

    /**
     * ¿El atributo guarda el número de otra tabla? role_id, id_perfil... o una columna
     * "rol" con números cuando existe su tabla (roles, perfiles...).
     */
    private function storesId(Model $user, string $attribute): bool
    {
        if ($this->isForeignKey($attribute)) {
            return true;
        }
        $raw = $user->getAttributes()[$attribute] ?? null;

        return ! $user->isRelation($attribute) && is_numeric($raw)
            && ($this->roleNames($attribute) !== [] || $this->schema()->sourceFor($user, $attribute) !== null);
    }

    /** role_id, id_rol, idperfil... (el rol guardado como número de otra tabla). */
    private function isForeignKey(string $attribute): bool
    {
        return (bool) preg_match('/(^id_?|_id$)/', $attribute);
    }

    /** "role_id" -> "role", "id_rol" -> "rol", "idperfil" -> "perfil" */
    private function foreignBase(string $attribute): string
    {
        return (string) preg_replace('/^id_?|_id$/', '', $attribute);
    }

    /**
     * Nombre del rol guardado como número: por la relación del modelo (role_id -> role())
     * o buscando en su tabla (roles, perfiles...). Si no se encuentra, el número.
     */
    private function roleFromId(Model $user, string $attribute, mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $base = $this->foreignBase($attribute);
        $relation = Str::camel($base);
        if ($user->isRelation($relation)) {
            $related = $user->getRelationValue($relation);
            if ($related instanceof Model) {
                return $this->roleValue($related);
            }
        }

        return $this->roleNames($attribute)[(string) $id]
            ?? $this->schema()->roleOf($user, $this->schema()->sourceFor($user, $attribute))
            ?? $this->roleValue($id);
    }

    /**
     * [id => nombre] de la tabla de roles de una clave foránea, o [] si no se encuentra.
     * Se guarda una hora.
     *
     * @return array<string, string>
     */
    private function roleNames(string $attribute): array
    {
        try {
            return Cache::remember('flags-client:role-names:'.$attribute, 3600, function () use ($attribute): array {
                $base = $this->foreignBase($attribute);
                foreach (self::ROLE_TABLES[$base] ?? [Str::plural($base), $base] as $table) {
                    if (! Schema::hasTable($table)) {
                        continue;
                    }
                    $columns = Schema::getColumnListing($table);
                    $name = collect(self::ROLE_NAME_COLUMNS)->first(fn (string $column) => in_array($column, $columns, true));
                    $key = collect(['id', 'id_'.$base, $base.'_id', 'id'.$base])->first(fn (string $column) => in_array($column, $columns, true));
                    if ($name !== null && $key !== null) {
                        return DB::table($table)->limit(100)->pluck($name, $key)
                            ->map(fn ($value) => mb_substr((string) $value, 0, 50))
                            ->mapWithKeys(fn ($value, $id) => [(string) $id => $value])->all();
                    }
                }

                return [];
            });
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Dónde se lee el rol, para php artisan flags:status:
     *   "columna rol_id (nombres de la tabla roles: Administrador, Vendedor...)"
     */
    public function roleSource(): string
    {
        if ($this->roleResolver !== null) {
            return 'una función propia (Flags::resolveRoleUsing)';
        }
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return 'no se encontró el modelo de usuarios (auth.providers.users.model)';
        }
        $user = new $class;
        if (! $this->config('role') && method_exists($user, 'getRoleNames')) {
            return 'Spatie (laravel-permission)';
        }
        if (! $this->config('role') && method_exists($user, 'getRoles')) {
            return method_exists($user, 'laratrustUserChecker') || method_exists($user, 'hasRole') ? 'Laratrust' : 'Bouncer';
        }
        $attribute = $this->roleAttribute($user) ?? $this->roleAttributeFromCasts($user);
        $roles = $this->findRoles();
        $list = $roles ? ' ('.implode(', ', array_slice($roles, 0, 6)).(count($roles) > 6 ? '...' : '').')' : '';
        $source = $this->schemaSourceInUse($user);
        if ($source !== null) {
            return $this->schema()->describe($source).$list;
        }
        if ($attribute === null) {
            return 'no se encontró'.($roles ? ' quién tiene cada rol; en el código salen'.$list : '')
                .': ejecutar php artisan flags:roles (o poner FLAGS_ROLE_ATTRIBUTE=<columna o relación del usuario> en el .env)';
        }

        return ($user->isRelation($attribute) ? "relación {$attribute}()" : "columna {$attribute}")
            .($roles ? ' ('.implode(', ', array_slice($roles, 0, 6)).(count($roles) > 6 ? '...' : '').')' : '');
    }

    /**
     * Columna o relación del usuario de donde se lee el rol ahora mismo, o null (también
     * con Spatie, Bouncer o una función propia, que no usan un atributo).
     */
    public function roleAttributeInUse(): ?string
    {
        $class = config('auth.providers.users.model');
        if ($this->roleResolver !== null || ! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }
        $user = new $class;
        if (! $this->config('role') && (method_exists($user, 'getRoleNames') || method_exists($user, 'getRoles'))) {
            return null;
        }

        return $this->roleAttribute($user) ?? $this->roleAttributeFromCasts($user)
            ?? $this->schema()->source($user)['attribute'] ?? null;
    }

    /**
     * Sitio de la base de donde se lee el rol (RoleSchema), si el rol no está en una
     * columna o relación normal del usuario.
     *
     * @return array<string, mixed>|null
     */
    private function schemaSourceInUse(Model $user): ?array
    {
        if ($this->roleResolver !== null
            || (! $this->config('role') && (method_exists($user, 'getRoleNames') || method_exists($user, 'getRoles')))) {
            return null;
        }
        $attribute = $this->roleAttribute($user) ?? $this->roleAttributeFromCasts($user);

        return $attribute === null ? $this->schema()->source($user) : $this->schema()->sourceFor($user, $attribute);
    }

    private function schema(): RoleSchema
    {
        return $this->schema ??= new RoleSchema;
    }

    /**
     * Atributo con el rol: el de la configuración o el primero de ROLE_ATTRIBUTES que
     * tenga el usuario (como columna o como relación).
     */
    private function roleAttribute(object $user): ?string
    {
        if ($attribute = $this->config('role')) {
            return (string) $attribute;
        }

        if (! $user instanceof Model) {
            return null;
        }

        // Sin usuario cargado (en la consola) no hay atributos: se miran las columnas de la tabla.
        $columns = $user->getAttributes() !== [] ? array_keys($user->getAttributes()) : $this->userColumns($user);
        foreach (self::ROLE_ATTRIBUTES as $attribute) {
            if (in_array($attribute, $columns, true) || $user->isRelation($attribute)) {
                return $attribute;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function userColumns(Model $user): array
    {
        try {
            return Schema::getColumnListing($user->getTable());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Texto del rol: enums (Role::Admin -> "admin"), modelos (su name, slug, nombre...)
     * o valores simples. null si no hay rol.
     */
    private function roleValue(mixed $role): ?string
    {
        if ($role instanceof BackedEnum) {
            $role = $role->value;
        } elseif ($role instanceof UnitEnum) {
            $role = $role->name;
        } elseif ($role instanceof Model) {
            $role = collect(['name', 'slug', 'nombre', 'key', 'code', 'codigo', 'system_name', 'display_name', 'descripcion', 'description', 'titulo', 'title'])
                ->map(fn (string $attribute) => $role->getAttribute($attribute))
                ->first(fn ($value) => is_scalar($value) && $value !== '') ?? $role->getKey();
        } elseif (is_iterable($role)) {
            $role = collect($role)->first();

            return $role === null || is_iterable($role) ? null : $this->roleValue($role);
        }

        return is_scalar($role) && $role !== '' ? mb_substr((string) $role, 0, 50) : null;
    }

    /**
     * Todos los roles del sistema, para que el portal los conozca desde el principio y
     * no solo cuando entra alguien con cada uno: los de la configuración ('roles'), los
     * casos del enum del atributo, la tabla de la relación (Role) o los roles de Spatie.
     * Se guarda una hora: no hace falta consultar la base de datos en cada petición.
     *
     * @return array<string, array{value: string, label: string|null}>
     */
    private function declaredRoles(): array
    {
        $roles = [];
        $labels = $this->knownLabels();
        foreach ($this->knownRoles() as $value) {
            $roles[$value] = ['value' => $value, 'label' => $labels[$value] ?? null];
        }
        foreach ((array) $this->config('roles', []) as $value => $label) {
            $roles[(string) $value] = ['value' => (string) $value, 'label' => $label];
        }

        return array_slice($roles, 0, 50, true);
    }

    /**
     * Nombres para mostrar de los roles leídos de la base (roles.display_name...).
     *
     * @return array<string, string>
     */
    private function knownLabels(): array
    {
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }

        try {
            $user = new $class;
            $labels = array_filter($this->schema()->rolesOf($this->schemaSourceInUse($user)));

            // El rol se lee por una relación (roles()) o una columna que la base no relaciona:
            // los nombres para mostrar salen igual de la tabla de roles que se reconoce sola.
            // Solo se usan los de los valores que se envían (declaredRoles busca por valor).
            return $labels ?: array_filter($this->schema()->rolesOf($this->schema()->source($user)));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function knownRoles(): array
    {
        if ($this->roleResolver !== null) {
            return []; // con una función propia no se sabe de dónde salen
        }

        // Es solo una ayuda para el portal: si algo falla (la caché, la tabla de roles...)
        // se envía sin roles en vez de romper el sistema.
        try {
            return $this->knownRoles ??= Cache::remember('flags-client:known-roles', 3600, fn (): array => $this->findRoles());
        } catch (Throwable) {
            return $this->knownRoles = [];
        }
    }

    /**
     * @return list<string>
     */
    private function findRoles(): array
    {
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }
        $user = new $class;

        $values = [];
        if (! $this->config('role') && method_exists($user, 'getRoleNames')) {
            $roleClass = config('permission.models.role');
            $values = is_string($roleClass) && class_exists($roleClass) ? $roleClass::query()->limit(50)->pluck('name')->all() : [];
        } elseif ($attribute = $this->roleAttribute($user) ?? $this->roleAttributeFromCasts($user)) {
            return $this->attributeRoles($user, $attribute);
        } else {
            // La estructura de la base o, si no dice nada, los roles que salen en el código.
            $values = array_keys($this->schema()->rolesOf($this->schema()->source($user))) ?: $this->schema()->fromCode();
        }

        return array_values(array_unique(array_filter(array_map(fn ($value) => $this->roleValue($value), $values))));
    }

    /**
     * Roles que hay en un atributo del usuario: los casos de su enum, los nombres de su
     * tabla (role_id -> roles.name), los registros de su relación o los valores distintos
     * de la columna. Para php artisan flags:roles. [] si no se encuentra nada o falla.
     *
     * @return list<string>
     */
    public function rolesOf(string $attribute): array
    {
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }

        try {
            return $this->attributeRoles(new $class, $attribute);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Nombres para mostrar de los roles de un atributo, si la base los tiene
     * (roles.display_name...): [valor => nombre].
     *
     * @return array<string, string>
     */
    public function roleLabels(string $attribute): array
    {
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }

        try {
            return array_filter($this->schema()->rolesOf($this->schema()->sourceFor(new $class, $attribute)));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function attributeRoles(Model $user, string $attribute): array
    {
        $values = [];
        $cast = $user->getCasts()[$attribute] ?? null;
        $source = str_contains($attribute, '.') || in_array(strtolower($attribute), RoleSchema::ADMIN_FLAGS, true)
            ? $this->schema()->sourceFor($user, $attribute) : null;
        if ($source !== null) {
            $values = array_keys($this->schema()->rolesOf($source));
        } elseif (is_string($cast) && function_exists('enum_exists') && enum_exists($cast)) {
            $values = $cast::cases();
        } elseif ($user->isRelation($attribute) && method_exists($user, $attribute)) {
            $values = $user->{$attribute}()->getRelated()->newQuery()->limit(50)->get()->all();
        } elseif (in_array($attribute, $this->userColumns($user), true)) {
            // Lo que hay guardado en la columna. Con más de 50 valores no es un rol.
            $values = DB::table($user->getTable())->whereNotNull($attribute)->distinct()->orderBy($attribute)->limit(51)->pluck($attribute)->all();
            if (count($values) > 50) {
                return [];
            }
            // Números de otra tabla (role_id, o "rol" con números): sus nombres.
            $names = $this->roleNames($attribute) ?: $this->schema()->idNames($this->schema()->sourceFor($user, $attribute));
            if ($this->isForeignKey($attribute) || ($names && collect($values)->every(fn ($value) => is_numeric($value)))) {
                $values = $names ? array_values($names) : $values;
            }
            // Los que permite la columna (enum o CHECK), aunque nadie los tenga todavía.
            $values = array_merge($values, $this->schema()->choices($user, $attribute));
        } elseif ($this->isForeignKey($attribute)) {
            $values = array_values($this->roleNames($attribute)) ?: array_keys($this->schema()->rolesOf($this->schema()->sourceFor($user, $attribute)));
        }

        return array_values(array_unique(array_filter(array_map(fn ($value) => $this->roleValue($value), $values))));
    }

    /**
     * Informa al portal de estos roles (p. ej. escritos a mano en php artisan flags:roles).
     * El portal los guarda: no hace falta volver a enviarlos.
     *
     * @param  list<string|array{value: string, label?: string|null}>  $roles  ['Cajero', ['value' => '1', 'label' => 'Administrador']]
     * @return array{ok: bool, message: string, status: string|null, created: array<int, string>}
     */
    public function sendRoles(array $roles): array
    {
        $list = [];
        foreach ($roles as $role) {
            [$value, $label] = is_array($role) ? [(string) $role['value'], $role['label'] ?? null] : [(string) $role, null];
            $value = mb_substr(trim($value), 0, 50);
            if ($value !== '') {
                $list[$value] = ['value' => $value, 'label' => $label !== null && $label !== '' ? mb_substr($label, 0, 100) : null];
            }
        }

        return $this->send([], array_slice(array_values($list), 0, 50));
    }

    /** Sin usuario cargado no hay columnas: el atributo se busca entre los casts. */
    private function roleAttributeFromCasts(Model $user): ?string
    {
        foreach (self::ROLE_ATTRIBUTES as $attribute) {
            if (array_key_exists($attribute, $user->getCasts())) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * ¿Cambiaron los módulos (rutas nuevas) o lo declarado en la configuración
     * desde el último envío? La primera petición tras instalar el paquete siempre
     * da true: así el portal conoce los módulos del sistema nada más conectarse.
     */
    private function declaredChanged(): bool
    {
        $hasModules = $this->modules->enabled() && $this->modules->detect();

        if (! $hasModules && ! $this->config('flags') && ! $this->declaredRoles()) {
            return false;
        }

        return ! Cache::has($this->declaredKey());
    }

    private function declaredKey(): string
    {
        return 'flags-client:declared:'.md5(json_encode([
            $this->config('url'), $this->config('token'), $this->config('flags'), $this->declaredRoles(),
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
