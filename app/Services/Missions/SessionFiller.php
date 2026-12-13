<?php

namespace App\Services\Missions;

use App\AI\Prompts\SessionFillerPrompt;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFActiveStatus;
use App\Enums\PRFFeature;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Enums\PRFMorphType;
use App\Enums\PRFSessionSource;
use App\Enums\PRFTranscriptionStatus;
use App\Events\MissionSession\SessionsFilledByAI;
use App\Models\AppSetting;
use App\Models\ClassGroup;
use App\Models\Media;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Speaker;
use App\Models\Transcript;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes a mission's sessions from its notes and recordings.
 *
 * A session is the AI's to replace only while no person has had a hand in it: the AI made it,
 * nobody edited it, nobody uploaded audio to it and nobody linked a recording to it. Every other
 * session, deleted ones included, is left as it is and not written a second time.
 */
class SessionFiller
{
    private const MAX_TRANSCRIPT_CHARACTERS = 200_000;

    private const MAX_SPEAKERS = 500;

    public function __construct(
        private readonly AIServiceInterface $ai,
    ) {}

    /**
     * @return int how many sessions and recording links changed
     */
    public function fill(Mission $mission): int
    {
        if (!AppSetting::isFeatureEnabled(PRFFeature::AI_SESSION_FILLER)) {
            return 0;
        }

        $context = $this->gather($mission);

        if ($context['debrief_notes'] === [] && $context['recordings'] === []) {
            return 0;
        }

        return $this->apply($mission, $this->ask($context));
    }

