<?php

namespace App\Http\Requests\Requisition;

use App\Models\LedgerEntry;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RecordDisbursementRequest extends FormRequest
{
    /**
     * Marking as paid out writes to the cashbook, so it needs cashbook rights.
     */
    public function authorize(): bool
    {
        return $this->user()->can(LedgerEntry::permission('create'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'financial_account_ulid' => ['required', 'string', 'exists:financial_accounts,ulid'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'paid_on' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'charge' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
