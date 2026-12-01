<?php

namespace App\Http\Middleware;

use App\Models\Application;
use App\Models\ApplicationToken;
use App\Models\Environment;
use App\Models\ErrorReport;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Grupo "api": anota en el Reporte de errores cada llamada de un sistema que el
 * portal rechaza (4xx): token inválido, aplicación pendiente, ambiente equivocado,
 * datos mal enviados, demasiadas peticiones...
 * Los 500 no: esos ya los anota el manejador de excepciones como fallo del portal.
 */
class RecordApiErrors
{
    /** Qué significa cada código para quien lo lee en el portal. */
    private const MEANING = [
        401 => 'Token inválido, revocado o ausente',
        403 => 'Acceso denegado',
        404 => 'Dirección o ambiente que no existe',
        405 => 'Método no permitido',
        422 => 'Datos mal enviados',
        429 => 'Demasiadas peticiones',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if ($status >= 400 && $status < 500) {
            $this->record($request, $response, $status);
        }

        return $response;
    }

    private function record(Request $request, Response $response, int $status): void
    {
        // El middleware del token solo deja la aplicación si todo fue bien: si no, se busca.
        $token = $request->attributes->get('token') ?? ApplicationToken::findByToken((string) $request->bearerToken());
        /** @var Application|null $application */
        $application = $request->attributes->get('application') ?? $token?->application;

        $body = json_decode((string) $response->getContent(), true);
        $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : '';

        // 422: qué campos estaban mal ("flags.0.key: ...").
        if ($status === 422 && is_array($body['errors'] ?? null)) {
            $message = 'Datos mal enviados: '.collect($body['errors'])->keys()->take(5)->implode(', ');
        }

        $meaning = self::MEANING[$status] ?? "Error {$status}";
        $message = $message === '' ? $meaning : ($status === 422 ? $message : "{$meaning}: {$message}");

        // El ambiente del token (el del sistema); sin token, el que pidió en la URL.
        $requested = $request->route('environment');
        $environment = $token?->environment->key
            ?? ($requested instanceof Environment ? $requested->key : (is_string($requested) ? $requested : null));

        ErrorReport::recordApi($request, $status, $message, $application, $environment);
    }
}