    /**
     * @return array{mission: array<string, mixed>, debrief_notes: list<string>, recordings: list<array<string, mixed>>, class_groups: list<array<string, mixed>>, team: list<array<string, mixed>>, guests: list<string>, speaker_archive: list<array<string, mixed>>, sessions_to_keep: list<array<string, mixed>>, sessions_from_ai: list<array<string, mixed>>}
     */
    public function gather(Mission $mission): array
    {
        $mission->load(['school', 'offlineMembers', 'debriefNotes']);

        $sessions = $this->sessions($mission)->with(['classGroup', 'facilitator', 'speaker', 'externalSpeaker'])->get();
        $recordings = $this->recordings($mission)->get();
        $replaceable = $this->replaceable($sessions, $recordings);
        $live = $sessions->reject(fn(MissionSession $session): bool => $session->trashed());

        $heard = $recordings->filter(
            fn(Transcript $recording): bool => (
                !$recording->trashed()
                && $recording->status === PRFTranscriptionStatus::SUCCEEDED
                && filled($recording->transcription_content)
            ),
        );
        $charactersEach = intdiv(self::MAX_TRANSCRIPT_CHARACTERS, max(1, $heard->count()));

        return [
            'mission' => [
                'school' => $mission->school?->name,
                'theme' => $mission->theme,
                'starts' => trim("{$mission->start_date->toDateString()} {$mission->start_time}"),
                'ends' => trim("{$mission->end_date->toDateString()} {$mission->end_time}"),
                'preparation_notes' => $mission->mission_prep_notes,
            ],
            'debrief_notes' => array_values($mission->debriefNotes->pluck('note')->all()),
            'recordings' => array_values(
                $heard->map(fn(Transcript $recording): array => [
                    'ulid' => $recording->ulid,
                    'recorded_at' => $recording->recorded_at?->toIso8601String(),
                    'duration_seconds' => $recording->duration_seconds,
                    'session_ulid' => $sessions->firstWhere('id', $recording->mission_session_id)?->ulid,
                    'transcript' => mb_substr((string) $recording->transcription_content, 0, $charactersEach),
                ])->all(),
            ),
            'class_groups' => array_values(
                ClassGroup::query()
                    ->where('is_active', PRFActiveStatus::ACTIVE)
                    ->when($mission->school?->institution_type, fn(Builder $query, $type) => $query->where(
                        'institution_type',
                        $type,
                    ))
                    ->get()
                    ->map(fn(ClassGroup $group): array => ['ulid' => $group->ulid, 'name' => $group->name])
                    ->all(),
            ),
            'team' => array_values(
                $this->team($mission)->map(fn(Member $member): array => [
                    'ulid' => $member->ulid,
                    'name' => $member->full_name,
                ])->all(),
            ),
            'guests' => array_values($mission->offlineMembers->pluck('name')->all()),
            'speaker_archive' => array_values(
                Speaker::query()
                    ->latest('id')
                    ->limit(self::MAX_SPEAKERS)
                    ->get()
                    ->map(fn(Speaker $speaker): array => [
                        'ulid' => $speaker->ulid,
                        'name' => $speaker->name,
                        'title' => $speaker->title,
                    ])
                    ->all(),
            ),
            'sessions_to_keep' => array_values(
                $live->reject(fn(MissionSession $session): bool => $replaceable->contains($session))->map(
                    fn(MissionSession $session): array => $this->describe($session),
                )->all(),
            ),
            'sessions_from_ai' => array_values(
                $replaceable->map(fn(MissionSession $session): array => $this->describe($session))->all(),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function ask(array $context): array
    {
        return $this->ai->structured(SessionFillerPrompt::for($context));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return int how many sessions and recording links changed
     */
    public function apply(Mission $mission, array $result): int
    {
        $proposals = array_values(array_filter((array) ($result['sessions'] ?? []), is_array(...)));

        return DB::transaction(function () use ($mission, $proposals): int {
            // One run at a time per mission.
            Mission::query()->whereKey($mission->id)->lockForUpdate()->value('id');

            // Read again, locked: a person may have saved while the model was thinking. Recordings
            // go first, so a link made meanwhile is seen before its session is judged.
            $recordings = $this->recordings($mission)->lockForUpdate()->get();
            $sessions = $this->sessions($mission)->lockForUpdate()->get();

            $replaceable = $this->replaceable($sessions, $recordings);
            $untouchable = $sessions->reject(fn(MissionSession $session): bool => $replaceable->contains($session));

            $used = [];
            $assigned = [];
            $understood = false;
            $changed = 0;

            foreach ($proposals as $proposal) {
                $wanted = $this->movable($mission, $proposal, $recordings, $replaceable, $assigned);
                $target = $untouchable->first(
                    fn(MissionSession $session): bool => (
                        !$session->trashed()
                        && $session->ulid === ($proposal['existing_session_ulid'] ?? null)
                    ),
                );

                if ($target === null) {
                    [$startsAt, $endsAt] = $this->times($proposal, $wanted);

                    if ($startsAt === null || $endsAt === null) {
                        continue;
                    }

                    $classGroupID = $this->classGroupID($proposal);
                    $clashes = $untouchable->filter(
                        fn(MissionSession $session): bool => $this->clashes(
                            $session,
                            $startsAt,
                            $endsAt,
                            $classGroupID,
                        ),
                    );

                    if ($clashes->isNotEmpty()) {
                        // A person already has this session. Only its recordings are ours to add.
                        $same = $clashes->filter(
                            fn(MissionSession $session): bool => (
                                !$session->trashed()
                                && $classGroupID !== null
                                && $session->class_group_id === $classGroupID
                            ),
                        );
                        $target = $same->count() === 1 ? $same->first() : null;
                    } else {
                        $attributes = $this->attributes($mission, $proposal, $startsAt, $endsAt, $classGroupID);
                        $target = $replaceable->first(
                            fn(MissionSession $session): bool => (
                                !in_array($session->id, $used, true) && $this->matches($session, $attributes)
                            ),
                        );

                        if ($target === null) {
                            $target = MissionSession::create($attributes);
                            $changed++;
                        }

                        $used[] = $target->id;
                    }
                }

                $understood = true;

                if ($target === null) {
                    continue;
                }

                foreach ($wanted as $recording) {
                    $assigned[] = $recording->id;

                    if ($recording->mission_session_id !== $target->id) {
                        $recording->update([
                            'mission_session_id' => $target->id,
                            'transcriptable_id' => $target->id,
                            'transcriptable_type' => PRFMorphType::MISSION_SESSION,
                        ]);
                        $changed++;
                    }
                }
            }

            // An answer with nothing usable in it is no reason to throw away the last one.
            if (!$understood) {
                return 0;
            }

            foreach ($replaceable as $stale) {
                if (in_array($stale->id, $used, true)) {
                    continue;
                }

                // Deleting the session row would take its recordings with it.
                $recordings
                    ->where('mission_session_id', $stale->id)
                    ->each(fn(Transcript $recording) => $recording->update([
                        'mission_session_id' => null,
                        'transcriptable_id' => $mission->id,
                        'transcriptable_type' => PRFMorphType::MISSION,
                    ]));

                // Force deleted, so a soft deleted session always means a person removed it.
                $stale->forceDelete();
                $changed++;
            }

            if ($changed > 0) {
                SessionsFilledByAI::dispatch($mission, $changed);
            }

            return $changed;
        });
    }

    /**
     * @return Builder<MissionSession>
     */
    private function sessions(Mission $mission): Builder
    {
        return MissionSession::withTrashed()->where('mission_id', $mission->id)->orderBy('starts_at');
    }

    /**
     * Every recording made on the mission, on a session or not.
     *
     * @return Builder<Transcript>
     */
    private function recordings(Mission $mission): Builder
    {
        return Transcript::withTrashed()
            ->where(fn(Builder $query) => $query->where(fn(Builder $query) => $query->where(
                'transcriptable_type',
                PRFMorphType::MISSION,
            )->where('transcriptable_id', $mission->id))->orWhereIn('mission_session_id', MissionSession::withTrashed()
                ->select('id')
                ->where('mission_id', $mission->id)))
            ->with('media')
            ->orderBy('recorded_at');
    }

    /**
     * @param  Collection<int, MissionSession>  $sessions
     * @param  Collection<int, Transcript>  $recordings
     * @return Collection<int, MissionSession>
     */
    private function replaceable(Collection $sessions, Collection $recordings): Collection
    {
        $uploadedTo = Media::query()
            ->where('model_type', new MissionSession()->getMorphClass())
            ->whereIn('model_id', $sessions->modelKeys())
            ->pluck('model_id')
            ->all();
        $linkedByPerson = $recordings->whereNotNull('linked_by_person_at')->pluck('mission_session_id')->all();

        return $sessions->filter(
            fn(MissionSession $session): bool => (
                !$session->trashed()
                && $session->source === PRFSessionSource::AI
                && $session->edited_by_person_at === null
                && !in_array($session->id, $uploadedTo)
                && !in_array($session->id, $linkedByPerson)
            ),
        );
    }

    /**
     * The recordings a proposal names that nobody has placed: uploaded to the mission, never
     * linked or unlinked by a person, and either loose or on a session about to be replaced.
     *
     * @param  array<array-key, mixed>  $proposal
     * @param  Collection<int, Transcript>  $recordings
     * @param  Collection<int, MissionSession>  $replaceable
     * @param  list<int>  $assigned
     * @return Collection<int, Transcript>
     */
    private function movable(
        Mission $mission,
        array $proposal,
        Collection $recordings,
        Collection $replaceable,
        array $assigned,
    ): Collection {
        $named = (array) ($proposal['recording_ulids'] ?? []);

        return $recordings->filter(
            fn(Transcript $recording): bool => (
                in_array($recording->ulid, $named, true)
                && !in_array($recording->id, $assigned, true)
                && !$recording->trashed()
                && $recording->linked_by_person_at === null
                && $recording->media?->getAttribute('model_type') == $mission->getMorphClass()
                && (
                    $recording->mission_session_id === null
                    || $replaceable->contains('id', $recording->mission_session_id)
                )
            ),
        );
    }

    /**
     * Stated times, else the span of the recordings. Null when neither says.
     *
     * @param  array<array-key, mixed>  $proposal
     * @param  Collection<int, Transcript>  $recordings
     * @return array{?CarbonInterface, ?CarbonInterface}
     */
    private function times(array $proposal, Collection $recordings): array
    {
        $timed = $recordings->whereNotNull('recorded_at');
        $startsAt = $this->time($proposal['starts_at'] ?? null) ?? $timed->min('recorded_at');
        $endsAt = $this->time($proposal['ends_at'] ?? null) ?? $timed
            ->whereNotNull('duration_seconds')
            ->map(fn(Transcript $recording) => $recording
                ->recorded_at
                ?->copy()
                ->addSeconds((int) $recording->duration_seconds))
            ->max();

        if ($startsAt === null || $endsAt === null || !$endsAt->greaterThan($startsAt)) {
            return [null, null];
        }

        return [$startsAt, $endsAt];
    }

    private function time(mixed $value): ?CarbonInterface
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config()->string('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Same time for the same class. A session without a class group covers any of them.
     */
    private function clashes(
        MissionSession $session,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $classGroupID,
    ): bool {
        return (
            $startsAt->lessThan($session->getAttribute('ends_at'))
            && $endsAt->greaterThan($session->getAttribute('starts_at'))
            && (
                $classGroupID === null
                || $session->class_group_id === null
                || $session->class_group_id === $classGroupID
            )
        );
    }

    /**
     * @param  array<array-key, mixed>  $proposal
     */
    private function classGroupID(array $proposal): ?int
    {
        $ulid = $proposal['class_group_ulid'] ?? null;

        return is_string($ulid) ? ClassGroup::query()->where('ulid', $ulid)->value('id') : null;
    }

    /**
     * @param  array<array-key, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function attributes(
        Mission $mission,
        array $proposal,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $classGroupID,
    ): array {
        $team = $this->team($mission);
        $facilitator = $team->firstWhere('ulid', $proposal['facilitator_ulid'] ?? null);
        [$speakerID, $externalSpeakerID] = $this->speaker($proposal, $team);
        $notes = $proposal['notes'] ?? null;

        return [
            'mission_id' => $mission->id,
            'class_group_id' => $classGroupID,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'facilitator_id' => $facilitator?->id,
            'speaker_id' => $speakerID,
            'external_speaker_id' => $externalSpeakerID,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
            'source' => PRFSessionSource::AI,
        ];
    }

    /**
     * A member, else someone in the archive, else a new archive entry marked as the AI's.
     *
     * @param  array<array-key, mixed>  $proposal
     * @param  Collection<int, Member>  $team
     * @return array{?int, ?int} the member speaker and the outside speaker; at most one is set
     */
    private function speaker(array $proposal, Collection $team): array
    {
        $member = $team->firstWhere('ulid', $proposal['speaker_member_ulid'] ?? null);

        if ($member !== null) {
            return [$member->id, null];
        }

        $ulid = $proposal['speaker_ulid'] ?? null;
        $archived = is_string($ulid) ? Speaker::query()->where('ulid', $ulid)->first() : null;

        if ($archived !== null) {
            return [null, $archived->id];
        }

        $name = is_string($proposal['speaker_name'] ?? null) ? trim($proposal['speaker_name']) : '';

        if ($name === '') {
            return [null, null];
        }

        $lower = mb_strtolower($name);
        $namesake = Member::query()->whereRaw('lower(full_name) = ?', [$lower])->first();

        if ($namesake !== null) {
            return [$namesake->id, null];
        }

        $speaker = Speaker::query()->whereRaw('lower(name) = ?', [$lower])->first();

        if ($speaker === null) {
            $speaker = new Speaker(['name' => mb_substr($name, 0, 255)]);
            $speaker->forceFill(['created_by_ai' => true])->save();
        }

        return [null, $speaker->id];
    }

    /**
     * @return Collection<int, Member>
     */
    private function team(Mission $mission): Collection
    {
        return Member::query()->whereIn(
            'id',
            $mission
                ->missionSubscriptions()
                ->where('status', PRFMissionSubscriptionStatus::APPROVED)
                ->select('member_id'),
        )->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function matches(MissionSession $session, array $attributes): bool
    {
        return (
            $session->class_group_id === $attributes['class_group_id']
            && $session->facilitator_id === $attributes['facilitator_id']
            && $session->speaker_id === $attributes['speaker_id']
            && $session->external_speaker_id === $attributes['external_speaker_id']
            && $session->notes === $attributes['notes']
            && $attributes['starts_at']->equalTo($session->getAttribute('starts_at'))
            && $attributes['ends_at']->equalTo($session->getAttribute('ends_at'))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(MissionSession $session): array
    {
        return [
            'ulid' => $session->ulid,
            'class_group_ulid' => $session->classGroup?->ulid,
            'starts_at' => $session->getAttribute('starts_at')?->toIso8601String(),
            'ends_at' => $session->getAttribute('ends_at')?->toIso8601String(),
            'facilitator' => $session->facilitator?->full_name,
            'speaker' => $session->speaker?->full_name ?? $session->externalSpeaker?->name,
            'notes' => $session->notes,
        ];
    }
}
