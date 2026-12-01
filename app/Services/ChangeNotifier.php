<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\FlagsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Avisos por correo de los cambios en producción (config flags.notify).
 *
 * Junta los cambios aplicados durante una petición (o una ejecución del comando de
 * programados) y al terminar manda UN correo por aplicación y ambiente: un cambio
 * masivo de 6 flags es un solo correo. Solo cuenta lo que se guardó de verdad: el
 * registro entra cuando su transacción se confirma.
 */
class ChangeNotifier
{
    /** @var list<AuditLog> */
    private array $logs = [];

    private bool $flushRegistered = false;

    public function add(AuditLog $log): void
    {
        if ($log->result !== AuditLog::RESULT_APPLIED
            || ! in_array($log->environment->key, (array) config('flags.notify.environments'), true)) {
            return;
        }

        DB::afterCommit(function () use ($log) {
            $this->logs[] = $log;

            if (! $this->flushRegistered) {
                $this->flushRegistered = true;
                app()->terminating(fn () => $this->flush());
            }
        });
    }

    /**
     * Envía lo acumulado. Lo llama Laravel al terminar la petición; el comando de
     * programados lo llama él mismo al acabar.
     */
    public function flush(): void
    {
        $logs = $this->logs;
        $this->logs = [];

        $groups = collect($logs)->groupBy(fn (AuditLog $log) => $log->feature->application_id.'|'.$log->environment_id);

        foreach ($groups as $group) {
            $actors = $group->pluck('user_id')->unique();

            // Admin y Release Manager activos, menos quien hizo el cambio (ya lo sabe).
            $users = User::whereIn('role', [Role::Admin, Role::ReleaseManager])
                ->whereNull('deactivated_at')
                ->whereNotNull('email_verified_at')
                ->get()
                ->reject(fn (User $user) => $actors->count() === 1 && $actors->first() === $user->id);

            $notification = new FlagsChanged(array_values($group->all()));
            Notification::send($users, $notification);

            foreach ((array) config('flags.notify.emails') as $email) {
                Notification::route('mail', $email)->notify($notification);
            }
        }
    }
}
