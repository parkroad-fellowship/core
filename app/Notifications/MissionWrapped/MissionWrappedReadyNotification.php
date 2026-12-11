<?php

namespace App\Notifications\MissionWrapped;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\MissionWrapped;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

class MissionWrappedReadyNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public MissionWrapped $wrapped,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['mail'];

        if ($this->shouldSendFcm($notifiable)) {
            $channels[] = FcmChannel::class;
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title())
            ->line($this->headline())
            ->action('See your Wrapped', $this->wrapped->shareURL());
    }

    /**
     * No topic: the figures are one member's own, so the push goes to their device tokens only.
     */
    public function toFcm(object $notifiable): FcmMessage
    {
        return new FcmMessage(notification: new FcmNotification(title: $this->title(), body: $this->headline()))->data([
            'type' => PRFNotificationType::MISSION_WRAPPED_READY->value,
            'wrapped_ulid' => $this->wrapped->ulid,
            'target_app' => PRFAppTopics::MISSIONS_APP->value,
        ]);
    }

    private function title(): string
    {
        return "Your {$this->wrapped->year} Wrapped is ready";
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
}
