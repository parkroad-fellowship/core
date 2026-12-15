<?php

namespace App\Notifications\MissionSession;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\MissionSession;
use App\Notifications\BaseNotification;
use NotificationChannels\Fcm\FcmMessage;

class MissionSessionAddedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public MissionSession $missionSession,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::SESSION_ADDED;
    }

    public function title(object $notifiable): string
    {
        return 'Session added';
    }

    public function body(object $notifiable): string
    {
        return "A session on {$this->missionSession->starts_at->format(
            'j M',
        )} was added to {$this->missionSession->mission->school->name}.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return [
            'kind' => 'mission_session',
            'ulids' => [
                'mission_session' => $this->missionSession->ulid,
                'mission' => $this->missionSession->mission->ulid,
            ],
        ];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['mission_ulid' => $this->missionSession->mission->ulid], toTopic: false);
    }

    protected function channels(object $notifiable): array
    {
        return [];
    }
}
