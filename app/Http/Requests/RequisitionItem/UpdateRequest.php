<?php

namespace App\Http\Requests\RequisitionItem;

use App\Models\RequisitionItem;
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
        return $this->user()->can(RequisitionItem::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'requisition_ulid' => ['sometimes', 'required', 'string', 'exists:requisitions,ulid'],
            'expense_category_ulid' => ['sometimes', 'required', 'string', 'exists:expense_categories,ulid'],
            'item_name' => ['sometimes', 'required', 'string', 'max:255'],
            'narration' => ['nullable', 'string'],
            'unit_price' => ['sometimes', 'required', 'integer', 'min:0'],
            'quantity' => ['sometimes', 'required', 'integer', 'min:1'],
            // What the fields held when the edit began; see RefusesStaleEdits.
            'base' => ['sometimes', 'array'],
            'own' => ['sometimes', 'array'],
            'own.*' => ['array'],
            'own.*.*' => [new ScalarOrNull()],
            'base.expense_category_ulid' => ['nullable', 'string'],
            'base.item_name' => ['nullable', 'string'],
            'base.narration' => ['nullable', 'string'],
            'base.unit_price' => ['nullable', 'integer'],
            'base.quantity' => ['nullable', 'integer'],
        ];
    }
}
