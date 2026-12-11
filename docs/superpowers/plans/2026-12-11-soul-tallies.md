# Soul Tallies Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the team key in a total number of souls per decision type for a mission, with named souls included in that total, and make every soul figure in the system use it.

**Architecture:** A new tenant model `SoulTally` (one live row per mission and decision type) with a plain CRUD API resource and a "Record totals" form in the mission's Souls tab. A static service `App\Services\Souls\SoulTotals` reads named souls and tallies; a value object `SoulSummary` holds the only copy of the rule `total = max(tally, named)`. Every place that counts `souls` rows today is moved onto that service.

**Tech Stack:** Laravel 13, PHP 8.5, Postgres 16 with RLS, Filament 5, spatie/laravel-query-builder, Pest, Mago, PHPStan level 10.

**Spec:** `docs/superpowers/specs/2026-12-11-soul-tallies-design.md`

## Global Constraints

- Follow `AGENTS.md`. Copy the nearest sibling: Department for the API resource (`app/Http/Controllers/API/DepartmentController.php`, `app/Jobs/Department/`, `app/Http/Requests/Department/`, `app/Http/Resources/Department/Resource.php`, `app/Policies/DepartmentPolicy.php`).
- The rule `max(tally count, named souls of that type)` is written once, in `SoulSummary::combine()`. No other file may call `max()` on soul numbers or count `souls` rows for a reported figure.
- A tally never creates rows in `souls`. Named-soul creation, editing, the follow-up list and `SoulExporter` are not changed.
- Figures **across** missions count missions with status `PRFMissionStatus::SERVICED` only, exclude soft-deleted missions, and are dated by the mission's `start_date`.
- Figures about **one** mission show its total whatever its status.
- No class group on a tally.
- All writes go through jobs. No query-level writes (`NoQueryBuilderWritesRule`).
- **No commit steps and no test-writing tasks in this plan** (owner's standing preference: they commit and write tests themselves). The tests the spec calls for are listed at the end for the owner.
- After each task: `vendor/bin/mago fmt` and `make stan` must pass without touching `phpstan-baseline.neon`.

## Review Focus

Conditions the spec implies that are most likely to bite, most likely first. With no test tasks in this plan, each is pinned to the task that owns the code as an explicit requirement, and repeated in the owner's test list.

1. **Named souls of a type with no tally.** Salvation tally 120 plus 5 named Rededication souls and no Rededication tally must total 125, not 120. (Task 2)
2. **Soft-deleted rows.** A soft-deleted tally or soft-deleted soul must not count; the raw SQL in `SoulTotals` bypasses Eloquent's soft-delete scope, so it must filter `deleted_at is null` itself. (Task 2)
3. **Re-creating a tally after deleting it.** Deleting the Salvation tally then keying a new one must work; the unique index must be partial (`where deleted_at is null`) and the validation rule must ignore trashed rows. (Tasks 1, 3)
4. **Another tenant's rows.** The raw SQL also bypasses the `BelongsToTenant` scope; totals must be restricted through a tenant-scoped `Mission` query, never by raw mission ids from input. (Task 2)
5. **A tally lower than the names recorded.** Count 10 with 15 named souls is valid input, not a 422, and reports 15. (Tasks 2, 3)

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/…_create_soul_tallies_table.php` | table and partial unique index |
| `app/Models/SoulTally.php`, `database/factories/SoulTallyFactory.php`, `app/Policies/SoulTallyPolicy.php` | the record |
| `app/Services/Souls/SoulSummary.php` | value object; owns the rule |
| `app/Services/Souls/SoulTotals.php` | reads the database, returns `SoulSummary` |
| `app/Jobs/SoulTally/{CreateJob,UpdateJob,RecordJob}.php` | writes |
| `app/Http/Requests/SoulTally/{CreateRequest,UpdateRequest}.php`, `app/Rules/SoulTally/UniqueDecisionForMission.php` | validation |
| `app/Http/Controllers/API/SoulTallyController.php`, `app/Http/Resources/SoulTally/Resource.php` | API |

---

### Task 1: `SoulTally` model, table and permissions

**Files:**
- Create: `database/migrations/2026_12_11_000000_create_soul_tallies_table.php` (via `php artisan make:migration create_soul_tallies_table --no-interaction`)
- Create: `app/Models/SoulTally.php`, `database/factories/SoulTallyFactory.php`, `app/Policies/SoulTallyPolicy.php`
- Modify: `app/Models/Mission.php` (relation near `souls()` at line 250; `INCLUDES` near line 116)
- Modify: `config/prf/roles.php`

**Interfaces:**
- Produces: `SoulTally` with attributes `mission_id`, `decision_type` (`PRFSoulDecisionType`), `count` (int), `notes` (?string), `named_souls_count` (int, always present); relations `mission(): BelongsTo<Mission>`, `namedSouls(): HasMany<Soul>`; `Mission::soulTallies(): HasMany<SoulTally>`; include name `soulTallies`; permission entity string `soul tally`.

- [ ] **Step 1: Migration.** Columns per the architecture checklist: `id`, `ulid` unique, `foreignId('mission_id')->constrained()`, `tinyInteger('decision_type')`, `unsignedInteger('count')`, `text('notes')->nullable()`, `string('tenant_id', 36)` with index and foreign key to `tenants` `cascadeOnDelete()`, timestamps, soft deletes. Then the partial unique index, which the schema builder cannot express:

```php
DB::statement(
    'create unique index soul_tallies_mission_decision_unique on soul_tallies (mission_id, decision_type) where deleted_at is null',
);
```

- [ ] **Step 2: Model.** Copy the trait list and attribute style from `app/Models/Soul.php`. `#[Fillable(['mission_id', 'decision_type', 'count', 'notes'])]`. Casts: `decision_type => PRFSoulDecisionType::class`, `count => 'integer'`. `INCLUDES = ['mission']`, `SORTS = ['created_at', 'updated_at', 'count']`. `filters()`: `mission_ulid` callback copied from `Soul::filters()`, plus `AllowedFilter::exact('decision_type')`. `getActivitylogOptions()` as in `Soul`. Always-on named count:

```php
protected $withCount = ['namedSouls'];

/** @return HasMany<Soul, $this> */
public function namedSouls(): HasMany
{
    // Count-only relation: the column comparison only resolves inside withCount's subquery.
    return $this->hasMany(Soul::class, 'mission_id', 'mission_id')
        ->whereColumn('souls.decision_type', 'soul_tallies.decision_type');
}
```

- [ ] **Step 3: Factory** with `mission_id => Mission::factory()`, `decision_type => PRFSoulDecisionType::SALVATION`, `count => fake()->numberBetween(1, 200)`. **Policy**: the `BasePolicy` one-liner.
- [ ] **Step 4: Mission.** Add `soulTallies(): HasMany` with generic PHPDoc, and `'soulTallies'` to `Mission::INCLUDES`.
- [ ] **Step 5: Permissions.** In `config/prf/roles.php`, for every line `'{action} soul',` add `'{action} soul tally',` to the same role (7 for `super admin` at lines 64-70; mirror the others at 676, 953, 1523, 1857, 2487, 2718 exactly as each role has them for `soul`).
- [ ] **Step 6: Verify.** `php artisan migrate --no-interaction`, then `php artisan tinker --execute 'echo App\Models\SoulTally::permission("create");'` prints `create soul tally`. `vendor/bin/mago fmt && make stan` pass.

---

### Task 2: The counting rule — `SoulSummary` and `SoulTotals`

**Files:**
- Create: `app/Services/Souls/SoulSummary.php`, `app/Services/Souls/SoulTotals.php`

**Interfaces:**
- Consumes: `soul_tallies` table and `SoulTally` from Task 1.
- Produces:

```php
final readonly class SoulSummary
{
    /** @param array<int, array{total: int, named: int}> $byDecision keyed by PRFSoulDecisionType value; types with nothing recorded are absent */
    public function __construct(public int $total, public int $named, public array $byDecision) {}

    public static function combine(int $tally, int $named): int;          // max($tally, $named): the only copy of the rule

    /** @param iterable<array{decision_type: int, named: int, tally: int}> $rows one mission's rows, or rows already grouped per mission */
    public static function fromRows(iterable $rows): self;                // combine() per row, then sum; same type from two missions adds up

    /** @param Collection<int, Soul> $souls  @param Collection<int, SoulTally> $tallies */
    public static function fromLoaded(Collection $souls, Collection $tallies): self; // builds rows in memory, delegates to fromRows

    public function totalFor(PRFSoulDecisionType $type): int;             // 0 when absent

    /** @return array{total: int, named: int, by_decision: list<array{decision_type: int, label: string, total: int, named: int}>} */
    public function toArray(): array;
}

class SoulTotals
{
    public static function forMission(Mission $mission): SoulSummary;                       // any status
    /** @param Builder<Mission> $missions */
    public static function forMissions(Builder $missions): SoulSummary;                     // exactly the caller's missions
    /** @param Builder<Mission> $missions  @return Collection<int, SoulSummary> keyed by mission id; missions with nothing recorded are absent */
    public static function perMission(Builder $missions): Collection;
    public static function forServiced(?CarbonInterface $from = null, ?CarbonInterface $to = null): SoulSummary; // SERVICED, start_date within [from, to] when given
}
```

- [ ] **Step 1: `SoulSummary`.** Pure PHP, no queries. `fromRows` must apply `combine()` to each `(mission, decision_type)` row **before** summing, so mission A (tally 120, named 15) and mission B (no tally, named 5) give Salvation 125.
- [ ] **Step 2: `SoulTotals`.** All four methods go through one private query returning rows of `mission_id, decision_type, named, tally`. It does no `greatest()`; the rule stays in `SoulSummary`:

```sql
select mission_id, decision_type, sum(named) as named, sum(tally) as tally
from (
    select mission_id, decision_type, count(*) as named, 0 as tally
    from souls where deleted_at is null group by mission_id, decision_type
    union all
    select mission_id, decision_type, 0 as named, count as tally
    from soul_tallies where deleted_at is null
) rows
where mission_id in ( /* the caller's Mission builder, ->select('id') */ )
group by mission_id, decision_type
```

  Build it with the query builder (`DB::query()->fromSub(...)->whereIn('mission_id', $missions->select('missions.id'))`). The `Mission` builder carries the tenant and soft-delete scopes; never accept raw ids. `forServiced` builds `Mission::query()->where('status', PRFMissionStatus::SERVICED)` plus `whereBetween('start_date', …)` when dates are given.
- [ ] **Step 3: Check the five Review Focus conditions by reading the code** against lines 1, 2, 4 and 5 above, then `vendor/bin/mago fmt && make stan`.

---

### Task 3: API resource `v1/soul-tallies`

**Files:**
- Create: `app/Jobs/SoulTally/CreateJob.php`, `app/Jobs/SoulTally/UpdateJob.php`
- Create: `app/Http/Requests/SoulTally/CreateRequest.php`, `app/Http/Requests/SoulTally/UpdateRequest.php`, `app/Rules/SoulTally/UniqueDecisionForMission.php`
- Create: `app/Http/Resources/SoulTally/Resource.php`, `app/Http/Controllers/API/SoulTallyController.php`
- Modify: `routes/api/v1.php` (new group directly after the `v1/souls` group at line 229)
- Modify: `app/Http/Resources/Mission/Resource.php`

**Interfaces:**
- Consumes: `SoulTally`, `named_souls_count`, `SoulSummary::combine()`, `SoulSummary::fromLoaded()`.
- Produces: `CreateJob(array $data): SoulTally`, `UpdateJob(array $data, string $ulid): SoulTally`; routes `api.soul-tallies.{index,show,store,update,destroy}`; Mission resource key `souls_summary`.

- [ ] **Step 1: Jobs.** Copy `app/Jobs/Department/`. `CreateJob` resolves `mission_ulid => Mission::class` with `ResolvesULIDs`. `UpdateJob` updates only `count` and `notes`.
- [ ] **Step 2: Requests.** Authorize with `SoulTally::permission('create')` / `('edit')`.
  - Create: `mission_ulid` `['required', 'string', 'exists:missions,ulid']`; `decision_type` `['required', 'integer', Rule::in(PRFSoulDecisionType::getValues()), new UniqueDecisionForMission($this->string('mission_ulid')->toString())]`; `count` `['required', 'integer', 'min:1']`; `notes` `['nullable', 'string']`.
  - Update: `count` `['sometimes', 'required', 'integer', 'min:1']`, `notes` `['nullable', 'string']`. Mission and decision type cannot be changed; delete and re-create instead.
  - `UniqueDecisionForMission`: fails with "This mission already has a total for that decision type. Update it instead." when a non-trashed `SoulTally` exists for that mission and type. No check of `count` against named souls.
- [ ] **Step 3: Resource.** `entity => 'soul-tally'`, `ulid`, `decision_type => $this->decision_type?->value`, `count`, `named_count => (int) $this->named_souls_count`, `total => SoulSummary::combine($this->count, (int) $this->named_souls_count)`, `notes`, timestamps, `mission` via `whenLoaded` with the fully qualified Mission resource.
- [ ] **Step 4: Controller and routes.** Controller exactly as `DepartmentController`. Route group `'prefix' => 'v1/soul-tallies'`, `'as' => 'api.soul-tallies.'` with index, show, store, update (`Route::match(['put', 'patch'], '/{ulid}', …)`) and destroy, each named.
- [ ] **Step 5: Mission resource.** Add, with no query:

```php
'soul_tallies' => \App\Http\Resources\SoulTally\Resource::collection($this->whenLoaded('soulTallies')),
'souls_summary' => $this->when(
    $this->relationLoaded('souls') && $this->relationLoaded('soulTallies'),
    fn () => SoulSummary::fromLoaded($this->souls, $this->soulTallies)->toArray(),
),
```

  The apps get a mission's totals with `?include=souls,soulTallies`.
- [ ] **Step 6: Verify.** `php artisan route:list --name=api.soul-tallies` shows five routes. `make test-file FILE=tests/Feature/Api/AuthorizationTest.php` and `make test-file FILE=tests/Feature/Api/ValidationTest.php` pass (they pick the new routes up automatically). `vendor/bin/mago fmt && make stan`.

---

### Task 4: Move every reported figure onto `SoulTotals`

**Files (modify):**
- `app/Services/Finance/ImpactSummaryService.php:30-45`
- `app/Filament/Widgets/StatsOverview.php:38`
- `app/Filament/Widgets/SoulsDecisionsChart.php:28-50`
- `app/Filament/Resources/Souls/SoulResource.php:63-78`
- `app/Jobs/MemberEngagement/GetEngagementJob.php:196-250`
- `app/Services/MissionCompletionService.php:129-137`
- `app/Jobs/Mission/CreateCohortJob.php:25`
- `app/Services/AI/Context/MissionSummaryContext.php:145-228`
- `app/AI/Prompts/SocialMediaCaptionsPrompt.php:30`, `app/Jobs/Mission/SendToSocialMediaJob.php:262,360`
- `resources/views/prf/reports/{mission,mission-pdf,mission-executive-summaries}.blade.php` and whatever passes them soul counts

**Interfaces:**
- Consumes: Task 2's `SoulTotals` and `SoulSummary` only.

- [ ] **Step 1: Across-mission figures (serviced only, by `start_date`).**
  - `ImpactSummaryService`: replace the `Soul` query with `SoulTotals::forMissions(clone $missions)`; `souls` is `->total`, `decisions` is label => total from `byDecision`.
  - `StatsOverview`: `SoulTotals::forServiced(now()->startOfYear(), now()->endOfYear())->total`.
  - `SoulsDecisionsChart`: one `forServiced($month->copy()->startOfMonth(), $month->copy()->endOfMonth())` per month; Salvation and Rededication from `totalFor()`, Other is `total` minus those two.
  - `SoulResource::getNavigationBadge()`: `SoulTotals::forServiced()->total`.
  - `GetEngagementJob::calculateImpactStats()`: build a `Mission` builder for the member's approved subscriptions' missions with status `SERVICED` and, when `$year` is given, `whereYear('start_date', $year)`; `souls_touched` from `forMissions()`, decision breakdown from `byDecision`, top mission from `perMission()`. Keep the returned array's keys unchanged.
  - `MissionSummaryContext` past-missions block (lines 215-228): replace `withCount('souls')` figures with `perMission()` totals.
- [ ] **Step 2: Single-mission figures (any status).**
  - `MissionCompletionService`: `$summary = SoulTotals::forMission($mission)`; pass when `total >= 1`; description `"{$summary->total} soul(s) recorded ({$summary->named} named)"`; `count` is `total`.
  - `CreateCohortJob`: `SoulTotals::forMission($mission)->total > 0`.
  - `MissionSummaryContext::souls()`: `total` and `by_decision` from `forMission()`; keep the per-class-group breakdown on named souls and rename its key to make that plain (e.g. `named_by_class_group`); adjust `ExecutiveSummaryPrompt` wording to match the key.
  - `SocialMediaCaptionsPrompt` and `SendToSocialMediaJob`: `souls_count` from `forMission()->total`.
  - Mission report views: pass a `SoulSummary` from the code that renders them and print `total`; lists of names stay as they are.
- [ ] **Step 3: Sweep.** `grep -rnE "souls(\(\))?->count\(|Soul::.*count\(|withCount\(.*souls|souls_count" app resources/views` must return only: `SoulsRelationManager` (handled in Task 5), `SoulExporter`, and code that lists named people. Move anything else.
- [ ] **Step 4: Verify.** `make test-file FILE=tests/Feature/Jobs/ReportSummary/MissionExecutiveSummaryTest.php`, `make test-file FILE=tests/Feature/Finance` and `make test-file FILE=tests/Feature/Api/MissionTest.php` pass (update an assertion only where it pinned the renamed class-group key). `vendor/bin/mago fmt && make stan`.

---

### Task 5: "Record totals" in the mission's Souls tab

**Files:**
- Create: `app/Jobs/SoulTally/RecordJob.php`
- Modify: `app/Filament/Resources/Missions/RelationManagers/SoulsRelationManager.php` (badge at 51-63, `headerActions` at 233)

**Interfaces:**
- Consumes: `SoulTotals::forMission()`, `CreateJob`, `UpdateJob`, `Mission::soulTallies()`.
- Produces: `RecordJob(Mission $mission, array $counts)` where `$counts` is `array<int, int|null>` keyed by `PRFSoulDecisionType` value; `handle(): void`.

- [ ] **Step 1: `RecordJob`.** Sync job (`Dispatchable`), one `DB::transaction()`. For each decision type in `$counts`: a positive number with no live tally dispatches `CreateJob`; a positive number with a live tally dispatches `UpdateJob` when it differs; `null` or `0` with a live tally loads the model and calls `$tally->delete()`. Types absent from `$counts` are left alone.
- [ ] **Step 2: Header action.** Before `CreateAction` add `Action::make('record_totals')` labelled "Record totals", visible with `userCan(SoulTally::permission('create'))`. Form: one `TextInput::make("counts.{$type->value}")->numeric()->integer()->minValue(0)` per `PRFSoulDecisionType` case, labelled with `getLabel()`, helper text "Total for this mission, including the people already named." Fill from the mission's live tallies. Action: `RecordJob::dispatchSync($this->getOwnerRecord(), $data['counts'])`.
- [ ] **Step 3: Summary line and badge.** Table description (or `->heading`'s description) built from `SoulTotals::forMission()`: `Salvation 120 (15 named) · Rededication 30 (0 named) · Total 150`, listing only types present. `getBadge()` and `getBadgeColor()` use `forMission()->total`.
- [ ] **Step 4: Verify in the panel.** On a mission with 15 named Salvation souls, record Salvation 120: the summary reads `Salvation 120 (15 named) · Total 120` and the tab badge reads 120. Clear the field and save: the summary returns to `Salvation 15 (15 named) · Total 15`. Record it again: it saves (Review Focus 3). `vendor/bin/mago fmt && make stan`, then `make test`.

---

## Tests for the owner to write

From the spec, with the Review Focus lines included:

- **`tests/Unit/Souls/SoulSummaryTest.php`:** tally only; names only; tally above names; names above tally (count 10, 15 named gives 15); several decision types; named type with no tally (120 + 5 = 125); two missions summed per mission before adding.
- **`tests/Feature/Missions/SoulTotalsTest.php`:** soft-deleted tally and soft-deleted souls ignored; non-serviced and soft-deleted missions left out of `forServiced`; date window by `start_date`; another tenant's souls and tallies never counted.
- **`tests/Feature/Api/SoulTallyTest.php`** (Department template): CRUD; `named_count` and `total` in the response; duplicate mission and decision type is 422; re-create after delete succeeds; count below named count is accepted; `souls_summary` on a mission with `?include=souls,soulTallies`.
- **One test per reporting site** showing the tally is included: impact summary, stats overview, completion checklist, cohort creation.
- **`RecordJob`:** creates, updates, deletes on clear, leaves absent types alone.
