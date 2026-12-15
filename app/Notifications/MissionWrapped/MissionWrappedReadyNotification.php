<?php

namespace App\Notifications\MissionWrapped;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\MissionWrapped;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmMessage;

class MissionWrappedReadyNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public MissionWrapped $wrapped,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title($notifiable))
            ->line($this->headline())
            ->action('See your Wrapped', $this->wrapped->shareURL());
    }

    private function headline(): string
    {
        $field = $this->wrapped->wrappedData()->field ?? [];
        $missions = is_int($field['missions_count'] ?? null) ? $field['missions_count'] : 0;
        $days = is_int($field['days_on_field'] ?? null) ? $field['days_on_field'] : 0;

        return (
            "{$missions} "
            . Str::plural('mission', $missions)
            . ", {$days} "
            . Str::plural('day', $days)
            . ' on the field'
        );
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_WRAPPED_READY;
    }

    public function title(object $notifiable): string
    {
        return "Your {$this->wrapped->year} Wrapped is ready";
    }

    public function body(object $notifiable): string
    {
        return $this->headline();
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'mission_wrapped', 'ulids' => ['mission_wrapped' => $this->wrapped->ulid]];
    }

    /**
     * No topic: the figures are one member's own, so the push goes to their device tokens only.
     */
    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['wrapped_ulid' => $this->wrapped->ulid], toTopic: false);
    }
}
