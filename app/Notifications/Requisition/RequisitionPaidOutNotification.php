<?php

namespace App\Notifications\Requisition;

use App\Contracts\HasTargetApp;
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

class RequisitionPaidOutNotification extends BaseNotification implements HasTargetApp
{
    use BuildsFinanceTargets;
    use ChoosesAppByToken;

    // Not promoted: notifications queued before this property existed must still unserialise with it set.
    public ?int $amount = null;

    public function __construct(
        public Requisition $requisition,
        public string $paidOn,
        public ?string $reference = null,
        public bool $atApproval = false,
        public ?string $fileName = null,
        ?int $amount = null,
    ) {
        $this->amount = $amount;
    }

    /**
     * The same news without the approval spreadsheet, which is for the desks and the requester.
     */
    public function forPayee(): self
    {
        return new self(
            requisition: $this->requisition,
            paidOn: $this->paidOn,
            reference: $this->reference,
            atApproval: $this->atApproval,
            amount: $this->amount,
        );
    }

    public function sentence(): string
    {
        return PayoutNotices::paidSentence(
            $this->requisition,
            $this->paidOn,
            $this->reference,
            $this->atApproval,
            $this->amount,
        );
    }

    public function type(): PRFNotificationType
    {
        return PRFNotificationType::REQUISITION_PAID_OUT;
    }

    public function title(object $notifiable): string
    {
        return $this->atApproval ? 'Approved and paid out' : 'Paid out';
    }

    public function body(object $notifiable): string
    {
        return $this->sentence();
    }

    /**
     * @return array{kind: string, ulids: array<string, string>}
     */
    public function target(): array
    {
        return $this->requisitionTarget($this->requisition);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage()
            ->subject($this->title($notifiable) . ': ' . PayoutNotices::title($this->requisition))
            ->greeting("Hello {$notifiable->full_name},")
            ->line($this->sentence())
            ->action('Open in the app', AppLink::for($this->appLinkName($notifiable), $this->target()));

        if ($this->fileName !== null) {
            $mail->attachData(Storage::get($this->fileName), basename($this->fileName), [
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

        return $mail;
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return $this->push($notifiable, ['requisition_ulid' => $this->requisition->ulid], toTopic: false);
    }
}
