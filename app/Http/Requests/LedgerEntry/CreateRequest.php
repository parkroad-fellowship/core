<?php

namespace App\Http\Requests\LedgerEntry;

use App\Enums\PRFLedgerCategoryKind;
use App\Enums\PRFLedgerChannel;
use App\Enums\PRFLedgerFlow;
use App\Models\LedgerCategory;
use App\Models\LedgerEntry;
use App\Rules\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(LedgerEntry::permission('create')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('ledger_entries', 'ulid')],
            'financial_account_ulid' => [
                'required',
                'string',
                Rule::exists('financial_accounts', 'ulid')->where(
                    fn($query) => $query->where('is_active', true)->whereNull('deleted_at'),
                ),
            ],
            'ledger_category_ulid' => [
                'required',
                'string',
                Rule::exists('ledger_categories', 'ulid')->where(
                    fn($query) => $query->where('is_active', true)->whereNull('deleted_at'),
                ),
            ],
            // Only needed for transfer categories; every other kind has a natural direction.
            'flow' => ['nullable', 'integer', Rule::in(PRFLedgerFlow::getElements())],
            'channel' => ['nullable', 'integer', Rule::in(PRFLedgerChannel::getElements())],
            'amount' => ['required', 'integer', 'min:1'],
            'transacted_on' => ['required', 'date', 'before_or_equal:today'],
            'counterparty' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'reference' => ['nullable', 'string', 'max:255'],
            'member_ulid' => ['nullable', 'string', 'exists:members,ulid'],
            'giver_email' => ['nullable', 'email', 'max:255'],
            'giver_phone' => ['nullable', 'string', new PhoneNumber()],
            'accounting_event_ulid' => ['nullable', 'string', 'exists:accounting_events,ulid'],
            'pledge_ulid' => ['nullable', 'string', 'exists:pledges,ulid', 'prohibits:membership_ulid'],
            'membership_ulid' => ['nullable', 'string', 'exists:memberships,ulid', $this->incomeCategoryOnly(...)],
            'send_receipt' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * A membership fee is money the fellowship receives.
     */
    private function incomeCategoryOnly(string $attribute, mixed $value, Closure $fail): void
    {
        $category = LedgerCategory::query()->where('ulid', $this->input('ledger_category_ulid'))->first();

        if ($category !== null && $category->kind !== PRFLedgerCategoryKind::INCOME) {
            $fail('A membership can only be recorded under an income category.');
        }
    }
}
