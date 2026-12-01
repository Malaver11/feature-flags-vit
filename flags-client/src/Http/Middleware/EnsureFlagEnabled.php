<?php

namespace FlagsPortal\Client\Http\Middleware;

use Closure;
use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\Http\DisabledResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea una ruta si su flag está apagado: muestra "Función no disponible" (503).
 *
 *   Route::get('stock', ...)->middleware('flag:nuevo-stock');
 *   Route::get('stock', ...)->middleware('flag:nuevo-stock,true');  // encendido por defecto
 */
class EnsureFlagEnabled
{
    public function __construct(private readonly FlagsClient $flags) {}

    public function handle(Request $request, Closure $next, string $flag, ?string $default = null): Response
    {
        $default = $default === null ? null : filter_var($default, FILTER_VALIDATE_BOOLEAN);

        if (! $this->flags->enabled($flag, $default)) {
            return DisabledResponse::make($request, $flag);
        }

        return $next($request);
    }
}
