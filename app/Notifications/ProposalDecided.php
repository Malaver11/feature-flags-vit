<?php

namespace App\Notifications;

use App\Models\ChangeRequest;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A quien la propuso: su propuesta se aprobó (y aplicó, o se programó para una fecha
 * desde el Tablero) o se rechazó.
 */
class ProposalDecided extends Notification
{
    public function __construct(public ChangeRequest $proposal, public ?CarbonInterface $scheduledFor = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $proposal = $this->proposal->loadMissing('application', 'environment', 'decider');
        $approved = $proposal->status === ChangeRequest::STATUS_APPROVED;

        $mail = (new MailMessage)
            ->subject("Propuesta #{$proposal->id} ".($approved ? 'aprobada' : 'rechazada'))
            ->greeting($approved ? 'Tu propuesta se aprobó' : 'Tu propuesta se rechazó')
            ->line("{$proposal->decider?->name} ".($approved ? ($this->scheduledFor ? 'aprobó y programó' : 'aprobó y aplicó') : 'rechazó')
                ." tu propuesta #{$proposal->id} para {$proposal->environment->name} ({$proposal->application->displayName()})"
                .($this->scheduledFor ? ': se aplicará el '.$this->scheduledFor->format('d/m/Y H:i').'.' : '.'));

        if ($proposal->decision_note) {
            $mail->line(($approved ? 'Nota: ' : 'Motivo: ').$proposal->decision_note);
        }

        return $mail->action('Ver en Aprobaciones', route('approvals.index'));
    }
}
