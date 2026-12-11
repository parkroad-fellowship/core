# Transcription Implementation Plan (Plan 2 of 4)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Audio recordings of mission sessions, mission questions and events become correct transcripts. Each one:
- has no duplicated text;
- handles Kenyan English and Swahili;
- labels speakers;
- has share links for the audio and the transcript that don't expire;
- gets an AI summary.

The 13 existing transcripts can be put through the fixed pipeline again.

**Architecture:**
- The pipeline splits into three queued jobs, so reprocessing can reuse the stored audio:
  1. **Convert** (`ProcessAudioTranscriptJob`, ffmpeg behind an interface).
  2. **Submit** (`SubmitTranscriptionJob`).
  3. **Poll** (`PollTranscriptStatusJob`).
- A pure `SpeechTranscriptParser` turns Azure's result JSON into clean, speaker-labelled text and phrases. The result is stored on the `Transcript` row and as a `.txt` media file on it.
- Share links are signed routes with no expiry. They redirect to a short-lived storage URL.
- Transcript summaries reuse Plan 1's `ReportSummary` pipeline as a new kind.

**Tech Stack:** Terraform (azurerm), Laravel 13, PHP 8.5, Azure Speech batch transcription REST v3.2, spatie/laravel-medialibrary, Symfony Process, `laravel/ai` 1.6 fakes, Filament 5, Pest in Docker, Mago, PHPStan level 10.

**Spec:** `docs/superpowers/specs/2026-12-10-prf-ai-features-design.md`. This plan covers section "3. Transcription" and the "Session or recording summary" row of section 2. It builds on Plan 1, which is merged:
- `ReportSummary`, `ReportSummary\CreateJob` and `GenerateJob`;
- `ReportSummarizer`, `HasAISummaryContext` and `SummarySections`;
- `AIUnavailableException` and `SkipWhenIntegrationMissing`.

## Global Constraints

- Follow `AGENTS.md` and `.ai/rules`:
  - jobs for every write, and no query-builder writes;
  - `Model::permission()`;
  - ULIDs in the API;
  - acronyms in capitals (`SubmitTranscriptionJob`, `shareURL()`);
  - other domains' resources referenced by their full name, `\App\Http\Resources\…\Resource`.
- Transcription stays on **Azure Speech batch** (v3.2), running in **West Europe** (Task 0) for the $0.18/hour batch rate. It never moves to Foundry, because South Africa North offers only whisper 001, with no batch or diarization. Nothing here needs real-time results.
- Speech locales: the top-level `locale` is `en-KE`, and `candidateLocales` are `en-KE`, `sw-KE`, `en-US`, `en-GB`. Read them from `config('prf.app.azure_speech.candidate_locales')`. On 2026-12-11 the live batch locales endpoint in `southafricanorth` listed `en-GB`, `en-KE`, `en-US` and `sw-KE`. Task 0, step 6.4 checks the same in `westeurope`.
- Queued work: `#[Queue('long')]`, `#[Timeout]` under 600, `Illuminate\Foundation\Queue\Queueable`, services injected into `handle()`.
- When the cost guard switches Speech off, Azure answers 403 "public access is disabled". Treat that as **paused** (`AIUnavailableException`), never as failed.
- Tests: `make test-file FILE=…` in Docker. Never call Azure or a model:
  - `Http::fake()` for Speech;
  - `StructuredPromptAgent::fake()` or `PromptAgent::fake()` for AI;
  - `Storage::fake()` for media;
  - the `FakeAudioConverter` for ffmpeg, which is absent from `Dockerfile.test`.
- After PHP changes run `vendor/bin/mago fmt`, then `make stan`, with no new baseline entries.
- **No commits by the agent.** Each task ends with `git add` of that task's files only. The user commits.
- Out of scope:
  - `TranscriptCleanupPrompt`, which the spec marks optional. The transcript summary already provides the short summary.
  - Mission executive summaries reading transcripts.

## Review Focus

1. **Speech paused by the cost guard.** Submit and poll jobs are released until the 1st, and the transcript is never marked FAILED. Pinned in Task 1 (`it('reports a paused Speech resource as AI unavailable')`) and Task 4 (`it('releases the submit job while Speech is paused')`).
2. **Transcription still queued at Azure for hours.** Polling continues through `NotStarted` and `Running`, and marks FAILED only 6 hours after `submitted_at`. A result that succeeded during a pause is still stored, even if that's more than 6 hours later. Pinned in Task 4.
3. **Two recordings uploaded at once with the same file name** (every phone sends `recording.m4a`). Each job uses its own temp directory, and the directory is deleted even when conversion fails. Pinned in Task 4.
4. **Azure's file list puts the report file before the transcription file.** Only the file with `kind: "Transcription"` is read. Pinned in Task 4.
5. **A share link for a deleted transcript, under another tenant, or with a tampered signature** returns 404 or 403 and never leaks the file. Pinned in Task 5.

