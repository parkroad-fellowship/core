# AI Foundation and Report Summaries Implementation Plan (Plan 1 of 4)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every AI call uses schema-based structured output and prompts kept in `app/AI/Prompts/`, and when the cost guard pauses AI, jobs wait instead of failing. Mission, event and finance reports get AI summaries, stored in one `ReportSummary` model.

**Architecture:**
- `AIPrompt` gains an optional schema. `LaravelAIService::structured()` sends it as a JSON schema through a `StructuredPromptAgent`. Prompts without a schema keep today's JSON-in-text fallback.
- A `ReportSummarizer` service turns any `HasAISummaryContext` model into a `ReportSummary` record. It's called from a queued `ReportSummary\GenerateJob` and, inline and non-fatally, from `FinancialReport\GenerateJob`.

**Tech Stack:** Laravel 13, PHP 8.5, `laravel/ai` 1.6 (`HasStructuredOutput`, `PromptAgent::fake`), Filament 5, Pest in Docker, Mago, PHPStan level 10.

**Spec:** `docs/superpowers/specs/2026-12-10-prf-ai-features-design.md`. This plan covers spec sections "Shared AI foundation", "1. Dressing and activity suggestions" and "2. Report summaries" (the mission, event and finance rows). Later plans:
- Plan 2: transcription, including transcript summaries.
- Plan 3: leadership insights.
- Plan 4: `LeadershipReport` (desk and AGM reports), which reuses `ReportSummarizer` from this plan.

## Global Constraints

- Follow `AGENTS.md`: jobs for every write, `Model::permission()`, ULIDs in the API, acronyms in capitals (`AIPrompt`, `HasAISummaryContext`), and fully qualified names for other domains' `Resource` classes.
- Queued AI work runs on `#[Queue('long')]` with `#[Timeout]` under 600. Inject services into `handle()`, never `app()`.
- Models: `gpt-5.4-mini` by default, through the feature names `weather_recommendations`, `social_media_captions`, `executive_summary`, `event_report` and `finance_narrative`. A tenant may override any of them with `ai.models.{feature}`.
- Tests: `make test-file FILE=…` (Docker, Postgres). Never call a real provider: use `PromptAgent::fake()` / `StructuredPromptAgent::fake()`.
- After PHP changes: `vendor/bin/mago fmt`, then `make stan`, with no new baseline entries.
- **No commits by the agent.** The user commits. Each task ends with a `git add` of the task's files only, so the user can review them and commit.

## Review Focus

1. **AI paused by the cost guard (Azure 403 "public access is disabled").** Queued AI jobs must be released until 00:10 UTC on the 1st, not failed or retried three times. Pinned in Task 1 (`it('releases a job until the 1st when AI is paused')`).
2. **A summary that fails** must leave the source report usable. A finance report is still emailed with no narrative, and a mission's existing `executive_summary` isn't wiped. Pinned in Task 7 (`it('emails the report without a narrative when AI fails')`) and Task 5 (`it('keeps the previous executive summary when generation fails')`).
3. **A model that returns fewer days than forecast**, or a date not in the forecast: only the matching `WeatherForecast` rows update, with no crash. Pinned in Task 2.
4. **Concurrent regeneration**, for example a leader clicking "regenerate" twice: one summary job per summarizable and kind at a time (`ShouldBeUnique`). Pinned in Task 4.
5. **Tenant isolation:** a `ReportSummary` is never readable from another tenant (RLS plus `BelongsToTenant`). Pinned in Task 8 (`it('does not show another tenant\'s summaries')`).

---

### Task 1: Structured output and the "AI paused" state

**Files:**
- Modify: `app/AI/AIPrompt.php`
- Create: `app/AI/Agents/StructuredPromptAgent.php`
- Modify: `app/Services/AI/LaravelAIService.php`
- Create: `app/Exceptions/AIUnavailableException.php`
- Modify: `app/Jobs/Middleware/SkipWhenIntegrationMissing.php`
- Test: `tests/Feature/Integrations/AIServiceTest.php`, `tests/Feature/Jobs/SkipWhenIntegrationMissingTest.php`

**Interfaces:**
- Produces:
  - `AIPrompt::__construct(string $systemPrompt, string $userPrompt, string $feature = 'default', ?int $maxTokens = null, int $timeout = 240, ?Closure $schema = null)`. `$schema` is `Closure(JsonSchema): array<string, Type>`.
  - `StructuredPromptAgent extends PromptAgent implements HasStructuredOutput`.
  - `AIUnavailableException::pausedUntil(): CarbonImmutable`, which is 00:10 UTC on the next 1st of the month.

