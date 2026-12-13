<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\TenantSetting\UpdateCourseworkRequest;
use App\Http\Resources\TenantSetting\Resource;
use App\Jobs\TenantSetting\UpdateCourseworkJob;
use App\Settings\TenantSettings;

/**
 * The current tenant's settings. There is one per tenant, so the routes take no ULID.
 */
class TenantSettingController extends Controller
{
    public function current(): Resource
    {
        $settings = TenantSettings::fromCurrentTenant();

        return new Resource($settings, $settings->existingDefaultMissionCourseULIDs());
    }

    public function updateCoursework(UpdateCourseworkRequest $request): Resource
    {
        UpdateCourseworkJob::dispatchSync($request->validated());

        return $this->current();
    }
}
