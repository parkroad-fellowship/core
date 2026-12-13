<?php

namespace App\Http\Resources\Member;

use App\Enums\PRFMemberEmailMode;
use App\Helpers\Utils;
use App\Models\AppSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class Resource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $executiveRoles = AppSetting::get('general.executive_committee_roles', []);

        $canViewSensitiveInfo =
            $request->user()?->member?->id === $this->id // Is the logged-in user viewing their own profile?
            || $request->user()?->hasAnyRole($executiveRoles);

        return [
            'entity' => 'member',

            'ulid' => $this->ulid,

            'gender' => $this->gender,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->full_name,
            'postal_address' => $this->postal_address,
            'phone_number' => $this->when($canViewSensitiveInfo, $this->phone_number),
            // In personal-email mode the login email is a personal address, so it is as sensitive as personal_email.
            'email' => $this->when(
                $canViewSensitiveInfo || Utils::memberEmailMode() === PRFMemberEmailMode::ORGANISATION_DOMAIN,
                $this->email,
            ),
            'personal_email' => $this->when($canViewSensitiveInfo, $this->personal_email),
            'residence' => $this->residence,
            'year_of_salvation' => $this->year_of_salvation,
            'church_volunteer' => $this->church_volunteer,
            'pastor' => $this->pastor,
            'profession_institution' => $this->profession_institution,
            'profession_location' => $this->profession_location,
            'profession_contact' => $this->profession_contact,
            'accept_terms' => $this->accept_terms,
            'approved' => $this->approved,
            'bio' => $this->bio,
            'linked_in_url' => $this->linked_in_url,

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'user' => new \App\Http\Resources\User\Resource($this->whenLoaded('user')),
            'marital_status' => new \App\Http\Resources\MaritalStatus\Resource($this->whenLoaded('maritalStatus')),
            'profession' => new \App\Http\Resources\Profession\Resource($this->whenLoaded('profession')),
            'church' => new \App\Http\Resources\Church\Resource($this->whenLoaded('church')),
            'departments' => \App\Http\Resources\Department\Resource::collection($this->whenLoaded('departments')),
            'gifts' => \App\Http\Resources\Gift\Resource::collection($this->whenLoaded('gifts')),
            'missions' => \App\Http\Resources\MissionSubscription\Resource::collection($this->whenLoaded('missions')),
            'group_members' => \App\Http\Resources\GroupMember\Resource::collection($this->whenLoaded('groupMembers')),
            'memberships' => \App\Http\Resources\Membership\Resource::collection($this->whenLoaded('memberships')),
            'profile_picture' => new \App\Http\Resources\Media\Resource($this->whenLoaded('profilePicture')),
        ];
    }
}
