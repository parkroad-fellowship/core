<?php

namespace App\Http\Requests\Member\V2;

use App\Models\Member;
use App\Rules\Media\TemporaryUploadPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AttachMediaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(Member::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'media_file_storage_path' => [
                'required',
                'string',
                new TemporaryUploadPath(),
            ],
            'collection' => [
                'required',
                'string',
                'in:' . implode(',', Member::MEDIA_COLLECTIONS),
            ],
        ];
    }
}
