<?php

use App\Enums\PRFFeature;
use App\Models\AppSetting;
use App\Models\Course;

function courseworkPayload(array $overrides = []): array
{
    return ['hold_applications' => true, 'default_mission_course_ulids' => [], ...$overrides];
}

describe('show', function () {
    it('returns the paybill and M-PESA line set for the tenant', function () {
        $request = actingAsTenantUser(['member']);
        AppSetting::set('finance.paybill_number', '400200', 'finance');
        AppSetting::set('finance.mpesa_line_number', '0700000000', 'finance');

        $request
            ->getJson(route('api.tenant-settings.show'))
            ->assertOk()
            ->assertJsonPath('data.paybill_number', '400200')
            ->assertJsonPath('data.mpesa_line_number', '0700000000')
            ->assertJsonStructure(['data' => ['organization_name', 'features', 'default_mission_course_ulids']]);
    });

    it('returns null when not set', function () {
        $request = actingAsTenantUser(['member']);
        AppSetting::set('finance.paybill_number', '', 'finance');

        $request
            ->getJson(route('api.tenant-settings.show'))
            ->assertOk()
            ->assertJsonPath('data.paybill_number', null)
            ->assertJsonPath('data.mpesa_line_number', null)
            ->assertJsonPath('data.default_mission_course_ulids', []);
    });

    it('lists every feature switch with its state', function () {
        $request = actingAsTenantUser(['member']);
        AppSetting::set('feature.hold_applications_for_coursework', '1', 'features', 'boolean');
        AppSetting::set('feature.ai_session_filler', '0', 'features', 'boolean');

        $request
            ->getJson(route('api.tenant-settings.show'))
            ->assertOk()
            ->assertJsonCount(count(PRFFeature::cases()), 'data.features')
            ->assertJsonPath('data.features.missions', true)
            ->assertJsonPath('data.features.hold_applications_for_coursework', true)
            ->assertJsonPath('data.features.ai_session_filler', false);
    });

    it("does not leak another tenant's settings", function () {
        $request = actingAsTenantUser(['member']);
        $own = tenancy()->tenant;
        initTenancy(createTenant());
        AppSetting::set('finance.paybill_number', '999999', 'finance');
        initTenancy($own);

        $request->getJson(route('api.tenant-settings.show'))->assertOk()->assertJsonPath('data.paybill_number', null);
    });
});

describe('coursework', function () {
    it('lets the mission desk set the hold switch and default coursework', function (string $method) {
        $request = actingAsTenantUser(['missions secretary']);
        $course = Course::factory()->create();

        $request
            ->json(
                $method,
                route('api.tenant-settings.update-coursework'),
                courseworkPayload([
                    'default_mission_course_ulids' => [$course->ulid],
                ]),
            )
            ->assertOk()
            ->assertJsonPath('data.features.hold_applications_for_coursework', true)
            ->assertJsonPath('data.default_mission_course_ulids', [$course->ulid]);

        expect(AppSetting::isFeatureEnabled(PRFFeature::HOLD_APPLICATIONS_FOR_COURSEWORK))->toBeTrue();
    })->with(['PUT', 'PATCH']);

    it('does not let a member change them', function () {
        actingAsTenantUser(['member'])->putJson(
            route('api.tenant-settings.update-coursework'),
            courseworkPayload(),
        )->assertForbidden();

        expect(AppSetting::isFeatureEnabled(PRFFeature::HOLD_APPLICATIONS_FOR_COURSEWORK))->toBeFalse();
    });

    it('rejects a course that does not exist', function () {
        actingAsTenantUser(['missions secretary'])
            ->putJson(
                route('api.tenant-settings.update-coursework'),
                courseworkPayload([
                    'default_mission_course_ulids' => ['01J00000000000000000000000'],
                ]),
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default_mission_course_ulids.0');
    });
});
