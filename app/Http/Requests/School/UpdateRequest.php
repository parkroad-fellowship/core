<?php

namespace App\Http\Requests\School;

use App\Models\School;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The same fields as a create, without `ulid`: a school keeps the identifier it was created with.
 */
class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can(School::permission('edit')) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'total_students' => ['nullable', 'integer', 'min:0'],
            'address' => ['required', 'string'],
            'directions' => ['nullable', 'string'],
            'latitude' => ['required', 'numeric'],
            'longitude' => ['required', 'numeric'],
            'is_active' => ['nullable', 'integer'],
            'institution_type' => ['nullable', 'integer'],
        ];
    }
}
