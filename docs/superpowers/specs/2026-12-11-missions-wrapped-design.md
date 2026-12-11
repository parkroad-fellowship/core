# Missions Wrapped: a member's year on the field

Date: 2026-12-11
Status: awaiting approval

## Intent

Every year a member can look at their impact through `GET /v1/members/{ulid}/engagement`
(`MemberController::getEngagement` → `GetEngagementJob`). It returns a handful of counts.

The product owner wants this to become a proper **Missions Wrapped**, for three reasons, in their words:

1. A member should be encouraged that **their time mattered**.
2. Those who serve in mission organisations can use it as an **impact story for fundraising**.
3. Everyone should leave **energized for the next year**.

## Decided with the product owner

- The story reaches supporters **both** ways: richer numbers the mobile apps draw as cards, **and** a
  shareable piece produced by the API (a PDF and a public link).
- Build order: a Wrapped as its own record, created on demand (phase 1 and 2), then a yearly release
  to every participating member with a notification (phase 3).
- A Wrapped is **frozen the moment it is made**. A newer one is a new version with its own link; the
  old link keeps its old numbers.
- A member sees and creates **only their own**. Seeing other members' needs a separate permission,
  held by super admin, chairperson and missions secretary.

## Goals

- One definition of "the year" for every mission figure, so no two numbers on a Wrapped disagree.
- Personal figures that show what the member gave (time, travel, roles, team).
- Team figures a supporter can trust (decisions, schools, students), worded as shared outcomes.
- A forward-looking part (growth against the member's own previous year, badges, what's next).
- A frozen, shareable version: PDF and public page that never change after they are made.
- The existing `engagement` endpoint keeps its response shape; released apps must not break.

## Non-goals

