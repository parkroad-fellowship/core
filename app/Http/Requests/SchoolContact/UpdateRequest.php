<?php

namespace App\Http\Requests\SchoolContact;

use App\Models\SchoolContact;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The same fields as a create, without `ulid`: a contact keeps the identifier it was created with.
 */
class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can(SchoolContact::permission('edit')) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'school_ulid' => ['required', 'exists:schools,ulid'],
            'contact_type_ulid' => ['required', 'exists:contact_types,ulid'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:255'],
            'is_active' => ['nullable', 'integer'],
            'preferred_name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
