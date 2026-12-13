<?php

namespace App\Http\Requests\Requisition;

use App\Models\Requisition;
use App\Rules\ScalarOrNull;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(Requisition::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'accounting_event_ulid' => ['sometimes', 'required', 'string', 'exists:accounting_events,ulid'],
            'requisition_date' => ['sometimes', 'required', 'date'],
            'responsible_desk' => ['sometimes', 'required', 'integer'],
            'remarks' => ['nullable', 'string'],
            // What the fields held when the edit began; see RefusesStaleEdits.
            'base' => ['sometimes', 'array'],
            'own' => ['sometimes', 'array'],
            'own.*' => ['array'],
            'own.*.*' => [new ScalarOrNull()],
            'base.accounting_event_ulid' => ['nullable', 'string'],
            'base.requisition_date' => ['nullable', 'date'],
            'base.responsible_desk' => ['nullable', 'integer'],
            'base.remarks' => ['nullable', 'string'],
        ];
    }
}
