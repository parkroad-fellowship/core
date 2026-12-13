<?php

namespace App\Http\Requests\AllocationEntry;

use App\Enums\PRFEntryType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddTokenRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('record money received');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'accounting_event_ulid' => ['required', 'exists:accounting_events,ulid'],
            'member_ulid' => ['required', 'exists:members,ulid'],
            'entry_type' => ['required', 'integer', Rule::in([PRFEntryType::CREDIT->value])],
            'unit_cost' => ['required', 'integer'],
            'confirmation_message' => ['required', 'string'],
            'received_on' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'narration' => ['required', 'string'],
            'financial_account_ulid' => ['sometimes', 'nullable', 'string', 'exists:financial_accounts,ulid'],
        ];
    }
}
