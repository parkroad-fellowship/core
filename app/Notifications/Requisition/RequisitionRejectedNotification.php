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

class RequisitionRejectedNotification extends BaseNotification implements HasTargetApp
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
        $requisition->load(['accountingEvent', 'member', 'approvedBy']);

        $eventName = $requisition->accountingEvent->name ?? 'N/A';
        $requesterName = $requisition->member->full_name ?? 'N/A';
        $rejectedBy = $requisition->approvedBy->full_name ?? 'System';
        $totalAmount = number_format($requisition->total_amount, 2);
        $rejectionNotes = $requisition->approval_notes ?? 'No specific reason provided.';

        return new MailMessage()
            ->subject("❌ Requisition Rejected - {$eventName}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('We regret to inform you that this requisition has been **rejected**.')
            ->line('')
            ->line('**Requisition Details:**')
            ->line("• **Event:** {$eventName}")
            ->line("• **Requested by:** {$requesterName}")
            ->line("• **Total Amount:** KES {$totalAmount}")
            ->line("• **Rejected by:** {$rejectedBy}")
            ->line('• **Rejection Date:** ' . now()->format('d/m/Y H:i:s'))
            ->line('')
            ->line('**Reason for Rejection:**')
            ->line($rejectionNotes)
            ->line('')
            ->line('**What\'s Next:**')
            ->line('1. Review the rejection reason above')
            ->line('2. Make necessary adjustments to this requisition')
            ->line('3. Submit a new requisition if needed')
            ->line('4. Contact the approver if you need clarification')
            ->line('')
            ->action('View Requisition Details', AppLink::for('leadership', $this->target()))
            ->line('')
            ->line(
                'If you have any questions about this rejection, please don\'t hesitate to reach out to the approver.',
            )
            ->line('')
            ->line('Thank you for your understanding.')
            ->salutation('Best regards,');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::REQUISITION_REJECTED;
    }

    public function title(object $notifiable): string
    {
        return '❌ Requisition Rejected';
    }

    public function body(object $notifiable): string
    {
        $total = number_format($this->requisition->total_amount, 2);
        $event = $this->requisition->accountingEvent->name ?? 'Unknown Event';

        return "The {$event} requisition (KES {$total}) has been rejected. Please review the details.";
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
            'rejection_reason' => $this->requisition->approval_notes ?? 'No reason provided',
            'notification_action' => 'view_requisition',
        ]);
    }
}
