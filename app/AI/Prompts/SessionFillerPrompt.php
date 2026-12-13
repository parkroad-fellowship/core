<?php

namespace App\AI\Prompts;

use App\AI\AIPrompt;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class SessionFillerPrompt
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(array $context): AIPrompt
    {
        $systemPrompt = <<<'EOT'
            You turn the notes and recordings of a school mission into its list of teaching sessions.

            Rules:
            - Use only what the notes and recordings say. Never guess. Leave a field null when they do not support it.
            - Identify class groups, members, archive speakers, sessions and recordings only by the ulids given.
            - `sessions_to_keep` were entered by people. Never repeat one as a new session. When a recording belongs to one, return an entry with its ulid in `existing_session_ulid` and the recording in `recording_ulids`.
            - `sessions_from_ai` came from an earlier run. Return every one that is still supported, revised as needed, with its ulid in `existing_session_ulid`. Those you leave out are removed.
            - Return each session once.
            - For a speaker: use `speaker_member_ulid` for a member of the team, else `speaker_ulid` for someone in the speaker archive, else `speaker_name` with the name as written.
            - `starts_at` and `ends_at` are ISO 8601 with an offset, always. Times written in the notes are East Africa Time (+03:00).
            - `notes` is what was taught in the session.
            - A recording belongs to one session at most.
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($context),
            feature: 'session_filler',
            schema: fn(JsonSchema $schema): array => [
                'sessions' => $schema
                    ->array()
                    ->items($schema->object([
                        'existing_session_ulid' => $schema->string()->nullable()->required(),
                        'class_group_ulid' => $schema->string()->nullable()->required(),
                        'starts_at' => $schema->string()->nullable()->required(),
                        'ends_at' => $schema->string()->nullable()->required(),
                        'facilitator_ulid' => $schema->string()->nullable()->required(),
                        'speaker_member_ulid' => $schema->string()->nullable()->required(),
                        'speaker_ulid' => $schema->string()->nullable()->required(),
                        'speaker_name' => $schema->string()->nullable()->required(),
                        'notes' => $schema->string()->nullable()->required(),
                        'recording_ulids' => $schema->array()->items($schema->string())->required(),
                    ]))
                    ->required(),
            ],
        );
    }
}
