<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Notifications\BaseNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

/**
 * Asks the missions desk to share the schedule, from the app's missions screen.
 */
class MissionScheduleReminderNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public int $missionCount,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_SCHEDULE_REMINDER;
    }

    public function title(object $notifiable): string
    {
        return 'Share the mission schedule';
    }

    public function body(object $notifiable): string
    {
        $count = $this->missionCount === 1 ? '1 mission is' : "{$this->missionCount} missions are";

        return "{$count} on the schedule. Open Missions, then tap \"Share schedule\" in the menu.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'missions', 'ulids' => []];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, toTopic: false);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title($notifiable))
            ->greeting('Hello,')
            ->line($this->body($notifiable))
            ->action('Open Missions', AppLink::for('leadership', $this->target()));
    }

    /**
     * Desk addresses get the email; members get the app notification only, so nobody is mailed twice.
     *
     * @return list<string>
     */
    protected function channels(object $notifiable): array
    {
        return $notifiable instanceof Model ? [] : ['mail'];
    }
}
