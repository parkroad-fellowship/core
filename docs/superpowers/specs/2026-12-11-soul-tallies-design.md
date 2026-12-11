# Soul tallies: keying in how many people responded at a mission

Date: 2026-12-11
Status: awaiting approval

## Intent

After a mission, the team records who got born again. Today each person is one row in `souls`
(name, class group, decision type), and every figure in the system is a count of those rows.
When many people respond, the team cannot write down every name, so the mission is under-reported.

The team must be able to key in a number ("120 got born again") as well as, or instead of, names.

## Decided with the product owner

- The number keyed in is the **total** for the mission, and named people are **included** in it.
  120 keyed in with 15 names recorded means 120, not 135.
- The number is kept **per decision type** (`PRFSoulDecisionType`), so the existing breakdowns
  (Salvation, Rededication, …) keep working. "Born again" is the Salvation tally.
- Entering names one by one stays exactly as it is.

## Goals

- Record a total per decision type for a mission, from the admin panel and the API.
- Every figure that reports souls uses the same rule and therefore agrees with every other figure.

## Non-goals

- No class group on a tally. Named souls keep theirs; "most receptive class" is based on names only.
- No change to the follow-up list or the soul export. They list named people only.
- No change to how a named soul is created, edited or validated.

## Anti-goals

- A tally must never produce nameless rows in `souls`.
- Named people must never be counted twice (once as a row, once inside the tally).
- Two screens must never show different soul totals for the same mission or period.

## Approaches considered

1. **Nameless rows in `souls` with a quantity.** Rejected: the quantity would have to shrink each
   time a name is added, and blank rows would leak into follow-up and the export.
2. **One "total souls" number on the mission.** Simplest, but the unnamed people would have no
   decision type, which weakens the decisions chart and the treasurer's impact summary.
3. **A tally per mission per decision type (chosen).** A new small record. Costs a table, an API
   resource and an admin form, but keeps every breakdown intact. Chosen by the product owner.

## Design

### The counting rule

For one mission and one decision type:

```
total = max(tally count, number of named souls of that type)
```

A decision type with no tally is just its named count. A mission's total is the sum over decision
types. `souls.decision_type` is never null (it defaults to Salvation), so every named soul falls
under exactly one type.

The `max` covers the case where names keep being added after the number was keyed in: 120 keyed
in, 125 names later recorded, the total is 125. A tally lower than the named count is allowed and
is not a validation error.

### Data

New tenant table `soul_tallies`, model `SoulTally`, following the migration checklist in
`.ai/prf/architecture`:

| Column | Notes |
|---|---|
| `mission_id` | foreign key to `missions` |
| `decision_type` | `PRFSoulDecisionType` |
| `count` | unsigned integer, at least 1 |
| `notes` | nullable text |

At most one live tally per mission and decision type (partial unique index on
`mission_id, decision_type` where `deleted_at is null`).

`Mission` gains a `soulTallies()` relation and a `soulTallies` include.

### One place that counts

A single service (suggested: `App\Services\Souls\SoulTotals`) owns the rule. It answers:

- for one mission: total, named, and both per decision type;
- for a set of missions (a period, a member's missions, a school's past missions): total and
  per-decision totals, computed in the database, with the `max` applied **per mission and type**
  before summing.

Every site below stops counting `souls` rows itself and asks this service:

| Site | Today |
|---|---|
| `Filament\Widgets\StatsOverview` | `Soul` rows this year |
| `Filament\Widgets\SoulsDecisionsChart` | `Soul` rows per month and type |
| `Services\Finance\ImpactSummaryService` | `Soul` rows grouped by type for serviced missions |
| `Services\AI\Context\MissionSummaryContext` | `souls->count()`, by decision, and `withCount('souls')` for past missions |
| `AI\Prompts\SocialMediaCaptionsPrompt`, `Jobs\Mission\SendToSocialMediaJob` | `souls->count()` |
| `Jobs\MemberEngagement\GetEngagementJob` | `Soul` rows for the member's missions |
| `Services\MissionCompletionService` | `souls()->count()` |
| `Jobs\Mission\CreateCohortJob` | `souls()->count() > 0` |

