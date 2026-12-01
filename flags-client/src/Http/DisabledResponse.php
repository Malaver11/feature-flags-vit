<?php

namespace FlagsPortal\Client\Http;

use Carbon\CarbonInterface;
use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\Notices;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo que ve el usuario al entrar en algo apagado en el portal: en vez de un error,
 * un aviso de "Función no disponible" (503, el código de "en mantenimiento").
 *
 * - Peticiones de datos (AJAX, API): JSON con el mismo mensaje.
 * - Peticiones de Inertia: se le pide que cargue la página entera para verlo.
 * - Si el sistema tiene la vista resources/views/flags/disabled.blade.php, se usa
 *   esa (recibe $title y $message), para que se vea con su propio diseño.
 * - Los textos se cambian en config/flags.php → "disabled" o con
 *   FLAGS_DISABLED_TITLE y FLAGS_DISABLED_MESSAGE en el .env.
 * - Si está apagado por un corte programado con aviso, dice cuándo vuelve
 *   (la vista propia recibe $backAt, o null).
 */
class DisabledResponse
{
    /**
     * @param  string|null  $flag  el flag o módulo apagado, para decir cuándo vuelve
     */
    public static function make(Request $request, ?string $flag = null): Response
    {
        $title = (string) config('flags.disabled.title', 'Función no disponible');
        $message = (string) config('flags.disabled.message', 'Esta sección está desactivada por el momento.');
        $backAt = $flag === null ? null : app(FlagsClient::class)->backAt($flag);

        // Inertia abre en un modal cualquier respuesta que no sea suya, y el aviso se
        // quedaba encima de la página sin dejar hacer nada: se le pide que cargue la
        // página entera (409 + X-Inertia-Location), que ya recibe el aviso normal.
        if ($request->hasHeader('X-Inertia')) {
            $url = $request->isMethod('GET') ? $request->fullUrl() : url()->previous();

            return response('', 409, ['X-Inertia-Location' => $url]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $backAt ? $message.' '.Notices::back($backAt) : $message,
                'disabled' => true,
                'back_at' => $backAt?->toIso8601String(),
            ], 503);
        }

        if (view()->exists('flags.disabled')) {
            return response()->view('flags.disabled', ['title' => $title, 'message' => $message, 'backAt' => $backAt], 503);
        }

        return response(self::html($title, $message, url('/'), $backAt), 503, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function html(string $title, string $message, string $home, ?CarbonInterface $backAt = null): string
    {
        $title = e($title);
        $message = e($message);
        $home = e($home);
        $back = $backAt ? '<p class="back">'.Notices::backHtml($backAt).'</p>' : '';

        return <<<HTML
            <!DOCTYPE html>
            <html lang="es">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$title}</title>
            <style>
              :root { --bg:#f6f7f9; --card:#fff; --ink:#1f2328; --muted:#59636e; --line:#d8dee4; --accent:#b45309; --soft:#fef3c7; }
              @media (prefers-color-scheme: dark) {
                :root { --bg:#0f1115; --card:#181b21; --ink:#e6e8eb; --muted:#9aa4ae; --line:#2c313a; --accent:#f59e0b; --soft:#3a2a0a; }
              }
              * { box-sizing: border-box; }
              body { margin:0; min-height:100vh; display:grid; place-items:center; padding:16px; background:var(--bg);
                     color:var(--ink); font-family: system-ui, "Segoe UI", Roboto, sans-serif; }
              .card { max-width:440px; width:100%; background:var(--card); border:1px solid var(--line); border-radius:14px;
                      padding:32px 28px; text-align:center; }
              .icon { width:56px; height:56px; margin:0 auto 16px; border-radius:50%; background:var(--soft); color:var(--accent);
                      display:grid; place-items:center; }
              h1 { font-size:1.35rem; margin:0 0 8px; }
              p { margin:0 0 24px; color:var(--muted); line-height:1.5; }
              p.back { margin-top:-12px; color:var(--accent); font-weight:600; }
              .actions { display:flex; gap:8px; justify-content:center; flex-wrap:wrap; }
              a { display:inline-block; padding:9px 16px; border-radius:8px; text-decoration:none; font-size:.95rem;
                  border:1px solid var(--line); color:var(--ink); }
              a.primary { background:var(--ink); color:var(--card); border-color:var(--ink); }
            </style>
            </head>
            <body>
            <main class="card">
              <div class="icon" aria-hidden="true">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
              </div>
              <h1>{$title}</h1>
              <p>{$message}</p>
              {$back}
              <div class="actions">
                <a href="javascript:history.back()">Volver</a>
                <a class="primary" href="{$home}">Ir al inicio</a>
              </div>
            </main>
            </body>
            </html>
            HTML;
    }
}
