<?php

namespace App\Http\Requests\MissionSubscription;

use App\Models\MissionSubscription;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Exempting a member from coursework, and undoing it.
 */
class ExemptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(MissionSubscription::permission('exempt')) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
