<?php

namespace App\Http\Requests\LedgerEntry;

use App\Models\LedgerEntry;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GiverPhoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(LedgerEntry::permission('edit')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'giver_phone' => ['required', 'string', new PhoneNumber()],
        ];
    }
}
