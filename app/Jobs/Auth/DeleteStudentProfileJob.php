<?php

namespace App\Jobs\Auth;

use App\Models\Member;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Removes a student from the current organisation. The login is shared by every organisation the
 * person belongs to, so it is deleted only when this was the last one.
 */
class DeleteStudentProfileJob
{
    use Dispatchable;

    public function __construct(
        public User $user,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            Student::query()
                ->where('user_id', $this->user->getKey())
                ->get()
                ->each(fn(Student $student) => $student->delete());

            if (!$this->user->tenants()->where('tenants.id', '!=', tenant('id'))->exists()) {
                $this->user->delete();

                return;
            }

            // Someone who is also a member here keeps their access.
            if (Member::query()->where('user_id', $this->user->getKey())->exists()) {
                return;
            }

            $this->user
                ->tokens()
                ->where('tenant_id', tenant('id'))
                ->get()
                ->each(fn($token) => $token->delete());
            $this->user->syncRoles([]);
            $this->user->tenants()->detach(tenant('id'));
        });
    }
}
