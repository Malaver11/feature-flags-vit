<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * Cuándo se hace la copia de seguridad diaria y cuántos días se conservan.
 *
 * El Admin lo elige en la página "Copias de seguridad" y se guarda en la tabla settings;
 * si nunca lo cambió, valen flags.backup.at / flags.backup.keep_days del .env (en hora UTC).
 * La hora se guarda con la zona horaria de quien la eligió: "09:00" en America/Caracas
 * son las 13:00 UTC.
 */
class BackupSettings
{
    public function at(): string
    {
        return (string) Setting::get('backup.at', (string) config('flags.backup.at'));
    }

    public function timezone(): string
    {
        return (string) Setting::get('backup.timezone', (string) config('app.timezone'));
    }

    public function keepDays(): int
    {
        return max(1, (int) Setting::get('backup.keep_days', (string) config('flags.backup.keep_days')));
    }

    public function save(string $at, string $timezone, int $keepDays): void
    {
        Setting::put('backup.at', $at);
        Setting::put('backup.timezone', $timezone);
        Setting::put('backup.keep_days', (string) $keepDays);
    }

    /**
     * ¿Toca hacer la copia en este minuto? Lo pregunta el scheduler cada minuto.
     */
    public function isDue(): bool
    {
        return now()->setTimezone($this->timezone())->format('H:i') === $this->at();
    }

    /**
     * Cuándo toca la próxima copia (en UTC).
     */
    public function nextRun(): Carbon
    {
        $next = Carbon::now($this->timezone())->setTimeFromTimeString($this->at());

        return ($next->isPast() ? $next->addDay() : $next)->utc();
    }

    /**
     * Las copias que hay, de la más reciente a la más antigua.
     *
     * @return array<int, array{name: string, size: int, created_at: Carbon}>
     */
    public function backups(): array
    {
        return collect(File::glob(config('flags.backup.path').'/*.sql.gz'))
            ->map(fn (string $file) => [
                'name' => basename($file),
                'size' => File::size($file),
                'created_at' => Carbon::createFromTimestamp(File::lastModified($file)),
            ])
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }
}
