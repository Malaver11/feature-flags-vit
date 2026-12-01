<?php

namespace FlagsPortal\Client\Http\Middleware;

use Closure;
use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\Notices;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Se añade solo al grupo "web": si hay un corte programado con aviso (por ejemplo,
 * "Pedidos no estará disponible hoy de 9:00 a 13:00"), añade un banner al final de
 * las páginas HTML. Se desactiva con FLAGS_NOTICE_BANNER=false; para mostrarlo con
 * el diseño propio del sistema, usar Flags::upcoming().
 *
 * Solo en páginas que ya consultaron los flags (el menú, un módulo...), para no
 * sumar una consulta al portal a las que no los usan. En Inertia sale al cargar
 * la página entera, no en cada navegación.
 */
class AnnounceUpcoming
{
    public function __construct(private readonly FlagsClient $flags) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! config('flags.notices.banner', true) || $request->hasHeader('X-Inertia') || $response->getStatusCode() !== 200) {
            return $response;
        }

        $type = (string) $response->headers->get('Content-Type');
        $content = $response->getContent();
        if (($type !== '' && ! str_contains($type, 'text/html')) || ! is_string($content)) {
            return $response;
        }

        $end = strripos($content, '</body>');
        if ($end === false || ! $this->flags->asked() || ! $upcoming = $this->flags->upcoming()) {
            return $response;
        }

        $response->setContent(substr($content, 0, $end).Notices::banner($upcoming).substr($content, $end));

        return $response;
    }
}
