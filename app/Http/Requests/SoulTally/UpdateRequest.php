<?php

namespace App\Http\Requests\SoulTally;

use App\Models\SoulTally;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(SoulTally::permission('edit')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'count' => ['sometimes', 'required', 'integer', 'min:1', 'max:2147483647'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
