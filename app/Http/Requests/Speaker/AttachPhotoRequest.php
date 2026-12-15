<?php

namespace App\Http\Requests\Speaker;

use App\Models\Speaker;
use App\Rules\Media\TemporaryUploadPath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AttachPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Speaker::permission('edit'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'media_file_storage_path' => ['required', 'string', 'regex:/\.(jpe?g|png)$/i', new TemporaryUploadPath()],
        ];
    }
}
