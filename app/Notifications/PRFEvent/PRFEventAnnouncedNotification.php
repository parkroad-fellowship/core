<?php

namespace App\Notifications\PRFEvent;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\AppSetting;
use App\Models\PRFEvent;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class PRFEventAnnouncedNotification extends BaseNotification implements HasTargetApp
{
    public function __construct(
        public PRFEvent $prfEvent,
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
        $event = $this->prfEvent;

        return new MailMessage()
            ->subject("New Event: {$event->name}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line($event->description)
            ->line("Start Date: {$event->start_date->format('D, d-M-Y')}")
            ->line("End Date: {$event->end_date->format('D, d-M-Y')}")
            ->line('Please visit the missions app to subscribe to this event and to view more details.')
            ->action('Google Play', AppSetting::get('app_stores.android_url', ''))
            ->line('Thank you for using our application!');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::PRF_EVENT_ANNOUNCED;
    }

    public function title(object $notifiable): string
    {
        return "New Event: {$this->prfEvent->name}";
    }

    public function body(object $notifiable): string
    {
        return (string) $this->prfEvent->description;
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'activity', 'ulids' => ['activity' => $this->prfEvent->ulid]];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['event_ulid' => $this->prfEvent->ulid]);
    }
}
