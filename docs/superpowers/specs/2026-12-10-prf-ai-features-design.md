# PRF AI features on Azure Foundry — design

Status: draft for approval · 2026-12-10

## Intent

PRF's AI runs on the fellowship's own Azure Foundry account (`prf-core-foundry`). That way it is paid for by the Azure subscription and kept under the project's $150/month cap. The cap includes a $50 AI budget, and an automation switches Foundry and Speech off when a cap is reached and back on at 00:10 UTC on the 1st. Four capabilities sit on this:

1. **Dressing and activity suggestions** for missions (and events), driven by the weather forecast and PRF's dress code.
2. **Report summaries of every kind**: missions, events, finance reports, transcripts, and the governance reports the constitution requires (Report of the Executive Committee to the AGM, desk reports for committee meetings).
3. **Audio transcription that is accurate and shareable**: mission sessions, mission questions and event recordings become clean transcripts with stable links.
4. **Leadership insights**: leaders ask questions of the system's data and get the insights they need **to carry out their duties under the PRF Constitution** (Revised 2017, Articles 5–8 and 11–12). The questions are asked on the `/admin` dashboard, which should become more interactive, and from the PRF Leadership app.

## Goals

- Every AI call goes through `laravel/ai` to Foundry, using `AIServiceInterface`, the per-tenant `ai.*` settings and per-feature model overrides (`ai.models.{feature}`).
- Prompts live in `app/AI/Prompts/`, as the project rules require, and features that need structured data use structured output.
- Transcripts are correct (no duplicated text), handle Kenyan English and Swahili, separate speakers, and have links that don't expire.
- Leaders get exact numbers, limited to what their role may see, with a visible "Based on …" line built from the data actually queried.
- The dashboard panel and the mobile app share one assistant and one conversation history.

## Non-goals (v1)

- `laravel/converse`. It's left out because its web chat targets Inertia React/Vue (the dashboard is Filament/Livewire), it documents no API for mobile clients, and it has no tenancy model. It is the natural way to add a Slack or Telegram channel later.
- Vector embeddings and semantic search. pgvector isn't available in the Postgres 19 accessory image; adding it means an image change. Postgres full-text search (`pg_trgm` is available) covers v1.
- Model-written SQL against the database (approach C, rejected).
- Any AI action that writes: insights never approve, edit or send anything.
- Moving transcription to Foundry. Foundry in South Africa North offers only `whisper` 001, with no batch or diarization, so transcription stays on Azure Speech.

## Anti-goals (failure even if it "works")

- A number in an insight answer that the tools didn't return. Numbers come from tools; the model only explains them.
- A leader seeing data their role can't see in `/admin`, or one tenant's data or conversation history showing up in another tenant.
- Pastoral free text (prayer requests, individual soul decisions, member contact details) sent to the model without leadership agreeing to it.
- Silent failure when the cost guard has switched Foundry off: the user must be told AI is paused until the 1st.

## Constraints

- Laravel 13, `laravel/ai` 1.6, Filament 5, stancl/tenancy with Postgres RLS. Users are central and can belong to several tenants. The project rules in `AGENTS.md` apply: jobs for writes, CRUD resources per model, ULIDs, `Model::permission()`, acronyms in capitals, Mago and PHPStan level 10, and tests in Docker.
- Deployments in Foundry, through Terraform (`manifests/terraform/main.tf`, `foundry_deployments`):
  - `gpt-5.4-mini` is the default for weather, captions and summaries;
  - `gpt-5.4` is the tenant setting `ai.models.leadership_insights`.
- Requests through Cloudflare time out at 100 s, the queue `retry_after` is 660 s, and `#[Timeout]` must stay under 600.
- Expected AI spend is about $1–5/month for features 1–3 and $10–25/month for insights at about 200 questions a month. The AI budget is $50.

