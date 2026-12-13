<?php

namespace App\Http\Requests\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Models\Requisition;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RejectRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Those who hold the reject permission, and the appointed approver if they may approve.
     */
    public function authorize(): bool
    {
        if ($this->user()->can(Requisition::permission('reject'))) {
            return true;
        }

        $memberId = $this->user()->member?->id;

        return (
            $memberId !== null
            && $this->user()->can(Requisition::permission('approve'))
            && Requisition::query()
                ->where('ulid', $this->route('ulid'))
                ->where('appointed_approver_id', $memberId)
                ->exists()
        );
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'approval_notes' => ['required', 'string'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $status = Requisition::query()->where('ulid', $this->route('ulid'))->first()?->approval_status;

                if ($status === PRFApprovalStatus::APPROVED) {
                    $validator->errors()->add('ulid', 'Recall this approved requisition before rejecting it.');
                }

                if ($status === PRFApprovalStatus::REJECTED) {
                    $validator->errors()->add('ulid', 'You cannot reject an already rejected requisition.');
                }
            },
        ];
    }
}
