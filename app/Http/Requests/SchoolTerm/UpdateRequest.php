<?php

namespace App\Http\Requests\SchoolTerm;

use App\Enums\PRFActiveStatus;
use App\Models\SchoolTerm;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(SchoolTerm::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'year' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'required', 'integer', 'in:' . implode(',', PRFActiveStatus::getElements())],
        ];
    }
}
