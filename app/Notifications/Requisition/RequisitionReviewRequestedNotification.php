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

class RequisitionReviewRequestedNotification extends BaseNotification implements HasTargetApp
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
        $requisition->load(['accountingEvent', 'member', 'appointedApprover', 'requisitionItems']);

        $eventName = $requisition->accountingEvent->name ?? 'N/A';
        $requesterName = $requisition->member->full_name ?? 'N/A';
        $totalAmount = number_format($requisition->total_amount, 2);
        $itemCount = $requisition->requisitionItems->count();
        $submissionDate = $requisition->review_requested_at
            ? $requisition->review_requested_at->format('d/m/Y H:i:s')
            : now()->format('d/m/Y H:i:s');

        return new MailMessage()
            ->subject("📋 Requisition Review Required - {$eventName}")
            ->greeting("Hello {$notifiable->full_name},")
            ->line('A new requisition has been submitted and requires your **review and approval**.')
            ->line('')
            ->line('**Requisition Summary:**')
            ->line("• **Event:** {$eventName}")
            ->line("• **Submitted by:** {$requesterName}")
            ->line("• **Total Amount:** KES {$totalAmount}")
            ->line("• **Number of Items:** {$itemCount}")
            ->line("• **Submission Date:** {$submissionDate}")
            ->line("• **Requisition ID:** {$requisition->ulid}")
            ->line('')
            ->line('**Action Required:**')
            ->line('Please review the requisition details and take one of the following actions:')
            ->line('• **Approve** - If all details are correct and within budget')
            ->line('• **Reject** - If changes are needed or request is invalid')
            ->line('')
            ->line('**Important Notes:**')
            ->line('• Review all line items and payment instructions carefully')
            ->line('• Ensure the requisition aligns with the event budget')
            ->line('• Add approval notes if rejecting to guide the requester')
            ->line('')
            ->action('Review Requisition Now', AppLink::for('leadership', $this->target()))
            ->line('')
            ->line('Please complete your review soon to avoid delays in event preparation.')
            ->line('')
            ->line('Thank you for your prompt attention to this matter.')
            ->salutation('Best regards,');
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::REQUISITION_REVIEW_REQUESTED;
    }

    public function title(object $notifiable): string
    {
        return '📋 Review Required';
    }

    public function body(object $notifiable): string
    {
        $total = number_format($this->requisition->total_amount, 2);
        $event = $this->requisition->accountingEvent->name ?? 'Unknown Event';
        $requester = $this->requisition->member->full_name ?? 'Unknown Member';

        return "{$requester} submitted a {$event} requisition (KES {$total}) for your review.";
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
            'requester_name' => $this->requisition->member->full_name ?? 'Unknown Member',
            'notification_action' => 'review_requisition',
            'priority' => 'high',
        ]);
    }
}
