<?php

namespace FlagsPortal\Client;

use Illuminate\Routing\Router;

/**
 * Detecta los "módulos" de un sistema a partir de sus rutas, sin tocar su código.
 *
 * Todas las URL que empiezan igual forman un módulo:
 *   productos, productos/crear, productos/{id}/editar  ->  "modulo-productos"
 *   api/clientes, api/clientes/{id}                    ->  "modulo-api-clientes"
 *
 * Y el tramo siguiente, un submódulo dentro de él (dos niveles como máximo):
 *   reportes/stock, reportes/stock/{fecha}  ->  "modulo-reportes-stock" (padre "modulo-reportes")
 * No cuentan como submódulo los parámetros ({id}) ni las acciones (create, edit...).
 * Si el padre está apagado, sus submódulos también lo están.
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
        '_ignition', '_debugbar', 'telescope', 'horizon', 'storage', 'up',
    ];

    /** Tramos que son una acción sobre el módulo, no un submódulo: productos/create. */
    public const ACTIONS = [
        'create', 'edit', 'store', 'update', 'destroy', 'delete', 'show', 'index', 'new',
        'crear', 'editar', 'nuevo', 'nueva', 'guardar', 'actualizar', 'eliminar', 'borrar', 'ver',
    ];

    private array $config;

    /** Resultado de detect(), para no recorrer las rutas más de una vez por proceso. */
    private ?array $detected = null;

    public function __construct(private readonly Router $router, array $config)
    {
        // Valores que falten si el sistema publicó su config/flags.php con un "modules" parcial.
        $this->config = [
            'enabled' => true,
            'prefix' => 'modulo-',
            'group_prefixes' => [],
            'ignore' => [],
            'submodules' => true,
            ...$config,
        ];
    }

    public function enabled(): bool
    {
        return (bool) $this->config['enabled'];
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
            $segments = $this->segmentsFor($route->uri());

            foreach ($segments as $level => $segment) {
                $modules[$this->keyFor($segment)] ??= [
                    'segment' => $segment,
                    'parent' => $level === 0 ? null : $this->keyFor($segments[0]),
                    'count' => 0,
                ];
                $modules[$this->keyFor($segment)]['count']++;
            }
        }

        ksort($modules);

        return $this->detected = array_map(fn (array $module) => [
            'key' => $this->keyFor($module['segment']),
            'name' => $module['parent'] === null
                ? 'Módulo '.$this->label($module['segment'])
                : 'Submódulo '.$this->label(dirname($module['segment'])).' › '.$this->label(basename($module['segment'])),
            'description' => "Detectado solo: {$module['count']} ruta(s) bajo /{$module['segment']}/",
            'default' => true,
            'parent' => $module['parent'],
        ], $modules);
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
        $parts = array_values(array_filter(explode('/', trim($uri, '/')), fn (string $part) => $part !== ''));

        if (! $parts || $this->isParameter($parts[0])) {
            return [];
        }

        $first = strtolower($parts[0]);
        $ignored = [...self::ALWAYS_IGNORED, ...array_map('strtolower', (array) $this->config['ignore'])];

        if (in_array($first, $ignored, true)) {
            return [];
        }

        // /api/clientes -> "api/clientes" (si hay segundo tramo y no es un parámetro).
        $next = 1;
        if (in_array($first, (array) $this->config['group_prefixes'], true)
            && isset($parts[1]) && ! $this->isParameter($parts[1])) {
            $first .= '/'.strtolower($parts[1]);
            $next = 2;
        }

        $segments = [$first];

        $sub = isset($parts[$next]) ? strtolower($parts[$next]) : null;
        if ($this->config['submodules'] && $sub !== null && ! $this->isParameter($sub) && ! in_array($sub, self::ACTIONS, true)) {
            $segments[] = $first.'/'.$sub;
        }

        return $segments;
    }

    private function label(string $segment): string
    {
        return str_replace(['-', '_', '/'], ' ', $segment);
    }

    private function keyFor(string $segment): string
    {
        return $this->config['prefix'].trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($segment)), '-');
    }

    private function isParameter(string $part): bool
    {
        return str_starts_with($part, '{');
    }
}
