<?php

namespace App\Http\Requests\Refund;

use App\Enums\PRFFinancialAccountType;
use App\Models\LedgerEntry;
use App\Models\Refund;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(Refund::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('refunds', 'ulid')],
            'accounting_event_ulid' => ['required', 'string', 'exists:accounting_events,ulid'],
            'amount' => ['required', 'integer', 'min:1'],
            'confirmation_message' => ['required', 'string'],
            'received_on' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'financial_account_ulid' => ['sometimes', 'nullable', 'string', 'exists:financial_accounts,ulid'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (!$this->filled('financial_account_ulid') || $this->user()->can(LedgerEntry::permission('create'))) {
                    return;
                }

                // Anyone may record their refund, but only into the account refunds go to anyway.
                $default = app(ChartOfAccounts::class)->account(PRFFinancialAccountType::PAYBILL);

                if ($this->input('financial_account_ulid') !== $default->ulid) {
                    $validator->errors()->add(
                        'financial_account_ulid',
                        'Only someone who keeps the cashbook can say which account received it.',
                    );
                }
            },
        ];
    }
}
