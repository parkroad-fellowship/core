<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class MissionCancelledNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public Mission $mission,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::MISSIONS_APP;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mission = $this->mission;
        $mission->load(['school', 'missionType']);

        $appStores = config('prf.app.app_stores');

        $mailMessage = new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject("Mission Cancelled: {$mission->school->name}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('❌ **Mission Cancelled**')
            ->line('')
            ->line('We regret to inform you that the following mission has been cancelled:')
            ->line('')
            ->line('**Mission Details:**')
            ->line("📍 **School:** {$mission->school->name}")
            ->line("📋 **Type:** {$mission->missionType->name}")
            ->line(
                "📅 **Was scheduled for:** {$mission->start_date->format('M j, Y')} - {$mission->end_date->format(
     'M j, Y',
 )}",
            )
            ->line('');

        if (filled($mission->status_reason)) {
            $mailMessage->line("**Reason:** {$mission->status_reason}")->line('');
        }

        return $mailMessage
            ->line("**Don't worry!** Check the app for other available mission opportunities:")
            ->line('')
            ->action('📱 Open Android App', $appStores['android']['url'])
            ->line('**Alternative Downloads:**')
            ->line("🍎 [iOS App Store]({$appStores['ios']['url']})")
            ->line("📲 [Huawei AppGallery]({$appStores['huawei']['url']})")
            ->line('')
            ->line('---')
            ->line('Thank you for your understanding,')
            ->line('**PRF Missions Team**');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_CANCELLED;
    }

    public function title(object $notifiable): string
    {
        return "Mission Cancelled: {$this->mission->school->name}";
    }

    public function body(object $notifiable): string
    {
        return "The {$this->mission->missionType->name} mission to {$this->mission->school->name} has been cancelled.";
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
        return $this->push($notifiable, ['mission_ulid' => $this->mission->ulid]);
    }
}
