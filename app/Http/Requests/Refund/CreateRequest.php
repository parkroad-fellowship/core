<?php

namespace App\Http\Requests\Refund;

use App\Models\Refund;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
}
