<?php

namespace App\Notifications\AccountingEvent;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Models\AccountingEvent;
use App\Models\Mission;
use App\Models\PRFEvent;
use App\Models\Requisition;
use App\Notifications\BaseNotification;
use App\Notifications\Concerns\BuildsFinanceTargets;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

/**
 * An accounting event was opened for a mission or an event: the responsible desk should raise
 * (or edit) its requisition.
 */
class AccountingEventCreatedNotification extends BaseNotification implements HasTargetApp
{
    use BuildsFinanceTargets;

    public function __construct(
        public AccountingEvent $accountingEvent,
    ) {}

    public function targetApp(object $notifiable): PRFAppTopics
    {
        return PRFAppTopics::LEADERSHIP_APP;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return new MailMessage()
            ->subject($this->title($notifiable))
            ->line($this->body($notifiable));
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::ACCOUNTING_EVENT_CREATED;
    }

    public function title(object $notifiable): string
    {
        $source = $this->accountingEvent->accountingEventable;

        return match (true) {
            $source instanceof Mission => sprintf(
                '%s: %s - %s Requisition',
                $source->start_date->format('d-m-Y'),
                $source->school->name,
                $source->missionType->name,
            ),
            $source instanceof PRFEvent => sprintf(
                '%s: %s Requisition',
                $source->start_date->format('d-m-Y'),
                $source->name,
            ),
            default => "{$this->accountingEvent->name} Requisition",
        };
    }

    public function body(object $notifiable): string
    {
        $what = $this->accountingEvent->accountingEventable instanceof Mission ? 'mission' : 'event';

        return "An accounting event has been created for this {$what}. Please go ahead and make or edit the requisition.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        $requisition = $this->requisition();

        return $requisition
            ? $this->requisitionTarget($requisition)
            : $this->accountingEventTarget($this->accountingEvent);
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, [
            'accounting_event_ulid' => $this->accountingEvent->ulid,
            'requisition_ulid' => (string) ($this->requisition()?->ulid ?? ''),
        ]);
    }

    private function requisition(): ?Requisition
    {
        return Requisition::query()->where('accounting_event_id', $this->accountingEvent->id)->first();
    }
}
