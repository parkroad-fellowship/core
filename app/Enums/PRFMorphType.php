<?php

namespace App\Enums;

use App\Models\ChatBot;
use App\Models\FinancialReport;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionExpense;
use App\Models\MissionQuestion;
use App\Models\MissionSession;
use App\Models\MissionWrapped;
use App\Models\PRFEvent;
use App\Models\ReportSummary;
use App\Models\School;
use App\Models\Student;
use App\Models\Transcript;
use Deprecated;

enum PRFMorphType: int
{
    case MEMBER = 1;
    case STUDENT = 2;

    #[Deprecated('Use new AccountingEvent')]
    case MISSION_EXPENSE = 3;

    case EVENT = 4;
    case MISSION = 5;

    case CHAT_BOT = 6;

    case SCHOOL = 7;

    case MISSION_SESSION = 8;

    case MISSION_QUESTION = 9;

    case REPORT_SUMMARY = 10;

    case FINANCIAL_REPORT = 11;

    case TRANSCRIPT = 12;

    case MISSION_WRAPPED = 13;

    public static function fromValue(int $value): self
    {
        return self::from($value);
    }

    public function getModel(): string
    {
        return match ($this) {
            self::MEMBER => Member::class,
            self::STUDENT => Student::class,
            self::MISSION_EXPENSE => MissionExpense::class,
            self::EVENT => PRFEvent::class,
            self::MISSION => Mission::class,
            self::CHAT_BOT => ChatBot::class,
            self::SCHOOL => School::class,
            self::MISSION_SESSION => MissionSession::class,
            self::MISSION_QUESTION => MissionQuestion::class,
            self::REPORT_SUMMARY => ReportSummary::class,
            self::FINANCIAL_REPORT => FinancialReport::class,
            self::TRANSCRIPT => Transcript::class,
            self::MISSION_WRAPPED => MissionWrapped::class,
        };
    }

    public function getName(): string
    {
        return match ($this) {
            self::MEMBER => 'Member',
            self::STUDENT => 'Student',
            self::MISSION_EXPENSE => 'Mission Expense',
            self::EVENT => 'Event',
            self::MISSION => 'Mission',
            self::CHAT_BOT => 'Chat Bot',
            self::SCHOOL => 'School',
            self::MISSION_SESSION => 'Mission Session',
            self::MISSION_QUESTION => 'Mission Question',
            self::REPORT_SUMMARY => 'Report Summary',
            self::FINANCIAL_REPORT => 'Financial Report',
            self::TRANSCRIPT => 'Transcript',
            self::MISSION_WRAPPED => 'Mission Wrapped',
        };
    }
}
