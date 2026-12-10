<?php

namespace FlagsPortal\Client;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Detecta los "módulos" de un sistema a partir de sus rutas, sin tocar su código.
 *
 * Todas las URL que empiezan igual forman un módulo:
 *   productos, productos/crear, productos/{id}/editar  ->  "modulo-productos"
 *   api/clientes, api/clientes/{id}                    ->  "modulo-api-clientes"
 *
 * Y el tramo siguiente, un submódulo dentro de él (dos niveles como máximo):
 *   reportes/stock, reportes/stock/{fecha}  ->  "modulo-reportes-stock" (padre "modulo-reportes")
 *   productos/{id}/imagenes                 ->  "modulo-productos-imagenes"
 * No cuentan como submódulo los parámetros ({id}) ni las acciones (create, listar...).
 * Se saltan las versiones (api/v1/clientes) y los parámetros iniciales ({locale}/productos).
 * Si el padre está apagado, sus submódulos también lo están.
 *
 * Con 'by' => 'controller' (FLAGS_MODULES_BY=controller) manda el código en vez de la URL:
 * cada controller es un módulo y cada una de sus funciones, un submódulo:
 *   VentasController@index, VentasController@anular  ->  "modulo-ventas" con los
 *   submódulos "modulo-ventas-index" (Listado) y "modulo-ventas-anular"
 *   Admin\UsuarioController@edit                      ->  "modulo-admin-usuario-edit"
 * Las rutas sin controller propio (funciones anónimas, Route::view, Inertia::render...)
 * no son módulos y nunca se bloquean. Los controllers de Auth\ (inicio de sesión) tampoco.
 *
 * Con 'by' => 'carpeta' (FLAGS_MODULES_BY=carpeta), tres niveles: la carpeta del controller
 * es el módulo, el controller un submódulo y cada función su propio flag:
 *   Ventas\FacturaController@anular  ->  "modulo-ventas" › "modulo-ventas-factura" › "modulo-ventas-factura-anular"
 *   Ventas\VentasController@index    ->  "modulo-ventas" › "modulo-ventas-index" (se llama como su carpeta)
 *   ClienteController@index          ->  "modulo-cliente" › "modulo-cliente-index" (sin carpeta)
 * Las carpetas que solo agrupan (Admin, Api, Modulos... ver 'group_prefixes') y las versiones
 * (V1) no cuentan. Es la misma regla que flags.php (PHP sin framework) con 'by' => 'carpeta'.
 *
 * Con 'menu' => true (lo normal), antes que todo eso manda el MENÚ del sistema: se lee de
 * sus vistas Blade (ver MenuParser) y cada opción agrupa el controller al que lleva:
 *   <li class="nav-header">VENTAS</li> <a href="{{ route('facturas.index') }}">Facturas</a>
 *   FacturaController@anular  ->  "modulo-ventas" › "modulo-ventas-facturas" › "modulo-ventas-facturas-anular"
 * Los nombres salen del menú (los que ve el usuario). Lo que no está en el menú sigue la
 * regla de 'by'. Los menús que se arman en el navegador (Vue, React) no se pueden leer.
 *
 * Por controller y por carpeta, las funciones que van en pareja son un solo flag:
 * create + store -> "alta" y edit + update -> "edicion" (apagar el formulario sin apagar
 * el guardado no tendría sentido).
 */
class RouteModules
{
    /**
     * Primeros tramos que NUNCA son módulos, diga lo que diga la configuración:
     * apagarlos podría dejar a todos sin poder iniciar sesión.
     */
    public const ALWAYS_IGNORED = [
        'login', 'logout', 'register', 'password', 'forgot-password', 'reset-password',
        'email', 'verify-email', 'confirm-password', 'two-factor-challenge', 'two-factor',
        'user', 'passkeys', 'passkey', '.well-known', 'sanctum', 'broadcasting', 'livewire',
        '_ignition', '_debugbar', '_inertia', 'telescope', 'horizon', 'storage', 'up',
    ];

    /**
     * Controllers que trae Laravel o sus kits de inicio (Breeze, Jetstream, laravel/ui,
     * Fortify): inicio de sesión, registro, contraseñas y verificación de email. Nunca son
     * módulos, estén en la carpeta que estén: apagarlos dejaría a todos sin poder entrar.
     */
    public const FRAMEWORK_CONTROLLERS = [
        'AuthenticatedSessionController', 'RegisteredUserController', 'PasswordResetLinkController',
        'NewPasswordController', 'PasswordController', 'ConfirmablePasswordController',
        'EmailVerificationPromptController', 'EmailVerificationNotificationController', 'VerifyEmailController',
        'LoginController', 'RegisterController', 'ForgotPasswordController', 'ResetPasswordController',
        'ConfirmPasswordController', 'VerificationController', 'LogoutController',
        'TwoFactorAuthenticatedSessionController', 'TwoFactorAuthenticationController', 'PasskeyController',
        'CsrfCookieController', 'HandleInertiaRequests', 'RedirectController', 'ViewController',
    ];

    /**
     * Ajustes de la cuenta de los starter kits de Laravel (settings/profile, settings/password,
     * settings/appearance, settings/security... y /profile de Breeze): son del usuario, no un
     * módulo del sistema. Apagarlos dejaría a todos sin poder cambiar su contraseña.
     * Un settings/empresa propio del sistema sí es un módulo.
     */
    public const STARTER_KIT_SETTINGS = [
        'profile', 'password', 'appearance', 'security', 'two-factor', 'passkeys', 'sessions', 'delete-account',
    ];

    /** Controllers de esos ajustes (en Settings\, o ProfileController de Breeze). */
    public const STARTER_KIT_CONTROLLERS = [
        'ProfileController', 'PasswordController', 'SecurityController', 'AppearanceController',
        'TwoFactorAuthenticationController', 'SessionsController', 'DeleteUserController',
    ];

