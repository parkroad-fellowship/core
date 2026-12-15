<?php

namespace App\Notifications\EventSubscription;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\EventSubscription;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class EventSubscriptionCreatedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public EventSubscription $eventSubscription,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $eventSubscription = $this->eventSubscription;
        $eventSubscription->load('prfEvent', 'member');
        $extraPeople = $eventSubscription->number_of_attendees - 1;

        return new MailMessage()
            ->subject("New Event Subscription: {$eventSubscription->prfEvent->name}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('🎉 **Someone new has subscribed to an event you are to be notified about!**')
            ->line('')
            ->line('**Subscription Details:**')
            ->line("👤 **Subscriber:** {$eventSubscription->member->full_name}")
            ->line(
                $eventSubscription->number_of_attendees === 1
                    ? '👥 **Number of Attendees:** Coming alone'
                    : "👥 **Number of Attendees:** Coming with {$extraPeople} people",
            )
            ->line('')
            ->line('---');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::EVENT_SUBSCRIPTION_CREATED;
    }

    public function title(object $notifiable): string
    {
        return "New Event Subscription: {$this->eventSubscription->prfEvent->name}";
    }

    public function body(object $notifiable): string
    {
        return "{$this->eventSubscription->member->full_name} has subscribed to your event with {$this->eventSubscription->number_of_attendees} attendee(s).";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return [
            'kind' => 'activity',
            'ulids' => [
                'activity' => $this->eventSubscription->prfEvent->ulid,
                'event_subscription' => $this->eventSubscription->ulid,
            ],
        ];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, [
            'event_subscription_ulid' => $this->eventSubscription->ulid,
            'event_ulid' => $this->eventSubscription->prfEvent->ulid,
        ]);
    }
}
