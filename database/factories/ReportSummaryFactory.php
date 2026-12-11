<?php

namespace Database\Factories;

use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Models\Mission;
use App\Models\ReportSummary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportSummary>
 */
class ReportSummaryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'summarizable_type' => PRFMorphType::MISSION->value,
            'summarizable_id' => Mission::factory(),
            'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE,
            'status' => PRFProcessingStatus::PENDING,
        ];
    }
}
