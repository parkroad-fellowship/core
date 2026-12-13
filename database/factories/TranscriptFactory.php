<?php

namespace Database\Factories;

use App\Enums\PRFMorphType;
use App\Enums\PRFTranscriptionStatus;
use App\Models\Mission;
use App\Models\MissionQuestion;
use App\Models\MissionSession;
use App\Models\PRFEvent;
use App\Models\Transcript;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Attaches a stub audio file to the owner, so fake the media disk first.
 *
 * @extends Factory<Transcript>
 */
class TranscriptFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transcriptable_type' => PRFMorphType::MISSION_SESSION,
            'transcriptable_id' => fn(): int => MissionSession::factory()->create()->id,
            'mission_session_id' => fn(array $attributes): ?int => $attributes['transcriptable_type']
                === PRFMorphType::MISSION_SESSION
                    ? $attributes['transcriptable_id']
                    : null,
            'media_id' => function (array $attributes): int {
                [$model, $collection] = match ($attributes['transcriptable_type']) {
                    PRFMorphType::MISSION_QUESTION => [MissionQuestion::class, MissionQuestion::QUESTION_ANSWERS],
                    PRFMorphType::EVENT => [PRFEvent::class, PRFEvent::EVENT_RECORDINGS],
                    PRFMorphType::MISSION => [Mission::class, Mission::MISSION_RECORDINGS],
                    default => [MissionSession::class, MissionSession::SESSION_AUDIOS],
                };

                return $model::query()
                    ->findOrFail($attributes['transcriptable_id'])
                    ->addMediaFromString('audio')
                    ->usingFileName('recording.wav')
                    ->toMediaCollection($collection)
                    ->id;
            },
            'status' => PRFTranscriptionStatus::NOT_STARTED,
        ];
    }

    public function succeeded(): static
    {
        return $this->state([
            'status' => PRFTranscriptionStatus::SUCCEEDED,
            'transcription_content' => 'Speaker 1: Good morning.',
            'locale' => 'en-KE',
            'duration_seconds' => 60,
            'speaker_count' => 1,
            'submitted_at' => now(),
        ]);
    }

    public function forMissionSession(?MissionSession $session = null): static
    {
        return $this->state([
            'transcriptable_type' => PRFMorphType::MISSION_SESSION,
            'transcriptable_id' => fn(): int => $session->id ?? MissionSession::factory()->create()->id,
        ]);
    }

    public function forMission(?Mission $mission = null): static
    {
        return $this->state([
            'transcriptable_type' => PRFMorphType::MISSION,
            'transcriptable_id' => fn(): int => $mission->id ?? Mission::factory()->create()->id,
        ]);
    }

    public function forEvent(?PRFEvent $event = null): static
    {
        return $this->state([
            'transcriptable_type' => PRFMorphType::EVENT,
            'transcriptable_id' => fn(): int => $event->id ?? PRFEvent::factory()->create()->id,
        ]);
    }

    public function forQuestion(?MissionQuestion $question = null): static
    {
        return $this->state([
            'transcriptable_type' => PRFMorphType::MISSION_QUESTION,
            'transcriptable_id' => fn(): int => $question->id ?? MissionQuestion::factory()->create()->id,
        ]);
    }
}