- No change to how missions, subscriptions, souls or tallies are recorded.
- No leaderboard and no ranking of members against each other.
- No image rendering on the server. The apps draw their own cards from the numbers.
- No Filament screens in this work beyond what falls out for free (none are required).
- No Wrapped for tenants as a whole (the fellowship's year). Only per member.

## Anti-goals

- A member must never be told they are "below average". Comparison is only with their own past.
- A supporter-facing figure must never claim a team result as one person's ("you won 214 souls").
- The public page must never expose a student's name, a teammate's name, or free-text notes.
- A shared link must never show different numbers on a later visit. A completed Wrapped is never
  recomputed.
- The public page must never run tenant queries for an anonymous visitor beyond loading the one
  Wrapped record.

## Approaches considered

1. **Grow `GetEngagementJob` in place and bolt on a PDF.** Quickest start. Rejected: the job is 500
   lines of live calculation, its year filters disagree with each other, and nothing is frozen, so a
   supporter's link would drift.
2. **A Wrapped as its own record, created on demand (chosen, first).** A `MissionWrapped` row
   stores the figures computed for a member and a year at one moment. A stats service made of small section calculators
   does the arithmetic. A queued job builds the PDF; a signed link shows the stored figures. Mirrors
   `FinancialReport`.
3. **Release to everyone at once (chosen, last).** A scheduled command creates every participating
   member's Wrapped and notifies them. It is a thin layer on top of 2, so it ships after it.

The product owner picked 2 followed by 3.

## Design

### The year rule

A mission belongs to a member's year when **all** of these hold:

- the member has an `APPROVED` subscription to it,
- the mission's status is `SERVICED`,
- the mission's `start_date` falls in that calendar year.

Every mission figure below is computed over exactly this set ("the member's missions"). This is the
rule `GetEngagementJob::calculateImpactStats()` already uses after the soul tallies work; it now
applies everywhere. Subscription `created_at` is no longer used for anything.

The year is the calendar year, in the app timezone. (My call. The codebase also has `SpiritualYear`
and `SchoolTerm`; the product owner spoke of "every year" and the existing endpoint takes a calendar
`year`.)

### The figures

Grouped by the aim they serve. Each group is one section calculator and one key in the stored data.

**`field` — your time mattered (personal)**

| Figure | How |
|---|---|
| `missions_count` | size of the member's missions |
| `days_on_field` | sum over missions of `start_date`→`end_date` inclusive days |
| `sessions_facilitated` | `MissionSession` rows on those missions with `facilitator_id` = member |
| `hours_facilitating` | sum of `ends_at - starts_at` over those sessions, rounded to one decimal |
| `roles` | count per `PRFMissionRole` from the subscriptions: `[{role, label, count}]` |
| `first_mission` | earliest by `start_date`: `{ulid, school, date}` |
| `busiest_month` | month number with most missions, with its count |
| `longest_streak` | longest run of consecutive calendar months with at least one mission |
| `favourite_mission_type` | most frequent `MissionType`: `{ulid, name, count}` |

`longest_streak` replaces the old "within 90 days" streak, which was hard to explain. (My call.)

**`reach` — where you went (personal + team)**

| Figure | How |
|---|---|
| `schools_count` | distinct `school_id` |
| `schools` | `[{ulid, name, missions_count}]`, most visited first |
| `students_reached` | sum of `total_students` over the **distinct** schools |
| `new_schools_count` | schools the member had no mission at in any earlier year |
| `kilometres_travelled` | round trips: 2 × school distance per mission, when the distance is known |

`School.distance` is a display string today. The builder should check its format; if it cannot be
read as kilometres reliably, leave `kilometres_travelled` as `null` rather than guess, and say so in
the plan. (Left to the builder.)

**`impact` — what the missions achieved (team)**

All soul figures come from `SoulTotals` over the member's missions. Nothing counts souls any other way.

| Figure | How |
|---|---|
| `decisions_total` | `SoulTotals::forMissions(...)->total` |
| `decisions_by_type` | `[{type, label, count}]` per `PRFSoulDecisionType` |
| `standout_mission` | highest total from `SoulTotals::perMission`: `{ulid, school, theme, date, decisions}` |

These are team outcomes. Field names say "decisions", not "souls won", and every piece of copy in
the PDF and public page uses the form "on the missions you served, N students made a decision".

**`team` — who you served with (personal, in-app only)**

| Figure | How |
|---|---|
| `teammates_count` | distinct other members with an approved subscription on the member's missions |
| `top_teammates` | up to three: `[{ulid, name, missions_together}]` |

This section is never shown on the PDF or public page.

**`beyond` — beyond the field (in-app only)**

The existing learning, prayer and event figures, kept as they are but filtered to the year by their
own dates (`completed_at` for lessons, `created_at` for prayer responses and event subscriptions,
as today). Not shown to supporters.

**`growth` — energized for next year**

| Figure | How |
|---|---|
| `previous_year` | `missions_count`, `days_on_field`, `schools_count`, `decisions_total` for year − 1 |
| `changes` | the difference for each of those four, only present when the previous year had missions |
| `badges` | `[{key, name, description}]`, thresholds evaluated on this year's figures |
| `lifetime` | all-time `missions_count`, `schools_count`, `decisions_total`, and year of first mission |
| `upcoming_missions_count` | open missions next on the calendar the member could still join (live only, never stored) |

Badges keep today's six, with thresholds moved to `config/prf/wrapped.php`. `earned_at` is dropped:
it was always "now". A member in their first year gets no `changes`, and a "First year on the field"
badge instead. (My calls.)

### Where the arithmetic lives

`App\Services\Wrapped\WrappedStats` with one method, `for(Member $member, int $year): WrappedData`.
It builds the member's missions query once and hands it to section calculators in
`App\Services\Wrapped\Sections\` (`FieldSection`, `ReachSection`, `ImpactSection`, `TeamSection`,
`BeyondSection`, `GrowthSection`). Each returns a small readonly value object with `toArray()`.
`WrappedData` holds them and has `toArray()` and `fromArray()` so the stored JSON round-trips.

Calculators only read. They use Eloquent and aggregates, not loaded collections, so a member with
hundreds of missions does not load hundreds of models.

### The existing endpoint

`GET /v1/members/{ulid}/engagement` keeps its route, name and response keys. `GetEngagementJob` is
rewritten as a thin adapter that asks `WrappedStats` and maps to the old shape. Visible changes:

- `mission_stats` counts now follow the year rule, so they agree with `impact_stats`. `total_missions`
  remains "all subscriptions in the year" (by mission date) so `completion_rate` still means something.
- The endpoint gets a `GetEngagementRequest` that authorizes: the member's own user, or anyone with
  `MissionWrapped::permission('viewAll')` (see Permissions). Today it has no check at all.

Kept exactly as today, because released apps may read them (my call): `mission_streak` with its
90-day rule, and the optional `badges` (with `icon` and `earned_at`) and `comparative_stats` blocks.
Their code stays in the adapter, marked deprecated. None of them appears in the new Wrapped.

With no `year`, it stays all-time as today.

### The Wrapped record

New tenant table `mission_wrappeds`, model `MissionWrapped`:

| Column | Notes |
|---|---|
| `id`, `ulid`, `tenant_id`, timestamps, soft deletes | standard |
| `member_id` | foreign key |
| `year` | small integer |
| `status` | `PRFProcessingStatus` |
| `data` | JSON, the frozen `WrappedData` |
| `narrative` | nullable text, the AI-written paragraph |
| `file_path` | nullable, the PDF |
| `error`, `completed_at`, `requested_by` | as `FinancialReport` |

**Rows are versions and are never recomputed.** Once a row is `COMPLETED`, its `data`, `narrative`
and file never change. A member may have several rows for the same year; the newest completed one
is "the latest". Each row has its own ULID and therefore its own public link.

Creating while a row for the same member and year is still `PENDING` or `PROCESSING` returns that
row instead of starting another. A `FAILED` row is left as it is; creating again starts a new one.

Deleting a row soft-deletes it and its public link stops working for good. Nothing restores it.

`data` also records `computed_at`, so the page can say "missions up to 1 December 2026", and the
member's name as it was then.

### Permissions

Entity: `mission wrapped`.

- `member` role: `viewAny`, `view`, `create`, `delete`. The policy limits all four to Wrappeds of the
  user's own member.
- A custom action `viewAll` (`MissionWrapped::permission('viewAll')`) lifts that limit for viewing
  and creating. It goes to `super admin`, `chairperson` and `missions secretary`, along with the
  seven CRUD permissions for `super admin`.

`Member::permission('view')` is **not** used for any of this: every member already holds it.

`MissionWrappedPolicy` extends `BasePolicy` and adds the ownership check. The index is scoped to the
caller's own member unless they hold `viewAll`.

### API

Inside the protected v1 group, prefix `v1/mission-wrappeds`, names `api.mission-wrappeds.*`:

| Route | Behaviour |
|---|---|
| `GET /` | index; filters `member_ulid`, `year`, `status`; default sort newest first. Scoped to own member without `viewAll` |
| `POST /` | `CreateRequest`: `year` (required, integer, not in the future), `member_ulid` (optional, defaults to the caller's member; another member needs `viewAll`). Runs `MissionWrapped\CreateJob` and always answers with a new or in-flight version |
| `GET /{ulid}` | show |
| `DELETE /{ulid}` | soft delete; the public link stops working |

There is also a live preview that stores nothing, for the in-app cards during the year:

`GET /v1/members/{ulid}/wrapped?year=2026` → `WrappedStats` → `MissionWrapped\Resource` shape with
`status: null`, no links, and `upcoming_missions_count` filled. Same authorization as `engagement`.
It is a read on the member, like `engagement`, so it sits on `MemberController`. (My call: a second
read endpoint rather than making the apps create a record just to look.)

`MissionWrapped\Resource`: `entity: 'mission-wrapped'`, `ulid`, `year`, `status`, `member` (when
loaded), the six sections, `narrative`, `share_url` and `pdf_url` when ready, `computed_at`,
`completed_at`, timestamps.

A `CreateRequest` for a member with no serviced mission in that year fails validation with a clear
message (rule in `app/Rules/MissionWrapped/`).

### Jobs

- `MissionWrapped\CreateJob(array $data): MissionWrapped` — sync. Returns the in-flight row for
  member + year if there is one; otherwise creates a new `PENDING` row and dispatches `GenerateJob`.
  Takes an optional `with_narrative` (default true).
- `MissionWrapped\GenerateJob(MissionWrapped $wrapped)` — queued on `long`, unique per ulid, timeout
  under 600s. Computes `WrappedStats`, stores `data`, asks for the narrative when the tenant has AI
  configured (same skip-on-failure handling and no-double-pay check as `FinancialReport\GenerateJob`),
  renders the PDF, stores it, marks `COMPLETED`. `failed()` marks `FAILED` with the error.

Completion raises `MissionWrappedCompleted` from the model's observer (status moved to `COMPLETED`).
A queued listener `NotifyMemberOfWrapped` sends `MissionWrapped/MissionWrappedReadyNotification`
(mail plus FCM to the Missions app) to the member. Every completed version notifies, whether the
member made it or the yearly release did; a row completes only once, so nobody is notified twice
for the same version. (My call.)

### The narrative

`App\AI\Prompts\Summaries\WrappedNarrativePrompt`, a new `PRFReportSummaryKind::MISSION_WRAPPED`, a
new `PRFMorphType` case, and `MissionWrapped` implementing `HasAISummaryContext`, following
`FinancialReport`. The context given to the model is the **supporter-safe** subset only (field,
reach, impact, growth; no names of people). The prompt asks for one short paragraph in the third
person about the member's year, stating team outcomes as team outcomes, and inventing nothing that
is not in the figures. No AI configured, or any failure: `narrative` stays null and everything else
proceeds. A narrative is written once per version, from that version's figures, and never rewritten.

### The shareable piece

Two public routes in `routes/web.php`, both with `InitializeTenancyByPath`, `signed` (no expiry) and
a throttle, like `receipts.show`:

- `GET /wrapped/{tenant}/{ulid}` → an HTML page (Blade) for supporters.
- `GET /wrapped/{tenant}/{ulid}/pdf` → the stored PDF, inline.

Both 404 unless the Wrapped is `COMPLETED`. Both render only from the stored `data` and `narrative`,
plus the tenant's name and logo.

What the supporter version shows: the member's name, the year, the organisation; `field` (missions,
days, sessions, hours, roles), `reach` (schools by name, students reached, kilometres), `impact`
(decisions by type, standout mission by school name and date), `growth.lifetime`, and the narrative.

What it never shows: `team`, `beyond`, badges, year-on-year changes, any person's name other than
the member's.

The PDF view is `prf.wrapped.mission-wrapped-pdf`; the page is `prf.wrapped.show`. Visual design of
both is the builder's, following the look of the existing `prf/reports` PDFs and the tenant's brand
assets (`tenant_asset()`).

### Phase 3: the yearly release

- Command `prf:wrapped:release {--year=}` using `RunsForEachTenant`. For each member with at least
  one mission in the year under the year rule, it runs `MissionWrapped\CreateJob`, making a new
  version that counts missions up to that day. Year defaults to the current year.
- Scheduled in `routes/console.php` for 1 December, `withoutOverlapping()->onOneServer()`. (My call
  on the date; it lives in `config/prf/wrapped.php`.)
- Each member is notified through the normal completion notification.
- The release writes the narrative too, where the tenant has AI configured: one short paragraph per
  participating member, charged to the tenant's own key. A config switch
  (`prf.wrapped.release_with_narrative`, default on) turns it off. (My call.)
- There is no second run. A member who serves after 1 December makes a newer version themselves
  from the app; the live preview always shows them the up-to-date figures.

## Constraints

- All writes go through jobs; no query-level writes; the observer only maps the status change to the
  event (project rules).
- Eloquent and the query builder, no `DB::` facade, per `.ai/rules/appdatabaseroutes.md`.
- PHPStan level 10 without touching the baseline; Mago formatting.
- Tests run in Docker against Postgres with RLS. PDFs use `fakePDFRendering()`; AI uses the
  `laravel/ai` fakes.
- The public routes must call nothing that needs a signed API client
  (they are web routes, so `VerifyRequestSignature` does not apply).

## Testing

- **Each section calculator**: unit-style feature tests with factories. The year rule gets its own
  dataset: approved + serviced + in year counts; pending subscription, cancelled mission, and a
  mission in another year do not.
- **Engagement endpoint**: keeps its structure test (rewritten to build its own data instead of
  seeding the whole database), plus authorization: own member allowed, another member forbidden
  without permission.
- **`MissionWrapped` API**: the standard index/store/show/destroy file; creating twice gives two
  versions and the first one's data is unchanged; creating while one is in flight returns it; a
  member cannot see, create or delete another member's without `viewAll`; a member with no missions
  gets a validation error.
- **`GenerateJob`**: stores data, writes a file, completes; AI off leaves narrative null; AI failure
  still completes.
- **Public page and PDF**: valid signature shows it; tampered signature 403; not completed 404; the
  rendered page contains no teammate name.
- **Release command**: creates for participating members only, per tenant.

## Phases

1. **Stats**: `WrappedStats`, the sections, the engagement adapter and its authorization, the live
   `wrapped` preview endpoint.
2. **Record and sharing**: `MissionWrapped` model, API, jobs, narrative, PDF, public page, ready
   notification.
3. **Release**: the command and its 1 December schedule.

Each phase is shippable on its own.

## Left to the builder

- Reading `School.distance` as kilometres, or leaving the figure null.
- Exact badge thresholds beyond today's six (kept as they are unless the config says otherwise).
- The visual design of the PDF and public page.
- Whether `upcoming_missions_count` reuses `Mission::scopeUpcoming` plus the existing
  "unsubscribed" filter logic.
