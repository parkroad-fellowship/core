<?php

namespace App\Http\Requests\User;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'timezone' => ['sometimes', 'string', 'max:255'],
            'mission_reminders' => ['sometimes', 'boolean'],
            'fcm_tokens' => ['sometimes', 'array'],
            'fcm_tokens.*' => ['string', 'max:255'],
        ];
    }
}