- [x] **Step 1: Write the failing tests** in `AIServiceTest.php`:

```php
it('sends the prompt schema as structured output', function () {
    StructuredPromptAgent::fake([['days' => [['date' => '2026-12-11']]]]);

    $result = app(AIServiceInterface::class)->structured(new AIPrompt('sys', 'user', schema: fn (JsonSchema $s) => [
        'days' => $s->array()->items($s->object(['date' => $s->string()->required()]))->required(),
    ]));

    expect($result['days'][0]['date'])->toBe('2026-12-11');
    StructuredPromptAgent::assertPrompted('user');
});

it('reports AI as paused when Foundry refuses public access', function () {
    PromptAgent::fake(fn () => throw new RequestException(new Response(new Psr7Response(403, [], '{"error":{"code":"AuthenticationTypeDisabled","message":"Public access is disabled. Please configure private endpoint."}}'))));

    app(AIServiceInterface::class)->text(new AIPrompt('s', 'u'));
})->throws(AIUnavailableException::class);
```

  In `SkipWhenIntegrationMissingTest.php`:

```php
it('releases a job until the 1st when AI is paused', function () {
    $this->travelTo('2026-12-10 16:00:00');
    $job = new class { public ?int $releasedFor = null; public function release(int $delay): void { $this->releasedFor = $delay; } };

    new SkipWhenIntegrationMissing()->handle($job, fn () => throw new AIUnavailableException());

    expect($job->releasedFor)->toBe((int) now()->diffInSeconds('2027-01-01 00:10:00', absolute: true));
});
```

- [x] **Step 2: Run them and watch them fail**

Run: `make test-file FILE=tests/Feature/Integrations/AIServiceTest.php` and `make test-file FILE=tests/Feature/Jobs/SkipWhenIntegrationMissingTest.php`
Expected: FAIL, because `StructuredPromptAgent` and `AIUnavailableException` don't exist yet.

- [x] **Step 3: Implement**
  - `structured()` uses `StructuredPromptAgent` and returns `$response->structured` when `$prompt->schema !== null`. Otherwise it keeps the current JSON-in-text path.
  - Wrap the `prompt()` call in `text()` and `structured()`. Rethrow as `AIUnavailableException` only when the response is 403, its body contains `public access is disabled` (case-insensitive), **and** `config('prf.ai.endpoint')` matches the PRF Foundry host. That host is the new key `config('prf.ai.platform_endpoint')`, defaulting to `https://prf-core-foundry.services.ai.azure.com` in `config/prf/ai.php`. Rethrow anything else unchanged.
  - The middleware catches `AIUnavailableException` and calls `$job->release($seconds)` until `pausedUntil()`, logging at `info`.

- [x] **Step 4: Run both test files again and confirm they pass**

- [x] **Step 5: Stage the files** (`git add` the files above)

---

### Task 2: The weather recommendations prompt, shared by missions and events

**Files:**
- Create: `app/AI/Prompts/WeatherRecommendationsPrompt.php`
- Modify: `app/Jobs/Mission/GenerateWeatherRecommendationsJob.php`, `app/Jobs/PRFEvent/GenerateWeatherRecommendationsJob.php`
- Test: `tests/Feature/Jobs/Mission/GenerateWeatherRecommendationsJobTest.php`, `tests/Feature/Jobs/PRFEvent/GenerateWeatherRecommendationsJobTest.php`

**Interfaces:**
- Consumes: `AIPrompt` with `schema` (Task 1).
- Produces:
  - `WeatherRecommendationsPrompt::daily(Mission|PRFEvent $subject, Collection<int, WeatherForecast> $forecasts): AIPrompt`. The schema is `days[]` of `{date: string Y-m-d, weather_description, temperature_range, precipitation_probability, dressing: string[], activities: string[]}`.
  - `WeatherRecommendationsPrompt::overview(array $days): AIPrompt`. The schema is `{temperature_range, precipitation_probability, dressing: string[], activities: string[]}`.
  - `WeatherRecommendationsPrompt::DRESS_CODE`: a `public const string` holding the Section H text. Copy it **verbatim** from the mission job's prompt (the "All attire must be clean…" block).

- [x] **Step 1: Write the failing tests (mission file)**

