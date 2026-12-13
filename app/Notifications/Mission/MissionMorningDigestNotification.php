<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Notifications\BaseNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmMessage;

/**
 * The missions desk's morning list: requisitions not yet in and missioners still needed.
 */
class MissionMorningDigestNotification extends BaseNotification implements HasTargetApp
{
    /** Keeps the digest within the push payload limit; the email lists every line. */
    private const PUSH_LINES = 5;

    /**
     * @param  list<string>  $lines  one per thing to do, the most pressing first
     * @param  bool  $urgent  a requisition is still not in for a mission starting today or tomorrow
     * @param  ?string  $missionUlid  the mission to open, when the list is about only one line
     */
    public function __construct(
        public array $lines,
        public bool $urgent = false,
        public ?string $missionUlid = null,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_MORNING_DIGEST;
    }

    public function title(object $notifiable): string
    {
        $count = count($this->lines);
        $title = $count . ' ' . Str::plural('thing', $count) . ' to do for missions';

        return $this->urgent ? "Urgent: {$title}" : $title;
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
        return (
            $this->missionUlid === null
                ? ['kind' => 'missions', 'ulids' => []]
                : ['kind' => 'mission', 'ulids' => ['mission' => $this->missionUlid]]
        );
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, toTopic: false);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage()
            ->subject($this->title($notifiable))
            ->greeting('Hello,');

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
