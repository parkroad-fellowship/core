<?php

namespace App\Notifications\Requisition;

use App\Contracts\HasTargetApp;
use App\Enums\PRFApprovalStatus;
use App\Enums\PRFNotificationType;
use App\Helpers\AppLink;
use App\Models\Requisition;
use App\Notifications\BaseNotification;
use App\Notifications\Concerns\BuildsFinanceTargets;
use App\Notifications\Concerns\ChoosesAppByToken;
use App\Services\Finance\PayoutNotices;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use NotificationChannels\Fcm\FcmMessage;

class RequisitionApprovedNotification extends BaseNotification implements HasTargetApp
{
    use BuildsFinanceTargets;
    use ChoosesAppByToken;

    public function __construct(
        public Requisition $requisition,
        public ?string $fileName = null,
        public bool $forPayee = false,
    ) {}

    /**
     * The payee's notice promises a payout still to come, so it is dropped once the requisition
     * is paid out or no longer approved by the time it is delivered.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (!$this->forPayee) {
            return true;
        }

        $requisition = $this->requisition->fresh();

        return (
            $requisition !== null
            && $requisition->approval_status === PRFApprovalStatus::APPROVED
            && $requisition->paid_out_notified_at === null
            && !$requisition->isPaidOut()
        );
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $requisition = $this->requisition;
        $greeting = "Hello {$notifiable->full_name},";

        // The person being paid is told the amount and what comes next, without the spreadsheet.
        if ($this->forPayee) {
            return new MailMessage()
                ->subject('Payment approved: ' . PayoutNotices::title($requisition))
                ->greeting($greeting)
                ->line(PayoutNotices::approvedSentence($requisition))
                ->action('Open in the app', AppLink::for($this->appLinkName($notifiable), $this->target()));
        }

        $requisition->load(['accountingEvent', 'member', 'approvedBy']);

        $eventName = $requisition->accountingEvent->name ?? 'N/A';
        $requesterName = $requisition->member->full_name ?? 'N/A';
        $approverName = $requisition->approvedBy->full_name ?? 'System';
        $totalAmount = number_format($requisition->total_amount, 2);

        return new MailMessage()
            ->subject("✅ Requisition Approved - {$eventName}")
            ->greeting($greeting)
            ->line('Great news! This requisition has been **approved** and is ready for processing.')
            ->line('')
            ->line('**Requisition Details:**')
            ->line("• **Event:** {$eventName}")
            ->line("• **Requested by:** {$requesterName}")
            ->line("• **Total Amount:** KES {$totalAmount}")
            ->line("• **Approved by:** {$approverName}")
            ->line('• **Approval Date:** ' . now()->format('d/m/Y H:i:s'))
            ->line('')
            ->line('**Next Steps:**')
            ->line('1. The attached Excel report contains all requisition details for accounting purposes')
            ->line('2. Payment instruction will be processed according to the provided details')
            ->line('')
            ->action('View Full Requisition', AppLink::for($this->appLinkName($notifiable), $this->target()))
            ->line('')
            ->line(
                'The detailed requisition report is attached to this email for your records and accounting purposes.',
            )
            ->line('')
            ->salutation('Best regards,')
            ->line('---')
            ->attachData(Storage::get($this->fileName), basename($this->fileName), [
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::REQUISITION_APPROVED;
    }

    public function title(object $notifiable): string
    {
        return '✅ Requisition Approved';
    }

    public function body(object $notifiable): string
    {
        if ($this->forPayee) {
            return PayoutNotices::approvedSentence($this->requisition);
        }

        $total = number_format($this->requisition->total_amount, 2);
        $event = $this->requisition->accountingEvent->name ?? 'Unknown Event';

        return "The {$event} requisition (KES {$total}) has been approved and is being processed.";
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
        return $this->push(
            $notifiable,
            [
                'requisition_ulid' => $this->requisition->ulid,
                'event_name' => $this->requisition->accountingEvent->name ?? 'Unknown Event',
                'total_amount' => (string) $this->requisition->total_amount,
                'notification_action' => 'view_requisition',
            ],
            toTopic: false,
        );
    }
}
