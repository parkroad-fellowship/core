<?php

namespace App\Http\Requests\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Models\LedgerEntry;
use App\Models\Requisition;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Validator;

class ApproveRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(Requisition::permission('approve'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // The total the approver was looking at.
            'expected_total' => ['required', 'integer', 'min:0'],
            'approval_notes' => ['sometimes', 'string'],
            // Optional: the account the treasurer paid it out of. Without it the disbursement is
            // booked later from the cashbook.
            'financial_account_ulid' => ['sometimes', 'nullable', 'string', 'exists:financial_accounts,ulid'],
            'charge' => ['sometimes', 'integer', 'min:0'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'paid_on' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->filled('financial_account_ulid') && !$this->user()->can(LedgerEntry::permission('create'))) {
                    $validator->errors()->add(
                        'financial_account_ulid',
                        'Only someone who keeps the cashbook can say which account paid it.',
                    );
                }

                $requisition = Requisition::query()->where('ulid', $this->route('ulid'))->first();

                if (!$requisition) {
                    return;
                }

                if ($requisition->approval_status === PRFApprovalStatus::APPROVED) {
                    $validator->errors()->add('ulid', 'You cannot approve an already approved requisition.');
                }

                if ($requisition->approval_status === PRFApprovalStatus::REJECTED) {
                    $validator->errors()->add('ulid', 'You cannot approve an already rejected requisition.');
                }

                $approverMemberId = Auth::user()?->member?->id;

                // A user with no member record is nobody's requester.
                if ($approverMemberId !== null && $requisition->member_id === $approverMemberId) {
                    $validator->errors()->add('ulid', 'You cannot approve your own requisition.');
                }

                // No appointed approver, or a user with no member record, means nobody may approve.
                if ($approverMemberId === null || $requisition->appointed_approver_id !== $approverMemberId) {
                    $validator->errors()->add('ulid', 'Only the appointed approver can approve this requisition.');
                }
            },
        ];
    }
}
