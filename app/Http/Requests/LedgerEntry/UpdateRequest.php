<?php

namespace App\Http\Requests\LedgerEntry;

use App\Enums\PRFLedgerChannel;
use App\Models\LedgerCategory;
use App\Models\LedgerEntry;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(LedgerEntry::permission('edit')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'financial_account_ulid' => ['sometimes', 'required', 'string', 'exists:financial_accounts,ulid'],
            'ledger_category_ulid' => ['sometimes', 'required', 'string', 'exists:ledger_categories,ulid'],
            'channel' => ['nullable', 'integer', Rule::in(PRFLedgerChannel::getElements())],
            'amount' => ['sometimes', 'required', 'integer', 'min:1'],
            'transacted_on' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'counterparty' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'reference' => ['nullable', 'string', 'max:255'],
            'member_ulid' => ['nullable', 'string', 'exists:members,ulid'],
            'giver_email' => ['nullable', 'email', 'max:255'],
            'giver_phone' => ['nullable', 'string', new PhoneNumber()],
            'accounting_event_ulid' => ['nullable', 'string', 'exists:accounting_events,ulid'],
        ];
    }

    /**
     * Lines the system posted (payments, transfers, disbursements) are not editable, and a line
     * cannot change direction: its flow and receipt number follow from its category's kind.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $entry = LedgerEntry::query()->with('ledgerCategory')->where('ulid', $this->route('ulid'))->first();

                if ($entry === null) {
                    return;
                }

                if (filled($entry->source_key)) {
                    $validator->errors()->add('ulid', 'This line was posted automatically and cannot be edited.');

                    return;
                }

                if (!$this->filled('ledger_category_ulid') || $entry->ledgerCategory === null) {
                    return;
                }

                $newCategory = LedgerCategory::query()->where('ulid', $this->input('ledger_category_ulid'))->first();

                if ($newCategory !== null && $newCategory->kind !== $entry->ledgerCategory->kind) {
                    $validator->errors()->add(
                        'ledger_category_ulid',
                        'A line can only move to a category of the same kind. Delete it and record a new one.',
                    );
                }
            },
        ];
    }
}