    /**
     * Tramos que son una acción sobre el módulo, no un submódulo: productos/create,
     * productos/listar, productos/{id}/detalle.
     */
    public const ACTIONS = [
        'create', 'edit', 'store', 'update', 'destroy', 'delete', 'show', 'index', 'new',
        'list', 'search', 'export', 'import', 'print', 'download', 'upload', 'detail', 'details',
        'toggle', 'restore', 'duplicate', 'dismiss', 'datatable', 'ajax',
        'crear', 'editar', 'nuevo', 'nueva', 'guardar', 'actualizar', 'eliminar', 'borrar', 'ver',
        'lista', 'listar', 'listado', 'buscar', 'exportar', 'importar', 'imprimir', 'descargar',
        'subir', 'detalle', 'detalles', 'agregar', 'registrar', 'modificar', 'duplicar', 'restaurar',
    ];

    /**
     * Primeros tramos que solo agrupan (/panel/usuarios, /api/clientes): el módulo es el
     * tramo siguiente. Se usan si la configuración no trae "group_prefixes".
     */
    public const GROUP_PREFIXES = ['api', 'admin', 'panel', 'dashboard', 'sistema', 'app', 'modulos', 'modules'];

    private array $config;

    /** Funciones típicas de un controller, con un nombre que se entienda en el portal. */
    public const METHOD_LABELS = [
        'index' => 'Listado', 'create' => 'Formulario de alta', 'store' => 'Guardar nuevo',
        'show' => 'Ver detalle', 'edit' => 'Formulario de edición', 'update' => 'Guardar cambios',
        'destroy' => 'Eliminar', 'alta' => 'Alta (formulario y guardar)',
        'edicion' => 'Edición (formulario y guardar)',
    ];

    /** Funciones que van en pareja: un solo flag para el formulario y para guardar. */
    public const METHOD_GROUPS = ['create' => 'alta', 'store' => 'alta', 'edit' => 'edicion', 'update' => 'edicion'];

    /** Resultado de detect(), para no recorrer las rutas más de una vez por proceso. */
    private ?array $detected = null;

    /** @var array<string, list<string>> key => de dónde sale (lo llena detect()) */
    private array $origins = [];

    /** @var array<string, list<string>> key => nombres de su camino: ['Ventas', 'Facturas'] */
    private array $paths = [];

    /** @var array<string, int>|null votos de cada par de nombres en un sentido (ver directions()) */
    private ?array $votes = null;

    /** Cuánto pesa cada fuente al decidir el orden de un par de nombres. */
    public const VOTE_WEIGHTS = ['menú' => 3, 'nombre de ruta' => 2, 'URL' => 1, 'carpetas del código' => 1];

    /** Menú leído de las vistas (ver menu()). */
    private ?array $menu = null;

    /** Opciones del menú por URI (ver menuPlaces()). */
    private ?array $menuPlaces = null;

    public function __construct(private readonly Router $router, array $config)
    {
        // Valores que falten si el sistema publicó su config/flags.php con un "modules" parcial.
        $this->config = [
            'enabled' => true,
            'prefix' => 'modulo-',
            'group_prefixes' => self::GROUP_PREFIXES,
            'ignore' => [],
            'submodules' => true,
            'by' => 'url',
            'menu' => true,
            'menu_views' => null,
            'majority' => true,
            ...$config,
        ];
    }

    public function enabled(): bool
    {
        return (bool) $this->config['enabled'];
    }

    /** De dónde salen los módulos: 'url', 'controller' o 'carpeta'. */
    public function mode(): string
    {
        return match ($this->config['by']) {
            'controller' => 'controller',
            'carpeta', 'folder' => 'carpeta',
            default => 'url',
        };
    }

    /**
     * Módulos y submódulos del sistema, listos para enviar al portal:
     *   ['modulo-reportes' => ['key' => ..., 'name' => ..., 'description' => ..., 'default' => true, 'parent' => null],
     *    'modulo-reportes-stock' => [..., 'parent' => 'modulo-reportes'], ...]
     *
     * @return array<string, array{key: string, name: string, description: string, default: bool, parent: string|null}>
     */
    public function detect(): array
    {
        if ($this->detected !== null) {
            return $this->detected;
        }

        $this->menu(true);
        $modules = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $levels = $this->levelsFor($route);

            $labels = [];
            foreach ($levels as $i => $level) {
                $labels[] = $level['label'];
                $this->paths[$level['key']] ??= $labels;
                $modules[$level['key']] ??= [
                    'key' => $level['key'],
                    'name' => $i === 0 ? 'Módulo '.$level['label'] : 'Submódulo '.implode(' › ', $labels),
                    'sources' => [],
                    'parent' => $i === 0 ? null : $levels[$i - 1]['key'],
                    'uris' => [],
                ];
                $modules[$level['key']]['sources'][$level['source']] = true;
                $modules[$level['key']]['uris'][$route->uri()] = true;
            }
        }

        ksort($modules);
        $this->origins = array_map(fn (array $module) => array_keys($module['sources']), $modules);

