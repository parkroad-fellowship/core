<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use Illuminate\Database\Seeder;

/**
 * Blank rows for settings the owner fills in, so they show in App Settings for new and existing
 * tenants. Only adds what is missing.
 */
class TenantAppSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['group' => 'finance', 'key' => 'finance.paybill_number', 'value' => '', 'type' => 'string'],
            ['group' => 'finance', 'key' => 'finance.mpesa_line_number', 'value' => '', 'type' => 'string'],
            ['group' => 'missions', 'key' => 'missions.default_course_ulids', 'value' => '[]', 'type' => 'array'],
            [
                'group' => 'features',
                'key' => 'feature.hold_applications_for_coursework',
                'value' => '0',
                'type' => 'boolean',
            ],
            ['group' => 'features', 'key' => 'feature.ai_session_filler', 'value' => '0', 'type' => 'boolean'],
        ];

        foreach ($settings as $setting) {
            AppSetting::firstOrCreate(['tenant_id' => tenant('id'), 'key' => $setting['key']], [
                'tenant_id' => tenant('id'),
                ...$setting,
            ]);
        }
    }
}
