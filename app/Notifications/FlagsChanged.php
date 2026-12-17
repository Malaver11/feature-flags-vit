<?php

namespace App\Notifications;

use App\Models\AuditLog;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Resumen de los cambios de flags de una aplicación en un ambiente (ver ChangeNotifier).
 */
class FlagsChanged extends Notification
{
    /**
     * @param  list<AuditLog>  $logs  de la misma aplicación y ambiente
     */
    public function __construct(public array $logs) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $first = $this->logs[0];
        $application = $first->feature->application;
        $roles = $application->roles();
        $count = count($this->logs);

        $mail = (new MailMessage)
            ->subject(($count === 1 ? "{$first->feature->name}" : "{$count} cambios")." en {$first->environment->name} ({$application->displayName()})")
            ->greeting("Cambios en {$first->environment->name}")
            ->line("Aplicación: {$application->displayName()}.");

        foreach ($this->logs as $log) {
            $mail->line("• **{$log->feature->name}**: ".self::value($log->old_value, $roles).' → '.self::value($log->new_value, $roles)
                ." — {$log->user->name}: {$log->reason}");
        }

        return $mail
            ->action('Ver en el historial', route('audit.index', [
                'application' => $application->key,
                'environment' => $first->environment->key,
            ]))
            ->line('Cada cambio se puede volver atrás desde el historial.');
    }

    /**
     * {enabled, percentage, roles, users, users_off} como "ON · 25 % · solo Vendedor · +2 usuarios
     * · apagado para 1 usuario" u "OFF".
     *
     * @param  array<string, mixed>|null  $value
     * @param  array<string, string>  $roles
     */
    public static function value(?array $value, array $roles): string
    {
        if (! $value || ! $value['enabled']) {
            return 'OFF';
        }

        $only = array_map(fn (string $role) => $roles[$role] ?? $role, $value['roles'] ?? []);

        $users = count($value['users'] ?? []);
        $off = count($value['users_off'] ?? []);

        return "ON · {$value['percentage']} %".($only ? ' · solo '.implode(', ', $only) : '')
            .($users ? ' · +'.$users.($users === 1 ? ' usuario' : ' usuarios') : '')
            .($off ? ' · apagado para '.$off.($off === 1 ? ' usuario' : ' usuarios') : '');
    }
}
