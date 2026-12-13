<?php

namespace App\Jobs\ReceiptDelivery;

use App\Enums\PRFDeliveryStatus;
use App\Enums\PRFReceiptChannel;
use App\Exceptions\NoContact;
use App\Helpers\Utils;
use App\Models\LedgerEntry;
use App\Models\ReceiptDelivery;
use App\Services\Finance\ReceiptDocument;
use Illuminate\Foundation\Bus\Dispatchable;
use InvalidArgumentException;

/**
 * Sends an income receipt to a giver over one channel. Email and SMS go out on the queue;
 * WhatsApp, and SMS marked `on_device`, return a link the treasurer opens to send it from their own phone.
 */
class CreateJob
{
    use Dispatchable;

    /**
     * @param  array{ledger_entry_ulid: string, channel: int|PRFReceiptChannel, recipient?: string|null, on_device?: bool|int|string, requested_by?: int|null}  $data
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(ReceiptDocument $receipts): ReceiptDelivery
    {
        $entry = LedgerEntry::query()->where('ulid', $this->data['ledger_entry_ulid'])->firstOrFail();

        if ($entry->receipt_number === null) {
            throw new InvalidArgumentException('Only receipted income can be sent to a giver.');
        }

        $channel = $this->data['channel'] instanceof PRFReceiptChannel
            ? $this->data['channel']
            : PRFReceiptChannel::from((int) $this->data['channel']);

        $recipient = $this->data['recipient'] ?? match ($channel) {
            PRFReceiptChannel::EMAIL => $entry->giver_email,
            PRFReceiptChannel::SMS, PRFReceiptChannel::WHATSAPP => $entry->giver_phone,
        };

        $onDevice =
            $channel === PRFReceiptChannel::SMS && filter_var($this->data['on_device'] ?? false, FILTER_VALIDATE_BOOL);

        // A link needs a number it can address; a stored one may be unreadable.
        $needsNumber = $onDevice || $channel === PRFReceiptChannel::WHATSAPP;

        if (blank($recipient) || $needsNumber && Utils::toE164($recipient) === null) {
            throw new NoContact($channel);
        }

        $shareURL = match (true) {
            $channel === PRFReceiptChannel::WHATSAPP => $receipts->whatsAppURL($entry, $recipient),
            $onDevice => $receipts->smsURL($entry, $recipient),
            default => null,
        };

        $delivery = ReceiptDelivery::create([
            'ledger_entry_id' => $entry->id,
            'channel' => $channel,
            'recipient' => $recipient,
            'status' => $shareURL === null ? PRFDeliveryStatus::PENDING : PRFDeliveryStatus::LINK_READY,
            'share_url' => $shareURL,
            'requested_by' => $this->data['requested_by'] ?? null,
        ]);

        if ($shareURL === null) {
            DeliverJob::dispatch($delivery);
        }

        return $delivery;
    }
}