```php
it('stores daily and overview recommendations from structured output', function () {
    $mission = Mission::factory()->create();
    WeatherForecast::factory()->for($mission, 'weatherForecastable')->create(['forecast_date' => '2026-12-11']);
    StructuredPromptAgent::fake([
        ['days' => [['date' => '2026-12-11', 'weather_description' => 'Rain', 'temperature_range' => '14-20', 'precipitation_probability' => '80%', 'dressing' => ['Rain jacket'], 'activities' => ['Indoor rally']]]],
        ['temperature_range' => '14-20', 'precipitation_probability' => '80%', 'dressing' => ['Layers'], 'activities' => ['Plan indoor sessions']],
    ]);

    new GenerateWeatherRecommendationsJob($mission)->handle(app(AIServiceInterface::class));

    expect($mission->weatherForecasts()->first()->dressing_recommendations)->toBe('Rain jacket')
        ->and($mission->fresh()->dressing_recommendations)->toBe('Layers');
});

it('ignores days the forecast does not have', function () { /* fake returns date 2030-01-01; assert forecast row unchanged and no exception */ });
```

  Copy both tests for `PRFEvent`. Check the factory's morph relation name in `WeatherForecastFactory` and the model before writing them.

- [x] **Step 2: Run them and watch them fail** (the fake shapes don't match the old JSON-in-text path)

- [x] **Step 3: Implement the prompt class.** Both jobs call `daily()` and then `overview()` and keep their existing persistence code. Delete the inline heredocs and `runPrompt()`. The persona line takes the subject's type: "gospel mission" for a `Mission`, "gospel event" for a `PRFEvent`.

- [x] **Step 4: Run both files and confirm they pass**

- [x] **Step 5: Stage the files**

---

### Task 3: Move the social media captions prompt

**Files:**
- Create: `app/AI/Prompts/SocialMediaCaptionsPrompt.php`
- Modify: `app/Jobs/Mission/SendToSocialMediaJob.php`
- Test: `tests/Feature/Jobs/Mission/SendToSocialMediaCaptionsTest.php`

**Interfaces:** Produces `SocialMediaCaptionsPrompt::for(Mission $mission, ...$the job's existing caption inputs): AIPrompt` with feature `social_media_captions`. The prompt text is moved **unchanged**, so this task changes no behaviour.

- [x] **Step 1: Write the failing test.** `it('builds the caption prompt for a mission')`: assert the returned `AIPrompt`'s `feature` is `'social_media_captions'` and that `userPrompt` contains the mission theme and school name.
- [x] **Step 2: Run it and watch it fail** (the class doesn't exist yet)
- [x] **Step 3: Extract the heredoc and its interpolations into the class.** The job calls it.
- [x] **Step 4: Run it and confirm it passes**
- [x] **Step 5: Stage the files**

---

### Task 4: The `ReportSummary` model, the summarizer and the queued job

**Files:**
- Create:
  - `database/migrations/2026_12_11_000000_create_report_summaries_table.php`
  - `app/Models/ReportSummary.php`
  - `database/factories/ReportSummaryFactory.php`
  - `app/Policies/ReportSummaryPolicy.php`
  - `app/Enums/PRFReportSummaryKind.php`
  - `app/Contracts/HasAISummaryContext.php`
  - `app/Services/AI/ReportSummarizer.php`
  - `app/Jobs/ReportSummary/GenerateJob.php`
- Modify:
  - `app/Enums/PRFMorphType.php` (add `REPORT_SUMMARY = 10`; add `FINANCIAL_REPORT = 11` if it's missing)
  - `config/prf/roles.php` (the seven CRUD permissions for `report summary` on `super admin`; `viewAny`, `view` and `create` on chairperson, vice chairperson, organising secretary, treasurer, missions secretary, follow-up secretary, prayer secretary and music secretary)
- Test: `tests/Feature/Jobs/ReportSummary/GenerateJobTest.php`

**Interfaces:**
- Produces:
  - The table `report_summaries` has:
    - the usual `id`, `ulid` (unique), `tenant_id` (FK and index), timestamps and soft deletes;
    - `summarizable_type` (unsignedSmallInteger morph) and `summarizable_id`;
    - `kind` (unsignedSmallInteger) and `status` (unsignedSmallInteger, `PRFProcessingStatus`);
    - `content` (longText, nullable), `sections` (json, nullable), `model` (string, nullable), `prompt_version` (string), `usage` (json, nullable), `error` (text, nullable);
    - `requested_by_id` (nullable FK to central users, **no** constraint across connections; copy how `financial_reports.requested_by` does it).
  - `enum PRFReportSummaryKind: int` has the cases `MISSION_EXECUTIVE = 1`, `EVENT_REPORT = 2`, `FINANCE_NARRATIVE = 3`. Later plans add `TRANSCRIPT = 4`, `DESK_REPORT = 5` and `AGM_REPORT = 6`. It also has `feature(): string`, returning `executive_summary`, `event_report` or `finance_narrative`.
  - `interface HasAISummaryContext { public function summaryContext(PRFReportSummaryKind $kind): array; public function summaryPrompt(PRFReportSummaryKind $kind, array $context): AIPrompt; }`
  - `ReportSummary::summarizable(): MorphTo`. `INCLUDES = ['summarizable']`, `SORTS = ['created_at']`, filters exact `kind` and `status`.
  - `ReportSummarizer::summarize(ReportSummary $summary, AIServiceInterface $ai): ReportSummary`. It:
    1. sets status to PROCESSING;
    2. builds the context and the prompt;
    3. calls `structured()`;
    4. stores `sections` plus a markdown `content`, rendered from the sections in order as `## {title}\n\n{body}`;
    5. stores `model`, then sets status to COMPLETED.

    On `AIUnavailableException` it rethrows. On any other `Throwable` it sets status to FAILED with the error and rethrows.
  - `ReportSummary\CreateJob(array $data): ReportSummary` (sync, CRUD shape). Input is `summarizable_type` (morph alias), `summarizable_ulid`, `kind` and the actor's id. It creates the record as PENDING and dispatches the queued job.
  - `ReportSummary\GenerateJob(ReportSummary $summary)` is queued: `#[Queue('long')]`, `#[Tries(3)]`, `#[Backoff([30, 120, 300])]`, `#[Timeout(540)]`, `ShouldBeUnique`. `uniqueId()` returns `"{$summary->summarizable_type->value}:{$summary->summarizable_id}:{$summary->kind->value}"`. It uses the `SkipWhenIntegrationMissing` middleware.
  - The event `App\Events\ReportSummary\ReportSummaryCompleted` (`ShouldDispatchAfterCommit`) is dispatched by `ReportSummarizer` once the summary is COMPLETED.

- [x] **Step 1: Write the failing tests.** Use a `Mission` as the summarizable with a test double for `HasAISummaryContext`, or wait for Task 5 and use an anonymous model.
  - `it('completes a summary from structured sections')`: content contains `## Overview`, status is COMPLETED, `ReportSummaryCompleted` is dispatched.
  - `it('marks the summary failed and rethrows on a provider error')`
  - `it('is unique per summarizable and kind')`: `expect(new GenerateJob($a)->uniqueId())->toBe(new GenerateJob($b)->uniqueId())` for two summaries of the same mission and kind.
- [x] **Step 2: Run them and watch them fail**
- [x] **Step 3: Implement the migration, model, enum, contract, service, both jobs, the event and the permissions.** The policy is a one-liner extending `BasePolicy`.
- [x] **Step 4: Run them and confirm they pass**, then run `make test-file FILE=tests/Feature/Api/AuthorizationTest.php` (role config sanity)
- [x] **Step 5: Stage the files**

---

### Task 5: The mission executive summary on `ReportSummary`

**Files:**
- Create: `app/AI/Prompts/Summaries/ExecutiveSummaryPrompt.php`, `app/Services/AI/Context/MissionSummaryContext.php`
- Modify:
  - `app/Models/Mission.php` (implements `HasAISummaryContext`, plus `reportSummaries(): MorphMany`)
  - `app/Listeners/Mission/GenerateMissionExecutiveSummary.php`
  - `app/Http/Controllers/API/MissionController.php:206`
  - `app/Filament/Resources/MissionPlanner/MissionActions.php:341`
  - `app/Filament/Resources/Missions/MissionResource.php:432`
  - `app/Console/Commands/Mission/RegenerateExecutiveSummaryCommand.php`, `app/Console/Commands/Reporting/GenerateExecutiveSummaries.php`
- Delete: `app/Jobs/Mission/GenerateExecutiveSummaryJob.php`. Also update `RetrySpecificJobCommand` if it names the job.
- Create: `app/Listeners/ReportSummary/ApplyMissionExecutiveSummary.php`
- Test: `tests/Feature/Jobs/ReportSummary/MissionExecutiveSummaryTest.php`

**Interfaces:**
- Consumes: Task 4.
- Produces:
  - `MissionSummaryContext::for(Mission $mission): array`. The keys are `mission`, `team`, `sessions`, `souls_by_decision`, `questions`, `debriefs`, `finance` and `school_history`. Copy the loads and history aggregation from the old job, lines 97–167, as data, not prose.
  - `ExecutiveSummaryPrompt::for(array $context): AIPrompt`. Keep the old system prompt's persona and its constitution-aligned section list verbatim, as the schema's section titles. The schema is `sections[]` of `{title: string, body: string}`, and the prompt version is `'executive-summary@2'`.
  - All triggers call `ReportSummary\CreateJob::dispatchSync([... 'kind' => MISSION_EXECUTIVE ...])`.
  - `ApplyMissionExecutiveSummary` (a queued listener on `ReportSummaryCompleted`) updates `mission.executive_summary` with the summary's `content` when the kind is MISSION_EXECUTIVE. The column stays, so the Filament editors and the mobile API keep working.

- [x] **Step 1: Write the failing tests**
  - `it('summarizes a serviced mission into the executive summary')`: dispatch `MissionServiced`, run the queue with a faked `StructuredPromptAgent`, then assert that one `ReportSummary` exists and that `mission.executive_summary` contains the first section's title.
  - `it('keeps the previous executive summary when generation fails')`: fake throws a `RuntimeException`; the old summary text stays and the `ReportSummary` is FAILED.
  - `it('includes school history in the context')`: a second mission at the same school makes `MissionSummaryContext::for()['school_history']['previous_missions']` equal 1.
- [x] **Step 2: Run them and watch them fail**
- [x] **Step 3: Implement it and switch every trigger listed above over**, then delete the old job
- [x] **Step 4: Run them and confirm they pass**, plus `make test-filter FILTER="executive summary"`
- [x] **Step 5: Stage the files**

---

### Task 6: Event reports

**Files:**
- Create:
  - `app/AI/Prompts/Summaries/EventReportPrompt.php`
  - `app/Services/AI/Context/EventSummaryContext.php`
  - `app/Console/Commands/PRFEvent/SummarizeEndedEventsCommand.php`
- Modify:
  - `app/Models/PRFEvent.php` (implements `HasAISummaryContext`, plus `reportSummaries()`)
  - `routes/console.php`
  - the `PRFEvent` Filament resource view page (a "Generate report" action that calls `ReportSummary\CreateJob`)
- Test: `tests/Feature/Jobs/ReportSummary/EventReportTest.php`

**Interfaces:**
- `EventSummaryContext::for(PRFEvent $event): array` has the keys `event`, `attendance` (registered, attended), `participants_by_role`, `speakers` and `recordings` (titles only; transcripts come in Plan 2).
- `EventReportPrompt` has the sections Overview, Attendance and Participation, Ministry and Teaching, Lessons and Recommendations. Its version is `'event-report@1'`.
- Command `prf:events:summarize-ended` uses `RunsForEachTenant` and runs daily at 06:00 with `withoutOverlapping()->onOneServer()`. It creates an EVENT_REPORT summary for each event whose `end_date` was yesterday and that has no COMPLETED event report yet.

- [x] **Step 1: Write the failing tests:** `it('summarizes events that ended yesterday')`, and `it('skips events that already have a report')`, using `Queue::fake()` and asserting `GenerateJob` is pushed once
- [x] **Step 2: Run them and watch them fail**
- [x] **Step 3: Implement it**
- [x] **Step 4: Run them and confirm they pass**
- [x] **Step 5: Stage the files**

---

### Task 7: The finance report narrative

**Files:**
- Create: `app/AI/Prompts/Summaries/FinanceNarrativePrompt.php`, `app/Services/AI/Context/FinanceSummaryContext.php`
- Modify:
  - `app/Models/FinancialReport.php` (implements `HasAISummaryContext`, plus `reportSummaries()`)
  - `app/Jobs/FinancialReport/GenerateJob.php`
  - `app/Notifications/FinancialReport/FinancialReportReadyNotification.php`
  - `resources/views/prf/finance/impact-summary-pdf.blade.php`
- Test: `tests/Feature/Finance/FinancialReportNarrativeTest.php`

**Interfaces:**
- `FinanceSummaryContext::for(FinancialReport $report): array` holds the period, then:
  - income by category, expense by desk, and opening and closing balances per account, all from the ledger through the existing `ImpactSummaryService` and ledger queries;
  - the type-specific figures.

  **Totals only: no names of givers, members or souls** (spec data policy).
- `FinanceNarrativePrompt` has the sections Summary, Income, Spending by Desk, and Points for the Treasurer. Its version is `'finance-narrative@1'`.
- In `GenerateJob::handle(ImpactSummaryService $impact, ReportSummarizer $summarizer, AIServiceInterface $ai)`:
  1. **before** rendering, create a FINANCE_NARRATIVE `ReportSummary` and call `$summarizer->summarize()` inline inside `try`;
  2. on any `Throwable` (including `AIUnavailableException`), log a warning and continue without a narrative;
  3. pass `narrative` (nullable markdown) to the impact PDF view and to the notification. The mail shows it above the download line when it isn't null.

- [x] **Step 1: Write the failing tests**
  - `it('adds the AI narrative to the report email')`: `Notification::fake()`, fake structured output, run the job, then assert the notification's `toMail()` lines contain the Summary body.
  - `it('emails the report without a narrative when AI fails')`: the fake throws; the report is COMPLETED and the notification is sent with a null narrative.
  - `it('keeps names out of the finance context')`: create a gift from a named member, then assert `json_encode(FinanceSummaryContext::for($report))` doesn't contain the member's name.

  Call `fakePDFRendering()` in this file.
- [x] **Step 2: Run them and watch them fail**
- [x] **Step 3: Implement it**
- [x] **Step 4: Run them and confirm they pass**, plus `make test-file FILE=tests/Feature/Finance` for regressions
- [x] **Step 5: Stage the files**

---

### Task 8: The API for summaries

**Files:**
- Create:
  - `app/Http/Controllers/API/ReportSummaryController.php`
  - `app/Http/Requests/ReportSummary/CreateRequest.php`
  - `app/Http/Resources/ReportSummary/Resource.php`
- Modify:
  - `routes/api/v1.php` (group `v1/report-summaries`, `api.report-summaries.*`: index, show, store)
  - `app/Models/Mission.php`, `app/Models/PRFEvent.php`, `app/Models/FinancialReport.php` (add `'latestReportSummary'` to `INCLUDES`; `latestReportSummary(): MorphOne` via `latestOfMany()`)
  - the three domain `Resource`s (`'summary' => new \App\Http\Resources\ReportSummary\Resource($this->whenLoaded('latestReportSummary'))`)
- Test: `tests/Feature/Api/ReportSummaryTest.php` (the `DepartmentTest` template)

**Interfaces:**
- `CreateRequest` rules:
  - `summarizable_type`: `['required', 'string', Rule::in(['mission', 'event', 'financial-report'])]`
  - `summarizable_ulid`: required string
  - `kind`: required, an enum value matching the type

  It authorizes `ReportSummary::permission('create')` **and** `view` on the summarizable.
- `store` returns 201 with the PENDING summary. Clients poll `show`.
- The resource returns:
  - `entity: 'report-summary'`, `ulid`, `kind`, `status` (values);
  - `content`, `sections`, `model`, `created_at`, `updated_at`.

  It never returns `usage` or `error`.

- [x] **Step 1: Write the failing tests**
  - `index`: lists summaries; forbids users without permission.
  - `store`: creates a pending summary for a mission, and `Queue::assertPushed(GenerateJob::class)`. Validation dataset: missing `kind`; unknown type; unknown ulid.
  - `show`: returns by ulid; 404 for an unknown ulid.
  - `it('does not show another tenant\'s summaries')`: `createTenant()` plus `tenantUser()`; a summary created in tenant B returns 404 in tenant A.
  - `it('includes the latest summary on a mission')`: `GET api.missions.show?include=latestReportSummary` returns `data.summary.entity = 'report-summary'`.
- [x] **Step 2: Run them and watch them fail**
- [x] **Step 3: Implement it**
- [x] **Step 4: Run them and confirm they pass**, plus `make test-file FILE=tests/Feature/Api/ValidationTest.php`
- [x] **Step 5: Stage the files**

---

### Task 9: Whole-plan verification

- [x] `vendor/bin/mago fmt`, then `vendor/bin/mago fmt --check` (clean)
- [ ] `make stan`: no errors beyond the baseline
- [x] `make test`: the full suite passes
- [ ] Deploy check on dev (`dev-app` tenant), with the user's go-ahead:
  1. Regenerate the executive summary for one serviced mission from Filament.
  2. Confirm a COMPLETED `ReportSummary` and an updated `executive_summary`.
  3. Generate an Impact Summary finance report and confirm the narrative appears in the PDF and the email.
