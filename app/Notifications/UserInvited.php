<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Correo que recibe un usuario nuevo con el enlace para poner su contraseña.
 * El enlace es el mismo del restablecimiento de contraseña de Fortify.
 */
class UserInvited extends Notification
{
    public function __construct(public string $url, public string $invitedBy) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = config('auth.passwords.users.expire');

        return (new MailMessage)
            ->subject('Tu acceso a '.config('app.name'))
            ->greeting("Hola, {$notifiable->name}")
            ->line("{$this->invitedBy} te ha dado acceso a ".config('app.name').'.')
            ->line('Para entrar, primero elige tu contraseña:')
            ->action('Elegir contraseña', $this->url)
            ->line("El enlace vale {$minutes} minutos. Si caduca, usa \"¿Olvidaste tu contraseña?\" en el login o pide que te lo reenvíen.");
    }
}
