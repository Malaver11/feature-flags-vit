<?php

namespace FlagsPortal\Client;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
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
 * siguen agrupándose por URL. Los controllers de Auth\ (inicio de sesión) nunca son módulos.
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
        'destroy' => 'Eliminar',
    ];

    /** Resultado de detect(), para no recorrer las rutas más de una vez por proceso. */
    private ?array $detected = null;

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
            ...$config,
        ];
    }

    public function enabled(): bool
    {
        return (bool) $this->config['enabled'];
    }

    /** De dónde salen los módulos: 'controller' o 'url'. */
    public function mode(): string
    {
        return $this->config['by'] === 'controller' ? 'controller' : 'url';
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

        $modules = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $levels = $this->levelsFor($route);

            foreach ($levels as $i => $level) {
                $modules[$level['key']] ??= [
                    'key' => $level['key'],
                    'name' => $i === 0 ? 'Módulo '.$level['label'] : 'Submódulo '.$levels[0]['label'].' › '.$level['label'],
                    'source' => $level['source'],
                    'parent' => $i === 0 ? null : $levels[0]['key'],
                    'uris' => [],
                ];
                $modules[$level['key']]['uris'][$route->uri()] = true;
            }
        }

        ksort($modules);

        return $this->detected = array_map(fn (array $module) => [
            'key' => $module['key'],
            'name' => mb_substr($module['name'], 0, 255),
            'description' => mb_substr('Detectado solo: '.$module['source'].', '.count($module['uris']).' ruta(s): /'
                .implode(', /', array_slice(array_keys($module['uris']), 0, 8)), 0, 1000),
            'default' => true,
            'parent' => $module['parent'],
        ], $modules);
    }

    /**
     * Módulo y, si lo hay, submódulo de una ruta, primero el padre. Es lo que usa el
     * bloqueo: la ruta está disponible solo si todos están encendidos.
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
     * Niveles (módulo y submódulo) de una ruta según 'by': por controller o por URL.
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

        // Por controller solo cuentan las rutas con un controller del sistema: el resto
        // (Route::view, closures, paquetes) no es un módulo y no se apaga.
        if ($this->config['by'] === 'controller') {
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
     * Controller (módulo) y función (submódulo) de una ruta, o null si la ruta no
     * tiene un controller del propio sistema (closures, Route::view, paquetes de vendor/).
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
        if (in_array($words[0], $ignored, true) || in_array(implode('-', $words), $ignored, true)) {
            return [];
        }

        $short = class_basename($class);
        $module = [
            'key' => $this->keyFor(implode('-', $words)),
            'label' => implode(' › ', array_map(fn (string $part) => Str::headline($part), $parts)),
            'source' => $short,
        ];

        // Controllers de una sola función (__invoke): solo el módulo.
        if (! $this->config['submodules'] || $method === '__invoke' || $method === $class || $method === '') {
            return [$module];
        }

        return [$module, [
            'key' => $this->keyFor(implode('-', $words).'-'.Str::kebab($method)),
            'label' => self::METHOD_LABELS[$method] ?? Str::headline($method),
            'source' => "{$short}@{$method}",
        ]];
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
        $first = strtolower(explode('/', trim($uri, '/'))[0]);
        $ignored = [...self::ALWAYS_IGNORED, ...array_map('strtolower', (array) $this->config['ignore'])];

        return in_array($first, $ignored, true);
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
        if (in_array($parts[0], $ignored, true)) {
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
