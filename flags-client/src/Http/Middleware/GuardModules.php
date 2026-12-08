<?php

namespace FlagsPortal\Client\Http\Middleware;

use Closure;
use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\Http\DisabledResponse;
use FlagsPortal\Client\RouteModules;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Se añade solo a los grupos "web" y "api": si la ruta pedida pertenece a un
 * módulo apagado en el portal, muestra "Función no disponible" (ver DisabledResponse).
 * Los módulos están encendidos por
 * defecto, así que mientras nadie apague nada el sistema funciona igual que antes.
 */
class GuardModules
{
    public function __construct(
        private readonly FlagsClient $flags,
        private readonly RouteModules $modules,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        // Módulo y submódulo (por URL o por controller): si el padre está apagado, el submódulo también.
        foreach ($route instanceof Route ? $this->modules->modulesForRoute($route) : [] as $module) {
            if (! $this->flags->enabled($module, true)) {
                return DisabledResponse::make($request, $module);
            }
        }

        return $next($request);
    }
}
