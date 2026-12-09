<?php

namespace FlagsPortal\Client\Console;

use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\RouteModules;
use Illuminate\Console\Command;

/**
 * Comprueba la conexión con el portal:  php artisan flags:status
 */
class FlagsStatusCommand extends Command
{
    protected $signature = 'flags:status
        {--modules : Lista los módulos y submódulos detectados}';

    protected $description = 'Comprueba la conexión con el portal de flags y muestra los flags de esta aplicación';

    public function handle(FlagsClient $flags, RouteModules $modules): int
    {
        $this->line('Portal:   '.(config('flags.url') ?: '(falta FLAGS_URL)'));
        $this->line('Token:    '.(config('flags.token') ? 'configurado' : '(falta FLAGS_TOKEN)'));
        $this->line('Ambiente: '.$flags->environment());
        $this->line('Módulos:  '.match (true) {
            ! $modules->enabled() => 'detección desactivada',
            $modules->mode() === 'controller' => count($modules->detect()).' detectados, solo por controller (FLAGS_MODULES_BY=controller)',
            $modules->mode() === 'carpeta' => count($modules->detect()).' detectados, por carpeta y controller (FLAGS_MODULES_BY=carpeta)',
            default => count($modules->detect()).' detectados por URL (para usar los controllers: FLAGS_MODULES_BY=controller o carpeta)',
        });
        $this->line('Roles:    '.$flags->roleSource());
        if ($modules->enabled()) {
            $menu = $modules->menu(true);
            $this->line('Menú:     '.($menu['controllers'] || $menu['uris']
                ? (count($menu['controllers']) + count($menu['uris'])).' opciones encontradas en las vistas: los módulos siguen el menú'
                : 'no se encontró en las vistas (los módulos siguen FLAGS_MODULES_BY)'));
        }
        if (app()->configurationIsCached()) {
            $this->warn('La configuración está en caché: los cambios del .env no se ven hasta ejecutar php artisan config:clear.');
        }
        if ($this->option('modules')) {
            $detected = $modules->detect();
            $origins = $modules->origins();
            $print = function (?string $parent, int $depth) use (&$print, $detected, $origins) {
                foreach ($detected as $module) {
                    if ($module['parent'] === $parent) {
                        $from = $origins[$module['key']] ?? [];
                        $this->line(($depth === 0 ? '  ' : str_repeat('   ', $depth).' └─ ').$module['name'].'  ('.$module['key'].')'
                            .($from ? '  ← '.implode('; ', array_slice($from, 0, 3)).(count($from) > 3 ? '; …' : '') : ''));
                        $print($module['key'], $depth + 1);
                    }
                }
            };
            $print(null, 0);
            $this->line('  (← de dónde sale: menú «título», URL /tramo, carpeta, controller o función del código)');
            foreach ($modules->inversions() as [$a, $b]) {
                $this->warn("Posible inversión: «{$this->path($detected, $a)}» y «{$this->path($detected, $b)}» tienen los mismos nombres al revés. "
                    .'Mira de dónde sale cada uno: casi siempre el menú agrupa de una forma y la URL o las carpetas de la otra.');
            }
        }
        $this->line('');

        // Envía los flags y roles declarados (si hay) y comprueba el token.
        $sync = $flags->sync();

        if (! $sync['ok']) {
            $this->error($sync['message']);

            return self::FAILURE;
        }

        if ($sync['status'] !== 'approved') {
            $this->warn('Conectada, pero pendiente de aprobación: un Admin debe aprobarla en el portal (Aplicaciones).');
            $this->line('Mientras tanto se usan los valores por defecto.');

            return self::SUCCESS;
        }

        $status = $flags->status();

        // El token es válido, pero no para este ambiente (o el portal falló al pedir los flags).
        if (! $status['ok']) {
            $this->error($status['error']);

            return self::FAILURE;
        }

        $this->info('Conectada y aprobada.');

        $rows = [];
        foreach ($flags->all() as $key => $enabled) {
            $rows[] = [$key, $enabled ? 'encendido' : 'apagado'];
        }

        if ($rows) {
            $this->table(['Flag (usuario invitado)', 'Estado'], $rows);
        } elseif ($status['ok']) {
            $this->line('El portal aún no tiene flags de esta aplicación: aparecen solos al usarlos en el código.');
        }

        return self::SUCCESS;
    }

    /**
     * "Submódulo Reportes › Ventas" -> "Reportes › Ventas"
     *
     * @param  array<string, array{name: string}>  $detected
     */
    private function path(array $detected, string $key): string
    {
        return (string) preg_replace('/^(Sub)?[mM]ódulo /u', '', $detected[$key]['name'] ?? $key);
    }
}
