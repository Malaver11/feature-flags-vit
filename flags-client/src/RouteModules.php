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

    /** Menú leído de las vistas (ver menu()). */
    private ?array $menu = null;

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
     * Niveles (módulo y submódulos) de una ruta según 'by': por URL, controller o carpeta.
     *
     * @return list<array{key: string, label: string, source: string}>
     */
    private function levelsFor(Route $route): array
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
            'source' => "URL /{$segments[0]}/",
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

        $levels = array_map(fn (string $label) => ['words' => [Str::slug($label)], 'label' => $label, 'source' => 'menú'], $labels);

        $method = $class !== null ? $route->getActionMethod() : '';
        if ($class !== null && $this->config['submodules'] && $method !== '__invoke' && $method !== $class && $method !== '') {
            $group = self::METHOD_GROUPS[$method] ?? null;
            $levels[] = [
                'words' => [$group ?? Str::kebab($method)],
                // El nombre que le da el menú, si alguna opción lleva justo a esta función.
                'label' => $menu['functions']["{$class}@{$method}"] ?? self::METHOD_LABELS[$group ?? $method] ?? Str::headline($method),
                'source' => class_basename($class)."@{$method}",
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

        return $this->menu = is_array($menu) ? $menu + $empty : $empty;
    }

    /** @return array{controllers: array<string, list<string>>, functions: array<string, string>, uris: array<string, list<string>>} */
    private function readMenu(): array
    {
        $menu = ['controllers' => [], 'functions' => [], 'uris' => []];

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
                if (! isset($menu['controllers'][$class])) {
                    $menu['controllers'][$class] = $link['labels'];
                } elseif ($menu['controllers'][$class] !== $link['labels']) {
                    $menu['functions'][$class.'@'.$route->getActionMethod()] ??= (string) end($link['labels']);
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
                $levels[] = ['words' => [Str::kebab($name)], 'label' => Str::headline($name), 'source' => $short];
            }
        } else {
            $levels[] = [
                'words' => $words,
                'label' => implode(' › ', array_map(fn (string $part) => Str::headline($part), $parts)),
                'source' => $short,
            ];
        }

        // Controllers de una sola función (__invoke): sin nivel de función.
        if ($this->config['submodules'] && $method !== '__invoke' && $method !== $class && $method !== '') {
            $group = self::METHOD_GROUPS[$method] ?? null;
            $levels[] = [
                'words' => [$group ?? Str::kebab($method)],
                'label' => self::METHOD_LABELS[$group ?? $method] ?? Str::headline($method),
                'source' => "{$short}@{$method}",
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
