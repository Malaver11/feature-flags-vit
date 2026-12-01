<?php

namespace App\Notifications;

use App\Models\ChangeRequest;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A quienes pueden aprobarla: hay una propuesta nueva en Aprobaciones.
 */
class ProposalSubmitted extends Notification
{
    public function __construct(public ChangeRequest $proposal) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $proposal = $this->proposal->loadMissing('application', 'environment', 'sourceEnvironment', 'requester', 'items.state.feature');
        $roles = $proposal->application->roles();

        $mail = (new MailMessage)
            ->subject("Propuesta #{$proposal->id} para {$proposal->environment->name} ({$proposal->application->displayName()})")
            ->greeting('Hay un cambio esperando tu aprobación')
            ->line("{$proposal->requester->name} propone cambiar en {$proposal->environment->name}"
                .($proposal->sourceEnvironment ? " (copiado de {$proposal->sourceEnvironment->name})" : '')
                .": {$proposal->reason}");

        foreach ($proposal->items as $item) {
            $mail->line("• **{$item->state->feature->name}**: ".FlagsChanged::value($item->old_value, $roles).' → '.FlagsChanged::value($item->new_value, $roles));
        }

        return $mail->action('Revisar en Aprobaciones', route('approvals.index'));
    }
}
