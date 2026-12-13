<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class MissionServicedNotification extends BaseNotification implements HasTargetApp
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

        return new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject("Thank You for Your Service: {$mission->school->name}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('🙏 **Thank you for your incredible service!**')
            ->line('')
            ->line('We want to express our heartfelt gratitude for your participation in the recent mission:')
            ->line('')
            ->line('**Mission Details:**')
            ->line("📍 **School:** {$mission->school->name}")
            ->line("📋 **Type:** {$mission->missionType->name}")
            ->line("📅 **Dates:** {$mission->start_date->format('M j, Y')} - {$mission->end_date->format('M j, Y')}")
            ->line('')
            ->line(
                '**Your Impact:** Your dedication and commitment have made a real difference in the lives of the children and educators at this school.',
            )
            ->line('')
            ->line(
                '**Recognition:** Your time, effort and heart do not go unnoticed. We hope this experience has been as rewarding for you as it has been meaningful for those you\'ve served.',
            )
            ->line('')
            ->line(
                '**Stay Connected:** Keep track of your mission history and discover new opportunities through the PRF app:',
            )
            ->line('')
            ->action('📱 Open Android App', $appStores['android']['url'])
            ->line('**Alternative Downloads:**')
            ->line("🍎 [iOS App Store]({$appStores['ios']['url']})")
            ->line("📲 [Huawei AppGallery]({$appStores['huawei']['url']})")
            ->line('')
            ->line('---')
            ->line(
                'Once again, thank you for being an incredible part of our mission. We look forward to having you join us again in future endeavors!',
            )
            ->line('');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_SERVICED;
    }

    public function title(object $notifiable): string
    {
        return "Thank You: {$this->mission->school->name}";
    }

    public function body(object $notifiable): string
    {
        return "Thank you for serving in the {$this->mission->missionType->name} mission to {$this->mission->school->name}.";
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