## Approaches considered (for insights)

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | One `laravel/ai` agent with curated, read-only, permission-checked tools, plus our own chat (a Livewire panel and REST resources) | Only answers what the tools cover; new question types need a new tool. In return the numbers are exact, permissions hold, the cost is low and the sources can be verified. |
| B | A plus Converse for the chat UI | Streaming and approval UX come built in, but it needs a React island inside Filament, mobile endpoints built by hand anyway, tenancy wired by hand and a new dependency. |
| C | The model writes SQL on a read-only database login | Answers anything, but the numbers can be quietly wrong, desk permissions are bypassed (the database separates only tenants) and answers are hard to verify. |

The user picked **A**. Features 1–3 are the same under every approach.

## Design

### Shared AI foundation

- `AIPrompt` classes per feature in `app/AI/Prompts/`:
  - `WeatherRecommendationsPrompt`
  - `ExecutiveSummaryPrompt`
  - `SocialMediaCaptionsPrompt`
  - `LeadershipInsightsPrompt`

  Their wording moves over from the jobs unchanged except where the work items below change it.
- Structured output where a job reads fields back. Weather uses `dressing[]`, `activities[]` and `day` per day; the summary uses sections. JSON-in-text parsing goes away.
- **A "paused" state.** When the cost guard has switched public access off, Foundry and Speech calls fail with 403 or a network error.
  - Both tenants use PRF's own `prf-core-foundry`, and the $50 AI budget is shared. Per-tenant AI spending limits are out of scope while there are two tenants.
  - **My call:** report "paused" only when the error is Azure's public-access-disabled 403 **and** the tenant's `ai.endpoint` is PRF's Foundry. Any other auth failure is reported as "AI misconfigured". This way a tenant that brings its own provider never sees a false "budget reached".
  - The service layer maps this to a new `AIUnavailableException` (paused) next to `IntegrationNotConfiguredException`.
  - Queued jobs log it and release themselves until the 1st, or skip; the builder picks.
  - The insights UI shows "AI is paused until {date}: monthly budget reached."

### 1. Dressing and activity suggestions

This already exists for missions and events (`GenerateWeatherRecommendationsJob` ×2). The work is:
- moving the prompt into `WeatherRecommendationsPrompt`;
- switching to structured output;
- reusing one prompt for both missions and events;
- sending the PRF dress code (Section H) as a constant, not an inline string.

Behaviour and when it runs are unchanged.

### 2. Report summaries (all kinds)

#### One summary model for every kind of report

A new tenant model `ReportSummary` stores every AI summary. It is polymorphic (`summarizable`) and holds:
- `kind` (`PRFReportSummaryKind`);
- `status` (pending, ready, failed);
- `content` (markdown) and `sections` (JSON from structured output);
- `model` and `prompt_version`;
- `usage` (tokens).

One queued job, `ReportSummary\GenerateJob` (queue `long`), loads the summarizable, asks it for a compact context, and runs the matching prompt. Each summarizable implements `HasAISummaryContext::summaryContext(): array`, so data gathering stays plain PHP and can be tested on its own. The prompt classes are one per kind in `app/AI/Prompts/Summaries/`.

