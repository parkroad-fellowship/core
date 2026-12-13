<?php

namespace App\Services\Finance;

use App\Enums\PRFApprovalStatus;
use App\Jobs\Requisition\SendApprovalSMSJob;
use App\Jobs\SMS\SendSMSJob;
use App\Models\Member;
use App\Models\Requisition;
use App\Notifications\Requisition\RequisitionApprovedNotification;
use App\Notifications\Requisition\RequisitionPaidOutNotification;
use Closure;
use Illuminate\Database\Eloquent\Builder;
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
     * late, so the payee is only promised a payout that is still to come. `$approvedAt` ties it to
     * the approval that queued it: a recalled or later approval is not announced by this one.
     */
    public function approved(Requisition $requisition, string $fileName, ?string $approvedAt = null): void
    {
        DB::transaction(function () use ($requisition, $fileName, $approvedAt): void {
            if (!$this->claim($requisition, 'approval_notified_at', $approvedAt)) {
                return;
            }

            $requisition->refresh();
            $recipients = $this->recipients($requisition);

            Notification::send($recipients, new RequisitionApprovedNotification($requisition, $fileName));

            // Paid out already (in the cashbook or before it): "you will be told when it is paid" would be wrong.
            if ($requisition->paid_out_notified_at !== null || $requisition->isPaidOut()) {
                return;
            }

            $this->tellPayee(
                $requisition,
                $recipients,
                fn() => new RequisitionApprovedNotification($requisition, forPayee: true),
                self::approvedSentence($requisition),
                fn(string $phone, string $message) => SendApprovalSMSJob::dispatch($requisition, $phone, $message),
            );
        });
    }

    /**
     * Sent once per approval, however often the payout is recorded, with the details of the
     * payout that is live when it is claimed. `$atApproval` words it as approved and paid in one
     * message, which claims the approval notice too. False when nothing was claimed: there is no
     * live payout, its notice has gone out already, or the requisition is not approved as given.
     */
    public function paidOut(
        Requisition $requisition,
        bool $atApproval = false,
        ?string $fileName = null,
        ?string $approvedAt = null,
    ): bool {
        return DB::transaction(function () use ($requisition, $atApproval, $fileName, $approvedAt): bool {
            // Locked in the order the payout jobs use: the requisition, then its lines.
            Requisition::query()->whereKey($requisition->id)->lockForUpdate()->first();

            $line = $requisition
                ->ledgerEntries()
                ->where('source_key', "requisition:{$requisition->id}:disbursement")
                ->lockForUpdate()
                ->first();

            // Removed from the cashbook before this ran: left unclaimed for the next payout.
            if ($line === null) {
                return false;
            }

            if (!$this->claim($requisition, 'paid_out_notified_at', $approvedAt)) {
                // Gone out already: the caller may still have the approval to announce, under its own claim.
                return false;
            }

            // The combined notice stands for the approval's too, so a retry cannot announce it again.
            if ($atApproval) {
                $this->claim($requisition, 'approval_notified_at', $approvedAt);
            }

            $notification = new RequisitionPaidOutNotification(
                requisition: $requisition,
                paidOn: $line->transacted_on->format('j M Y'),
                reference: $line->reference,
                atApproval: $atApproval,
                fileName: $fileName,
                amount: $line->amount,
            );
            $recipients = $this->recipients($requisition);

            Notification::send($recipients, $notification);

            $this->tellPayee(
                $requisition,
                $recipients,
                fn() => $notification->forPayee(),
                $notification->sentence(),
                fn(string $phone, string $message) => SendSMSJob::dispatch($phone, $message, $requisition),
            );

            return true;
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

    /**
     * `$amount` is the payout's, read with its date and reference; null falls back to the total.
     */
    public static function paidSentence(
        Requisition $requisition,
        string $paidOn,
        ?string $reference,
        bool $atApproval,
        ?int $amount = null,
    ): string {
        $verb = $atApproval ? 'has been approved and paid out' : 'was paid out';
        $code = filled($reference) ? " Code: {$reference}." : '';

        return self::subject($requisition, $amount) . " {$verb} on {$paidOn}.{$code}";
    }

    private static function subject(Requisition $requisition, ?int $amount = null): string
    {
        $amount = number_format($amount ?? $requisition->total_amount);

        return "KES {$amount} for \"" . self::title($requisition) . '"';
    }

    /**
     * True for the one caller that gets to send, and only while the requisition is still approved
     * (by the approval given, when there is one). A rolled back transaction gives the claim back.
     */
    private function claim(Requisition $requisition, string $column, ?string $approvedAt = null): bool
    {
        return Requisition::query()
            ->whereKey($requisition->id)
            ->whereNull($column)
            ->where('approval_status', PRFApprovalStatus::APPROVED)
            ->when($approvedAt !== null, fn(Builder $query) => $query->where('approved_at', $approvedAt))
            ->update([$column => now()]) === 1;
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
     * @param  Closure(string, string): mixed  $text  queues the SMS
     */
    private function tellPayee(
        Requisition $requisition,
        Collection $told,
        Closure $notification,
        string $sentence,
        Closure $text,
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
            $text($phone, "PRF: {$sentence}");
        }
    }
}
