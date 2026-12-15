<?php

namespace App\Http\Requests\PaymentInstruction;

use App\Models\PaymentInstruction;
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
        return $this->user()->can(PaymentInstruction::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('payment_instructions', 'ulid')],
            'requisition_ulid' => ['required', 'string', 'exists:requisitions,ulid'],
            'payment_method' => ['required', 'integer'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'mpesa_phone_number' => ['nullable', 'integer'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'regex:/^[0-9]+$/', 'max:34'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'bank_branch' => ['nullable', 'string', 'max:255'],
            'bank_swift_code' => ['nullable', 'string', 'max:255'],
            'paybill_number' => ['nullable', 'regex:/^[0-9]+$/', 'max:34'],
            'paybill_account_number' => ['nullable', 'string', 'max:255'],
            'till_number' => ['nullable', 'regex:/^[0-9]+$/', 'max:34'],
        ];
    }
}
