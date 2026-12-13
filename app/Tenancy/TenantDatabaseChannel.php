<?php

namespace App\Tenancy;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * Users belong to several tenants, so each stored notification records the one it was written
 * in. Null when sent from the central app.
 */
class TenantDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification)
    {
        return [...parent::buildPayload($notifiable, $notification), 'tenant_id' => tenant()?->getTenantKey()];
    }
}
