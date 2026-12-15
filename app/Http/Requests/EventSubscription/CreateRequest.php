<?php

namespace App\Http\Requests\EventSubscription;

use App\Models\EventSubscription;
use App\Models\Member;
use App\Models\PRFEvent;
use App\Rules\EventSubscription\FutureOnly;
use App\Rules\EventSubscription\Unique;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can(EventSubscription::permission('create'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ulid' => [
                'sometimes',
                'ulid',
                'lowercase',
                Rule::unique('event_subscriptions', 'ulid')->ignore($this->deletedSubscriptionId()),
            ],
            'event_ulid' => [
                'required',
                'exists:prf_events,ulid',
                new FutureOnly(),
            ],
            'member_ulid' => [
                'required',
                'exists:members,ulid',
                new Unique($this->input('event_ulid')),
            ],
            'number_of_attendees' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * The deleted subscription of this member to this event, which `CreateJob` restores, so it may
     * come back with its own ulid.
     */
    private function deletedSubscriptionId(): ?int
    {
        $id = EventSubscription::query()
            ->onlyTrashed()
            ->where([
                'member_id' => Member::query()
                    ->where('ulid', $this->string('member_ulid')->toString())
                    ->limit(1)
                    ->select('id'),
                'prf_event_id' => PRFEvent::query()
                    ->where('ulid', $this->string('event_ulid')->toString())
                    ->limit(1)
                    ->select('id'),
            ])
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }
}
