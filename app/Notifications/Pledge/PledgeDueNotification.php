<?php

namespace App\Notifications\Pledge;

use App\Enums\PRFNotificationType;
use App\Models\Pledge;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;

class PledgeDueNotification extends BaseNotification
{
    public function __construct(
        public Pledge $pledge,
    ) {}

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $pledge = $this->pledge;
        $dueOn = $pledge->next_due_on?->format('F j, Y') ?? 'soon';

        return new MailMessage()
            ->subject('A gentle reminder about your PRF pledge')
            ->greeting("Hello {$pledge->name},")
            ->line("Thank you for your commitment to support the fellowship. Your next pledge is due on **{$dueOn}**.")
            ->line('')
            ->line('If you have already given, thank you so much — no further action is needed.')
            ->line('')
            ->action('Give', route('pledges.page'))
            ->line('With gratitude, the PRF Treasurer.');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::PLEDGE_DUE;
    }

    public function title(object $notifiable): string
    {
        return 'A gentle reminder about your PRF pledge';
    }

    public function body(object $notifiable): string
    {
        $dueOn = $this->pledge->next_due_on?->format('F j, Y') ?? 'soon';

        return "Your next pledge is due on {$dueOn}.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'pledge', 'ulids' => ['pledge' => $this->pledge->ulid]];
    }
}
