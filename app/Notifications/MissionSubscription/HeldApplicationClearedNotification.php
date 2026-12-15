<?php

namespace App\Notifications\MissionSubscription;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Models\MissionSubscription;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class HeldApplicationClearedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public MissionSubscription $missionSubscription,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::HELD_APPLICATION_CLEARED;
    }

    public function title(object $notifiable): string
    {
        return 'Coursework finished';
    }

    public function body(object $notifiable): string
    {
        return "{$this->missionSubscription->member->full_name} finished the coursework. Their place on {$this->missionSubscription->mission->school->name} can be confirmed.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return [
            'kind' => 'mission_subscription',
            'ulids' => [
                'mission_subscription' => $this->missionSubscription->ulid,
                'mission' => $this->missionSubscription->mission->ulid,
            ],
        ];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['mission_ulid' => $this->missionSubscription->mission->ulid], toTopic: false);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title($notifiable))
            ->greeting('Hello,')
            ->line($this->body($notifiable))
            ->action('Open in the app', AppLink::for('leadership', $this->target()));
    }
}
