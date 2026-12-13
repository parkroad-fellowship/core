<?php

namespace App\Notifications\MissionSubscription;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Enums\PRFNotificationType;
use App\Models\MissionSubscription;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class MissionSubscriptionStatusChangedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public MissionSubscription $missionSubscription,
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
        $missionSubscription = $this->missionSubscription;
        $missionSubscription->load(['mission', 'mission.missionType', 'mission.school', 'member']);

        $mission = $missionSubscription->mission;
        $member = $missionSubscription->member;

        $appStores = config('prf.app.app_stores');

        // Status-specific messages and emojis
        [$statusEmoji, $statusMessage] = match ($missionSubscription->mission_subscription_status) {
            PRFMissionSubscriptionStatus::APPROVED => [
                '✅',
                "**Congratulations!** You have been approved for the {$mission->missionType->name} mission to {$mission->school->name}.",
            ],
            PRFMissionSubscriptionStatus::WITHDRAWN => [
                '❌',
                "You have been withdrawn from the {$mission->missionType->name} mission to {$mission->school->name}.",
            ],
            PRFMissionSubscriptionStatus::PENDING => [
                '⏳',
                "Your subscription for the {$mission->missionType->name} mission to {$mission->school->name} is currently under review.",
            ],
            PRFMissionSubscriptionStatus::FULLY_SUBSCRIBED => [
                '🔄',
                "The {$mission->missionType->name} mission to {$mission->school->name} is currently fully subscribed.",
            ],
            PRFMissionSubscriptionStatus::CONFLICT => [
                '⚠️',
                'There is a scheduling conflict with another mission you are approved for.',
            ],
            default => [
                '📝',
                "Your subscription for the {$mission->missionType->name} mission to {$mission->school->name} has been updated.",
            ],
        };

        $mailMessage = new MailMessage()
            ->replyTo(config('prf.app.missions_desk.emails')[0] ?? config('mail.from.address'))
            ->subject("{$statusEmoji} {$missionSubscription->status_label}: {$mission->school->name}")
            ->greeting("Hello {$member->full_name},")
            ->line("{$statusEmoji} **Mission Subscription Update**")
            ->line('')
            ->line($statusMessage)
            ->line('')
            ->line('**Mission Details:**')
            ->line("📍 **School:** {$mission->school->name}")
            ->line("📋 **Type:** {$mission->missionType->name}")
            ->line("📅 **Dates:** {$mission->start_date->format('M j, Y')} - {$mission->end_date->format('M j, Y')}")
            ->line('');

        // Add specific content based on status
        if ($missionSubscription->mission_subscription_status === PRFMissionSubscriptionStatus::APPROVED) {
            $mailMessage
                ->line('🎯 **Prepare for Your Mission:**')
                ->line('To help you prepare effectively, please review these important resources:')
                ->line('')
                ->line('📚 **Mission Preparation Materials:**')
                ->line('• [Mission Guidelines & Expectations](http://bit.ly/43yfEtP)')
                ->line('• [Resource Preparation Guide](http://bit.ly/4iceBUU)')
                ->line('')
                ->line('**Next Steps:**')
                ->line('• Review all preparation materials thoroughly')
                ->line('• Join the mission WhatsApp group when created')
                ->line('• Prepare any required materials or resources')
                ->line('• Contact the mission desk if you have any questions')
                ->line('');
        } elseif ($missionSubscription->mission_subscription_status === PRFMissionSubscriptionStatus::PENDING) {
            $mailMessage
                ->line('⏳ **What happens next?**')
                ->line('• The mission desk will review your subscription')
                ->line('• You will be notified once a decision is made')
                ->line('• Please ensure your availability for the mission dates')
                ->line('');
        } elseif ($missionSubscription->mission_subscription_status === PRFMissionSubscriptionStatus::CONFLICT) {
            $mailMessage
                ->line('⚠️ **Action Required:**')
                ->line('Please contact the mission desk immediately to resolve the scheduling conflict.')
                ->line('We will work with you to find the best solution.')
                ->line('');
        } elseif (
            $missionSubscription->mission_subscription_status === PRFMissionSubscriptionStatus::FULLY_SUBSCRIBED
        ) {
            $mailMessage
                ->line('📋 **Alternative Options:**')
                ->line('• You have been added to a waiting list in case of any changes')
                ->line('• Consider subscribing to other available missions')
                ->line('');
        }

        return $mailMessage
            ->line('**Stay Connected:** Access your mission information through the PRF app:')
            ->line('')
            ->action('📱 Open Android App', $appStores['android']['url'])
            ->line('**Alternative Downloads:**')
            ->line("🍎 [iOS App Store]({$appStores['ios']['url']})")
            ->line("📲 [Huawei AppGallery]({$appStores['huawei']['url']})")
            ->line('');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::MISSION_SUBSCRIPTION_STATUS_CHANGED;
    }

    public function title(object $notifiable): string
    {
        return "Mission Subscription Update: {$this->missionSubscription->mission->school->name}";
    }

    public function body(object $notifiable): string
    {
        $subscription = $this->missionSubscription;
        $mission = $subscription->mission;
        $name = "{$mission->missionType->name} mission to {$mission->school->name}";

        return match ($subscription->mission_subscription_status) {
            PRFMissionSubscriptionStatus::FULLY_SUBSCRIBED
                => "The {$name} is currently fully subscribed. You have been added to the waiting list.",
            PRFMissionSubscriptionStatus::CONFLICT
                => 'There is a scheduling conflict with another mission you are approved for. Please contact the mission desk to resolve.',
            default => "Your subscription for the {$name} is now {$subscription->status_label}.",
        };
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
        return $this->push($notifiable, [
            'mission_ulid' => $this->missionSubscription->mission->ulid,
            'subscription_status' => $this->missionSubscription->status_label,
        ]);
    }
}
