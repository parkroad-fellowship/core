<?php

namespace App\Http\Requests\AllocationEntry;

use App\Enums\PRFEntryType;
use App\Models\AllocationEntry;
use App\Rules\AllocationEntry\LockedByAccountingEvent;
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
        if (!$this->user()->can(AllocationEntry::permission('create'))) {
            return false;
        }

        // Members hold "create allocation entry" for their expenses. A credit is money received.
        return (
            $this->integer('entry_type') !== PRFEntryType::CREDIT->value
            || $this->user()->can('record money received')
        );
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('allocation_entries', 'ulid')],
            'accounting_event_ulid' => [
                'required',
                'exists:accounting_events,ulid',
                new LockedByAccountingEvent(),
            ],
            'expense_category_ulid' => ['required', 'exists:expense_categories,ulid'],
            'member_ulid' => ['required', 'exists:members,ulid'],
            'entry_type' => ['required', 'integer', Rule::enum(PRFEntryType::class)],
            'charge_type' => ['required', 'numeric'],
            'charge' => ['required', 'integer'],
            'unit_cost' => ['required', 'integer'],
            'confirmation_message' => ['required', 'string'],
            'quantity' => ['required', 'integer'],
            'narration' => ['required', 'string'],
        ];
    }
}
