# Future work: leadership insights

Logged 2026-12-11. Status: **future work**. Nothing here is designed in detail or approved for building.

**Goal:** the system provides all the insights below.

**Sources**
- PRF Constitution, Revised 2017 ("Art.")
- PRF Strategic Plan 2017–2020 ("Plan", with its key result areas, "KRA")
- Related design: `docs/superpowers/specs/2026-12-10-prf-ai-features-design.md`

What is "available" below means the app has somewhere to record it. Production data was not checked, so completeness is unknown.

## Time-sensitive (manual for now)

These dates assume the AGM is on 31 March 2027, the latest allowed (Art. 8b). An earlier AGM moves them earlier.

| By | Task | Source |
|---|---|---|
| 31 December 2026 | Form the Election Committee (90 days before the AGM) | Art. 4c |
| 31 December 2026 to 17 February 2027 | Make up the accounts for the auditor to a date in this window | Art. 11a |
| At least 21 days before the AGM | Send the notice and agenda, with the audited accounts | Art. 8b, 11b |
| 31 March 2027 | Annual subscriptions due; latest AGM date | Art. 3.1c, 8b |

## How to build it

Each insight is calculated once, by a plain query, and shown on the `/admin` dashboard and in the PRF Leadership app. The assistant from the AI design later explains the same figures, so the numbers always match. Targets are settings that leaders can edit, because the Plan's targets date from 2017–2020.

## Stage 1: AGM readiness (mostly existing data)

| Insight | Source | Office |
|---|---|---|
| Who has paid their subscription, and who is therefore eligible to stand | Art. 3.1c, 4a | Organising Secretary, Treasurer |
| Registered members, and the 50% quorum | Art. 8b.iii | Organising Secretary |
| State of the accounts for the auditor | Art. 11a | Treasurer |
| Key dates and what is still outstanding | Art. 4c, 8b, 11 | Chairperson, Organising Secretary |

## Stage 2: missions, membership and money (existing data)

| Insight | Source | Office |
|---|---|---|
| Membership growth, and the mix of friends, yearly and life members | Plan KRA 1 (50% growth in year 1, 200% by year 4) | Chairperson, Organising Secretary |
| Members who served on a mission in the past year (stand-in for "active") | Plan KRA 1 (90% participating) | Chairperson, Missions Secretary |
| Members with a recorded gift who have not served on a mission | Plan KRA 1 (70% using their gifts) | Music Secretary, Missions Secretary |
| Progression from team member to leader or discipleship trainer | Plan KRA 2 | Missions Secretary |
| Training completed before going on mission | Plan SWOT, KRA 2 (90% equipped) | Missions Secretary |
| Cancellations and postponements by reason and term | Plan SWOT (school calendar threat) | Missions Secretary |
| Schools not visited recently, and suggested grounds not followed up | Art. 5e | Missions Secretary |
| Decisions by region, school type and term (totals only, no names) | Art. 5g, Plan KRA 2 | Follow-up Secretary |
| School contacts and teacher feedback requests | Plan 1.1.4, KRA 3 | Missions Secretary |
| Income growth year on year, by source | Plan KRA 4 (50% a year) | Treasurer |
| Share of spending covered by interest income | Plan KRA 4 (20% from investments) | Treasurer |
| Spending on the strategic plan (`expense.bot` category) | Plan 5.1 | Treasurer, Chairperson |
| Payments without an approved requisition | Art. 7b, 12c | Treasurer |
| Petty cash against the KES 2,000 limit | Art. 12d | Treasurer |

## Stage 3: insights that need new records

| Insight | Source | What must be recorded first | Office |
|---|---|---|---|
| New believers followed up | Plan KRA 2 (100%), Art. 5g | Student contacts, follow-up visits and messages | Follow-up Secretary |
| Regular fellowship attendance | Plan KRA 1 (90%) | Attendance at Tuesday meetings | Prayer Secretary |
| Cross-generation mentorship | Plan KRA 1 (80%), KRA 2 (90% committed) | Mentor and mentee pairs, and their meetings | Chairperson |
| New partners each year | Plan KRA 4 (5 a year) | Partners and engagements | Chairperson |
| Two consecutive terms at most | Art. 4d.iv | Who held which office, and when | Organising Secretary |

Today the app records a student's name and decision, but no contact details and no follow-up. The AI design assumes both exist (`FollowUpStatus`, and the Follow-up Secretary's "names and contact"), so it needs correcting before the assistant is built.

## Stage 4: ask in plain language

The leadership assistant answers questions from stages 1–3, using the permissions and data rules in the AI design. Each answer should name the constitution article or Plan target it relates to.

## Open questions

1. How do follow-up and Tuesday attendance happen today, and who would record them?
2. Many students are under 18. Does holding their contact details need parental consent under Kenya's Data Protection Act? Settle this before designing stage 3.
3. Is there a strategic plan newer than 2017–2020?
4. What is the date of the next AGM?
