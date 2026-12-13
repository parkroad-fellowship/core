<?php

namespace App\Services\Finance;

use App\Enums\PRFApprovalStatus;
use App\Jobs\SMS\SendSMSJob;
use App\Models\Member;
use App\Models\Requisition;
use App\Notifications\Requisition\RequisitionApprovedNotification;
use App\Notifications\Requisition\RequisitionPaidOutNotification;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears that a requisition was approved or paid out: the stakeholders, whoever raised it, and
 * the person being paid. A payee who is not a member gets an SMS instead.
 */
class PayoutNotices
{
    /**
     * Sent once per approval, so a retried job does not repeat a message about money. It can run
     * late, so the payee is only promised a payout that is still to come.
     */
    public function approved(Requisition $requisition, string $fileName): void
    {
        DB::transaction(function () use ($requisition, $fileName): void {
            if (!$this->claim($requisition, 'approval_notified_at')) {
                return;
            }

            $requisition->refresh();
            $recipients = $this->recipients($requisition);

            Notification::send($recipients, new RequisitionApprovedNotification($requisition, $fileName));

            // Recalled, or paid out already (in the cashbook or before it): "you will be told when it is paid" would be wrong.
            if (
                $requisition->approval_status !== PRFApprovalStatus::APPROVED
                || $requisition->paid_out_notified_at !== null
                || $requisition->isPaidOut()
            ) {
                return;
            }

            $this->tellPayee(
                $requisition,
                $recipients,
                fn() => new RequisitionApprovedNotification($requisition, forPayee: true),
                self::approvedSentence($requisition),
            );
        });
    }

    /**
     * Sent once per approval, however often the payout is recorded. `$atApproval` words it as
     * approved and paid in one message.
     */
    public function paidOut(Requisition $requisition, bool $atApproval = false, ?string $fileName = null): void
    {
        $line = $requisition
            ->ledgerEntries()
            ->where('source_key', "requisition:{$requisition->id}:disbursement")
            ->first();

        // Recalled or removed from the cashbook before this ran.
        if ($line === null) {
            return;
        }

        DB::transaction(function () use ($requisition, $line, $atApproval, $fileName): void {
            if (!$this->claim($requisition, 'paid_out_notified_at')) {
                return;
            }

            $notification = new RequisitionPaidOutNotification(
                requisition: $requisition,
                paidOn: $line->transacted_on->format('j M Y'),
                reference: $line->reference,
                atApproval: $atApproval,
                fileName: $fileName,
            );
            $recipients = $this->recipients($requisition);

            Notification::send($recipients, $notification);

            $this->tellPayee($requisition, $recipients, fn() => $notification->forPayee(), $notification->sentence());
        });
    }

    public static function title(Requisition $requisition): string
    {
        return $requisition->accountingEvent?->name ?? 'your requisition';
    }

    public static function approvedSentence(Requisition $requisition): string
    {
        return self::subject($requisition) . ' has been approved. You will get another message when it is paid out.';
    }

    public static function paidSentence(
        Requisition $requisition,
        string $paidOn,
        ?string $reference,
        bool $atApproval,
    ): string {
        $verb = $atApproval ? 'has been approved and paid out' : 'was paid out';
        $code = filled($reference) ? " Code: {$reference}." : '';

        return self::subject($requisition) . " {$verb} on {$paidOn}.{$code}";
    }

    private static function subject(Requisition $requisition): string
    {
        $amount = number_format($requisition->total_amount);

        return "KES {$amount} for \"" . self::title($requisition) . '"';
    }

    /**
     * True for the one caller that gets to send; a rolled back transaction gives the claim back.
     */
    private function claim(Requisition $requisition, string $column): bool
    {
        return Requisition::query()->whereKey($requisition->id)->whereNull($column)->update([$column => now()]) === 1;
    }

    /**
     * @return Collection<int, Member>
     */
    private function recipients(Requisition $requisition): Collection
    {
        return $requisition->stakeholders(includeRequester: true, includeTreasury: true)->toBase();
    }

    /**
     * Nothing more when the payee has already been told, or when there is no number.
     *
     * @param  Collection<int, Member>  $told
     * @param  Closure(): \Illuminate\Notifications\Notification  $notification
     */
    private function tellPayee(
        Requisition $requisition,
        Collection $told,
        Closure $notification,
        string $sentence,
    ): void {
        $payee = $requisition->payeeMember();

        if ($payee !== null) {
            if (!$told->contains('id', $payee->id)) {
                $payee->notify($notification());
            }

            return;
        }

        $phone = $requisition->payeePhone();

        if ($phone !== null) {
            SendSMSJob::dispatch($phone, "PRF: {$sentence}", $requisition);
        }
    }
}
