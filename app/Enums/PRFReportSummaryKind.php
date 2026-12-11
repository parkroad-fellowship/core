<?php

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;
use App\Models\FinancialReport;
use App\Models\Mission;
use App\Models\MissionWrapped;
use App\Models\PRFEvent;
use App\Models\Transcript;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Model;

/**
 * What an AI summary is about. Each kind has its own prompt and model setting.
 */
enum PRFReportSummaryKind: int implements HasLabel, HasColor
{
    use HasEnumHelpers;

    case MISSION_EXECUTIVE = 1;
    case EVENT_REPORT = 2;
    case FINANCE_NARRATIVE = 3;
    case TRANSCRIPT = 4;
    case MISSION_WRAPPED = 5;

    /**
     * The AI feature name, for the `ai.models.{feature}` override.
     */
    public function feature(): string
    {
        return match ($this) {
            self::MISSION_EXECUTIVE => 'executive_summary',
            self::EVENT_REPORT => 'event_report',
            self::FINANCE_NARRATIVE => 'finance_narrative',
            self::TRANSCRIPT => 'transcript_summary',
            self::MISSION_WRAPPED => 'mission_wrapped',
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::MISSION_EXECUTIVE => 'Mission executive summary',
            self::EVENT_REPORT => 'Event report',
            self::FINANCE_NARRATIVE => 'Finance narrative',
            self::TRANSCRIPT => 'Recording summary',
            self::MISSION_WRAPPED => 'Mission Wrapped narrative',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::MISSION_EXECUTIVE => 'primary',
            self::EVENT_REPORT => 'info',
            self::FINANCE_NARRATIVE => 'success',
            self::TRANSCRIPT => 'gray',
            self::MISSION_WRAPPED => 'warning',
        };
    }

    /**
     * Request type => the one kind of summary written for it.
     *
     * @return array<string, self>
     */
    public static function types(): array
    {
        return [
            'mission' => self::MISSION_EXECUTIVE,
            'event' => self::EVENT_REPORT,
            'financial-report' => self::FINANCE_NARRATIVE,
            'transcript' => self::TRANSCRIPT,
        ];
    }

    public static function forType(mixed $type): ?self
    {
        return is_string($type) ? self::types()[$type] ?? null : null;
    }

    public function morphType(): PRFMorphType
    {
        return match ($this) {
            self::MISSION_EXECUTIVE => PRFMorphType::MISSION,
            self::EVENT_REPORT => PRFMorphType::EVENT,
            self::FINANCE_NARRATIVE => PRFMorphType::FINANCIAL_REPORT,
            self::TRANSCRIPT => PRFMorphType::TRANSCRIPT,
            self::MISSION_WRAPPED => PRFMorphType::MISSION_WRAPPED,
        };
    }

    /**
     * @return class-string<Model>
     */
    public function summarizableClass(): string
    {
        return match ($this) {
            self::MISSION_EXECUTIVE => Mission::class,
            self::EVENT_REPORT => PRFEvent::class,
            self::FINANCE_NARRATIVE => FinancialReport::class,
            self::TRANSCRIPT => Transcript::class,
            self::MISSION_WRAPPED => MissionWrapped::class,
        };
    }

    public function findSummarizable(mixed $ulid): ?Model
    {
        return is_string($ulid) ? $this->summarizableClass()::query()->where('ulid', $ulid)->first() : null;
    }
}
