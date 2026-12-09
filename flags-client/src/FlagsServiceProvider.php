<?php

namespace FlagsPortal\Client;

use FlagsPortal\Client\Console\FlagsCheckCommand;
use FlagsPortal\Client\Console\FlagsRolesCommand;
use FlagsPortal\Client\Console\FlagsStatusCommand;
use FlagsPortal\Client\Http\DisabledResponse;
use FlagsPortal\Client\Http\Middleware\AnnounceUpcoming;
use FlagsPortal\Client\Http\Middleware\EnsureFlagEnabled;
use FlagsPortal\Client\Http\Middleware\GuardModules;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Laravel lo carga solo (package discovery). Deja listos:
 *  - Flags::enabled('x') / app(FlagsClient::class)
 *  - el middleware de rutas  ->middleware('flag:x')
 *  - la directiva de Blade   @flag('x') ... @else ... @endflag
 *  - el comando              php artisan flags:status
 *  - la detección de módulos por URL y su bloqueo (GuardModules en "web" y "api")
 *  - el banner de los cortes programados con aviso (AnnounceUpcoming en "web")
 */
class FlagsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/flags.php', 'flags');

        $this->app->singleton(RouteModules::class, fn ($app) => new RouteModules(
            $app['router'],
            (array) $app['config']->get('flags.modules', []),
        ));

        // Una instancia por petición: los flags se consultan una sola vez aunque se
        // usen en el middleware, en el controlador y en la vista.
        $this->app->scoped(FlagsClient::class);
        $this->app->alias(FlagsClient::class, 'flags');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/flags.php' => config_path('flags.php')], 'flags-config');

        $this->app['router']->aliasMiddleware('flag', EnsureFlagEnabled::class);

        Blade::if('flag', fn (string $key, ?bool $default = null) => app(FlagsClient::class)->enabled($key, $default));

        if ($this->app->runningInConsole()) {
            $this->commands([FlagsStatusCommand::class, FlagsCheckCommand::class, FlagsRolesCommand::class]);
        }

        $this->guardModules();
        $this->noticeInsteadOfNotFound();

        // Al terminar cada petición, informar al portal de lo nuevo que vio.
        $this->app->terminating(function () {
            if ($this->app->resolved(FlagsClient::class)) {
                $this->app->make(FlagsClient::class)->reportDiscoveries();
            }
        });
    }

    /**
     * Bloqueo de módulos apagados en el portal, sin tocar las rutas del sistema:
     * añade GuardModules al final de los grupos "web" y "api" que existan.
     * (Con la detección desactivada, GuardModules no hace nada.)
     *
     * Se hace en el Kernel y no en el router porque el Kernel vuelve a copiar sus
     * grupos al router y borraría lo añadido allí.
     */
    private function guardModules(): void
    {
        $kernel = $this->app->make(HttpKernel::class);

        foreach (['web', 'api'] as $group) {
            if (array_key_exists($group, $kernel->getMiddlewareGroups())) {
                $kernel->appendMiddlewareToGroup($group, GuardModules::class);
            }
        }

        // El banner de los cortes programados, solo en páginas (no en la API).
        if (array_key_exists('web', $kernel->getMiddlewareGroups())) {
            $kernel->appendMiddlewareToGroup('web', AnnounceUpcoming::class);
        }
    }

    /**
     * Un registro que no existe (/clientes/999/editar) da 404 al cargar el modelo, antes
     * de llegar a GuardModules o a flag:x. Si su módulo o su flag están apagados, se
     * muestra el aviso en vez del 404. Se hace aquí y no adelantando los middleware
     * porque eso rompía otros (por ejemplo, la verificación de correo).
     */
    private function noticeInsteadOfNotFound(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(function (NotFoundHttpException $e, Request $request) {
            $route = $request->route();

            if (! $route instanceof Route) {
                return null;
            }

            $flags = $this->app->make(FlagsClient::class);
            foreach ($this->app->make(RouteModules::class)->modulesForRoute($route) as $module) {
                if (! $flags->enabled($module, true)) {
                    return DisabledResponse::make($request, $module);
                }
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'flag:')) {
                    continue;
                }

                [$flag, $default] = array_pad(explode(',', substr($middleware, 5), 2), 2, null);
                $default = $default === null ? null : filter_var($default, FILTER_VALIDATE_BOOLEAN);

                if (! $flags->enabled($flag, $default)) {
                    return DisabledResponse::make($request, $flag);
                }
            }

            return null;
        });
    }
}
