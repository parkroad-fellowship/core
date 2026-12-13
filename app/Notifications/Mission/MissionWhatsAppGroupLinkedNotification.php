<?php

namespace App\Notifications\Mission;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\Mission;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class MissionWhatsAppGroupLinkedNotification extends BaseNotification implements HasTargetApp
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
            ->subject("🗨️ WhatsApp Group Ready: {$mission->school->name}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('📱 **Great news! Your mission WhatsApp group is ready!**')
            ->line('')
            ->line(
                'We\'ve created a dedicated WhatsApp group to help you stay connected with your fellow volunteers and receive important updates throughout your mission.',
            )
            ->line('')
            ->line('**Mission Details:**')
            ->line("📍 **School:** {$mission->school->name}")
            ->line("📋 **Type:** {$mission->missionType->name}")
            ->line("📅 **Dates:** {$mission->start_date->format('M j, Y')} - {$mission->end_date->format('M j, Y')}")
            ->line('')
            ->line('**Why Join the Group?**')
            ->line('• 🔔 Receive real-time mission updates and announcements')
            ->line('• 🤝 Connect and coordinate with your fellow missioners')
            ->line('• ❓ Get quick answers to mission-related questions')
            ->line('• 📚 Share resources and helpful tips')
            ->line('• 🎯 Stay informed about any schedule changes')
            ->line('')
            ->line('**Ready to connect?** Join your mission WhatsApp group now:')
            ->line('')
            ->action('💬 Join WhatsApp Group', $mission->whats_app_link)
            ->line('')
            ->line('**Stay Updated:** You can also access mission information through the PRF app:')
            ->line("📲 [Android Play Store]({$appStores['android']['url']})")
            ->line("🍎 [iOS App Store]({$appStores['ios']['url']})")
            ->line("📲 [Huawei AppGallery]({$appStores['huawei']['url']})")
            ->line('')
            ->line('---')
            ->line('We\'re excited to have you as part of this mission team!')
            ->line('');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_WHATSAPP_GROUP_LINKED;
    }

    public function title(object $notifiable): string
    {
        return "WhatsApp Group Ready: {$this->mission->school->name}";
    }

    public function body(object $notifiable): string
    {
        return "Your WhatsApp group for the {$this->mission->missionType->name} mission to {$this->mission->school->name} is ready.";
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
        return $this->push($notifiable, [
            'mission_ulid' => $this->mission->ulid,
            'whats_app_link' => (string) $this->mission->whats_app_link,
        ]);
    }
}
