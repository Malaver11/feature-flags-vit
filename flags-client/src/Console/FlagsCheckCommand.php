<?php

namespace FlagsPortal\Client\Console;

use FlagsPortal\Client\FlagsClient;
use Illuminate\Console\Command;

/**
 * Revisa la configuración antes de desplegar:  php artisan flags:check
 *
 * Falla (código 1) si el sistema leería los flags de otro ambiente: por ejemplo,
 * un servidor con APP_ENV=production y el .env de desarrollo copiado tal cual.
 * Pensado para el script de despliegue: si falla, no se despliega.
 */
class FlagsCheckCommand extends Command
{
    protected $signature = 'flags:check';

    protected $description = 'Comprueba que este sistema lee los flags de su ambiente (para usar antes de desplegar)';

    /** Hosts que nunca deberían ser el portal de un servidor de producción. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '0.0.0.0'];

    public function handle(FlagsClient $flags): int
    {
        $environment = $flags->environment();
        $appEnv = (string) $this->laravel->environment();
        $url = (string) config('flags.url');

        $this->line("APP_ENV:  {$appEnv}");
        $this->line("Ambiente: {$environment}".(config('flags.environment') ? ' (FLAGS_ENVIRONMENT)' : ' (deducido de APP_ENV)'));
        $this->line('Portal:   '.($url ?: '(falta FLAGS_URL)'));
        $this->line('');

        $problems = [];

        if (! $url || ! config('flags.token')) {
            $problems[] = 'Faltan FLAGS_URL o FLAGS_TOKEN en el .env.';
        }

        if ($appEnv === 'production') {
            if ($environment !== 'production') {
                $problems[] = "APP_ENV=production pero se consultan los flags de «{$environment}»: quita o corrige FLAGS_ENVIRONMENT.";
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($url && (in_array(trim($host, '[]'), self::LOCAL_HOSTS, true) || preg_match('/\.(test|local|localhost)$/', $host))) {
                $problems[] = "FLAGS_URL apunta a {$host}, una dirección local: en producción tiene que ser la del portal.";
            }
        }

        if (! $problems) {
            // Pregunta de verdad al portal (sin caché): ¿el token es de este ambiente?
            $flags->refresh();
            $status = $flags->status();

            if ($status['status'] === 'pending') {
                $this->warn('El token es válido, pero la aplicación está pendiente de aprobación: usará sus valores por defecto.');
            } elseif (! $status['ok']) {
                $problems[] = (string) $status['error'];
            }
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems) {
            return self::FAILURE;
        }

        $this->info("Correcto: este sistema lee los flags de «{$environment}» con un token de ese ambiente.");

        return self::SUCCESS;
    }
}
