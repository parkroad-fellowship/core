<?php

namespace App\Http\Requests\Requisition;

use App\Models\RequisitionItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AcceptChargeSuggestionRequest extends FormRequest
{
    /**
     * Whoever can add items may answer the suggestion.
     */
    public function authorize(): bool
    {
        return $this->user()->can(RequisitionItem::permission('create'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => ['sometimes', 'ulid', 'lowercase', Rule::unique('requisition_items', 'ulid')],
        ];
    }
}
