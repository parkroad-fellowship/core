# Missions Wrapped Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the yearly member engagement figures into a Missions Wrapped: richer figures under one year rule, a frozen `MissionWrapped` record with a PDF and a public page for supporters, and a 1 December release to every participating member.

**Architecture:** A read-only stats service (`App\Services\Wrapped\WrappedStats`) builds one query for "the member's missions" and hands it to small section calculators; the result is a `WrappedData` value object that round-trips through JSON. `GetEngagementJob` becomes an adapter over it. A new tenant model `MissionWrapped` stores one frozen version per creation, following `FinancialReport` (sync `CreateJob` → queued `GenerateJob` → PDF on the default disk → signed web routes). A scheduled command creates one for every participating member.

**Tech Stack:** Laravel 13, PHP 8.5, Postgres 16 with RLS, spatie/laravel-query-builder, spatie/laravel-pdf, laravel/ai through `AIServiceInterface`, Pest, Mago, PHPStan level 10.

**Spec:** `docs/superpowers/specs/2026-12-11-missions-wrapped-design.md`. Read it first. The figure tables in its "The figures" section are the contract for every key name in this plan; they are not repeated here.

## Global Constraints

- Follow `AGENTS.md` and `.ai/rules/appdatabaseroutes.md` (Eloquent and the query builder; no `DB::` facade). Copy the nearest sibling: **`FinancialReport`** for the record (`app/Models/FinancialReport.php`, `app/Jobs/FinancialReport/`, `app/Http/Controllers/API/FinancialReportController.php`, `app/Http/Resources/FinancialReport/Resource.php`, the `financial-reports.download` route in `routes/web.php`).
- **The year rule** is written once, in `MemberMissions`. A mission counts when the member's subscription is `PRFMissionSubscriptionStatus::APPROVED`, the mission is `PRFMissionStatus::SERVICED`, and `missions.start_date` is in the calendar year. No other file filters missions for a Wrapped figure. Subscription `created_at` is never used.
- **Soul figures** come only from `App\Services\Souls\SoulTotals`. Nothing else counts souls or tallies.
- **A `COMPLETED` `MissionWrapped` is never recomputed.** Its `data`, `narrative` and file are written once.
- **Supporter-safe subset** = `member_name`, `year`, `computed_at`, `field`, `reach`, `impact`, `growth.lifetime`. The PDF, the public page and the AI context use only `WrappedData::supporterSafe()`. `team`, `beyond`, badges and year-on-year changes never reach them.
- **Copy rule for team outcomes:** "On the missions you served, N students made a decision." Never "you won", "your souls", or any wording that credits the member alone.
- No comparison with other members anywhere in the new Wrapped.
- `GET /v1/members/{ulid}/engagement` keeps its route name and every response key.
- All writes go through jobs. No query-level writes (`NoQueryBuilderWritesRule`).
- **No commit steps and no test-writing tasks in this plan** (owner's standing preference: they commit and write tests themselves). The tests the spec calls for are listed at the end for the owner.
- Do not run the roles seeder from a script. Task 4 only edits `config/prf/roles.php`; the owner syncs roles.
- After each task: `vendor/bin/mago fmt` and `make stan` must pass without touching `phpstan-baseline.neon`.

**Two small departures from the spec, decided here:**

- Section calculators return documented array shapes; `WrappedData` is the one value object. (The spec said a value object per section; that adds six classes that only hold arrays.)
- The config key is `prf.wrapped.release.with_narrative` (the spec wrote `prf.wrapped.release_with_narrative`), and `mission_wrappeds` gets a `with_narrative` boolean so the queued job knows what the creator asked for.

## Review Focus

Conditions the spec implies that are most likely to bite, most likely first. With no test tasks in this plan, each is pinned to the task that owns the code as an explicit requirement, and repeated in the owner's test list.

1. **A user with no member record** (an admin-only account) posts a Wrapped without `member_ulid`, or opens the preview. Expected: 422 on `member_ulid` / 403, never a 500 from `->member->id`. (Tasks 4, 5, 6)
2. **Incomplete mission data.** A mission with a null `end_date`, a session with a null `ends_at`, a mission whose school was soft-deleted, a school with a null or unreadable `distance`. Expected: one day, the session skipped for hours, the school skipped by name but the mission still counted, kilometres skipped for that mission. No exception. (Task 2)
3. **Source rows change after freezing.** A mission is un-serviced or deleted, a member renamed or deleted after a Wrapped completed. Expected: the public page and PDF still render, with the stored figures and the stored name. They read nothing but the `MissionWrapped` row. (Tasks 7, 8)
4. **A year with missions but no decisions recorded.** Expected: `decisions_total` 0, `standout_mission` null, and the PDF and page leave the decisions block out instead of showing "0 students made a decision". (Tasks 2, 7, 8)
5. **A Wrapped from another tenant** opened with this tenant in the path, or a signed URL for a deleted Wrapped. Expected: 404. (Task 8)
6. **A mission that spans New Year** (starts 30 December, ends 2 January). Expected: counted once, in the start year, with all four days. (Tasks 1, 2)

## File Structure

| File | Responsibility |
|---|---|
| `config/prf/wrapped.php` | release date, narrative switch, badge thresholds |
| `app/Services/Wrapped/MemberMissions.php` | the year rule; the only builder of "the member's missions" |
| `app/Services/Wrapped/Sections/{Field,Reach,Impact,Team,Beyond,Growth}Section.php` | one group of figures each |
| `app/Services/Wrapped/WrappedData.php` | value object; JSON round-trip; supporter-safe subset |
| `app/Services/Wrapped/WrappedStats.php` | runs the sections |
| `app/Jobs/MemberEngagement/GetEngagementJob.php` | adapter to the old response shape |
| `app/Http/Requests/Member/{GetEngagementRequest,GetWrappedRequest}.php` | authorization for the two reads |
| `database/migrations/…_create_mission_wrappeds_table.php`, `app/Models/MissionWrapped.php`, `database/factories/MissionWrappedFactory.php`, `app/Policies/MissionWrappedPolicy.php`, `app/Observers/MissionWrappedObserver.php` | the record |
| `app/Jobs/MissionWrapped/{CreateJob,GenerateJob}.php` | writes |
| `app/Http/Requests/MissionWrapped/CreateRequest.php`, `app/Rules/MissionWrapped/HasMissionsInYear.php` | validation |
| `app/Http/Controllers/API/MissionWrappedController.php`, `app/Http/Resources/MissionWrapped/Resource.php` | API |
| `app/AI/Prompts/Summaries/WrappedNarrativePrompt.php` | the narrative prompt |
| `resources/views/prf/wrapped/{mission-wrapped-pdf,show}.blade.php`, `resources/views/prf/wrapped/partials/story.blade.php` | supporter PDF and page, sharing one partial |
| `app/Events/MissionWrapped/MissionWrappedCompleted.php`, `app/Listeners/MissionWrapped/NotifyMemberOfWrapped.php`, `app/Notifications/MissionWrapped/MissionWrappedReadyNotification.php` | ready notification |
| `app/Console/Commands/Wrapped/ReleaseWrappedCommand.php`, `routes/console.php` | yearly release |

Phase 1 (stats) is Tasks 1–5. Phase 2 (record and sharing) is Tasks 6–9. Phase 3 (release) is Task 10. Each phase is shippable alone.

---

## Phase 1: the figures

### Task 1: Config and the year rule

**Files:**
- Create: `config/prf/wrapped.php`
- Create: `app/Services/Wrapped/MemberMissions.php`

**Interfaces:**
- Produces:
  - `MemberMissions::for(Member $member, ?int $year = null): Builder<Mission>` — `null` means all time.
  - `MemberMissions::before(Member $member, int $year): Builder<Mission>` — the same rule, `start_date` in any earlier year.
  - `MemberMissions::participants(int $year): Builder<Member>` — members with at least one mission in the year under the same rule. Only the release command (Task 10) uses it.
  - `MemberMissions::subscribed(Member $member, ?int $year = null): Builder<MissionSubscription>` — every subscription of the member, any status, whose mission's `start_date` is in the year. Only the engagement adapter uses it.
  - config keys `prf.wrapped.release.{month,day,time,with_narrative}` and `prf.wrapped.badges`.

- [ ] **Step 1: Create `config/prf/wrapped.php`**

```php
return [
    'release' => ['month' => 12, 'day' => 1, 'time' => '08:00', 'with_narrative' => true],

    // key => [figure path in WrappedData::toArray(), threshold]
    'badges' => [
        'mission_veteran' => ['field.missions_count', 10],
        'harvest_partner' => ['impact.decisions_total', 50],
        'school_explorer' => ['reach.schools_count', 5],
        'faithful_servant' => ['field.longest_streak', 3],
        'learning_champion' => ['beyond.learning.courses_completed', 3],
        'prayer_warrior' => ['beyond.prayer.prayer_responses', 30],
    ],
];
```

Check how the other `config/prf/*.php` files are loaded (key prefix `prf.`) and match it.

- [ ] **Step 2: Implement `MemberMissions`**

Start from `Mission::query()` (tenant and soft-delete scopes apply), `whereHas('missionSubscriptions', member + APPROVED)`, `where('status', SERVICED)`, `whereYear('start_date', $year)` when given. `before()` uses `whereDate('start_date', '<', "{$year}-01-01")`. The class docblock states the year rule in one sentence and that it is the only place it is written.

- [ ] **Step 3: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

### Task 2: Field, Reach, Impact and Team sections

**Files:**
- Create: `app/Services/Wrapped/Sections/FieldSection.php`, `ReachSection.php`, `ImpactSection.php`, `TeamSection.php`

**Interfaces:**
- Consumes: `MemberMissions::for()`, `MemberMissions::before()`, `SoulTotals::forMissions()`, `SoulTotals::perMission()`.
- Produces: each class has `public function compute(Member $member, ?int $year): array` returning exactly the keys in the spec's table for that section, with a PHPDoc array shape. Keys: `field` → `missions_count, days_on_field, sessions_facilitated, hours_facilitating, roles, first_mission, busiest_month, longest_streak, favourite_mission_type`; `reach` → `schools_count, schools, students_reached, new_schools_count, kilometres_travelled`; `impact` → `decisions_total, decisions_by_type, standout_mission`; `team` → `teammates_count, top_teammates`.

Rules the spec's tables do not settle:

- `days_on_field`: per mission `start_date->diffInDays($end_date, absolute: true) + 1`; a null `end_date` is 1 day.
- `hours_facilitating`: only sessions with both `starts_at` and `ends_at`; rounded to one decimal. `sessions_facilitated` counts all of the member's sessions on those missions.
- `roles`: `[{role: int, label: string, count: int}]`, from the member's approved subscriptions on those missions, most frequent first.
- `first_mission`, `standout_mission`: `school` is the school's name or `null`. `date` is `Y-m-d`.
- `busiest_month`: `{month: int, count: int}` or `null` with no missions; ties go to the earlier month.
- `longest_streak`: longest run of consecutive calendar months (year and month, so December→January continues when `$year` is null) with at least one mission.
- `students_reached`: sum of `total_students` over distinct schools.
- `new_schools_count`: `null` when `$year` is null.
- `kilometres_travelled`: `School.distance` is Google's display text (`"45.2 km"`, `"850 m"`, `"1,204 km"`, and `"10 km (test)"` outside production). Read it with one private method `kilometres(?string $text): ?float` matching `^([\d.,]+)\s*(km|m)\b`, strip commas, divide metres by 1000. Sum `2 ×` that per mission, rounded to whole kilometres. `null` when no mission had a readable distance.
- `standout_mission`: `null` when `decisions_total` is 0.
- `decisions_by_type`: `[{type: int, label: string, count: int}]`, only types with a count above 0.
- `top_teammates`: up to three `{ulid, name, missions_together}`, most missions first, then name.

- [ ] **Step 1: Implement `FieldSection`** using aggregates and `pluck`, not loaded mission models, except the single `first_mission` row.
- [ ] **Step 2: Implement `ReachSection`**. Schools come from `School::query()->whereIn('id', …)`, so a soft-deleted school drops out of `schools` and `students_reached` while its mission still counts in `FieldSection`.
- [ ] **Step 3: Implement `ImpactSection`** over `SoulTotals` only.
- [ ] **Step 4: Implement `TeamSection`** from `MissionSubscription` (APPROVED, other members, on the member's missions) joined to their members.
- [ ] **Step 5: Check Review Focus 2, 4 and 6 by reading each method** against those conditions: null `end_date`, null `ends_at`, deleted school, unreadable distance, no decisions, a mission crossing New Year.
- [ ] **Step 6: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

### Task 3: Beyond, Growth, `WrappedData` and `WrappedStats`

**Files:**
- Create: `app/Services/Wrapped/Sections/BeyondSection.php`, `GrowthSection.php`
- Create: `app/Services/Wrapped/WrappedData.php`, `app/Services/Wrapped/WrappedStats.php`

**Interfaces:**
- Consumes: the four sections from Task 2, `MemberMissions`, `config('prf.wrapped.badges')`.
- Produces:
  - `BeyondSection::compute(Member $member, ?int $year): array` → `['learning' => […], 'prayer' => […], 'events' => […]]`. The inner keys are **exactly** today's `learning_stats`, `prayer_stats` and `event_stats` keys from `GetEngagementJob`, so the adapter can pass them through.
  - `GrowthSection::compute(Member $member, ?int $year, array $current, bool $live): array` → `previous_year, changes, badges, lifetime, upcoming_missions_count`. `$current` is the `field`/`reach`/`impact`/`beyond` arrays already computed.
  - `final readonly class WrappedData` with public `string $memberName`, `?int $year`, `CarbonImmutable $computedAt`, and arrays `$field, $reach, $impact, $team, $beyond, $growth`; `toArray(): array` (keys `member_name, year, computed_at, field, reach, impact, team, beyond, growth`); `static fromArray(array $data): self`; `supporterSafe(): array`.
  - `WrappedStats::for(Member $member, ?int $year, bool $live = false): WrappedData`.

- [ ] **Step 1: Implement `BeyondSection`** by moving `calculateLearningStats`, `calculateLearningStreak`, `calculatePrayerStats` and `calculateEventStats` out of `GetEngagementJob` unchanged in result. Query by the year directly (`completed_at` for lessons, `created_at` for the rest) instead of relying on relations the job pre-loaded.

- [ ] **Step 2: Implement `GrowthSection`**
  - `previous_year`: `missions_count, days_on_field, schools_count, decisions_total` for `$year - 1`, computed with the Task 2 sections. `null` when `$year` is null.
  - `changes`: the four differences (this year minus previous). `null` when `previous_year` is null or its `missions_count` is 0.
  - `badges`: `[{key, name, description}]`. For each config entry, read the figure with `data_get()` and compare to the threshold. Names and descriptions live in a private `match` on the key; `harvest_partner` reads "Served on missions where 50+ students made a decision". Add `first_year` ("First year on the field") when `MemberMissions::before($member, $year)` is empty and this year has missions.
  - `lifetime`: all-time `missions_count, schools_count, decisions_total`, and `first_year` (year of the earliest mission, or null).
  - `upcoming_missions_count`: when `$live`, `Mission::query()->upcoming()` that the member has no subscription to; otherwise `null`.

- [ ] **Step 3: Implement `WrappedData`**. `computed_at` serialises as ISO 8601. `supporterSafe()` returns only the subset named in Global Constraints, with `growth` reduced to `['lifetime' => …]`.

- [ ] **Step 4: Implement `WrappedStats::for()`**. Sections are constructor-injected. `memberName` is `$member->full_name` at this moment.

- [ ] **Step 5: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

### Task 4: The `MissionWrapped` record and its permissions

This comes before the endpoints because both reads authorize through its policy.

**Files:**
- Create: migration `create_mission_wrappeds_table` (`php artisan make:migration create_mission_wrappeds_table --no-interaction`)
- Create: `app/Models/MissionWrapped.php`, `database/factories/MissionWrappedFactory.php`, `app/Policies/MissionWrappedPolicy.php`, `app/Observers/MissionWrappedObserver.php`, `app/Events/MissionWrapped/MissionWrappedCompleted.php`
- Modify: `app/Enums/PRFMorphType.php`, `app/Enums/PRFReportSummaryKind.php`, `config/prf/roles.php`

**Interfaces:**
- Consumes: `WrappedData`.
- Produces:
  - Table columns: `id`, `ulid` unique, `tenant_id` (string 36, FK to `tenants` cascade, indexed), `member_id` FK, `year` smallInteger, `status` smallInteger, `with_narrative` boolean default true, `data` json nullable, `narrative` text nullable, `file_path` nullable, `error` text nullable, `completed_at` nullable, `requested_by` nullable, timestamps, soft deletes. Index on `(member_id, year)`. No unique index: rows are versions.
  - `MissionWrapped`: `INCLUDES = ['member']`; `SORTS = ['created_at', 'updated_at', 'year', 'completed_at']`; filters `member_ulid` (callback), exact `year`, exact `status`; `member(): BelongsTo`, `requestedBy(): BelongsTo`, `reportSummaries(): MorphMany`; `wrappedData(): ?WrappedData`; `static disk(): Filesystem`; `storagePath(): string` → `mission-wrappeds/{tenant_id}/{ulid}.pdf`; `isReady(): bool`; `shareUrl(): string` and `pdfUrl(): string` (`URL::signedRoute('wrapped.show' | 'wrapped.pdf', ['tenant' => tenant_id, 'ulid' => ulid])`); `static preview(Member $member, int $year, WrappedData $data): self` (unsaved, no ulid, status null, `member` relation set); implements `HasAISummaryContext`.
  - `MissionWrappedPolicy extends BasePolicy` with `forMember(User $user, Member $member): bool`.
  - `MissionWrapped::permission('viewAll')` → `'viewAll mission wrapped'`.
  - `PRFMorphType::MISSION_WRAPPED`, `PRFReportSummaryKind::MISSION_WRAPPED` (next free values).
  - `MissionWrappedCompleted(public MissionWrapped $wrapped)` implementing `ShouldDispatchAfterCommit`.

- [ ] **Step 1: Migration and model**, following `FinancialReport`. Casts: `status` → `PRFProcessingStatus`, `data` → `array`, `with_narrative` → `boolean`, `completed_at` → `datetime`. Check `permissionEntity()` yields `mission wrapped` for the class name.

- [ ] **Step 2: Factory** with states `completed(?WrappedData $data = null)` and `failed()`. The default `data` for `completed()` is a small hand-written `WrappedData` array, not a call to `WrappedStats`.

- [ ] **Step 3: Policy**

```php
/** Own member, or anyone holding viewAll. A user with no member record owns nothing. */
public function forMember(User $user, Member $member): bool
{
    return $user->member?->is($member) === true || $user->can(MissionWrapped::permission('viewAll'));
}
```

Override `view` and `delete` to require the base permission **and** `forMember($user, $model->member)`. `create` stays the plain permission; the request checks the target member. Super admin passes through `BasePolicy::before()`.

- [ ] **Step 4: Observer** — `updated()`: when `status` changed to `COMPLETED`, dispatch `MissionWrappedCompleted`. Nothing else. Register with `#[ObservedBy]`.

- [ ] **Step 5: `HasAISummaryContext`** — `summaryContext()` returns `$this->wrappedData()?->supporterSafe() ?? []`; `summaryPrompt()` returns `WrappedNarrativePrompt::for($context)` (the class arrives in Task 7; add the method there if stan needs the class to exist).

- [ ] **Step 6: Roles** in `config/prf/roles.php`:
  - `super admin`: the seven CRUD permissions and `viewAll mission wrapped`.
  - `chairperson`, `missions secretary`: `viewAny`, `view`, `create`, `delete`, `viewAll`.
  - `member`: `viewAny`, `view`, `create`, `delete`.

- [ ] **Step 7: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors. Do not run migrations or seeders against the owner's database.

### Task 5: The engagement adapter and the live preview

**Files:**
- Modify: `app/Jobs/MemberEngagement/GetEngagementJob.php`
- Create: `app/Http/Requests/Member/GetEngagementRequest.php`, `app/Http/Requests/Member/GetWrappedRequest.php`
- Create: `app/Http/Resources/MissionWrapped/Resource.php`
- Modify: `app/Http/Controllers/API/MemberController.php` (`getEngagement`, new `getWrapped`), `routes/api/v1.php` (next to the `engagement` route, line ~511)

**Interfaces:**
- Consumes: `WrappedStats::for()`, `MemberMissions::subscribed()`, `MissionWrappedPolicy::forMember()`, `MissionWrapped::preview()`.
- Produces:
  - `GetEngagementJob::handle(WrappedStats $stats): array` with the same top-level keys as today.
  - Route `GET /v1/members/{ulid}/wrapped` named `api.members.wrapped`.
  - `MissionWrapped\Resource` keys: `entity` (`'mission-wrapped'`), `ulid`, `year`, `status`, `member` (when loaded), `member_name`, `field`, `reach`, `impact`, `team`, `beyond`, `growth`, `narrative`, `share_url`, `pdf_url`, `computed_at`, `completed_at`, `created_at`, `updated_at`. The six sections and `member_name`/`computed_at` come from `data`; `share_url` and `pdf_url` only `when(isReady())`.

- [ ] **Step 1: Both form requests** — `authorize()`: load the member by the route `ulid` (`firstOrFail`) and return `$this->user()->can('forMember', [MissionWrapped::class, $member])`. Rules, array syntax:
  - `GetEngagementRequest`: `year` nullable integer between 2000 and the current year; `include_badges`, `include_comparative_stats` nullable boolean.
  - `GetWrappedRequest`: `year` required, same bounds.

- [ ] **Step 2: Rewrite `GetEngagementJob` as an adapter.** Mapping:

| Old key | Source |
|---|---|
| `mission_stats.total_missions` | `MemberMissions::subscribed($member, $year)->count()` |
| `mission_stats.approved_missions` | `field.missions_count` |
| `mission_stats.completion_rate` | approved ÷ total × 100, two decimals, 0 when total is 0 |
| `mission_stats.schools_reached` | `reach.schools_count` |
| `mission_stats.favorite_mission_type` | `field.favourite_mission_type` reduced to `{ulid, name}` |
| `mission_stats.mission_roles` | `field.roles` as `{role: label, count}` |
| `mission_stats.mission_streak` | the existing 90-day `calculateMissionStreak()`, kept |
| `impact_stats.souls_touched` | `impact.decisions_total` |
| `impact_stats.decision_types` | `impact.decisions_by_type` as `{type: label, count}` |
| `impact_stats.most_impactful_mission` | `impact.standout_mission` as `{ulid, theme, name: school, souls_count}` |
| `learning_stats`, `prayer_stats`, `event_stats` | `beyond.learning`, `beyond.prayer`, `beyond.events` unchanged |

Keep `calculateBadges()`, `calculateComparativeStats()` and `calculateMissionStreak()` as they are, each with a one-line `@deprecated` saying it serves released apps only. Delete everything else that moved to the sections. Remove the eager `load()`.

- [ ] **Step 3: Controller** — `getEngagement(GetEngagementRequest $request, string $ulid)` passes `$request->validated()`. Add `getWrapped(GetWrappedRequest $request, string $ulid, WrappedStats $stats): \App\Http\Resources\MissionWrapped\Resource`. This controller's own domain is `Member`, so refer to the Wrapped resource by its fully qualified name, without an alias. It returns that resource around `MissionWrapped::preview($member, $year, $stats->for($member, $year, live: true))`.

- [ ] **Step 4: Resource** — written to accept an unsaved preview: `ulid`, `status`, `narrative`, links and timestamps are null or absent for it.

- [ ] **Step 5: Review Focus 1** — confirm a user whose `member` is null gets 403 from both requests unless they hold `viewAll`.

- [ ] **Step 6: Verify**

Run: `vendor/bin/mago fmt && make stan`, then `make test-file FILE=tests/Feature/Api/MemberEngagementTest.php`
Expected: stan clean. The existing structure test still passes (it runs as super admin). If it fails on data, report it to the owner; do not edit the test.

---

## Phase 2: the record and sharing

### Task 6: API and `CreateJob`

**Files:**
- Create: `app/Jobs/MissionWrapped/CreateJob.php`
- Create: `app/Http/Requests/MissionWrapped/CreateRequest.php`, `app/Rules/MissionWrapped/HasMissionsInYear.php`
- Create: `app/Http/Controllers/API/MissionWrappedController.php`
- Modify: `routes/api/v1.php`

**Interfaces:**
- Consumes: `MissionWrapped`, `MemberMissions::for()`, `MissionWrappedPolicy::forMember()`, `GenerateJob` (Task 7; until then `CreateJob` references it and Task 7 creates it — do Tasks 6 and 7 together if stan blocks).
- Produces:
  - `CreateJob(array $data): MissionWrapped` with `$data` shape `array{member_ulid: string, year: int, requested_by?: int|null, with_narrative?: bool}`.
  - Routes under prefix `v1/mission-wrappeds`, names `api.mission-wrappeds.{index,store,show,destroy}`.

- [ ] **Step 1: `CreateJob`** — resolve the member by ULID (`firstOrFail`). If a row for that member and year is `PENDING` or `PROCESSING`, return it. Otherwise create a `PENDING` row and `GenerateJob::dispatch($wrapped)`. Never touches a `COMPLETED` or `FAILED` row.

- [ ] **Step 2: `HasMissionsInYear`** — a `ValidationRule` + `DataAwareRule` on `year`, constructed with the target `?Member`. Fails when the member is null or `MemberMissions::for($member, $year)` is empty. Message: `This member has no serviced missions in :year, so there is nothing to wrap up yet.`

- [ ] **Step 3: `CreateRequest`**
  - A protected `targetMember(): ?Member` — the member for `member_ulid` when sent, else `$this->user()->member`.
  - `authorize()`: `can(MissionWrapped::permission('create'))`, and when a target member exists, `can('forMember', [MissionWrapped::class, $target])`.
  - Rules: `year` required integer between 2000 and the current year, plus `HasMissionsInYear`; `member_ulid` nullable string `exists:members,ulid`, and `required` when the caller has no member record (Review Focus 1).

- [ ] **Step 4: Controller** — `store(CreateRequest $request): JsonResponse` runs `CreateJob::dispatchSync` with `member_ulid` filled from the target member and `requested_by` from the user, returns 201 through `showResource()`. Override `index()`: same as the base method, with the query limited to the caller's own member (`member_id` of `$user->member`, or no rows when there is none) unless they can `viewAll`. `show` and `destroy` come from the base controller and the policy.

- [ ] **Step 5: Routes** inside the protected v1 group: `GET /`, `POST /`, `GET /{ulid}`, `DELETE /{ulid}`. No update route.

- [ ] **Step 6: Verify**

Run: `vendor/bin/mago fmt && make stan`, then `make test-file FILE=tests/Feature/Api/AuthorizationTest.php` and `make test-file FILE=tests/Feature/Api/ValidationTest.php`
Expected: stan clean; both route-wide tests pass with the new routes.

### Task 7: `GenerateJob`, the narrative and the PDF

**Files:**
- Create: `app/Jobs/MissionWrapped/GenerateJob.php`
- Create: `app/AI/Prompts/Summaries/WrappedNarrativePrompt.php`
- Create: `resources/views/prf/wrapped/mission-wrapped-pdf.blade.php`, `resources/views/prf/wrapped/partials/story.blade.php`

**Interfaces:**
- Consumes: `WrappedStats::for()`, `MissionWrapped` (Task 4), `ReportSummarizer::summarize()`, `TenantIntegrations::isConfigured(PRFIntegration::AI)`, `TenantSettings::fromCurrentTenant()->organizationName`.
- Produces:
  - `GenerateJob(public MissionWrapped $wrapped)`, `#[Queue('long')]`, `#[Tries(2)]`, `#[Timeout(300)]`, `ShouldBeUnique` with `uniqueId()` = the ulid.
  - `WrappedNarrativePrompt::for(array $context): AIPrompt`.
  - Partial `prf.wrapped.partials.story` taking `$story` (the `supporterSafe()` array), `$narrative` (`?string`), `$organisation` (`string`).

- [ ] **Step 1: `GenerateJob::handle()`** in this order:
  1. Return at once if the row is already `COMPLETED` (a retry must not recompute a frozen version).
  2. `PROCESSING`, clear `error`.
  3. `data` = `WrappedStats::for($member, $year)->toArray()`; save it before the narrative, which reads it.
  4. Narrative, when `with_narrative` and AI is configured: copy `FinancialReport\GenerateJob::narrative()` (reuse a completed `ReportSummary` for this row, otherwise create one, catch everything, log a warning, return null) with `PRFMorphType::MISSION_WRAPPED` and `PRFReportSummaryKind::MISSION_WRAPPED`.
  5. Render `prf.wrapped.mission-wrapped-pdf` with `supporterSafe()`, the narrative and the organisation name; put it at `storagePath()` on `MissionWrapped::disk()`.
  6. One `update()` to `COMPLETED` with `narrative`, `file_path`, `completed_at`. The observer raises the event.

  `failed()`: `FAILED` with the error message, and `Log::error`.

- [ ] **Step 2: `WrappedNarrativePrompt`**, following `FinanceNarrativePrompt`. The instructions must say: one paragraph of at most 120 words; third person, using the member's name; state decisions as outcomes of the missions the member served on, never as the member's own; use only figures present in the context and invent nothing; no names of other people; plain, warm, no superlatives.

- [ ] **Step 3: Views.** `story.blade.php` holds all content; the PDF view wraps it in the page chrome used by `resources/views/prf/reports/mission-pdf.blade.php` and the tenant logo via `tenant_asset()`. Content, in order: member name, year, organisation, "missions up to {computed_at date}"; time on the field (missions, days, sessions, hours, roles); where they went (schools by name, students reached, kilometres when not null); what the missions achieved (omitted entirely when `decisions_total` is 0), headed with the copy rule sentence; lifetime line; the narrative when present. Every block guards its own nulls.

- [ ] **Step 4: Review Focus 3 and 4** — confirm the views use only `$story`, `$narrative`, `$organisation` and tenant assets, and that the decisions block disappears at 0.

- [ ] **Step 5: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

### Task 8: The public page and PDF link

**Files:**
- Modify: `routes/web.php` (beside `financial-reports.download`)
- Create: `resources/views/prf/wrapped/show.blade.php`

**Interfaces:**
- Consumes: `MissionWrapped::isReady()`, `wrappedData()`, `disk()`, the `story` partial.
- Produces: routes `wrapped.show` (`GET /wrapped/{tenant}/{ulid}`) and `wrapped.pdf` (`GET /wrapped/{tenant}/{ulid}/pdf`), both with `[InitializeTenancyByPath::class, 'signed', 'throttle:60,1']`. Signatures have no expiry.

- [ ] **Step 1: Routes.** Each loads `MissionWrapped::query()->where('ulid', $ulid)->firstOrFail()` and `abort_unless($wrapped->isReady(), 404)`. `wrapped.show` returns the view with `supporterSafe()`, the narrative, the organisation name and `pdfUrl()`. `wrapped.pdf` returns the stored file inline as `application/pdf`, 404 when the file is missing. Neither loads the member, missions or anything else.

- [ ] **Step 2: `show.blade.php`** — a standalone, mobile-first HTML page (no app layout, no auth chrome) that includes the `story` partial, the tenant logo, a "Download PDF" link, and Open Graph title and description tags so a shared link previews well ("{name}'s {year} on the field with {organisation}").

- [ ] **Step 3: Review Focus 5** — confirm a ULID from another tenant resolves to 404 through the tenant scope, and a soft-deleted row to 404.

- [ ] **Step 4: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

### Task 9: The ready notification

**Files:**
- Create: `app/Listeners/MissionWrapped/NotifyMemberOfWrapped.php`
- Create: `app/Notifications/MissionWrapped/MissionWrappedReadyNotification.php`
- Modify: `app/Enums/PRFNotificationType.php`

**Interfaces:**
- Consumes: `MissionWrappedCompleted` (Task 4), `MissionWrapped::shareUrl()`.
- Produces: `PRFNotificationType::MISSION_WRAPPED_READY = 'mission_wrapped_ready'`; `MissionWrappedReadyNotification(public MissionWrapped $wrapped)` extending `BaseNotification`, `targetApp()` → `PRFAppTopics::MISSIONS_APP`.

- [ ] **Step 1: Notification.** Mail subject and FCM title: `Your {year} Wrapped is ready`. Body: one line with the headline figure ("{missions_count} missions, {days_on_field} days on the field"), then an action button to `shareUrl()`. FCM body is the same line.
- [ ] **Step 2: Listener** — queued, `handle(MissionWrappedCompleted $event)`: `Notification::send($event->wrapped->member, …)`; skip quietly when the member no longer exists.
- [ ] **Step 3: Verify**

Run: `vendor/bin/mago fmt && make stan`
Expected: no new errors.

---

## Phase 3: the release

### Task 10: The yearly release command

**Files:**
- Create: `app/Console/Commands/Wrapped/ReleaseWrappedCommand.php`
- Modify: `routes/console.php`

**Interfaces:**
- Consumes: `MissionWrapped\CreateJob`, `MemberMissions::participants()`, `config('prf.wrapped.release')`, the `RunsForEachTenant` trait (`app/Console/Concerns/RunsForEachTenant.php`).
- Produces: `prf:wrapped:release {--year=}`, returning `int`.

- [ ] **Step 1: Command.** Year defaults to `now()->year`. Per tenant: members who have at least one mission under the year rule — `MemberMissions::participants($year)` from Task 1. Iterate with `lazyById()` and run `CreateJob::dispatchSync(['member_ulid' => …, 'year' => …, 'requested_by' => null, 'with_narrative' => config('prf.wrapped.release.with_narrative')])`. Print the count per tenant.

- [ ] **Step 2: Schedule** in `routes/console.php`: `yearlyOn(month, day, time)` from the config, `withoutOverlapping()->onOneServer()`.

- [ ] **Step 3: Verify**

Run: `vendor/bin/mago fmt && make stan`, then `make test`
Expected: stan clean; the full suite passes.

---

## Tests for the owner

Not written by this plan. Suggested files and cases, from the spec's Testing section and the Review Focus list.

**`tests/Feature/Missions/WrappedStatsTest.php`**
- The year rule dataset: approved + serviced + in year counts; pending subscription, cancelled mission, mission in another year, soft-deleted mission do not.
- A mission from 30 December to 2 January counts once, in the start year, as four days. (RF 6)
- Null `end_date` is one day; a session without `ends_at` counts as a session but adds no hours. (RF 2)
- A soft-deleted school is absent from `schools` and `students_reached`; its mission still counts. (RF 2)
- Kilometres: `"45.2 km"` → 90, `"850 m"` → 2, `"1,204 km"` → 2408, null or junk → skipped; all unreadable → null. (RF 2)
- Decisions agree with `SoulTotals` for a mission with a tally and named souls; no decisions gives 0 and a null standout. (RF 4)
- Streak across consecutive months; `changes` absent for a first-year member, who gets the `first_year` badge.
- `WrappedData::fromArray(toArray())` round-trips; `supporterSafe()` has no `team`, `beyond`, badges or changes.

**`tests/Feature/Api/MemberEngagementTest.php`** (existing; rewrite to build its own data)
- Structure unchanged, including the optional blocks.
- Own member allowed; another member forbidden for a plain member; allowed with `viewAll`; a user with no member record forbidden. (RF 1)
- Same four cases for `api.members.wrapped`.

**`tests/Feature/Api/MissionWrappedTest.php`**
- Standard index/store/show/destroy.
- Creating twice gives two rows and the first row's `data` is unchanged.
- Creating while one is pending returns that one.
- A member cannot see, create or delete another member's without `viewAll`; the index lists only their own.
- No serviced missions in the year → 422 on `year`. No member record and no `member_ulid` → 422 on `member_ulid`. (RF 1)

**`tests/Feature/Jobs/GenerateMissionWrappedTest.php`** (`fakePDFRendering()`, AI fakes)
- Stores data, writes the file, completes, dispatches `MissionWrappedCompleted`.
- AI not configured → narrative null, still completes. AI throws → still completes.
- Running it again on a completed row changes nothing.

**`tests/Feature/Missions/WrappedShareTest.php`**
- Valid signature shows the page and the PDF; tampered signature 403; pending row 404; deleted row 404; another tenant's ULID 404. (RF 5)
- After the member is renamed and a mission deleted, the page shows the stored name and figures. (RF 3)
- The page contains no teammate's name and no decisions block when the total is 0. (RF 4)

**`tests/Feature/Listeners/NotifyMemberOfWrappedTest.php`**
- The member is notified once on completion.

**`tests/Feature/Missions/ReleaseWrappedCommandTest.php`**
- Creates one for each participating member and none for the rest, per tenant, with two tenants.
