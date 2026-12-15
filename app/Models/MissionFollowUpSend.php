<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\MissionFollowUpSendFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * Ledger of reminders to the missions desk, so a re-run sends nothing twice. A weekly follow-up
 * digest is recorded against its oldest mission. The schedule reminder and the morning digest are
 * about no one mission, and go out at most once a day each.
 */
#[Fillable([
    'mission_id',
    'kind',
    'sent_on',
    'sent_at',
])]
class MissionFollowUpSend extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<MissionFollowUpSendFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    public const DAY_AFTER = 'day_after';

    public const WEEKLY_DIGEST = 'weekly_digest';

    public const SCHEDULE_REMINDER = 'schedule_reminder';

    public const MORNING_DIGEST = 'morning_digest';

    public const INCLUDES = [
        'mission',
    ];

    public const SORTS = ['created_at', 'sent_on'];

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [];
    }

    protected function casts(): array
    {
        return [
            'sent_on' => 'date',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Mission, $this>
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class);
    }
}
