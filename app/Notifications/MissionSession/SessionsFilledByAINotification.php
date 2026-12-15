<?php

namespace App\Notifications\MissionSession;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use NotificationChannels\Fcm\FcmMessage;

class SessionsFilledByAINotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public Mission $mission,
        public PRFAppTopics $app = PRFAppTopics::MISSIONS_APP,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return $this->app;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::SESSIONS_FILLED_BY_AI;
    }

    public function title(object $notifiable): string
    {
        return 'Sessions filled in';
    }

    public function body(object $notifiable): string
    {
        return "Sessions for {$this->mission->school->name} were written from the debrief notes.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'mission', 'ulids' => ['mission' => $this->mission->ulid]];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['mission_ulid' => $this->mission->ulid], toTopic: false);
    }

    protected function channels(object $notifiable): array
    {
        return [];
    }
}