| Kind | Source | When | Model |
|---|---|---|---|
| Mission executive summary | `Mission` (replaces today's 589-line job) | the mission is serviced, plus regenerate on demand | mini |
| Event report | `PRFEvent`: attendance, participants, speakers, recordings' transcripts | the event ends, plus on demand | mini |
| Session or recording summary | `Transcript` | the transcript succeeds | mini |
| Finance report narrative | `FinancialReport` (cashbook, monthly accountability, income distribution, impact summary) | `GenerateJob` finishes; the narrative goes into the PDF and email | mini |
| Desk report | `LeadershipReport` (desk, period): what the desk did since the last committee meeting, from its own data | created by the desk before an Executive Committee meeting (Art. 6a: at least every 2 months) | mini |
| Report of the Executive Committee (AGM) | `LeadershipReport` (type AGM, financial year), assembled from each desk's year, plus the audited-accounts figures (Art. 8b, 11) | created by the Organising Secretary or Chairperson ahead of the AGM (by 31 March) | gpt-5.4 |

`LeadershipReport` is a new CRUD model:
- type: desk or AGM; desk; period; status: draft or final;
- the generated summary, with human edits stored separately.

Producing a report means creating a `LeadershipReport`, following the project's CRUD-per-model rule. The AI writes a **draft**: the office bearer edits it and marks it final, and the AI never finalizes it.

A summary is regenerated by creating a new `ReportSummary`, which keeps the history. The API exposes summaries as an include on each summarizable resource, plus `v1/leadership-reports`.

### 3. Transcription

These are the current defects, each to be fixed:

| Defect | Fix |
|---|---|
| Locale fixed at `en-US`; Swahili not considered | Candidate locales `en-KE`, `sw-KE`, `en-US`, `en-GB` (check that batch language ID accepts `sw-KE`) |
| Every `nBest` alternative is concatenated, so text is duplicated | Use `combinedRecognizedPhrases[0].display`, or `nBest[0]` per phrase |
| No speaker separation | `diarizationEnabled: true`; store phrases with speaker and offset |
| Polling stops on `NotStarted` | Keep polling while NotStarted or Running, with a cap (for example 6 h), then mark it failed |
| `transcription_content_url` is an Azure link that expires | Store the transcript as a text/JSON media file on the transcriptable (own storage) and serve it through our signed URL |
| The ffmpeg temp files are never cleaned up | Delete them in a `finally` block |

**"Prepare links"** means each transcript gets:
- a stable link to the processed audio (the existing media) and to the transcript file, both served through the media pipeline (`media.parkroadfellowship.org` or signed routes for private collections);
- the links exposed on the `Transcript` API resource and in Filament, plus a "Copy share link" action.

(Assumption, to be confirmed.)

**Existing transcripts (my call).** Production has 13 transcripts (Jan–Jul 2026), all with the duplicated text and Azure links that expire. A one-off command `prf:transcripts:reprocess` sends their stored processed audio through the fixed pipeline. It costs a few dollars of Speech, and afterwards there is a single transcript format, so the API and Filament don't need to handle old and new side by side.

An optional AI step, `TranscriptCleanupPrompt` on mini, adds punctuation, speaker labels and a 3-line summary. Its output is stored alongside the raw transcript, never in place of it.

### 4. Leadership insights

#### The assistant

`App\AI\Agents\LeadershipInsightsAgent`:
- a `laravel/ai` agent using `RemembersConversations`;
- model from `ai.models.leadership_insights` (gpt-5.4);
- `#[MaxSteps(8)]`.

It receives the acting `User`; it never calls `Auth::`.

#### Grounded in the constitution

- The tenant uploads its governing document (the PRF Constitution) in App Settings (`organization.constitution`, stored as media).
- Its text goes into the agent's instructions, about 4k tokens. Every turn also gets the asker's office and that office's duties.
- That lets the assistant frame answers around the office's mandate, for example: *"As Follow-up Secretary you're responsible for those saved during missions (Art. 5g). 14 decisions from last term have had no follow-up contact."*

#### What each office sees

**The assistant sees exactly what the office can see in `/admin`, no more.** Every tool checks the actor's existing permissions for its area, so the constitution's division of duties (already mirrored in `config/prf/roles.php`) decides what's in scope.

Seven of the ten offices exist as roles. The two assistant offices take over their principal's duties (Art. 5f, 5j) and use the principal's role.

| Office (Art. 5) | Duties that drive its insights | Main tools |
|---|---|---|
| Chairperson | coordinates all activities, accountable to the fellowship, spokesperson, reaches potential members | all |
| Vice Chairperson | deputises; visitors; members' financial and welfare needs | all; `MemberStats`, `EventStats` |
| Organising Secretary | members register, applications, meetings and minutes, correspondence | `MemberStats`, `MembershipCompliance`, `SearchRecords` |
| Treasurer | receipts, disbursements, books, auditor's statements | `GivingStats`, `SpendingStats`, `FinanceCompliance` |
| Missions Secretary (and assistant) | outreach ministry, special needs in schools, outreach finance | `MissionStats`, `SchoolCoverage`, `MissionerActivity`, `SpendingStats` (missions desk) |
| Follow-up Secretary | those saved during missions, keeping in touch with them, camps | `OutreachOutcomes` **with names and contact**, `FollowUpStatus` |
| Prayer Secretary (and assistant) | prayer, weekly meetings, Bible studies, retreats | `PrayerStats`, `EventStats`, `CourseStats` |
| Music Secretary | singing ministry, talents, youth programmes | `MemberStats` (talents, departments), `EventStats` |

#### The tools

These are read-only and permission-checked. Each tool:
- takes the actor;
- checks `$actor->can(Model::permission('viewAny'))` for its area, and returns "not permitted" when that fails;
- runs a fixed query inside the tenant;
- returns a small payload plus a `source` descriptor (area, filters, date range).

| Tool | Answers |
|---|---|
| `MissionStats` | missions by status, type, region, term or date; served vs cancelled |
| `SchoolCoverage` | schools reached, last visit, schools not visited in N months, ground suggestions |
| `OutreachOutcomes` | souls and decisions by mission, region and period; with `view soul` permission, the people themselves |
| `FollowUpStatus` | decisions without follow-up contact, follow-up groups, camp sponsorship |
| `MemberStats` | members and growth by department, type and status; retention; talents |
| `MembershipCompliance` | subscriptions due by 31 March (Art. 3.1c), entrance fees, pending applications |
| `MissionerActivity` | participation per member or period |
| `GivingStats` | gifts, pledges and fulfilment, income by category and period |
| `SpendingStats` | budget vs actual, requisitions by desk and status, real spending per accounting event |
| `FinanceCompliance` | constitution checks: petty cash within KES 2,000 (Art. 12d), payments with committee approval (Art. 7b, 12c), accounts ready for the auditor 6 weeks to 3 months before the AGM (Art. 11a) |
| `CourseStats` | enrolment and completion by course or cohort |
| `EventStats` | events, attendance, registrations |
| `PrayerStats` | prayer requests by status and category; request text only for the prayer desk's own permission |
| `SearchRecords` | full-text search over debrief notes, transcripts, report summaries and leadership reports the actor may view, with snippets and the source record |

#### Answer shape

The answer comes back as structured output:
- `answer` (markdown text);
- an optional `chart`: `{type: bar|line|table, labels, series}`;
- `followups[]` (up to 3 suggestions).

The **"Based on…" line is built from the stored tool-call steps**, not from the model's text. If `laravel/ai` 1.6 can't combine tools and structured output in one agent call, use two steps:
1. tool loop to a text answer;
2. a cheap mini call that formats it into the shape above.

#### Conversation storage

The `laravel/ai` default tables have no `tenant_id` and no `ulid`, and users belong to several tenants. So:
- add new tenant tables `insight_conversations` and `insight_messages`, following project conventions (`ulid`, `tenant_id`, `BelongsToTenant`, soft deletes, `user_id`);
- add a custom `ConversationStore` implementation, bound in `AppServiceProvider`, that writes to them.

The stock `agent_conversations` tables are empty in production and can be dropped or left unused.

#### Request flow

The request flow is asynchronous; there's no single long HTTP request:
1. A leader posts a message, which goes through `InsightMessage\CreateJob`.
2. A user message row is stored, plus an assistant row with status `pending`.
3. `AnswerInsightJob` (queued on `long`, `#[Timeout(300)]`) runs the agent and fills the assistant row. Its status ends as `answered` or `failed`.
4. Completion is broadcast on a private Reverb channel for the user (`PRFLiveEvent` shape), with polling as a fallback.

#### Surfaces

- **Dashboard:** an "Ask PRF" Livewire panel on `/admin/` (`Dashboard.php`) with a conversation list, messages, charts (rendered with the existing Filament chart widget library) and follow-up chips.
- **API for the Leadership app:**
  - `v1/insight-conversations` (index, show, store, destroy);
  - `v1/insight-messages` (index filtered by conversation, store, show for polling).

  These are CRUD resources per the project rules.

#### Who sees conversations (my call)

A conversation belongs to the leader who started it. `index`, `show`, `delete` and the Reverb channel are restricted by `user_id`, even for super admin. Questions and answers can hold finance figures and names. Sharing an answer is a later feature, not v1.

#### Permissions

- Add a new entity `insight conversation` with the seven CRUD permissions for `super admin`.
- `view`, `create` and `delete` for the eight office roles: chairperson, vice chairperson, organising secretary, treasurer, missions secretary, follow-up secretary, prayer secretary and music secretary (Constitution Art. 4b). These cover their own conversations only (see "Who sees conversations").
- Each tool's own area permission still applies.

#### Cost controls

- A per-user daily limit (default 30 questions per tenant, set by the tenant setting `ai.insights.daily_limit`).
- `MaxSteps(8)`.
- A cap on output tokens.
- Token usage is stored per message (the `usage` field) so spend per tenant can be reported.

#### Data policy

- **The rule:** the assistant may use any record the asking office can already open in `/admin`, as set by `config/prf/roles.php`, which follows the constitution's duties.
  - Names and contact details reach the model only through tools whose permissions include them, for example the Follow-up Secretary's view of souls.
  - Summaries may include names of team members, speakers and facilitators, as the executive summary does today. Soul and prayer names never go into summaries meant for wider circulation (finance narratives, the AGM report).
- **Where data goes:** to PRF's own Azure Foundry deployment, inside PRF's Azure subscription. Azure OpenAI doesn't use prompts or completions to train models. Abuse-monitoring storage can be turned off by request later if wanted.
- **Kept out of scope:** trustees and auditors (no roles yet), and members' own inspection of accounts (Art. 16). Those go through the existing reports, not the assistant.

## Build order

1. Shared foundation: prompts into `app/AI/Prompts/`, structured output, `AIUnavailableException` (paused). Port weather recommendations to it.
2. `ReportSummary` plus the mission, event and finance summaries (the executive summary job is replaced).
3. Transcription fixes and links, the reprocessing of the 13 existing transcripts, and transcript summaries.
4. Insights backend: the constitution setting, tables, store, agent, tools, jobs, API resources, permissions.
5. Insights dashboard panel.
6. `LeadershipReport`: desk reports, then the AGM Report of the Executive Committee.
7. The PRF Leadership app screens (mobile repo, against the APIs from steps 2, 4 and 6).

Each step ships with tests (`laravel/ai` fakes, `Http::fake()` for Speech, a tool test per area that also checks permission denial).

## Left to the builder

- The exact tool parameter schemas and payload sizes.
- Whether paused jobs release or skip.
- Polling interval and cap.
- Panel layout details.
- Chart rendering component.
- The full-text index choice (`tsvector` column vs expression index).
- Whether to keep or drop the stock `agent_conversations` tables.

## Decisions from the user

- Approach A for insights.
- Summarize **all kinds of reports** (section 2).
- Insights serve leadership **as set out in the PRF Constitution**: what each office sees and what it's asked about come from Article 5 duties (section 4).

## Calls made by the designer (check these)

- The data policy follows the existing `/admin` permissions per office, and the Follow-up Secretary gets names (section 4, Data policy).
- The AI drafts leadership reports, and an office bearer always finalizes them.
- "Prepare links" means stable links to audio and transcript through PRF's media storage.
- The 13 existing transcripts are reprocessed.
- Conversations are private to the leader who asked.
- "Paused" is reported only when PRF's Foundry refuses because of the cost cap.
- Assistant offices use their principal's role. Trustees and auditors are out of scope.
