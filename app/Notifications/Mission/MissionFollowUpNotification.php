<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmMessage;

/**
 * Asks the missions desk to follow up ended missions: one mission the day after it ends, or the
 * weekly digest of all outstanding ones (opening the oldest).
 */
class MissionFollowUpNotification extends BaseNotification implements HasTargetApp
{
    /** Keeps the digest within the push payload limit; the email lists every mission. */
    private const PUSH_LINES = 5;

    /**
     * @param  list<string>  $lines  one per mission: where, when it ended and what is missing
     */
    public function __construct(
        public Mission $mission,
        public array $lines,
        public bool $digest = false,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_FOLLOW_UP;
    }

    public function title(object $notifiable): string
    {
        if (!$this->digest) {
            return 'Follow up on ' . ($this->mission->school?->name ?: $this->mission->missionType?->name);
        }

        $count = count($this->lines);

        return $count . ' ' . Str::plural('mission', $count) . ' to follow up';
    }

    public function body(object $notifiable): string
    {
        $body = implode("\n", array_slice($this->lines, 0, self::PUSH_LINES));
        $more = count($this->lines) - self::PUSH_LINES;

        return $more > 0 ? "{$body}\nand {$more} more" : $body;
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

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage()
            ->subject($this->title($notifiable))
            ->greeting('Hello,')
            ->line(
                $this->digest
                    ? 'These missions have ended and are not yet completed, oldest first.'
                    : 'This mission has ended. Look over its details and follow up.',
            );

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail->action('Open in the app', AppLink::for('leadership', $this->target()));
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
