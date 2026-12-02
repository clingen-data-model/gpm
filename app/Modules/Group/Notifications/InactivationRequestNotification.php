<?php

namespace App\Modules\Group\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class InactivationRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $groupName, public string $url, public string $action, public ?string $comment = null)
    {
        $this->afterCommit();
    }

    public function via($notifiable): array { return ['mail']; }

    public function toMail($notifiable): MailMessage
    {
        $label = match ($this->action) {
            'judgement_created' => 'OC judgement recorded; Core decision required',
            'judgement_updated' => 'OC judgement changed; Core decision required',
            'judgement_withdrawn' => 'OC judgement withdrawn; Core decision required',
            'revision_requested' => 'Revisions requested',
            'forwarded' => 'OC review requested',
            'approved' => 'Approved; Expert Panel is now inactive',
            'resubmitted' => 'Resubmitted for review',
            default => 'Submitted for Core review',
        };
        $mail = (new MailMessage)->subject('Inactivation request: '.$label)->line($this->groupName.': '.$label.'.');
        if ($this->comment) $mail->line($this->comment);
        return $mail->action('View inactivation request', $this->url);
    }
}
