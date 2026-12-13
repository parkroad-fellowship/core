<?php

namespace App\Notifications\Requisition;

use App\Contracts\HasTargetApp;
use App\Enums\PRFAppTopics;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Models\Requisition;
use App\Notifications\BaseNotification;
use App\Notifications\Concerns\BuildsFinanceTargets;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\Fcm\FcmMessage;

class RequisitionRecalledNotification extends BaseNotification implements HasTargetApp
{
    use BuildsFinanceTargets;

    public function __construct(
        public Requisition $requisition,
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
        $requisition = $this->requisition;
        $requisition->load(['accountingEvent', 'member']);

        $eventName = $requisition->accountingEvent->name ?? 'N/A';
        $requesterName = $requisition->member->full_name ?? 'N/A';
        $totalAmount = number_format($requisition->total_amount, 2);

        return new MailMessage()
            ->subject("⚠️ Requisition Recalled - {$eventName}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('**IMPORTANT:** This requisition has been **recalled** and is **NO LONGER VALID**.')
            ->line('')
            ->line('**Please do not take any further action on this requisition.**')
            ->line('')
            ->line('**Requisition Details:**')
            ->line("• **Event:** {$eventName}")
            ->line("• **Requested by:** {$requesterName}")
            ->line("• **Total Amount:** KES {$totalAmount}")
            ->line('• **Recall Date:** ' . now()->format('d/m/Y H:i:s'))
            ->line('')
            ->line('**Important Information:**')
            ->line('• All prior approvals have been cancelled')
            ->line('• Any pending payment instructions have been cancelled')
            ->line('• No payments should be processed for this requisition')
            ->line('• A new requisition may be submitted if needed')
            ->line('')
            ->action('View Requisition Details', AppLink::for('leadership', $this->target()))
            ->line('')
            ->line('If you have any questions about this recall, please contact the requisition originator.')
            ->line('')
            ->line('Thank you for your attention to this matter.')
            ->salutation('Best regards,');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::REQUISITION_RECALLED;
    }

    public function title(object $notifiable): string
    {
        return '⚠️ Requisition Recalled';
    }

    public function body(object $notifiable): string
    {
        $total = number_format($this->requisition->total_amount, 2);
        $event = $this->requisition->accountingEvent->name ?? 'Unknown Event';

        return "The {$event} requisition (KES {$total}) has been recalled. No action is needed.";
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return $this->requisitionTarget($this->requisition);
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, [
            'requisition_ulid' => $this->requisition->ulid,
            'event_name' => $this->requisition->accountingEvent->name ?? 'Unknown Event',
            'total_amount' => (string) $this->requisition->total_amount,
            'notification_action' => 'view_requisition',
        ]);
    }
}
