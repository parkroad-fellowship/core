<?php

namespace App\Livewire;

use Filament\Livewire\DatabaseNotifications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The admin panel's bell. A user can belong to several organisations and the notifications table
 * has no Row Level Security, so only rows written in this tenant are listed, counted or cleared.
 */
class TenantDatabaseNotifications extends DatabaseNotifications
{
    public function getNotificationsQuery(): Builder|Relation
    {
        return parent::getNotificationsQuery()->where('tenant_id', tenant('id'));
    }
}
