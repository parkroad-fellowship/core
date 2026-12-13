<?php

namespace App\Models;

use App\AI\AIPrompt;
use App\AI\Prompts\Summaries\TranscriptSummaryPrompt;
use App\Contracts\HasAISummaryContext;
use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Enums\PRFTranscriptionStatus;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use App\Observers\TranscriptObserver;
use App\Services\AI\Context\TranscriptSummaryContext;
use Database\Factories\TranscriptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\URL;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * @property string $ulid
 * @property string $tenant_id
 * @property int|null $mission_session_id
 * @property int|null $transcriptable_id
 * @property PRFMorphType|null $transcriptable_type
 * @property int $media_id
 * @property int|null $text_media_id
 * @property PRFTranscriptionStatus $status
 * @property string|null $transcription_status_url
 * @property string|null $transcription_content
 * @property list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}>|null $phrases
 * @property string|null $locale
 * @property int|null $duration_seconds
 * @property int|null $speaker_count
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property \Illuminate\Support\Carbon|null $recorded_at
 * @property \Illuminate\Support\Carbon|null $linked_by_person_at
 * @property \Illuminate\Support\Carbon|null $linked_by_ai_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
#[Fillable([
    'mission_session_id',
    'transcriptable_id',
    'transcriptable_type',
    'media_id',
    'transcription_status_url',
    'transcription_content_url',
    'status',
    'transcription_content',
    'transcription_request_meta',
    'transcription_meta',
    'text_media_id',
    'locale',
    'duration_seconds',
    'speaker_count',
    'phrases',
    'error',
    'submitted_at',
    'recorded_at',
    'linked_by_person_at',
    'linked_by_ai_at',
])]
#[ObservedBy(TranscriptObserver::class)]
#[Table('mission_session_transcripts')]
class Transcript extends Model implements HasQueryBuilderCapabilities, HasAISummaryContext
{
    use BelongsToTenant;
    /** @use HasFactory<TranscriptFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    /** Media collection, on the transcriptable, holding each transcript's {ulid}.txt. */
    public const TRANSCRIPT_TEXT = 'transcript-text';

    public const INCLUDES = [
        'media',
        'transcriptable',
        'missionSession',
        'latestReportSummary',
    ];

    public const SORTS = ['created_at', 'updated_at'];

    public static function filters(): array
    {
        return [];
    }

    protected function casts(): array
    {
        return [
            'transcriptable_type' => PRFMorphType::class,
            'status' => PRFTranscriptionStatus::class,
            'transcription_request_meta' => 'array',
            'transcription_meta' => 'array',
            'phrases' => 'array',
            'submitted_at' => 'datetime',
            'recorded_at' => 'datetime',
            'linked_by_person_at' => 'datetime',
            'linked_by_ai_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function transcriptable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<MissionSession, $this>
     */
    public function missionSession(): BelongsTo
    {
        return $this->belongsTo(MissionSession::class);
    }

    /**
     * The mission a recording belongs to, whether or not it is on a session yet.
     * Null for recordings of questions and events.
     */
    public function recordingMissionID(): ?int
    {
        if ($this->transcriptable_type === PRFMorphType::MISSION) {
            return $this->transcriptable_id;
        }

        if ($this->mission_session_id === null) {
            return null;
        }

        // A deleted session still says which mission its recording can be moved within.
        $missionID = MissionSession::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->whereKey($this->mission_session_id)
            ->value('mission_id');

        return $missionID === null ? null : (int) $missionID;
    }

    /**
     * The processed audio.
     *
     * @return BelongsTo<Media, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /**
     * @return MorphOne<ReportSummary, $this>
     */
    public function latestReportSummary(): MorphOne
    {
        return $this->morphOne(ReportSummary::class, 'summarizable')->latestOfMany();
    }

    /**
     * The newest summary that was actually written.
     *
     * @return MorphOne<ReportSummary, $this>
     */
    public function latestCompletedSummary(): MorphOne
    {
        return $this->morphOne(ReportSummary::class, 'summarizable')->ofMany(
            ['id' => 'max'],
            fn(Builder $query) => $query->where('status', PRFProcessingStatus::COMPLETED),
        );
    }

    public function summaryContext(PRFReportSummaryKind $kind): array
    {
        return TranscriptSummaryContext::for($this);
    }

    public function summaryPrompt(PRFReportSummaryKind $kind, array $context): AIPrompt
    {
        return TranscriptSummaryPrompt::for($context);
    }

    /**
     * A signed link, without expiry, to the audio or the text of this transcript.
     *
     * @param  'audio'|'text'  $file
     */
    public function shareURL(string $file): ?string
    {
        $mediaID = $file === 'audio' ? $this->media_id : $this->text_media_id;

        if ($mediaID === null) {
            return null;
        }

        return URL::signedRoute('transcripts.file', [
            'tenant' => $this->tenant_id,
            'ulid' => $this->ulid,
            'file' => $file,
        ]);
    }

    /**
     * The transcript as a text file.
     *
     * @return BelongsTo<Media, $this>
     */
    public function textFile(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'text_media_id');
    }
}
