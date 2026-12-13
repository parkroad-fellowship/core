<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use NotificationChannels\Fcm\FcmMessage;

/**
 * The morning push on a mission day, to each approved participant.
 */
class MissionDayNudgeNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public Mission $mission,
        public int $day,
        public int $days,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_DAY_NUDGE;
    }

    public function title(object $notifiable): string
    {
        $place = $this->mission->school?->name ?: $this->mission->missionType?->name;

        return $this->days === 1 ? "{$place} today" : "{$place}: day {$this->day} of {$this->days}";
    }

    public function body(object $notifiable): string
    {
        return 'Praying for you today. Your reminders for the day are in the app.';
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

    /**
     * Stored and pushed only, never mailed.
     *
     * @return list<string>
     */
    protected function channels(object $notifiable): array
    {
        return [];
    }
}
