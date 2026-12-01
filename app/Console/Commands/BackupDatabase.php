<?php

namespace App\Console\Commands;

use App\Services\BackupSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Copia de seguridad de la base del portal con pg_dump, comprimida:
 *   storage/app/backups/feature_flags-2026-11-02-0300.sql.gz
 *
 * La corre el scheduler cada día a la hora que elige el Admin en "Copias de seguridad"
 * (BackupSettings) y se borran las que tengan más días de los que diga ahí. Para restaurar:
 *   gunzip -c feature_flags-....sql.gz | psql -h HOST -U USUARIO feature_flags
 */
class BackupDatabase extends Command
{
    protected $signature = 'flags:backup';

    protected $description = 'Copia de seguridad comprimida de la base del portal (pg_dump)';

    public function handle(): int
    {
        $db = config('database.connections.'.config('database.default'));
        if (($db['driver'] ?? null) !== 'pgsql') {
            $this->error('Las copias solo están preparadas para PostgreSQL.');

            return self::FAILURE;
        }

        $dir = (string) config('flags.backup.path');
        File::ensureDirectoryExists($dir, 0700);
        $file = $dir.'/'.$db['database'].'-'.now()->format('Y-m-d-Hi').'.sql.gz';

        // --clean --if-exists: al restaurar, reemplaza las tablas que ya existan.
        // La contraseña va por PGPASSWORD, no en la línea de comandos.
        $result = Process::env(['PGPASSWORD' => (string) $db['password']])
            ->timeout(600)
            ->run([
                // pipefail: si pg_dump falla, el comando falla aunque gzip haya creado el archivo.
                'bash', '-o', 'pipefail', '-c', 'pg_dump --clean --if-exists --no-owner -h "$1" -p "$2" -U "$3" "$4" | gzip > "$5"',
                'pg_dump', (string) $db['host'], (string) $db['port'], (string) $db['username'], (string) $db['database'], $file,
            ]);

        if ($result->failed() || ! File::exists($file) || File::size($file) === 0) {
            File::delete($file);
            $this->error('No se pudo hacer la copia: '.trim($result->errorOutput() ?: $result->output()));

            return self::FAILURE;
        }

        chmod($file, 0600); // tiene todos los datos del portal: solo para su dueño
        $this->info('Copia guardada en '.$file.' ('.number_format(File::size($file) / 1024, 1).' KB).');
        $this->prune($dir, (string) $db['database']);

        return self::SUCCESS;
    }

    /**
     * Borra las copias con más días que BackupSettings::keepDays(). Solo se llama
     * después de una copia buena, así que nunca se queda sin ninguna.
     */
    private function prune(string $dir, string $database): void
    {
        $limit = now()->subDays(app(BackupSettings::class)->keepDays())->getTimestamp();

        $old = collect(File::glob("{$dir}/{$database}-*.sql.gz"))
            ->filter(fn (string $file) => File::lastModified($file) < $limit);

        foreach ($old as $file) {
            File::delete($file);
            $this->line('Borrada la copia antigua '.basename($file).'.');
        }
    }
}