---

### Task 0: Move Speech to West Europe for the batch rate

**Why:** South Africa North has no batch meter, so batch transcription there is billed at the standard $1.00 per audio hour. West Europe bills batch at **$0.18** per hour. Recordings stay stored in PRF's South Africa storage. Azure only fetches each file to transcribe it, and Task 4 deletes Azure's copy afterwards.

**Files:**
- Modify: `manifests/terraform/main.tf`, in resource `azurerm_cognitive_account.speech_service` (line ~305) and resource `azurerm_role_assignment.cost_guard` (line ~544)
- Modify: `config/prf/app.php`, so the `azure_speech.region` default is `'westeurope'`
- Modify: `manifests/kamal/deploy.yml` and `manifests/kamal/deploy.dev.yml`, adding `AZURE_SPEECH_REGION: westeurope` under `env.clear`

**Interfaces:**
- Produces: the Speech region `westeurope`, the same resource name `prf-core-speech-service` (so its resource ID, the cost guard's ID list and the AI budget filter stay the same), and a **new key** (the Terraform output `speech_service_key`).

- [ ] **Step 1: Change the resource's location.** Set `location = "westeurope"` with a comment: `# batch transcription is $0.18/h here; South Africa North bills it at the $1.00 standard rate`. Change the `S0` comment to `# Standard: no fixed fee, billed per audio hour`.
- [ ] **Step 2: Re-create the cost guard's role assignments when the resource is replaced.** Changing the location replaces the account. The resource ID string doesn't change, so Terraform wouldn't re-create the role assignment on its own, and the cost guard would lose its permission on the new account. Add `lifecycle { replace_triggered_by = [azurerm_cognitive_account.speech_service] }` to `azurerm_role_assignment.cost_guard`. The Foundry assignment is re-created too, which is harmless.
- [ ] **Step 3: Set the region in config and in both Kamal files** as listed above.
- [ ] **Step 4: Verify locally.**
  - Run `cd manifests/terraform && terraform fmt -check && terraform validate`. Expected: no output from fmt, then "Success! The configuration is valid."
  - Run `make test-file FILE=tests/Services/PlatformServicesTest.php`. Expected: PASS. The tests set their own region.
- [ ] **Step 5: Stage the files.** Run `git add` on the four files.
- [ ] **Step 6: Hand the infrastructure steps to the user.** The agent never runs `terraform plan`/`apply`, never changes secrets and never deploys. Stop and give the user this checklist, in this order:
  1. `terraform plan`. Expected: replace `azurerm_cognitive_account.speech_service` and both `azurerm_role_assignment.cost_guard[...]`, and **nothing else**.
  2. `terraform apply`. Transcription is down from here until step 5, which is minutes.
  3. `terraform output -raw speech_service_key`, then put the value into the GitHub secret `AZURE_SPEECH_SUBSCRIPTION_KEY` and the local `.kamal/secrets` source. Don't paste it in chat.
  4. Check the new region offers the locales, without printing the key: `curl -s -H "Ocp-Apim-Subscription-Key: $(terraform output -raw speech_service_key)" https://westeurope.api.cognitive.microsoft.com/speechtotext/v3.2/transcriptions/locales | grep -o '"sw-KE"\|"en-KE"'`. Expected: both locales.
  5. Redeploy dev and production.
  6. Run the cost-guard runbook in enable mode. Expected: "prf-core-speech-service public network access: Enabled".

  Uploads made during the gap fail on submit and stay FAILED with the error recorded. Before Plan 2 is deployed, the old code drops them silently. Run this task's apply in a quiet hour, or after Plan 2 is deployed, so `prf:transcripts:reprocess --transcript=…` can resend any that failed.

### Task 1: Speech service sends the right request and fails loudly

**Files:**
- Modify: `app/Contracts/Services/SpeechToTextServiceInterface.php`
- Modify: `app/Services/SpeechToText/AzureSpeechService.php`
- Modify: `config/prf/app.php`, the `azure_speech` block
- Test: `tests/Services/PlatformServicesTest.php`, the `describe('Azure speech')` block

**Interfaces:**
- Produces:
  - `transcribe(array $contentUrls, string $displayName): array{self: string, status: string}`
  - `getTranscriptionStatus(string $statusUrl): array{status: string, properties?: array, links?: array{files?: string}}`
  - `getTranscriptionFiles(string $filesUrl): array{values: list<array{kind: string, links: array{contentUrl: string}}>}`
  - `deleteTranscription(string $statusUrl): void`
  - All four throw `App\Exceptions\AIUnavailableException` on 403 "public access is disabled". On any other non-2xx response they throw `App\Exceptions\SpeechRequestException`, a new `RuntimeException` whose message carries the status and the Azure error code. They never return `[]` or `['status' => 'failed']`.

- [ ] **Step 1: Write the failing tests.** Replace `it('returns empty results when Azure fails')` with the tests below. The behaviour changed on purpose: today an HTTP 500 on the status poll returns `'failed'`, and `PRFTranscriptionStatus::fromValue()` has no case for that, so it crashes with `UnhandledMatchError`.
  - `it('submits with Kenyan locales, language identification and speaker separation')`:
    - `Http::assertSent` with `locale === 'en-KE'`;
    - `properties.languageIdentification.candidateLocales === ['en-KE','sw-KE','en-US','en-GB']`;
    - `properties.diarizationEnabled === true`;
    - `properties.diarization.speakers === ['minCount' => 1, 'maxCount' => 6]`;
    - `properties.wordLevelTimestampsEnabled === false`;
    - `properties.timeToLive === 'PT72H'`.
  - `it('throws when Azure refuses a request')`: a 500 on each of the four methods throws `SpeechRequestException`.
  - `it('reports a paused Speech resource as AI unavailable')`: a 403 with body `{"error":{"code":"Forbidden","message":"Public access is disabled. Please configure private endpoint."}}` throws `AIUnavailableException`.
  - `it('deletes a finished transcription')`: `Http::assertSent` with method `DELETE` on the status URL.
- [ ] **Step 2: Run the tests and confirm they fail.** Run `make test-file FILE=tests/Services/PlatformServicesTest.php`. Expected: the four new tests FAIL.
- [ ] **Step 3: Implement.**
  - Add `'candidate_locales' => ['en-KE', 'sw-KE', 'en-US', 'en-GB']` to `config/prf/app.php`.
  - Build the request headers in one private `request(): PendingRequest`.
  - Detect a pause with the same body match that `LaravelAIService::isPausedByCostGuard()` uses (`'public access is disabled'`, case-insensitive). Speech is always PRF's own resource, so there is no endpoint check.
  - Leave `wordLevelTimestampsEnabled` false: we store phrases, not words, and this keeps the result file small.
- [ ] **Step 4: Run the tests and confirm they pass.** Run `make test-file FILE=tests/Services/PlatformServicesTest.php`. Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the four files above plus `app/Exceptions/SpeechRequestException.php`.

### Task 2: Parse Azure's result into clean text

**Files:**
- Create: `app/Services/SpeechToText/SpeechTranscriptParser.php`
- Create: `app/Services/SpeechToText/SpeechTranscript.php`
- Create: `tests/Fixtures/speech/transcription.json`
- Test: `tests/Unit/SpeechTranscriptParserTest.php`

**Interfaces:**
- Produces:
  - `SpeechTranscriptParser::parse(array $result): SpeechTranscript`
  - `final readonly class SpeechTranscript` with these properties:
    - `string $text`
    - `list<array{speaker: ?int, offset: float, duration: float, locale: ?string, text: string}> $phrases`, with offset and duration in seconds
    - `?string $locale`, the locale with the most phrases
    - `int $durationSeconds`, from `durationInTicks / 10_000_000`, rounded
    - `int $speakerCount`
    - `isEmpty(): bool`

**The fixture** is a trimmed real-shape Azure v3.2 result:
- `durationInTicks: 1234500000`;
- `combinedRecognizedPhrases` with one entry for channel 0;
- `recognizedPhrases` with 5 entries, deliberately out of `offsetInTicks` order:
  - each phrase has `channel: 0`, `speaker` (1 or 2), `locale` (`en-KE` or `sw-KE`) and `offsetInTicks`/`durationInTicks`;
  - each `nBest` holds **3** alternatives with different `display` text;
  - one phrase has `channel: 1`;
  - one phrase has no `speaker` key.

- [ ] **Step 1: Write the failing tests.**
  - `it('keeps only the best alternative of each phrase')`: `text` contains each `nBest[0].display` once and no `nBest[1]` or `nBest[2]` text. This pins the duplication bug.
  - `it('orders phrases by offset')`: `phrases[*]['offset']` is ascending.
  - `it('ignores channels other than the first')`: the channel-1 display text is absent.
  - `it('labels speakers and joins their consecutive phrases')`:
    - `text` reads `"Speaker 1: …\n\nSpeaker 2: …"`, with consecutive same-speaker phrases joined by a space and speaker changes separated by a blank line;
    - a phrase with no speaker continues the current paragraph;
    - `speakerCount === 2`.
  - `it('picks the most common locale')`: `locale === 'en-KE'` and `durationSeconds === 123`.
  - `it('treats a result with no phrases as empty')`: `parse(['recognizedPhrases' => []])->isEmpty()` is true and `text === ''`.
- [ ] **Step 2: Run the tests and confirm they fail.** Run `make test-file FILE=tests/Unit/SpeechTranscriptParserTest.php`. Expected: FAIL, because the class doesn't exist.
- [ ] **Step 3: Implement both classes.** Use plain PHP with no I/O. If a model's `speaker` is absent everywhere, `speakerCount` is 0 and the text has no "Speaker" labels.
- [ ] **Step 4: Run the tests and confirm they pass.** Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the four files.

### Task 3: Transcript model, storage columns and permissions

**Files:**
- Create: the migration `add_transcription_details_to_mission_session_transcripts_table`
- Modify: `app/Models/Transcript.php`
- Modify: `app/Enums/PRFMorphType.php`, adding `TRANSCRIPT = 12`
- Create: `database/factories/TranscriptFactory.php`
- Create: `app/Observers/TranscriptObserver.php`
- Create: `app/Events/Transcript/TranscriptSucceeded.php`
- Create: `app/Contracts/Services/AudioConverterInterface.php`
- Create: `app/Services/SpeechToText/FFmpegAudioConverter.php`
- Create: `tests/Fakes/FakeAudioConverter.php`
- Modify: `app/Providers/AppServiceProvider.php`, to bind the converter
- Test: `tests/Unit/MissionSessionTranscriptPolymorphismTest.php` (extend it)
- Test: `tests/Feature/Api/TranscriptTest.php` (new)

**Interfaces:**
- Produces:
  - New columns, all nullable:
    - `locale` string(10)
    - `duration_seconds` unsignedInteger
    - `speaker_count` unsignedSmallInteger
    - `phrases` jsonb
    - `error` text
    - `submitted_at` timestamp
  - `transcription_status_url` becomes nullable, because a row exists before it is submitted.
  - Casts: `phrases` as array and `submitted_at` as datetime.
  - `Transcript implements HasMedia`, with `public const TRANSCRIPT_TEXT = 'transcript-text'`, registered as `singleFile()`.
  - `Transcript` uses `HasFactory`.
  - `TranscriptObserver::updated()` dispatches `TranscriptSucceeded($transcript)` when `status` changes to `SUCCEEDED`. The event implements `ShouldDispatchAfterCommit`.
  - `AudioConverterInterface::toSpeechWav(string $source, string $target): void` converts to 16 kHz mono WAV and throws `RuntimeException` on failure.
  - `FakeAudioConverter` copies the source to the target, or throws when it is built with `failing: true`.
  - Factory states: `succeeded()` and `forMissionSession()`, `forEvent()` and `forQuestion()`.

- [ ] **Step 1: Write the failing tests.**
  - `it('grants transcripts to non-admin roles that hold the transcript permission')`, in `TranscriptTest`:
    - `actingAsTenantUser(['missions secretary'])` gets `route('api.transcripts.index')` and sees `assertOk()`.
    - Today this is forbidden: `permissionEntity()` returns `'mission session transcript'`, but `config/prf/roles.php` only grants `'… transcript'`.
  - `it('announces a transcript that succeeds')`: with `Event::fake([TranscriptSucceeded::class])`, updating a NOT_STARTED transcript to SUCCEEDED dispatches the event once, and a second save doesn't.
  - Extend the polymorphism test: `PRFMorphType::TRANSCRIPT->getModel() === Transcript::class`.
- [ ] **Step 2: Run the tests and confirm they fail.** Run `make test-file FILE=tests/Feature/Api/TranscriptTest.php`. Expected: FAIL (403, and the missing event class).
- [ ] **Step 3: Implement.**
  - Delete the `permissionEntity()` override, so the entity becomes `transcript`.
  - `FFmpegAudioConverter` runs `ffmpeg -y -i {source} -ar 16000 -ac 1 {target}` through `Symfony\Component\Process\Process`, with an argument array (no shell string) and a timeout of 300.
  - Bind the interface in `AppServiceProvider::register()`.
- [ ] **Step 4: Run the tests and confirm they pass.** Run the two test files. Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the files listed above.

### Task 4: Convert, submit and poll

**Files:**
- Modify: `app/Jobs/Transcript/ProcessAudioTranscriptJob.php`
- Create: `app/Jobs/Transcript/SubmitTranscriptionJob.php`
- Modify: `app/Jobs/Transcript/PollTranscriptStatusJob.php`
- Test: `tests/Feature/Jobs/TranscriptPipelineTest.php`

**Interfaces:**
- Consumes:
  - Task 1's service methods;
  - Task 2's `SpeechTranscriptParser`;
  - Task 3's columns, `AudioConverterInterface` and `Transcript::TRANSCRIPT_TEXT`.
- Produces:
  - `ProcessAudioTranscriptJob(Media $media, MissionSession|MissionQuestion|PRFEvent $transcriptable)`, with an unchanged signature, so the five controllers stay as they are. It:
    - converts the audio into the target collection;
    - creates a `NOT_STARTED` `Transcript` pointing at the converted media;
    - dispatches `SubmitTranscriptionJob`.
  - `SubmitTranscriptionJob(Transcript $transcript)` submits `transcript->media`. It resets these fields on the row:
    - `status = NOT_STARTED`
    - `error`, `transcription_content`, `phrases`, `locale`, `duration_seconds` and `speaker_count` to null
    - `transcription_status_url = self`
    - `submitted_at = now()`
    - `transcription_request_meta = response`

    It then dispatches `PollTranscriptStatusJob` with a 2-minute delay.
  - `PollTranscriptStatusJob(Transcript $transcript)`, which is `ShouldBeUniqueUntilProcessing` on `transcript->ulid`. It must not be plain `ShouldBeUnique`: that lock is held while the job runs, so the job's own re-dispatch would be silently dropped and polling would stop after the first check. It must not use `release()` either, because every release counts against `Tries(30)` and the 6-hour cap needs about 180 checks.

**Rules the tests pin:**
- All three jobs:
  - use `#[Queue('long')]`, `#[Tries(30)]`, `#[MaxExceptions(3)]`, `#[Backoff([30, 120, 300])]` and `#[Timeout(540)]`;
  - use `middleware(): [new SkipWhenIntegrationMissing()]`;
  - have a `failed()` that sets the transcript `FAILED` with `error` filled in. Process has no transcript yet, so it only logs.
  - drop the `set_time_limit` calls.
- **Process** works in `storage_path('app/temp/'.Str::ulid())`.
  - It copies the original from its disk with `Storage::disk($media->disk)->readStream($media->getPathRelativeToRoot())`, not over HTTP.
  - It deletes the directory in `finally`.
  - It returns early for non-audio files, as today.
- **Submit** sends `contentUrls` as one URL:
  - for the `azure` disk, `getTemporaryUrl(now()->addHours(12))`. That is longer than the 6-hour poll cap, and Azure may only fetch the audio when the job leaves NotStarted.
  - otherwise, `getUrl()`.
- **Poll:**
  - On `NotStarted` or `Running`, it dispatches itself again after 2 minutes, unless `submitted_at` is more than **6 hours** ago. Then it marks the transcript FAILED with `error = 'Azure did not finish within 6 hours.'`.
  - On `Failed`, it sets FAILED with `error` taken from `properties.error.message`.
  - On `Succeeded`:
    1. Take the file where `kind === 'Transcription'`, then `Http::get(contentUrl)`, then `parse()`.
    2. Store the text as `{ulid}.txt` in `TRANSCRIPT_TEXT`, using `addMediaFromString()->usingFileName()`.
    3. Fill `transcription_content`, `phrases`, `locale`, `duration_seconds`, `speaker_count` and `transcription_meta` (the file list).
    4. Set `transcription_content_url = null`; it is replaced by the share link from Task 5.
    5. Set `status = SUCCEEDED` **last**, in the same `update()` as the content, so `TranscriptSucceeded` sees the full row.
    6. Then call `deleteTranscription()` best-effort: catch and log, never fail the job.
  - An empty parse still SUCCEEDS, with empty content, so the user sees "no speech detected" rather than a failure.

- [ ] **Step 1: Write the failing tests.** All of them use `Http::fake()`, `Storage::fake('local')`, `Queue::fake()` where dispatch is asserted, and the fake converter bound in the container.
  - `it('converts an upload and queues its submission')`: one Transcript exists with NOT_STARTED, `media_id` is the converted media, and `SubmitTranscriptionJob` is pushed.
  - `it('converts two uploads with the same file name independently')`: two jobs for media both named `recording.m4a` produce two transcripts with different media, and `storage_path('app/temp')` holds no leftover directories.
  - `it('removes its temp files when conversion fails')`: with `FakeAudioConverter(failing: true)` the job throws, and the temp directory is empty afterwards.
  - `it('submits a transcript and starts polling')`:
    - `submitted_at` is set and `status` is NOT_STARTED;
    - `PollTranscriptStatusJob` is pushed with a delay;
    - `Http::assertSent` shows the `contentUrls[0]` it was given.
  - `it('releases the submit job while Speech is paused')`:
    - Azure answers the 403 body from Task 1, and the job runs with `->withFakeQueueInteractions()`;
    - `assertReleased()` passes;
    - the transcript status is unchanged, never FAILED.
  - `it('keeps polling while Azure has not started')`: `NotStarted` re-dispatches the poll and the status stays NOT_STARTED.
  - `it('releases its unique lock before it runs, so it can queue the next check')`: `expect(new PollTranscriptStatusJob($transcript))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)`. `Queue::fake()` doesn't enforce unique locks, so this pins the trap above directly.
  - `it('fails a transcript Azure has not finished after six hours')`: with `submitted_at = now()->subHours(7)` and `Running`, the status is FAILED and `error` contains "6 hours".
  - `it('stores a succeeded result even after a long pause')`: with `submitted_at = now()->subDays(3)` and `Succeeded`, the status is SUCCEEDED.
  - `it('stores the transcription file and not the report file')`:
    - the files list is `[{kind: 'TranscriptionReport', …}, {kind: 'Transcription', …}]`, and only the Transcription contentUrl is fetched (`Http::assertNotSent` for the report URL);
    - `transcription_content` equals the parser's text for the fixture;
    - `getFirstMedia(Transcript::TRANSCRIPT_TEXT)->file_name === "{ulid}.txt"`;
    - `speaker_count === 2`;
    - an Azure `DELETE` was sent.
  - `it('records Azure\'s reason when a transcription fails')`: `Failed` with `properties.error.message = 'Invalid audio'` leaves `error === 'Invalid audio'`.
- [ ] **Step 2: Run the tests and confirm they fail.** Run `make test-file FILE=tests/Feature/Jobs/TranscriptPipelineTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement the three jobs to the rules above.**
- [ ] **Step 4: Run the tests and confirm they pass.** Also run the three existing upload paths: `make test-filter FILTER="attach"` should show no regressions.
- [ ] **Step 5: Stage the files.** Run `git add` on the three jobs and the test.

### Task 5: Share links, API and Filament

**Files:**
- Modify: `routes/web.php`, next to `receipts.show`
- Modify: `app/Models/Transcript.php`, adding `shareURL()`
- Modify: `app/Http/Resources/Transcript/Resource.php`
- Modify: `resources/views/filament/schemas/components/transcript.blade.php`
- Modify: `app/Filament/Resources/PRFEvents/PRFEventResource.php`, adding a "Transcripts" section like the one in `MissionSessionsRelationManager`, hidden on create and edit
- Test: `tests/Feature/Api/TranscriptTest.php` (extend it)
- Test: `tests/Feature/Filament/TranscriptViewTest.php`

**Interfaces:**
- Produces:
  - Route `GET /transcripts/{tenant}/{ulid}/{file}`, where `file` is `audio` or `text`. It is named `transcripts.file` and uses the middleware `[InitializeTenancyByPath::class, 'signed', 'throttle:60,1']`. It redirects (302) to a fresh 30-minute URL:
    - for the `azure` disk, `Utils::convertAzureURLToMediaURL($media->getTemporaryUrl(now()->addMinutes(30)))`;
    - otherwise, `$media->getUrl()`.
  - `Transcript::shareURL(string $file): ?string`. It returns `URL::signedRoute('transcripts.file', ['tenant' => $this->tenant_id, 'ulid' => $this->ulid, 'file' => $file])`, with no expiry, and returns null when that media doesn't exist.
  - Resource fields:
    - `audio_url` and `transcript_url`;
    - `transcription_content_url`, now equal to `transcript_url` and kept for mobile clients that read it;
    - `status` as `->value`;
    - `locale`, `duration_seconds`, `speaker_count` and `error`;
    - `transcription_content` (unchanged);
    - `latest_summary`, loaded through the `latestReportSummary` include and only for users who can view `ReportSummary`, the same way as `FinancialReport\Resource`.
  - `transcription_status_url` is **removed** from the resource. It is an internal Azure URL that only works with PRF's key.

- [ ] **Step 1: Write the failing tests.**
  - `it('exposes stable links to the audio and the transcript')`: the show response has `data.audio_url` and `data.transcript_url` signed with no `expires` parameter, and `data.transcription_status_url` is missing.
  - `it('redirects a share link to the file')`: `get($transcript->shareURL('text'))` gives `assertRedirect()`.
  - `it('refuses a share link with a tampered signature')`: changing `{file}` from `text` to `audio` while keeping the signature gives `assertForbidden()`.
  - `it('returns not found for a deleted transcript\'s link')`: soft-delete the transcript, then `assertNotFound()`.
  - `it('returns not found for a link under another tenant')`: use `createTenant()`, put tenant B's id in the path with tenant A's ULID, and re-sign. Expect `assertNotFound()`.
  - `it('shows each transcript\'s status and share link')`, in the Filament test: a mission session with two transcripts (SUCCEEDED and FAILED) renders without error. Today `ucfirst()` on the enum throws. The page shows the "Copy share link" button for the succeeded one and the `error` text for the failed one.
  - Re-run `tests/Feature/Api/MissionSessionTest.php`. Its `transcripts` structure assertions must still pass. If they listed `transcription_status_url`, update them, and list the change in your report.
- [ ] **Step 2: Run the tests and confirm they fail.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - The blade view shows, per transcript:
    - the status badge, using `$transcript->status->getLabel()`; add `getLabel()`/`getColor()` to `PRFTranscriptionStatus` if they are missing;
    - the locale and the duration;
    - the speaker-labelled text, with paragraphs preserved;
    - "Open audio", "Open transcript" and "Copy share link". Copy uses Alpine `navigator.clipboard.writeText(...)` with the `transcript_url`.
- [ ] **Step 4: Run the tests and confirm they pass.** Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the files above.

### Task 6: Transcript summaries, and event reports that read them

**Files:**
- Modify: `app/Enums/PRFReportSummaryKind.php`
- Create: `app/AI/Prompts/Summaries/TranscriptSummaryPrompt.php`
- Create: `app/Services/AI/Context/TranscriptSummaryContext.php`
- Modify: `app/Models/Transcript.php`, to implement `HasAISummaryContext` and add a `latestReportSummary()` `MorphOne`, added to `INCLUDES`
- Create: `app/Listeners/Transcript/SummarizeSucceededTranscript.php`
- Modify: `app/Services/AI/Context/EventSummaryContext.php`
- Modify: `app/AI/Prompts/Summaries/EventReportPrompt.php`
- Test: `tests/Feature/Jobs/TranscriptSummaryTest.php`; extend `tests/Feature/Jobs/ReportSummary/EventReportTest.php`

**Interfaces:**
- Produces:
  - `PRFReportSummaryKind::TRANSCRIPT = 4`, with every match arm filled:
    - feature `'transcript_summary'`
    - label `'Recording summary'`
    - colour `'gray'`
    - type key `'transcript'`
    - `PRFMorphType::TRANSCRIPT`
    - `Transcript::class`
  - `TranscriptSummaryPrompt::for(array $context): AIPrompt`, with version `'transcript-summary@1'`, feature `'transcript_summary'`, timeout 480 and `SummarySections` schema. Its sections, in order:
    1. "Summary" (at most 3 sentences)
    2. "Key points"
    3. "Scripture and themes"
    4. "Questions and follow-up"

    Its rules:
    - only what is in the transcript;
    - the transcript is machine-generated and may mishear words;
    - speakers are numbered, not named, unless the context names them;
    - never name a student, or anyone who shared a personal matter or prayer request.
  - `TranscriptSummaryContext::for(Transcript $transcript): array{recording: array{of: string, title: string, locale: ?string, duration_seconds: ?int, speaker_count: ?int}, transcript: string, truncated: bool}`:
    - `of` is the morph label (`Mission Session`, `Mission Question`, `Event`);
    - `title` is the session or question title, or the event name;
    - `transcript` is cut at **200,000 characters**, with `truncated` set to true when it was cut.
  - `SummarizeSucceededTranscript` (queued listener) on `TranscriptSucceeded` calls `ReportSummary\CreateJob::dispatchSync([... 'kind' => TRANSCRIPT ...])`, unless `transcription_content` is blank.
  - `EventSummaryContext` replaces `recordings` (titles only) with `recordings: list<array{title: string, summary: ?string}>`. Each item is the latest COMPLETED transcript summary's `content` for the event's SUCCEEDED transcripts, or null. `EventReportPrompt` becomes `'event-report@2'`, and its rule now reads "`recordings[].summary` is a summary of what was said; use it in Ministry and Teaching; a null summary means it was not transcribed."

- [ ] **Step 1: Write the failing tests.**
  - `it('summarizes a transcript when it succeeds')`: with `Queue::fake()`, update a transcript to SUCCEEDED, run the listener, and check a `ReportSummary` exists with kind TRANSCRIPT and `GenerateJob` is pushed.
  - `it('does not summarize an empty transcript')`: the same with `transcription_content = ''`, which creates no `ReportSummary`.
  - `it('writes a recording summary from the transcript')`:
    - `StructuredPromptAgent::fake()` returns 4 sections, and `ReportSummarizer` runs;
    - the summary is COMPLETED with `prompt_version === 'transcript-summary@1'`;
    - the faked prompt's user message contains the transcript text.
  - `it('cuts very long transcripts and says so')`: a 250,000-character transcript gives `strlen(context['transcript']) === 200000` and `truncated === true`.
  - `it('gives the event report its recordings\' summaries')`: an event with a SUCCEEDED transcript and a COMPLETED TRANSCRIPT summary has `context['recordings'][0]['summary']` equal to that content.
  - `POST route('api.report-summaries.store')` with `summarizable_type: 'transcript'` gives `assertCreated()`. This is the existing store test with a new dataset row.
- [ ] **Step 2: Run the tests and confirm they fail.** Expected: FAIL.
- [ ] **Step 3: Implement to the interfaces above.**
- [ ] **Step 4: Run the tests and confirm they pass.** Run the new file, `tests/Feature/Jobs/ReportSummary/EventReportTest.php` and `tests/Feature/Api/ReportSummaryTest.php`. Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the files above.

### Task 7: Reprocess existing transcripts

**Files:**
- Create: `app/Console/Commands/Transcript/ReprocessTranscriptsCommand.php`
- Test: `tests/Feature/Jobs/ReprocessTranscriptsCommandTest.php`

**Interfaces:**
- Produces: `prf:transcripts:reprocess {--transcript=* : ULIDs} {--all : include transcripts already in the new format} {--dry-run}`.
  - It uses `RunsForEachTenant` and is not scheduled.
  - It picks transcripts whose `media` still exists and, unless `--all`, whose `submitted_at` is null, meaning the old format.
  - It dispatches `SubmitTranscriptionJob` for each one, updating the row in place, so ULIDs and share links survive.
  - It prints one line per tenant (`{tenant}: {n} queued, {m} skipped (audio missing)`) and returns `tenantExitCode()`.

- [ ] **Step 1: Write the failing tests.**
  - `it('requeues old-format transcripts in place')`: with `Queue::fake()`, two old rows and one with `submitted_at` set give two `SubmitTranscriptionJob` pushes, and the ULIDs are unchanged.
  - `it('skips transcripts whose audio is gone')`: the output contains `1 skipped`.
  - `it('changes nothing on a dry run')`: nothing is pushed.
- [ ] **Step 2: Run the tests and confirm they fail.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the tests and confirm they pass.** Expected: PASS.
- [ ] **Step 5: Stage the files.** Run `git add` on the command and its test.

### Task 8: Verification

- [ ] `vendor/bin/mago fmt --check` passes.
- [ ] `make stan` passes, with no baseline change: `git diff --stat phpstan-baseline.neon` is empty.
- [ ] `make test` gives the full suite green. Report the final summary line.
- [ ] **Dev check, only with the user's go-ahead.** Deploy dev, then upload a short (~1 min) recording with two voices, one English and one Swahili, to a mission session through the app. Confirm:
  - Azure accepted `diarizationEnabled` together with `languageIdentification` (no 400). If Azure refuses that combination, stop and report the error body; don't drop one of them on your own;
  - the transcript has no repeated lines, shows "Speaker 1/2", and has a `sw-KE` or `en-KE` locale;
  - both share links open in a private window;
  - a recording summary appears.
- [ ] **Production reprocess (the user runs it after deploying).** First `kamal app exec -c manifests/kamal/deploy.yml 'php artisan prf:transcripts:reprocess --dry-run'`, then without `--dry-run`. The expected count is 13 across both tenants. It is about 7.3 hours of audio, roughly $1.30 at the West Europe batch rate. Run it only after Task 0 is applied.
