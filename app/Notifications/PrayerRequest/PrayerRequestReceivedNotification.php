<?php

namespace App\Notifications\PrayerRequest;

use App\Enums\PRFNotificationType;
use App\Models\PrayerRequest;
use App\Notifications\BaseNotification;
use Illuminate\Notifications\Messages\MailMessage;

class PrayerRequestReceivedNotification extends BaseNotification
{
    public function __construct(
        public PrayerRequest $prayerRequest,
    ) {}

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $prayerRequest = $this->prayerRequest;
        $prayerRequest->load(['member']);

        return new MailMessage()
            ->replyTo($prayerRequest->member->email)
            ->subject("New Prayer Request: {$prayerRequest->title}")
            ->greeting('Hello Prayer Desk,')
            ->line("{$prayerRequest->member->full_name} has submitted a prayer request.")
            ->line('')
            ->line($prayerRequest->description)
            ->line('')
            ->action('View', route('filament.admin.resources.prayer-requests.edit', $prayerRequest->id))
            ->line('Thank you!');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::PRAYER_REQUEST_RECEIVED;
    }

    public function title(object $notifiable): string
    {
        return "New Prayer Request: {$this->prayerRequest->title}";
    }

    public function body(object $notifiable): string
    {
        return "{$this->prayerRequest->member->full_name} has submitted a prayer request.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return ['kind' => 'prayer_request', 'ulids' => ['prayer_request' => $this->prayerRequest->ulid]];
    }
}
