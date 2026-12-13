<?php

namespace App\Http\Requests\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Models\Member;
use App\Models\Requisition;
use App\Rules\Requisition\RequireLineItem;
use App\Rules\Requisition\RequirePaymentInstruction;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RequestReviewRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * The requester may appoint or change the approver of their own requisition.
     */
    public function authorize(): bool
    {
        return $this->isRequester($this->requisition()) || $this->user()->can(Requisition::permission('edit'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'appointed_approver_ulid' => [
                'required',
                'string',
                'exists:members,ulid',
                new RequirePaymentInstruction(ulid: $this->route('ulid')),
                new RequireLineItem(ulid: $this->route('ulid')),
            ],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $requisition = $this->requisition();

                // An unknown ulid already fails the payment instruction and line item rules.
                if (!$requisition) {
                    return;
                }

                if ($requisition->approval_status === PRFApprovalStatus::APPROVED) {
                    $validator->errors()->add(
                        'ulid',
                        'Recall this approved requisition before requesting another review.',
                    );
                }

                $approverUlid = $this->input('appointed_approver_ulid');
                $approverId = is_string($approverUlid)
                    ? Member::query()->where('ulid', $approverUlid)->value('id')
                    : null;

                if ($approverId === null) {
                    return;
                }

                if ($approverId === $requisition->member_id) {
                    $validator->errors()->add(
                        'appointed_approver_ulid',
                        'The requester cannot be the appointed approver.',
                    );
                }

                // The requester has their own message above. An approver who is already appointed may
                // re-send to themselves: that is a reminder, not an appointment.
                if (
                    $approverId === $this->user()->member?->id
                    && $approverId !== $requisition->member_id
                    && $approverId !== $requisition->appointed_approver_id
                ) {
                    $validator->errors()->add(
                        'appointed_approver_ulid',
                        'You cannot appoint yourself as the approver.',
                    );
                }

                // Sending again to the same approver is a reminder, not a change.
                if (
                    $requisition->appointed_approver_id !== null
                    && $requisition->appointed_approver_id !== $approverId
                    && !$this->isRequester($requisition)
                ) {
                    $validator->errors()->add(
                        'appointed_approver_ulid',
                        'Only the requester can change the appointed approver.',
                    );
                }
            },
        ];
    }

    private function requisition(): ?Requisition
    {
        return Requisition::query()->where('ulid', $this->route('ulid'))->first();
    }

    private function isRequester(?Requisition $requisition): bool
    {
        $memberId = $this->user()->member?->id;

        return $memberId !== null && $requisition?->member_id === $memberId;
    }
}