        return $this->detected = array_map(fn (array $module) => [
            'key' => $module['key'],
            'name' => mb_substr($module['name'], 0, 255),
            'description' => mb_substr('Detectado solo: '.implode(', ', array_keys($module['sources'])).', '.count($module['uris']).' ruta(s): /'
                .implode(', /', array_slice(array_keys($module['uris']), 0, 8)), 0, 1000),
            'default' => true,
            'parent' => $module['parent'],
        ], $modules);
    }

    /**
     * De dónde sale cada módulo, para revisar uno mal colocado (php artisan flags:status --modules):
     *   ['modulo-ventas' => ['menú «Ventas»'], 'modulo-ventas-facturas' => ['URL /ventas/facturas']]
     * Un módulo con varias fuentes junta rutas que llegaron a él por caminos distintos.
     *
     * @return array<string, list<string>>
     */
    public function origins(): array
    {
        $this->detect();

        return $this->origins;
    }

    /**
     * Submódulos invertidos: el mismo par de nombres en los dos sentidos ("Reportes › Ventas"
     * y "Ventas › Reportes"). Suele pasar cuando el menú agrupa de una forma y la URL o las
     * carpetas del código de la otra.
     *
     * @return list<array{0: string, 1: string}> pares de keys
     */
    public function inversions(): array
    {
        $this->detect();
        $pairs = [];
        foreach ($this->paths as $key => $path) {
            if (count($path) >= 2) {
                $pairs[$this->pairKey($path[count($path) - 2], $path[count($path) - 1])][] = $key;
            }
        }

        $found = [];
        foreach ($this->paths as $key => $path) {
            if (count($path) < 2) {
                continue;
            }
            foreach ($pairs[$this->pairKey($path[count($path) - 1], $path[count($path) - 2])] ?? [] as $other) {
                if ($key < $other) {
                    $found[] = [$key, $other];
                }
            }
        }

        return $found;
    }

    /** "Reportes", "Ventas" -> "reporte|venta" (sin tildes ni plurales). */
    private function pairKey(string $parent, string $child): string
    {
        return $this->normalize($parent).'|'.$this->normalize($child);
    }

    /** "Reportes" -> "reporte", "NotaCredito" / "Notas de crédito" -> "nota-credito" / "nota-de-credito" */
    private function normalize(string $label): string
    {
        $slug = Str::slug((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $label));

        return implode('-', array_map(fn (string $word) => self::singular($word), array_filter(explode('-', $slug))));
    }

    /**
     * Pone el módulo y el submódulo en el orden de la mayoría. Si el menú agrupa
     * "Reportes › Ventas" y una ruta salió "Ventas › Reportes" (por su URL o su carpeta),
     * se le da la vuelta para que todo el sistema vaya en el mismo sentido. Las funciones
     * del controller siempre quedan abajo.
     *
     * @param  list<array{key: string, label: string, source: string}>  $levels
     * @return list<array{key: string, label: string, source: string}>
     */
    private function orient(array $levels): array
    {
        if (! $this->config['majority'] || count($levels) < 2
            || str_starts_with($levels[0]['source'], 'función ') || str_starts_with($levels[1]['source'], 'función ')) {
            return $levels;
        }
        [$keep, $reason] = $this->order($this->normalize($levels[0]['label']), $this->normalize($levels[1]['label']));
        if ($keep) {
            return $levels;
        }

        // Tramo de cada nivel en la key: modulo-ventas › modulo-ventas-reportes -> ['ventas', 'reportes'].
        $parts = [];
        $previous = null;
        foreach ($levels as $level) {
            $base = $previous === null ? $this->config['prefix'] : $previous.'-';
            if (! str_starts_with($level['key'], $base)) {
                return $levels;
            }
            $parts[] = substr($level['key'], strlen($base));
            $previous = $level['key'];
        }

        // Los dos niveles dicen de dónde salió la ruta (la fuente más concreta) y que se giró.
        $source = $levels[1]['source']." (se le dio la vuelta: {$reason})";
        [$levels[0], $levels[1]] = [$levels[1], $levels[0]];
        [$parts[0], $parts[1]] = [$parts[1], $parts[0]];
        $levels[0]['source'] = $source;
        $levels[1]['source'] = $source;
        foreach ($levels as $i => $level) {
            $levels[$i]['key'] = substr($this->config['prefix'].implode('-', array_slice($parts, 0, $i + 1)), 0, 100);
        }

        return $levels;
    }

    /**
     * ¿El par va en este orden ($parent › $child)? Cada par tiene un solo orden en todo el
     * sistema, así que nunca quedan "Reportes › Ventas" y "Ventas › Reportes" a la vez:
     *   1. lo que diga el menú (es lo que ve el usuario), haya las páginas que haya;
     *   2. si el menú no lo ordena, la mayoría del código (nombre de ruta, URL, carpetas);
     *   3. si empatan, cómo quedaron las rutas;
     *   4. si siguen empatados, arriba el nombre más general (el que agrupa más cosas);
     *   5. y si no, el orden alfabético, para que el resultado sea siempre el mismo.
     * Un par que solo aparece en un sentido no se toca.
     *
     * @return array{0: bool, 1: string} [¿se deja así?, por qué se le da la vuelta]
     */
    private function order(string $parent, string $child): array
    {
        $votes = $this->directions();
        $kept = 0;
        $reversed = 0;
        foreach (['menu' => 'el menú', 'code' => 'el código', 'levels' => 'las rutas'] as $bucket => $who) {
            $kept = $votes[$bucket]["{$parent}|{$child}"] ?? 0;
            $reversed = $votes[$bucket]["{$child}|{$parent}"] ?? 0;
            if ($kept !== $reversed) {
                return [$kept > $reversed, "{$who} lo ordena al revés, {$reversed} votos contra {$kept}"];
            }
        }
        $seen = fn (string $direction) => isset($votes['menu'][$direction]) || isset($votes['code'][$direction]) || isset($votes['levels'][$direction]);
        if (! $seen("{$child}|{$parent}")) {
            return [true, ''];
        }

        $partners = fn (string $name) => count($votes['partners'][$name] ?? []);
        if ($partners($parent) !== $partners($child)) {
            return [$partners($parent) > $partners($child), "empate: «{$child}» agrupa más cosas que «{$parent}»"];
        }

        return [strcmp($parent, $child) <= 0, 'empate: por orden alfabético'];
    }

    /**
     * Votos de cada par de nombres en cada sentido, sumando todas las rutas, por fuente:
     *   ['menu' => ['reporte|venta' => 3], 'code' => ['venta|reporte' => 2], 'levels' => [...],
     *    'partners' => ['reporte' => ['venta' => true, 'compra' => true]]]
     * 'code' suma el nombre de la ruta (ventas.reportes.index), la URL y las carpetas del
     * controller, con su peso (VOTE_WEIGHTS); 'levels', cómo quedó cada ruta. Se guarda 5 minutos.
     *
     * @return array{menu: array<string, int>, code: array<string, int>, levels: array<string, int>, partners: array<string, array<string, bool>>}
     */
    public function directions(): array
    {
        if ($this->votes !== null) {
            return $this->votes;
        }

        $count = fn () => $this->countVotes();
        try {
            $signature = md5(json_encode($this->config).implode("\n", array_map(
                fn (Route $route) => $route->uri().'|'.$route->getActionName().'|'.$route->getName(),
                $this->router->getRoutes()->getRoutes(),
            )));
            $votes = Cache::remember('flags-portal:order:v2:'.$signature, 300, $count);
        } catch (Throwable) {
            $votes = $count();
        }

        return $this->votes = is_array($votes) && isset($votes['menu']) ? $votes : ['menu' => [], 'code' => [], 'levels' => [], 'partners' => []];
    }

    /** @return array{menu: array<string, int>, code: array<string, int>, levels: array<string, int>, partners: array<string, array<string, bool>>} */
    private function countVotes(): array
    {
        $votes = ['menu' => [], 'code' => [], 'levels' => [], 'partners' => []];
        $add = function (array $names, int $weight, string $bucket = 'code') use (&$votes): void {
            $names = array_values(array_filter(array_map(fn (string $name) => $this->normalize($name), $names)));
            for ($i = 0; $i + 1 < count($names); $i++) {
                [$a, $b] = [$names[$i], $names[$i + 1]];
                if ($a !== $b) {
                    $votes[$bucket]["{$a}|{$b}"] = ($votes[$bucket]["{$a}|{$b}"] ?? 0) + $weight;
                    $votes['partners'][$a][$b] = true;
                    $votes['partners'][$b][$a] = true;
                }
            }
        };

        $menu = $this->menu();
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $levels = $this->rawLevelsFor($route);
            if ($levels === []) {
                continue; // no es un módulo (login, closures en modo controller...)
            }
            // Cómo quedó la ruta (sin las funciones): así ningún par se queda sin votos.
            $add(array_column(array_filter($levels, fn (array $level) => ! str_starts_with($level['source'], 'función ')), 'label'), 1, 'levels');
            $class = $this->ownControllerClass($route);
            $labels = $class !== null ? ($menu['controllers'][$class] ?? null) : ($menu['uris'][$route->uri()] ?? null);
            if ($labels !== null) {
                $add($labels, self::VOTE_WEIGHTS['menú'], 'menu');
            }
            $name = (string) $route->getName();
            if ($name !== '' && ! str_starts_with($name, 'generated::')) {
                $add($this->nameWords($name), self::VOTE_WEIGHTS['nombre de ruta']);
            }
            $add($this->uriWords($route->uri()), self::VOTE_WEIGHTS['URL']);
            if ($class !== null) {
                $add($this->classWords($class), self::VOTE_WEIGHTS['carpetas del código']);
            }
        }

        return $votes;
    }

    private function ownControllerClass(Route $route): ?string
    {
        try {
            $class = $route->getControllerClass();
        } catch (Throwable) {
            return null;
        }

        return is_string($class) && $this->isOwnController($class) ? $class : null;
    }

    /** "ventas.reportes.index" -> ['ventas', 'reportes'] (sin la acción ni los prefijos que solo agrupan). */
    private function nameWords(string $name): array
    {
        return $this->meaningful(explode('.', $name));
    }

    /** "admin/ventas/{id}/reportes/edit" -> ['ventas', 'reportes'] */
    private function uriWords(string $uri): array
    {
        return $this->meaningful(array_map(
            fn (string $part) => (string) preg_replace('/\.[a-z0-9]{1,5}$/i', '', $part),
            array_filter(explode('/', trim($uri, '/')), fn (string $part) => ! $this->isParameter($part)),
        ));
    }

    /** "App\Http\Controllers\Admin\Ventas\ReporteController" -> ['Ventas', 'Reporte'] */
    private function classWords(string $class): array
    {
        $relative = Str::contains($class, '\\Controllers\\') ? Str::afterLast($class, '\\Controllers\\') : class_basename($class);
        $parts = explode('\\', Str::beforeLast($relative, 'Controller') ?: $relative);
        if (preg_match('/^Modules\\\\([^\\\\]+)\\\\/', $class, $match) && ! Str::startsWith($class, $this->appNamespace())) {
            array_unshift($parts, $match[1]);
        }

        return $this->meaningful($parts);
    }

    /**
     * Quita lo que no nombra un módulo: acciones (index, edit...), prefijos que solo agrupan
     * (admin, api...), versiones (v1) y vacíos.
     *
     * @param  array<int, string>  $parts
     * @return list<string>
     */
    private function meaningful(array $parts): array
    {
        $groups = array_map('strtolower', (array) $this->config['group_prefixes']);

        return array_values(array_filter($parts, function (string $part) use ($groups): bool {
            $lower = strtolower(Str::kebab($part));

            return $lower !== '' && ! preg_match('/^v\d+(\.\d+)?$/', $lower)
                && ! in_array($lower, self::ACTIONS, true) && ! in_array($lower, $groups, true)
                && ! isset(self::METHOD_LABELS[$lower]) && ! isset(self::METHOD_GROUPS[$lower]);
        }));
    }

    /**
     * Módulo y submódulos de una ruta, primero el de arriba. Es lo que usa el bloqueo:
     * la ruta está disponible solo si todos están encendidos.
     *
     * @return list<string>
     */
    public function modulesForRoute(Route $route): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return array_column($this->levelsFor($route), 'key');
    }

    /**
     * Niveles (módulo y submódulos) de una ruta, con el módulo y el submódulo en el orden
     * que dice la mayoría de las fuentes (ver orient()).
     *
     * @return list<array{key: string, label: string, source: string}>
     */
    private function levelsFor(Route $route): array
    {
        return $this->orient($this->rawLevelsFor($route));
    }

    /**
     * Niveles (módulo y submódulos) de una ruta según 'by': por URL, controller o carpeta.
     *
     * @return list<array{key: string, label: string, source: string}>
     */
    private function rawLevelsFor(Route $route): array
    {
        // La URL manda siempre en lo que nunca se apaga (login, password...).
        $segments = $this->segmentsFor($route->uri());
        if ($segments === [] && $this->isIgnoredUri($route->uri())) {
            return [];
        }

        // Lo que está en el menú del sistema va donde dice el menú.
        $menu = $this->menuLevels($route);
        if ($menu !== null) {
            return $menu;
        }

        // Lo que no está en el menú pero cuelga de una opción (/ventas/imprimir/{id}) o se
        // llama igual que una (/ajax/clientes), va con ella.
        $near = $this->nearMenuLevels($route);
        if ($near !== null) {
            return $near;
        }

        // Por controller solo cuentan las rutas con un controller del sistema: el resto
        // (Route::view, closures, paquetes) no es un módulo y no se apaga.
        if ($this->mode() !== 'url') {
            return $this->controllerLevels($route) ?? [];
        }

        return array_map(fn (string $segment) => [
            'key' => $this->keyFor($segment),
            'label' => str_contains($segment, '/') && $segment !== $segments[0]
                ? $this->label(substr($segment, strlen($segments[0]) + 1))
                : $this->label($segment),
            'source' => "URL /{$segment}",
        ], $segments);
    }

    /**
     * Niveles de una ruta según el menú del sistema, o null si la ruta no está en él.
     * Un controller del menú lleva debajo sus funciones; una ruta sin controller
     * (Route::view...) es solo la opción del menú.
     *
     * @return list<array{key: string, label: string, source: string}>|null
     */
    private function menuLevels(Route $route): ?array
    {
        $menu = $this->menu();
        if ($menu['controllers'] === [] && $menu['uris'] === []) {
            return null;
        }

        $own = $this->controllerLevels($route); // null = sin controller propio, [] = ignorado (Auth...)
        if ($own === []) {
            return [];
        }
        $class = $own !== null ? $route->getControllerClass() : null;
        $labels = $class !== null ? ($menu['controllers'][$class] ?? null) : ($menu['uris'][$route->uri()] ?? null);
        if ($labels === null) {
            return null;
        }

        $levels = array_map(fn (string $label) => ['words' => [Str::slug($label)], 'label' => $label, 'source' => "menú «{$label}»"], $labels);

        $method = $class !== null ? $route->getActionMethod() : '';
        if ($class !== null && $this->config['submodules'] && $method !== '__invoke' && $method !== $class && $method !== '') {
            $group = self::METHOD_GROUPS[$method] ?? null;
            $levels[] = [
                'words' => [$group ?? Str::kebab($method)],
                // El nombre que le da el menú, si alguna opción lleva justo a esta función.
                'label' => $menu['functions']["{$class}@{$method}"] ?? self::METHOD_LABELS[$group ?? $method] ?? Str::headline($method),
                'source' => 'función '.class_basename($class)."@{$method}",
            ];
        }

        $result = [];
        $path = [];
        foreach ($levels as $level) {
            $path = [...$path, ...$level['words']];
            $result[] = ['key' => $this->keyFor(implode('-', $path)), 'label' => $level['label'], 'source' => $level['source']];
        }

        return $result;
    }

    /**
     * Niveles de una ruta que no está en el menú, pero va con una de sus opciones:
     *   - debajo de ella: finance/transactions/print/{id}  ->  Finance › Transactions
     *   - con el mismo nombre: ajax/customers  ->  Sales › Customers (si solo una se llama así)
     * null si no hay ninguna o hay varias igual de parecidas.
     *
     * @return list<array{key: string, label: string, source: string}>|null
     */
    private function nearMenuLevels(Route $route): ?array
    {
        $places = $this->menuPlaces();
        if ($places === []) {
            return null;
        }

        $uri = strtolower(trim((string) preg_replace('#\{[^}]*\}#', '', $route->uri()), '/'));
        $uri = (string) preg_replace('#/+#', '/', rtrim($uri, '/'));
        if ($uri === '') {
            return null;
        }

        // 1. Debajo de una opción: la más larga que la contenga.
        $best = null;
        foreach (array_keys($places) as $placeUri) {
            if (str_starts_with($uri.'/', $placeUri.'/') && $uri !== $placeUri
                && ($best === null || strlen($placeUri) > strlen($best))) {
                $best = $placeUri;
            }
        }
        if ($best !== null) {
            return $this->placeLevels($places[$best], "debajo de /{$best}: /{$route->uri()}");
        }

        // 2. Con el mismo nombre, sin lo que solo agrupa (ajax, api, admin...).
        $parts = array_values(array_filter(explode('/', $uri), fn (string $part) => ! in_array(
            $part, ['ajax', ...array_map('strtolower', (array) $this->config['group_prefixes'])], true,
        ) && ! preg_match('/^v\d+(\.\d+)*$/', $part)));
        // ajax/clientes/store -> "clientes": la acción del final no es parte del nombre.
        while (count($parts) > 1 && in_array(end($parts), [...self::ACTIONS, 'search', 'buscar', 'store', 'update', 'destroy'], true)) {
            array_pop($parts);
        }
        if ($parts === []) {
            return null;
        }
        $wanted = $this->normalize(implode(' ', $parts));

        foreach ([true, false] as $whole) {
            $found = [];
            foreach ($places as $placeUri => $labels) {
                $names = $whole
                    ? [$this->normalize(implode(' ', $labels)), $this->normalize(str_replace('/', ' ', $placeUri))]
                    : [$this->normalize((string) end($labels)), $this->normalize((string) Str::afterLast($placeUri, '/'))];
                if (in_array($wanted, $names, true)) {
                    $found[implode('|', $labels)] = $labels;
                }
            }
            if (count($found) === 1) {
                return $this->placeLevels(reset($found), "mismo nombre: /{$route->uri()}");
            }
            if (count($found) > 1) {
                return null; // varias opciones se llaman así: no se adivina
            }
        }

        return null;
    }

    /**
     * Opciones del menú por su URI (sin parámetros): 'finance/transactions' => ['Finance', 'Transactions'].
     *
     * @return array<string, list<string>>
     */
    private function menuPlaces(): array
    {
        if ($this->menuPlaces !== null) {
            return $this->menuPlaces;
        }

        $menu = $this->menu();
        $places = [];
        if ($menu['controllers'] !== [] || $menu['uris'] !== []) {
            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                if (! in_array('GET', $route->methods(), true)) {
                    continue;
                }
                try {
                    $class = $route->getControllerClass();
                } catch (Throwable) {
                    $class = null;
                }
                $labels = is_string($class) && isset($menu['controllers'][$class])
                    ? ($route->getActionMethod() === 'index' ? $menu['controllers'][$class] : null)
                    : ($menu['uris'][$route->uri()] ?? null);
                $uri = strtolower(trim((string) preg_replace('#\{[^}]*\}#', '', $route->uri()), '/'));
                $uri = (string) preg_replace('#/+#', '/', rtrim($uri, '/'));
                if ($labels !== null && $uri !== '') {
                    $places[$uri] ??= $labels;
                }
            }
        }

        return $this->menuPlaces = $places;
    }

    /**
     * @param  list<string>  $labels
     * @return list<array{key: string, label: string, source: string}>
     */
    private function placeLevels(array $labels, string $why): array
    {
        $result = [];
        $path = [];
        foreach ($labels as $i => $label) {
            $path[] = Str::slug($label);
            $result[] = [
                'key' => $this->keyFor(implode('-', $path)),
                'label' => $label,
                'source' => $i === count($labels) - 1 ? "menú «{$label}» ({$why})" : "menú «{$label}»",
            ];
        }

        return $result;
    }

    /**
     * El menú del sistema, leído de sus vistas Blade (se guarda 5 minutos):
     *   'controllers' => [clase => ['Ventas', 'Facturas']]   la primera opción que lleva a él
     *   'functions'   => ['Clase@metodo' => 'Movimientos por producto']   otras opciones al mismo controller
     *   'uris'        => [uri => ['Ayuda']]                  opciones a rutas sin controller
     *
     * @return array{controllers: array<string, list<string>>, functions: array<string, string>, uris: array<string, list<string>>}
     */
    public function menu(bool $fresh = false): array
    {
        $empty = ['controllers' => [], 'functions' => [], 'uris' => []];
        if (! $this->config['menu'] || ! $this->enabled()) {
            return $empty;
        }
        if ($this->menu !== null && ! $fresh) {
            return $this->menu;
        }

        $read = fn () => $this->readMenu();
        try {
            $key = 'flags-portal:menu:v1:'.md5(json_encode($this->viewPaths()) ?: '');
            if ($fresh) {
                Cache::put($key, $menu = $read(), 300);
            } else {
                $menu = Cache::remember($key, 300, $read);
            }
        } catch (Throwable) {
            $menu = $read(); // sin caché configurada
        }

        $this->menuPlaces = null;

        return $this->menu = is_array($menu) ? $menu + $empty : $empty;
    }

    /** @return array{controllers: array<string, list<string>>, functions: array<string, string>, uris: array<string, list<string>>} */
    private function readMenu(): array
    {
        $menu = ['controllers' => [], 'functions' => [], 'uris' => []];
        $via = []; // clase => función a la que lleva la opción que la nombra

        foreach ($this->menuFiles() as $file => $wholeFile) {
            foreach (MenuParser::parse((string) @file_get_contents($file), $wholeFile) as $link) {
                $route = $this->routeForHref($link['href']);
                if ($route === null) {
                    continue;
                }
                $own = $this->controllerLevels($route);
                if ($own === []) {
                    continue; // salir, login...
                }
                if ($own === null) {
                    $menu['uris'][$route->uri()] ??= $link['labels'];

                    continue;
                }
                $class = (string) $route->getControllerClass();
                $method = $route->getActionMethod();
                if (! isset($menu['controllers'][$class])) {
                    $menu['controllers'][$class] = $link['labels'];
                    $via[$class] = $method;
                } elseif ($menu['controllers'][$class] !== $link['labels']) {
                    if ($method === 'index' && $via[$class] !== 'index') {
                        // La opción que lleva al listado nombra el controller; la que vino
                        // antes (Ventas › POS, que lleva a create) pasa a nombrar su función.
                        $menu['functions'][$class.'@'.$via[$class]] ??= (string) end($menu['controllers'][$class]);
                        $menu['controllers'][$class] = $link['labels'];
                        $via[$class] = 'index';
                    } else {
                        $menu['functions'][$class.'@'.$method] ??= (string) end($link['labels']);
                    }
                }
            }
        }

        return $menu;
    }

    /**
     * Vistas Blade donde buscar el menú: primero las que lo parecen (menu, sidebar, nav,
     * layouts...), que además se leen enteras; luego el resto. Sin vendor/ (paquetes).
     *
     * @return array<string, bool> archivo => ¿el archivo entero es un menú?
     */
    private function menuFiles(): array
    {
        $first = [];
        $rest = [];
        foreach ($this->viewPaths() as $path) {
            if (! is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $name = str_replace('\\', '/', $file->getPathname());
                if (! str_ends_with($name, '.blade.php') || str_contains(substr($name, strlen($path)), '/vendor/')) {
                    continue;
                }
                $relative = strtolower(substr($name, strlen($path)));
                if (preg_match('/menu|sidebar|nav|aside|barra|lateral/', basename($relative))) {
                    $first[$name] = true;
                } elseif (preg_match('/layout|partial|header|plantilla|template|componen/', $relative)) {
                    $first[$name] = false;
                } else {
                    $rest[$name] = false;
                }
                if (count($first) + count($rest) >= 2000) {
                    break 2;
                }
            }
        }
        ksort($first);
        ksort($rest);

        return $first + $rest;
    }

    /** @return list<string> */
    private function viewPaths(): array
    {
        $paths = $this->config['menu_views'];
        if ($paths === null) {
            try {
                $paths = config('view.paths');
            } catch (Throwable) {
                $paths = [];
            }
        }

        return array_values(array_map(fn ($path) => rtrim(str_replace('\\', '/', (string) $path), '/'), (array) $paths));
    }

    /**
     * Ruta a la que lleva un enlace del menú:
     *   {{ route('facturas.index') }}, {{ url('/clientes') }}, /clientes, {{ action([X::class, 'index']) }}
     */
    private function routeForHref(string $href): ?Route
    {
        $routes = $this->router->getRoutes();

        if (preg_match('/\broute\(\s*[\'"]([^\'"]+)[\'"]/', $href, $m)) {
            return $routes->getByName($m[1]);
        }
        if (preg_match('/\baction\(\s*\[\s*\\\\?([\w\\\\]+)::class\s*,\s*[\'"](\w+)[\'"]|\baction\(\s*[\'"]([\w\\\\]+)@(\w+)[\'"]/', $href, $m)) {
            $class = $m[1] !== '' ? $m[1] : $m[3];
            $method = $m[2] !== '' ? $m[2] : $m[4];
            foreach ($routes->getRoutes() as $route) {
                $action = $route->getActionName();
                if ($action === $class.'@'.$method || str_ends_with($action, '\\'.class_basename($class).'@'.$method)) {
                    return $route;
                }
            }

            return null;
        }

        $path = preg_match('/\b(?:url|secure_url)\(\s*[\'"]([^\'"]*)[\'"]/', $href, $m)
            ? $m[1]
            : trim((string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}|<\?.*?(\?>|$)/s', '', $href));
        $path = (string) parse_url($path, PHP_URL_PATH);
        if (str_contains($path, '{') || str_contains($path, '$')) {
            return null;
        }

        try {
            return $routes->match(Request::create('/'.ltrim($path, '/'), 'GET'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Niveles de una ruta por su controller, o null si no tiene un controller del propio
     * sistema (closures, Route::view, paquetes de vendor/). Con 'controller': controller
     * › función. Con 'carpeta': carpeta › controller › función.
     *   App\Http\Controllers\Admin\UsuarioController      -> "admin-usuario"
     *   Modules\Ventas\Http\Controllers\FacturaController  -> "factura" (sistemas por módulos)
     *
     * @return list<array{key: string, label: string, source: string}>|null
     */
    private function controllerLevels(Route $route): ?array
    {
        try {
            $class = $route->getControllerClass();
            $method = $route->getActionMethod();
        } catch (Throwable) {
            return null;
        }

        if (! is_string($class) || ! $this->isOwnController($class)) {
            return null; // Route::view, Inertia, paquetes de terceros...
        }

        // "Admin\UsuarioController" -> ['Admin', 'Usuario']
        $namespace = $this->appNamespace().'Http\\Controllers\\';
        $relative = str_starts_with($class, $namespace)
            ? substr($class, strlen($namespace))
            : (Str::contains($class, '\\Controllers\\') ? Str::afterLast($class, '\\Controllers\\') : class_basename($class));
        $parts = explode('\\', Str::beforeLast($relative, 'Controller') ?: 'Controller');
        $words = array_map(fn (string $part) => Str::kebab($part), $parts);

        $ignored = [...self::ALWAYS_IGNORED, 'auth', ...array_map('strtolower', (array) $this->config['ignore'])];
        if (in_array($words[0], $ignored, true) || in_array(implode('-', $words), $ignored, true)
            || in_array(class_basename($class), self::FRAMEWORK_CONTROLLERS, true)
            || in_array('auth', array_map('strtolower', explode('\\', $class)), true)
            || $this->isStarterKitController($class, $namespace)) {
            return [];
        }

        $short = class_basename($class);
        $levels = [];
        if ($this->mode() === 'carpeta') {
            // Ventas\FacturaController -> carpeta "ventas" › controller "factura".
            $name = array_pop($parts);
            // Sistemas por módulos: Modules\Ventas\Http\Controllers\FacturaController -> carpeta "Ventas".
            if (! str_starts_with($class, $namespace) && preg_match('/^Modules\\\\([^\\\\]+)\\\\/', $class, $match)) {
                array_unshift($parts, $match[1]);
            }
            $folder = $this->controllerFolder($parts);
            if ($folder !== null) {
                $levels[] = ['words' => [Str::kebab($folder)], 'label' => Str::headline($folder), 'source' => "carpeta {$folder}"];
            }
            // Ventas\VentasController: el controller es la propia carpeta.
            if ($folder === null || self::singular(Str::kebab($folder)) !== self::singular(Str::kebab($name))) {
                $levels[] = ['words' => [Str::kebab($name)], 'label' => Str::headline($name), 'source' => "controller {$relative}"];
            }
        } else {
            $levels[] = [
                'words' => $words,
                'label' => implode(' › ', array_map(fn (string $part) => Str::headline($part), $parts)),
                'source' => "controller {$relative}",
            ];
        }

        // Controllers de una sola función (__invoke): sin nivel de función.
        if ($this->config['submodules'] && $method !== '__invoke' && $method !== $class && $method !== '') {
            $group = self::METHOD_GROUPS[$method] ?? null;
            $levels[] = [
                'words' => [$group ?? Str::kebab($method)],
                'label' => self::METHOD_LABELS[$group ?? $method] ?? Str::headline($method),
                'source' => "función {$short}@{$method}",
            ];
        }

        $result = [];
        $path = [];
        foreach ($levels as $level) {
            $path = [...$path, ...$level['words']];
            $result[] = ['key' => $this->keyFor(implode('-', $path)), 'label' => $level['label'], 'source' => $level['source']];
        }

        return $result;
    }

    /**
     * Carpeta que hace de módulo con 'carpeta': la primera del namespace que no solo
     * agrupa (Admin, Api, Modulos... ni versiones como V1). Sin ella, null.
     *   ['Admin', 'Ventas', 'Reportes'] -> "Ventas",  ['Api', 'V1'] -> null
     *
     * @param  list<string>  $folders
     */
    private function controllerFolder(array $folders): ?string
    {
        $groups = array_map('strtolower', (array) $this->config['group_prefixes']);
        foreach ($folders as $folder) {
            if (! in_array(strtolower($folder), $groups, true) && ! preg_match('/^v\d+$/i', $folder)) {
                return $folder;
            }
        }

        return null;
    }

    /** ventas -> venta, proveedores -> proveedor (la misma regla que flags.php). Solo para comparar. */
    private static function singular(string $word): string
    {
        if (strlen($word) <= 3 || ! str_ends_with($word, 's')) {
            return $word;
        }
        if (str_ends_with($word, 'es') && in_array(substr($word, -3, 1), ['l', 'r', 'n', 'd', 'j', 'y'], true)) {
            return substr($word, 0, -2);
        }

        return substr($word, 0, -1);
    }

    /** Controller escrito en el sistema: no viene de vendor/ (Laravel, paquetes...). */
    private function isOwnController(string $class): bool
    {
        if (str_starts_with($class, $this->appNamespace())) {
            return true;
        }
        if (! class_exists($class)) {
            return false;
        }
        $file = (new \ReflectionClass($class))->getFileName();

        return is_string($file) && ! str_contains(str_replace('\\', '/', $file), '/vendor/');
    }

    private function appNamespace(): string
    {
        try {
            return app()->getNamespace();
        } catch (Throwable) {
            return 'App\\';
        }
    }

    private function isIgnoredUri(string $uri): bool
    {
        $parts = explode('/', strtolower(trim($uri, '/')));
        $ignored = [...self::ALWAYS_IGNORED, ...array_map('strtolower', (array) $this->config['ignore'])];

        return in_array($parts[0], $ignored, true) || $this->isStarterKitUri($parts);
    }

    /**
     * settings, settings/profile, settings/password/{id}, profile (Breeze)...
     *
     * @param  list<string>  $parts  tramos de la URI en minúsculas
     */
    private function isStarterKitUri(array $parts): bool
    {
        if ($parts[0] === 'profile') {
            return true;
        }

        return $parts[0] === 'settings' && (count($parts) === 1 || in_array($parts[1], self::STARTER_KIT_SETTINGS, true));
    }

    /** Settings\ProfileController, Settings\SecurityController... o el ProfileController de Breeze. */
    private function isStarterKitController(string $class, string $namespace): bool
    {
        if (! in_array(class_basename($class), self::STARTER_KIT_CONTROLLERS, true)) {
            return false;
        }

        return $class === $namespace.'ProfileController'
            || in_array('settings', array_map('strtolower', explode('\\', $class)), true);
    }

    /**
     * Key del módulo más concreto al que pertenece una URI de ruta (el submódulo si
     * lo tiene), o null si no es un módulo (la portada, rutas ignoradas, rutas que
     * empiezan con un parámetro...).
     *
     * @param  string  $uri  como la define la ruta: "productos/{id}/editar"
     */
    public function moduleFor(string $uri): ?string
    {
        $modules = $this->modulesFor($uri);

        return $modules === [] ? null : end($modules);
    }

    /**
     * Módulo y, si lo hay, submódulo de una URI de ruta, primero el padre:
     *   "reportes/stock/{fecha}"  ->  ['modulo-reportes', 'modulo-reportes-stock']
     *
     * La ruta está disponible solo si todos están encendidos.
     *
     * @return list<string>
     */
    public function modulesFor(string $uri): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return array_map(fn (string $segment) => $this->keyFor($segment), $this->segmentsFor($uri));
    }

    /**
     * Tramos que forman el módulo y el submódulo: "reportes/stock/{fecha}" -> ['reportes', 'reportes/stock'].
     *
     * @return list<string>
     */
    private function segmentsFor(string $uri): array
    {
        $parts = [];
        foreach (explode('/', trim($uri, '/')) as $part) {
            // reportes/ventas.pdf -> "ventas"; los {parámetros} se dejan tal cual.
            $part = $this->isParameter($part) ? $part : strtolower(preg_replace('/\.[a-z0-9]{1,5}$/i', '', $part));
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        // Lo que no nombra nada: {locale}/productos, v1/clientes -> "productos", "clientes".
        $parts = $this->skipNoise($parts);
        if (! $parts) {
            return [];
        }

        $ignored = [...self::ALWAYS_IGNORED, ...array_map('strtolower', (array) $this->config['ignore'])];
        if (in_array($parts[0], $ignored, true) || $this->isStarterKitUri(array_map('strtolower', $parts))) {
            return [];
        }

        // /api/v1/clientes -> "api/clientes", /panel/usuarios -> "panel/usuarios" (si hay algo detrás).
        $first = array_shift($parts);
        $groups = array_map('strtolower', (array) $this->config['group_prefixes']);
        if (in_array($first, $groups, true)) {
            $rest = $this->skipNoise($parts);
            if ($rest && ! in_array($rest[0], self::ACTIONS, true)) {
                $first .= '/'.array_shift($rest);
                $parts = $rest;
            }
        }

        $segments = [$first];

        // Submódulo: el primer tramo que nombra algo, aunque vaya tras un parámetro
        // (productos/{id}/imagenes -> "productos/imagenes"). Si es una acción, no hay.
        $sub = $this->skipNoise($parts)[0] ?? null;
        if ($this->config['submodules'] && $sub !== null && ! in_array($sub, self::ACTIONS, true)) {
            $segments[] = $first.'/'.$sub;
        }

        return $segments;
    }

    /**
     * Quita del principio los parámetros ({id}, {locale}) y las versiones (v1, v2.1).
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function skipNoise(array $parts): array
    {
        while ($parts && ($this->isParameter($parts[0]) || preg_match('/^v\d+(\.\d+)*$/', $parts[0]))) {
            array_shift($parts);
        }

        return $parts;
    }

    private function label(string $segment): string
    {
        return str_replace(['-', '_', '/'], ' ', $segment);
    }

    private function keyFor(string $segment): string
    {
        return substr($this->config['prefix'].trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($segment)), '-'), 0, 100);
    }

    private function isParameter(string $part): bool
    {
        return str_starts_with($part, '{');
    }
}
