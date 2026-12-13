<?php

namespace App\Helpers;

use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The stored notifications one person may read in the current tenant: those sent to their member
 * record, and those sent to their user account while in this tenant.
 */
final class NotificationInbox
{
    /**
     * @return Builder<DatabaseNotification>
     */
    public static function for(User $user): Builder
    {
        $member = Member::query()->where('user_id', $user->getKey())->first();

        return DatabaseNotification::query()
            // Rows without a type belong to the admin panel's bell only.
            ->whereNotNull('data->type')
            ->where(function (Builder $query) use ($user, $member): void {
                // Users belong to several tenants and the table has no RLS.
                $query->where(fn(Builder $own) => $own
                    ->where('notifiable_type', (string) $user->getMorphClass())
                    ->where('notifiable_id', $user->getKey())
                    ->where('tenant_id', tenant()->getTenantKey()));

                // A member belongs to one tenant, so older rows without a tenant_id still count.
                if ($member) {
                    $query->orWhere(fn(Builder $own) => $own->where(
                        'notifiable_type',
                        (string) $member->getMorphClass(),
                    )->where('notifiable_id', $member->getKey()));
                }
            });
    }
}