The builder must grep for any remaining `souls` counts (exports, notifications, the mission PDF
and executive-summaries views, the relation-manager tab badge) and move those too.

The Souls navigation badge ("N souls won for Christ") is a reported figure and moves to the
all-time total from the service (builder's call, flagged for review).

Per-class-group figures in the executive summary context stay based on named souls and are
labelled as such, next to the full totals.

### Which missions count (decided by the product owner)

Every figure across missions (dashboard stats and chart, impact summary, member engagement, the
navigation badge, past-mission comparisons) counts **Serviced missions only** and excludes
soft-deleted missions. This is the impact summary's existing rule, now applied everywhere. Effect:
souls on a mission not yet marked serviced do not appear on the dashboard until it is.

Figures about one mission (its Souls tab, the completion checklist, the cohort check, its
`souls_summary`, its executive summary and captions) show that mission's total whatever its
status, because they are used before and while it is being marked serviced.

### Which period a soul belongs to (builder's call, flagged for review)

The dashboard widgets and member engagement stats currently date a soul by the row's
`created_at`. The impact summary dates it by the mission's `start_date`. Because the rule
combines a tally and names per mission, both must be dated the same way, so **all period figures
move to the mission's `start_date`**. Effect: a soul keyed in during January for a December
mission moves from January to December on the dashboard chart.

### API

A plain CRUD resource for the mobile apps, built from the nearest sibling (Department):

- `v1/soul-tallies`, names `api.soul-tallies.*`: index, show, store, update, destroy.
- Payload: `mission_ulid`, `decision_type`, `count` (integer, min 1), `notes`.
- A second tally for the same mission and decision type is a 422; the app updates the existing one.
- Filter by `mission_ulid` and `decision_type`.
- The resource returns `count`, `named_count` and `total` (the rule applied), so the apps never
  re-implement the rule. No query inside the resource: the controller's query supplies
  `named_count`.
- Writes go through `SoulTally\CreateJob` and `SoulTally\UpdateJob`.
- **Mission totals (builder's call, flagged for review).** A tally only exists for types someone
  keyed a number for, so summing tallies is not the mission total. The Mission resource therefore
  returns a `souls_summary` from the counting service: overall `total` and `named`, plus both per
  decision type. It is supplied by the controller's query or an explicit include, never queried
  inside the resource. The apps read mission totals from there.
- Permissions: the seven CRUD permissions for `SoulTally`, given to every role in
  `config/prf/roles.php` in the same measure that role has them for `Soul`. Policy is the
  `BasePolicy` one-liner.

### Admin panel

In the mission's Souls tab (`SoulsRelationManager`):

```
Souls
  Salvation 120 (15 named) · Rededication 30 (0 named) · Total 150      [Record totals] [New soul]

  Name            Class     Decision      …
  Jane Wanjiru    Form 2    Salvation
  …
```

"Record totals" opens a small form with one number field per decision type, prefilled with the
current tallies. Saving creates, updates or deletes (when a field is cleared) the tallies through
the same jobs as the API. The named-soul table and "New soul" are unchanged.

The mission completion checklist reads "150 soul(s) recorded (15 named)".

### Side effects

None new. No domain event, notification or queued work. `SoulTally` uses `LogsActivity` so
changes to a reported number are auditable.

### Tests

- Unit tests for the counting rule: tally only, names only, tally above names, names above tally,
  several decision types, soft-deleted tally and soft-deleted souls ignored, a period spanning
  several missions, non-serviced and soft-deleted missions left out of period figures.
- `tests/Feature/Api/SoulTallyTest.php` from the Department template, including the duplicate
  mission and decision type case.
- One test per changed reporting site proving it now includes the tally (impact summary, stats
  overview, completion checklist, cohort creation at minimum).

## Left to the builder

- Class, method and file names not fixed above.
- The exact SQL for set-based totals.
- Layout details of the summary line and the "Record totals" form.
