# Maintenance — domain rules and API contract

_Last updated: 2026-10-31_

This is the contract the backend implements and the dashboard calls. Responses
are `{ "data": ... }` (lists: `{ "data": [...], "meta": {pagination} }` where
paginated), keys are snake_case, money is a string with 2 decimals, hours a
string with 2 decimals, datetimes ISO-8601. Every path below is under `/api`.
Everything is behind `auth.token.store` except `public/trips/{token}/…`.
Validation errors are Laravel 422s; a refused workflow step is a 422 with
`errors.status` (or the field at fault) saying why in plain words.

Vocabulary (use these words in labels and messages, never the old ones):
technician (never "payee"), supplier, payment, payment line, trip, visit /
stop, session (a clock-in → clock-out), inspection, approval, stock count,
Bought / Used / Returned / Moved / Opening stock / Stock count / Damaged or
lost / Undone.

Settled while building (2026-10-30):
- An issue's `status` is a plain string, with `status_label`, `step` and
  `whose_turn` beside it; priority, assigned_priority, impact and resolution
  are `{value, label}`.
- Workflow actions return `{data: <issue>, trip_link?: {url_token,
  expires_after_hours, trip_id}}` — `trip_link` sits next to `data`, only when a
  new link was issued.
- `costs.total_actual` = non-mistaken payment lines linked to the issue (each
  line counts in full on every issue it names; refund lines, negative, net
  it) + stock used at cost;
  `paid_total` is the lines alone; unpaid purchases are shown, not added.
- `store_id` in request bodies is the numeric `stores.id`, never the store
  number (paths use the number).
- The finances trend is grouped by the server: ISO weeks (keyed by their
  Monday) up to 92 days, months beyond. There is no grouping parameter.
- A payment-level lump sum from Daily Pay ("one price for the day") was
  converted to an Inspection line, as the owner asked.
- The technician link is throttled at 60 requests a minute per link and IP.

---------------------------------------------------------------------------

## 1. Catalog

### Technicians
Technician = person OR company. Fields: `name` (unique ignoring case and
repeated spaces → 422 `name: "There is already a technician called X."`),
`phone`, `contact_person`, `category_id` (editable list), `location`,
`coverage_notes`, `hourly_rate`, `emergency_available` (bool),
`emergency_notes`, `coverage_stores` (store numbers, replaces the list),
`account_email` (write only: the email of the account he signs in with; null
unlinks; 422 when no account has it or another technician already does).
Presented as `user {id, name, email}|null`. A linked technician works his
trips signed in, with no link (§3).

Presented technician adds: `category {id,name}`, `coverage_stores [{id,
store_number}]`, `covered_issues [{issue_id, title, rating|null, notes,
call_first}]` (when loaded), `average_rating` (string|null: average of
non-null per-issue ratings, 1 decimal), `covered_issue_count`, notes,
attachments, `deleted_at`.

- `GET technicians?search=&category_id=&emergency=1&store=<store_number>&issue_id=&with_trashed=1`
  — `store`/`issue_id` filter to those who cover it. Rank order when
  `issue_id` or `store` given: covers store → covers issue → emergency (if
  `urgent=1`) → call first on that issue → rating desc → name. Each row adds
  `standing {covers_store, covers_issue, call_first, rating}` when ranking.
  Every list row (ranked or not) adds `paid_this_month` (money): non-mistaken
  payments to the technician with `paid_at` in the current calendar month,
  summed by one aggregate subquery. List rows only, not show.
- `POST technicians`, `GET technicians/{t}`, `PATCH technicians/{t}`,
  `DELETE technicians/{t}`, `POST technicians/{t}/restore`
- Coverage of issues: `PUT technicians/{t}/abilities/{issue}` `{rating?:1-5|null, notes?, call_first?}`
  — an entry with nothing set is kept ("covers this issue, not rated yet";
  moving the call-first pin away also keeps the old holder covering it),
  `DELETE technicians/{t}/abilities/{issue}` takes the issue off,
  `GET technician-abilities` (exists; drop the `overall` part).
- REMOVED: `PATCH technicians/{t}/rating` (overall rating is computed now).

### Technician categories
`GET/POST categories`, `PATCH/DELETE categories/{c}` — `name` unique the same
way. Seeded: In-house, Company, Independent.

### Suppliers (new)
`name` (unique, same rule), `phone`, `website`, `description`.
`GET suppliers?search=&with_trashed=1`, `POST suppliers`, `GET suppliers/{s}`,
`PATCH suppliers/{s}`, `DELETE suppliers/{s}`, `POST suppliers/{s}/restore`,
`POST suppliers/{s}/notes`, `POST suppliers/{s}/attachments`.
Presented: id, name, phone, website, description, `total_paid` (money:
non-mistaken payments to the supplier — on list rows too, one aggregate
subquery, and on show/create/update/restore), notes, attachments, deleted_at.

### Parts
Adds `brand`, `model`, `part_number`, `unit` (each|box|pack|ft|m|gal|l|kg|lb|set),
`track_serials` (bool). `name` unique the same way. Also `name_ar`, `code` (the
warehouse number written on the part, unique), `part_category_id` (presented as
`category {id, name, name_ar}`) and `condition` (new|used).
- `GET parts?search=&trashed=with|only&per_page=` — `search` matches name,
  Arabic name, number, brand, model or part number, ignoring capitals.
- `POST parts` — without `code` it gets the next number, once any part has one.
  `opening {storage_location_id, quantity, place_value_ids[]}` counts what is
  already on the shelf in with it (an opening_stock movement; not with
  `track_serials`); both are saved or neither.
- `GET part-categories` → `data [{id, name, name_ar, parts_count, on_hand}]`,
  `uncategorized {parts_count, on_hand}`; `POST part-categories`,
  `PATCH/DELETE part-categories/{c}` (422 `part_category` while a part uses it).
  `GET stock-balances?part_category_ids[]=` filters by them (`none` = without one).
- `php artisan maintenance:import-warehouse {folder} --user= --location= [--dry-run]`
  loads a prepared `plan.json` with its photos: parts, categories, shelves,
  opening counts, photos and notes. All or nothing; numbers already here are
  skipped, so it can be run again.
- `GET parts/{part}` → the list row plus `units_count` (part units recorded,
  every status). Deleted parts are readable (withTrashed).
- `GET parts/{part}/units?status=` → part units (serial_number, status
  in_stock|installed|returned|damaged_lost, storage_location {id,name},
  ticket_issue {id, ticket_id, store_number, title}, installed_at,
  warranty_until).
- `PATCH part-units/{unit}` `{serial_number?, warranty_until?}`

### Troubleshooting guides (shared across issues, 2026-12-08)
One guide can be linked to several issues ("A sink or faucet has a major leak"
is a Sink, a Sink faucet/tap and a Leakage problem). It is one guide: editing
it changes it on every issue, with one version number.
- `POST issues/{issue}/troubleshooting-guides` `{title, steps, link_url?, issue_ids?}`
  — `issue_ids` links the new guide to other issues as well.
- `PUT troubleshooting-guides/{guide}` `{title, steps, link_url?, issue_ids?}` —
  `issue_ids` is the whole new list (at least one; live issues only): add an
  issue to share the guide, drop one to take it off. Leave it out to keep the
  links.
- `DELETE troubleshooting-guides/{guide}` removes it from every issue.
- A guide now returns `issue_ids` and `issues [{id, title}]`; `issue_id` is
  gone. The library lists a shared guide under each of its issues (same id).
- `fixed_count` / `not_fixed_count` count the guide on all of its issues.
- Opening a ticket or logging a fix accepts the guide on any issue it is
  linked to.

---------------------------------------------------------------------------

## 2. Tickets and the issue workflow

Statuses (`App\Enums\IssueStatus`):

| value | label | whose turn |
|---|---|---|
| new | New | office |
| in_review | In review | office |
| waiting_on_store | Waiting on store | store |
| inspection | Inspection | technician |
| waiting_approval | Waiting for approval | approver |
| scheduled | Scheduled | technician |
| work_done | Work done (checking) | office / store |
| closed | Closed | — |
| cancelled | Cancelled | — |

Ticket status stays DERIVED from its issues (`TicketStatusService` + its SQL
twin), first match wins: any waiting_on_store → waiting_on_store; any
waiting_approval → waiting_approval; any scheduled → scheduled; any
inspection → inspection; any work_done → work_done; any in_review →
in_review; any new → new; all cancelled → cancelled; otherwise closed.
`TicketStatus` enum mirrors IssueStatus.

Step numbers for the progress strip (`IssueWorkflowService::stepOf`):
new 1, in_review 2, waiting_on_store 3, inspection 5, waiting_approval 7,
scheduled 8, work_done 10, closed/cancelled 11.

### Create a ticket
`POST stores/{store}/tickets` and `POST tickets` (other store) — unchanged
plus per issue: `impact` (none|slowed|partly_down|closed),
`contact_name`, `contact_phone`. Troubleshooting confirmation stays required
exactly as today. New issues start `new`.

### Read
`GET stores/{store}/tickets/{ticket}/issues/{ticketIssue}` (and the list)
returns the issue with:
- core: id, ticket_id, title, issue {id,title}, other_title, description,
  priority, assigned_priority, impact, contact_name, contact_phone, status,
  status_label, step, target_completion_at, next_action, work_performed,
  resolution, store_confirmed_at, store_confirmed_working,
  store_confirmed_by_name, closed_at, created_at, creator {id,name}.
- `technicians` (assigned to): [{id, name, phone, category}]
- `info_requests`: [{id, question, asked_by {name}, created_at, answer,
  answered_by_name (typed, optional), answered_by {name}, answered_at, mistaken}]
- `inspections`: [{id, technician {id,name}, status scheduled|done|cancelled,
  scheduled_date, scheduled_time, scheduled_time_to, inspection_fee, done_at, findings, recommended_repair,
  parts_needed, estimated_cost, attachments, notes, mistaken}]
- `approvals`: [{id, amount, level, level_label, decision approved|rejected,
  approver_name, decided_at, note, inspection_id, attachments, mistaken}]
- `schedules`: [{id, kind work|inspection, technician {id,name}, date, time,
  expected_completion_date, trip_id, inspection_id, mistaken, ended_at,
  ended_reason, delays [...]}] — `ended_at`/`ended_reason` are set when the
  issue was closed or cancelled before the booking's day (see "Finished
  issues" below); an ended booking cannot be moved.
- `visits`: [{trip_id, trip_stop_id, technician {id,name}, store_number,
  arrived_at, left_at, task_status pending|done|not_done, done_at,
  not_done_reason, purpose work|inspection}]
- `costs`: {estimated (latest non-mistaken inspection estimate|null),
  approved (latest approved approval amount|null), labor, inspection,
  parts, gas, other, total_actual} — sums of non-mistaken payment lines linked
  to this issue, plus `unpaid_purchases` (technician purchases not yet paid)
  and `stock_used_value` (Used movements from storage on this issue, at cost).
- `payments`: [{payment_id, line_id, paid_at, paid_to {type
  technician|supplier, id, name}, type, amount, invoice_number, has_invoice,
  invoices [{id, original_name, url}]}] — `invoices` are the attachments on
  that payment.
- `purchases`: technician purchases on this issue (see §4).
- `stock_used`: [{movement_id, moved_at, part {id,name}, quantity, value,
  storage_location {id,name}, serials[]}]
- `warranties`: existing shape.
- `workflow`: `{ step, status, next: [{action, label, primary: bool}],
  checklist: [{key, label, done: bool}], approval_level_for: {amount,
  level, label} | null }` — `next` lists the actions valid now (first one
  primary). The checklist is the close checklist (§ close).
- `status_changes`, `notes`, `attachments`, troubleshooting fields — as today.
  An attachment carries `kind`: `before` | `after` for a job photo (its
  `original_name` starts "Before - " / "After - ", §3), else null.
- `timeline`: one merged, newest-first list of {at, kind, text, actor}
  (status changes, info requests/answers, inspections, approvals,
  schedules, visits, payments, purchases, stock used, notes).

Ticket lists (`GET tickets`, `GET stores/{store}/tickets`, and the ticket
returned by create/restore) keep their light issue rows (no costs, no
timeline) and add `technicians` [{id, name}] per issue — who it is assigned
to, removed technicians included, eager-loaded (no query per issue).

### Issue lookup (pickers)
`GET ticket-issues?search=&store=<store_number>&statuses[]=&limit=` — global
(every store), newest first, `limit` default 20, max 100. `search` matches the
catalog title, `other_title`, the description (ignoring capitals), the
store number or other-store name (not for a plain number: `7` is a ticket,
`00007` a store) or the ticket id (digits, a leading `#` allowed). Issues of a deleted ticket are left
out. Rows: `{id, ticket_id, title, status, status_label, priority {value,
label}, store {id, store_number}|null, other_store}` — never the full read.

### Workflow actions
All under `stores/{store}/tickets/{ticket}/issues/{ticketIssue}/…`, POST,
return the presented issue. Each moves the status as shown; a step that does
not fit the current status → 422 with a plain reason.

| path | body | effect |
|---|---|---|
| `review` | target_completion_at?, next_action?, assigned_priority? | new → in_review. In every other open status (in_review, waiting_on_store, inspection, waiting_approval, scheduled, work_done) it only updates these fields and the status stays; refused once closed/cancelled |
| `info-requests` | question (required), files[] | → waiting_on_store; outbox `maintenance.issue.info_requested` |
| `info-requests/{request}/answer` | answer (required), files[], answered_by_name? (who answered, free text, max 120) | → in_review; outbox `maintenance.issue.info_answered` |
| `inspections` | technician_id, scheduled_date, scheduled_time?, scheduled_time_to? (a window: the end needs a start and comes after it), inspection_fee? (what the inspection itself costs; it is the issue's inspection cost until a live payment line with that `issue_inspection_id` covers it — never both, `costs.inspection_fees` = fees still uncovered; a fee also ticks `cost_recorded`), instructions? | → inspection; creates a `kind=inspection` schedule + an inspection(status scheduled) + adds the issue to the technician's open trip for that date (TripService::scheduleIssue). Response adds `trip_link` {url_token, expires_after_hours} when a NEW token was issued. |
| `inspections/{inspection}/result` | findings (required), recommended_repair?, parts_needed?, estimated_cost?, files[] | marks the inspection done; status unchanged (stays inspection) |
| `approval-request` | amount (required), inspection_id? | → waiting_approval; outbox `maintenance.issue.approval_needed` with level |
| `approvals` | amount, decision approved\|rejected, approver_name, note?, inspection_id?, files[] | records it; → in_review (next_action set to "Schedule the work" / "Find another option") |
| `schedule` | technician_id, date, time?, time_to? (window), expected_completion_date?, instructions? | → scheduled; creates a `kind=work` schedule, adds the issue to the technician's trip (same as inspections), puts the technician on the issue. `trip_link` as above. |
| `schedules/{assignment}/move` | date, time?, time_to?, reason | writes an assignment delay; moves the trip stop to the matching trip. The old day's trip is REMOVED when that leaves it with no stops and it was never used (no session ever, link never opened, no purchases / notes / files, not mistaken) |
| `work-done` | work_performed (required), files[] (before/after photos), warranty? {body, expiry_date} | scheduled → work_done (the specialist recording it for the technician) |
| `confirmation` | working (bool), note?, confirmed_by_name? (who said so, free text, max 120) | records store_confirmed_*; working=false → in_review with next_action "Schedule more work" |
| `close` | resolution repaired\|fixed_by_troubleshooting\|not_needed\|replaced, final_note (REQUIRED, ≥ 10 chars: what was wrong and how it was fixed), what_we_learned?, override_reason? | → closed. Checklist keys: `resolved` (store confirmed working, or resolution fixed_by_troubleshooting/not_needed), `cost_recorded` (a payment line on the issue, or resolution fixed_by_troubleshooting/not_needed), `invoice_attached` (a linked payment has an attachment, same exemption), `notes_completed` (work_performed set, same exemption). Any not done → 422 unless `override_reason` is given (logged in the status change reason). |
| `jump` | status (any), reason (required) | the escape hatch: any status → any status, logged |
| `cancel` | reason | existing endpoint, keep |
| `assigned-priority` | existing, keep | |

Finished issues: when an open issue becomes closed or cancelled (close,
cancel, ticket cancel, jump — `TicketStatusService::changeIssueStatus` calls
`TripService::releaseFinishedIssue`), what was still planned for it stops:
- its PENDING tasks on open trips: on a trip with no clocked session the
  task is taken off (an empty stop nobody went to goes too, and an unused
  trip left empty is removed, as for a move); on a trip with clocked time
  the task stays as history, `task_status` not_done with `not_done_reason`
  "No longer needed: the issue was closed." / "…cancelled.", so the
  technician sees it. Done / not done tasks are never touched.
- its bookings dated today or later (not mistaken) get `ended_at` and
  `ended_reason` (same words). Past bookings stay as they were.
- its inspections still `scheduled` become `cancelled`.

Approval levels come from `maintenance_settings.approval_levels`, default
`[{"max": 300, "level": "specialist", "label": "Maintenance Specialist"},
{"max": 1000, "level": "manager", "label": "Maintenance Manager"},
{"max": null, "level": "management", "label": "Management"}]` (`max`
exclusive upper bound, null = no limit).

Settings: `GET maintenance-settings`, `PUT maintenance-settings`
`{approval_levels?, trip_link_idle_hours?}`.

REMOVED from tickets: issues/status, defer, wait, assignments (+delays,
change-technicians, mistaken), diagnoses, attendance-entries (+events),
part-usages, pay-entries, warranties (creation moves into work-done),
tickets/{t}/technicians attach, `GET unpaid-work` (moved, §4),
daily-pay-entries/*, attendance-entries (global).

---------------------------------------------------------------------------

## 3. Trips (clocking)

Event kinds (`App\Enums\TripEventKind`): break_start, break_end,
travel_start, travel_end, parts_run_start, parts_run_end. Clock in/out are
the session itself. Paid time of a session = (clock_out − clock_in) − breaks.
Durations per session: work (minus travel, parts run, breaks), travel,
parts_run, break, paid (= work + travel + parts_run), all in minutes.

Trip statuses: open | closed. A trip link works while: status open, not
mistaken, and `last_used_at` (or created_at) is within `link_idle_hours`.
Opening the link counts as use. Token: 40 random chars, URL-safe; only the
sha256 hash is stored; the plain token is returned ONCE when issued.

`TripService` public methods other services call:
- `scheduleIssue(TicketIssue $issue, Technician $t, string $date, ?string $time, string $purpose /* work|inspection */, ?string $instructions, User $by): array{trip: Trip, stop: TripStop, token: ?string}`
  — finds the technician's OPEN trip whose planned_date is that date (or
  creates one), finds/creates the stop for the issue's store, attaches the
  issue (purpose). `token` is non-null only when the trip was created.
- `issueLink(Trip $trip): string` — rotate and return the plain token.

Dashboard endpoints (MOS):
- `GET trips?status=open|closed&technician_id=&from=&to=&on_clock=1&search=` (paginated)
  — `history_before=YYYY-MM-DD` (the viewer's today) keeps the History tab's
  trips: planned before that day, plus closed trips of any day (a future open
  trip is never history).
- `POST trips` `{technician_id, planned_date, instructions?, stops?: [{store_id?|other_store?, ticket_issue_ids[]}]}` → trip + `trip_link`
- `GET trips/{trip}`, `PATCH trips/{trip}` `{planned_date?, instructions?, link_idle_hours?}`
- `POST trips/{trip}/link` → new `trip_link`; `POST trips/{trip}/close`; `POST trips/{trip}/reopen`; `POST trips/{trip}/mistaken`
- `POST trips/{trip}/stops` `{store_id?|other_store?, ticket_issue_ids[], purpose?}`; `POST trips/{trip}/stops/{stop}/mistaken`
- `POST trips/{trip}/stops/{stop}/edit` — same body as adding a stop + `reason?`. Edit = the old stop is
  marked mistaken (audited) and a new stop takes its place (same `sort_order`) with `revision_of_id` +
  `edited_by`; the old one presents `replaced_by_id`. The arrival carries over; issues that stay keep their
  purpose and task status; added issues start pending for `purpose`. Notes, files and the technician's
  purchases at the stop move to the new one. 422 `status` (stop or trip already mistaken), 422 `store_id`
  (another live visit of the trip is at that place). Audit action `edited` on the new stop.
- `POST trips/{trip}/sessions` `{clock_in, clock_out?, using_car?, odometer_in?, odometer_out?, reason}` (specialist adds one)
- `PATCH trips/{trip}/sessions/{session}` `{clock_in?, clock_out?, odometer_in?, odometer_out?, reason}`; `POST …/sessions/{session}/mistaken` `{reason}`
- `POST trips/{trip}/sessions/{session}/events` `{kind, at, reason}`; `PATCH …/events/{event}` `{at, reason}`; `POST …/events/{event}/mistaken`
- `POST trips/{trip}/notes`, `POST trips/{trip}/attachments`
- `GET trip-sessions/unpaid?technician_id=` → sessions with no payment claim (not mistaken, closed), with durations and the ticket issues of their trip's stops.

Dashboard edits write `trip_audits` (before/after, reason, user).

Presented trip: id, technician {id, name, phone}, status, planned_date,
instructions, link {active: bool, expires_at|null, last_used_at}, on_clock
(bool), open_session_id, `state` (off_clock | on_clock | on_break |
travelling | parts_run — `TripService::state`, the same reading as the link;
on list rows and show), totals {paid_minutes, break_minutes, miles},
stops [{id, store {id, store_number}|null, other_store, status
planned|arrived|done|not_done, arrived_at, left_at, arrival_odometer,
not_done_reason, attachments, issues [{ticket_issue_id, ticket_id, title,
status, priority, purpose, task_status, done_at, not_done_reason}]}],
sessions [{id, clock_in, clock_out, using_car, odometer_in, odometer_out,
miles, source technician|specialist|migrated, mistaken, paid (bool),
payment_id|null, durations {...}, events [{id, kind, label, at,
mistaken}], attachments}], purchases [...], notes, attachments, audits
(on show only), created_at.

Public endpoints (`public/trips/{token}`, middleware `trip.token`, throttle
60/min; 404 for an unknown token, 410 `{message}` for an expired/closed one):
- `GET public/trips/{token}` → the trip as above minus audits/private notes
  (`state` included), plus `stores` (for adding a stop: stores of open issues assigned to him + his
  coverage stores).
- `POST …/clock-in` `{using_car?, odometer?, photo?}` — refuses if he is
  already clocked in anywhere (one open session per technician).
- `POST …/clock-out` `{odometer?, photo?}` — closes open events first.
- `POST …/events` `{kind}` — at = now; must make sense (no break_end without
  break_start, only on the clock).
- `POST …/stops` `{store_id}` — add a store visit.
- `POST …/stops/{stop}/arrive` `{odometer?, photo?}`, `POST …/stops/{stop}/leave`,
  `POST …/stops/{stop}/not-done` `{reason}`
- `POST …/stops/{stop}/issues/{ticketIssue}/done` `{note?, findings?, estimated_cost?, files[], before[], after[]}`
  — purpose work: the issue → work_done (work_performed = note), outbox
  `maintenance.issue.work_done`; purpose inspection: the open inspection
  gets findings/estimate and is done (status unchanged). Files go on the issue:
  `files[]` as sent, `before[]` / `after[]` with `original_name` prefixed
  "Before - " / "After - " (no column of their own;
  `AttachmentService::BEFORE_PREFIX`), read back as attachment `kind`
  before|after.
- `POST …/stops/{stop}/issues/{ticketIssue}/not-done` `{reason}`
- `POST …/purchases` `{description, part_id?, quantity?, total_cost, supplier_id?|supplier_name?, ticket_issue_id?, serial_number?, receipt[]}`
  (supplier_name creates the supplier when new, same uniqueness).
- `POST …/notes` `{body, stop_id?, files[]}` — always non-private.
- `GET …/suppliers?search=`, `GET …/parts?search=` — name lookups.

Every technician action stamps `last_used_at`.

### Signed-in technicians (`my/trips`, middleware `trip.mine`)
A technician linked to an account (§1 `account_email`) has the same endpoints
under `my/trips/{trip}/…`, by trip id: links idling out or being replaced do not
touch him. A trip that is not his (or is mistaken) is 404. A closed trip can be
read, not written.
- `GET my/trips?status=open|closed&per_page=` → his trips (open soonest first,
  closed latest first), `technician {id, name}|null` (null: the account is not
  linked), `meta`.

### What a trip says about its tickets
Each stop issue of a trip carries the ticket's `description` and `details`: time booked, store
impact, contact at the store, target date, next action, inspections, the
store's answers, work done, notes (never private ones) and photos. A ticket
issue's `visits` carry the whole trip back: planned date, trip and stop status,
place, office instructions, clocked sessions with durations, reasons not done,
notes and photos of the stop.

---------------------------------------------------------------------------

## 4. Payments

Line types (`App\Enums\PaymentLineType`): hourly, fixed, inspection, parts,
gas, other. Methods (`App\Enums\PaymentMethod`): cash, check, card,
bank_transfer, zelle, other (null = not recorded, migrated rows).

A payment is paid to exactly one technician XOR one supplier.
Every line has exactly one of store_id / other_store / storage_location_id
(storage only for parts going into storage).

Line amount rules (server computes, client previews):
- hourly: `hours` = sum of paid minutes of `trip_session_ids` / 60 unless
  `hours` is sent (then `hours_overridden` = true); `rate` defaults to the
  technician's hourly_rate; amount = hours × rate. A session already paid →
  422.
- parts: amount = quantity × unit_cost. `destination`: `storage` (needs
  storage_location_id, optional `place` [{level_id, value_id}]) → a Bought
  stock movement (payment_line_id set); `ticket` (needs ticket_issue_ids) →
  linked to the issue(s), no stock movement. Parts with track_serials need
  `serials[]` (count = quantity) → part_units (in_stock at the location, or
  installed on the first issue). `technician_purchase_ids[]` marks those
  purchases paid back by this line.
- gas: amount sent, or miles × rate.
- fixed / inspection / other: amount sent. inspection may carry
  issue_inspection_id. other may carry `technician_purchase_ids[]` too: it
  pays back what the technician bought that is not a catalog part (zip ties,
  a cleaner), same checks as on a parts line (his own, not mistaken, not paid
  yet). Any other line type naming purchases → 422.
Payment total = sum of its lines.

- `GET payments?from=&to=&technician_id=&supplier_id=&category_id=&store=&type=&search=&include_mistaken=1` (paginated; search matches invoice_number, reference, names)
  → rows {id, paid_at, paid_to {type, id, name, category}, payment_method {id, name}|null, reference,
  invoice_number, total, line_count, stores [store_number…], types [...],
  has_invoice, mistaken, mistaken_reason (the body of its `mistaken` note, or
  null), created_at}, and `meta.totals {count, total}`.
- `POST payments` `{paid_at, technician_id?|supplier_id?, payment_method_id?, reference?, invoice_number?, note?, notes[]?, files[], lines: [{type, store_id?|other_store?|storage_location_id?, description?, amount?, hours?, rate?, trip_session_ids[]?, ticket_issue_ids[]?, part_id?, quantity?, unit_cost?, bought_from_supplier_id?, destination?, place?, serials[]?, technician_purchase_ids[]?, miles?, issue_inspection_id?, notes[]?, files[]?}]}`
  (multipart allowed: lines as JSON string in `lines`, or bracket notation).
  payment_method_id picks from the editable list `GET/POST payment-methods`,
  `PATCH/DELETE payment-methods/{id}` (names unique ignoring case and spaces;
  delete refused with 422 while a payment uses it; seeded with Cash, Check,
  Card, Bank transfer, Zelle, Other). The old `payments.method` column stays
  for older readers and is no longer written. reference / invoice_number are
  optional and the dashboard no longer asks for them. Payments can be
  recorded for closed issues too (an invoice that comes in late). Notes and files, as many as wanted, on the payment and on
  each line: `notes[]` (strings; blank ones dropped, `note` still accepted)
  and `files[]` (≤ 10 MB each) on the payment; `lines[i][notes][]` and
  `lines[i][files][]` on a line. A line's files need bracket notation (they
  cannot ride inside a JSON-string `lines`). A parts line into storage writes
  a Bought stock movement whose `moved_at` is now when `paid_at` is today,
  else 12:00 UTC on `paid_at` (so it reads as that day in every time zone).
- `GET payments/{payment}` → the row (mistaken_reason included) + lines [{…,
  store {id,store_number}, storage_location {id,name}, part {id,name},
  bought_from {id,name}, place (parts going to storage: where that part sits
  in the location NOW — the stock balance's address [{level_id, level,
  value_id, value}], `[]` when nobody has said; null on every other line),
  ticket_issues [{id, ticket_id, title, store_number}], trip_sessions [{id,
  clock_in, clock_out, paid_minutes}], stock_movement_id, serials[],
  technician_purchases[], notes [the line's notes], attachments [the line's
  files]}], notes, attachments, revisions [{id, edited_by, created_at}]
- `POST payments/{payment}/edit` — same body as create + `expected_updated_at`
  (409 when stale). Replaces the lines: undoes the old lines' stock movements
  (reversal, `undone`), releases their session claims and purchases, then
  writes the new lines. Saves a revision snapshot first.
  Notes and files on edit:
  - the payment's own stay; `remove_note_ids[]` / `remove_attachment_ids[]`
    take the named ones off (soft-deleted; an id not on this payment → 422 on
    that field). New `notes[]` / `files[]` are added.
  - a line's saved notes and files belong to the line being replaced, so a
    new line names the ones it keeps: `lines[i][keep_note_ids][]`,
    `lines[i][keep_attachment_ids][]` (ids from the payment's current lines;
    they move to the new line). One kept by no line is removed
    (soft-deleted). An id that is not on a line of this payment → 422
    `lines.i.keep_note_ids`; the same id on two lines → 422. New
    `lines[i][notes][]` / `lines[i][files][]` are added on top.
  - the revision snapshot keeps everything as it was before the edit.
  `remove_*` and `keep_*` are refused on create.
- `POST payments/{payment}/mistaken` `{reason}` — mistaken=true, same undo
  as edit, lines kept for history (with their notes and files).
- `POST payments/{payment}/refunds` `{refunded_at, payment_method_id?, reference?,
  reason, lines [{line_id, amount}]}` → 201, the payment (refunds included).
  See Refunds below.

### Refunds

Money that came back for a payment (a return, a cancelled order, an
overcharge) is a **refund**: a payment row of its own with `kind = refund`,
`refund_of_payment_id` = the payment, `paid_at` = when the money came back,
the same technician or supplier, and one **negative** line per line refunded.
Each refund line has `refund_of_line_id` and copies that line's type, place
(store / other store / storage location), description, part and ticket issues.

- So everything that adds up payments or lines nets the refund, in the month
  it came back, at the store and type of the line: the list's `meta.totals`,
  supplier `total_paid`, technician `paid_this_month` / analytics, finances,
  ticket `costs`, the report datasets and the export. Finances' `payments` and
  `lines` counts leave refunds out.
- A line cannot get back more than it cost, across all live refunds (422 on
  `lines.N.amount`: "At most X of this line can still be refunded.").
  `refunded_at` is not before the payment and not in the future; `amount` > 0.
- The reason is the refund's note of type `refund`.
- **Undo** a refund by marking it mistaken (`POST payments/{refund}/mistaken`).
  A refund cannot be edited or refunded. While a payment has live refunds it
  cannot be edited or marked mistaken (422 `status`): undo the refunds first.
- A refund moves nothing else: sessions stay paid, technician purchases stay
  paid back, parts that went into storage stay there (record a stock movement
  if they went back).
- The list shows refunds as rows (filter `kind=payment|refund`). Every row has
  `kind`, `refund_of {id, paid_at, total}|null`, `refund_reason`,
  `refunded_total` (payments: what live refunds gave back; null on refunds)
  and `net_total`. The payment page adds `refunds [{id, refunded_at, amount,
  payment_method, reference, reason, mistaken, mistaken_reason, lines [{id,
  refund_of_line_id, amount}], created_by, created_at}]` and, per line,
  `refunded` / `refundable` (null on refund lines, which carry
  `refund_of_line_id`).
- `POST payments/{payment}/notes`, `POST payments/{payment}/attachments`
- `GET unpaid-work?technician_id=` → per technician {technician, sessions
  [unpaid sessions as in trip-sessions/unpaid], purchases [unpaid technician
  purchases], totals {paid_minutes, purchases_total}}.

Inspection lookup (the payment dialog's Inspection line):
`GET issue-inspections?technician_id=&unpaid=1&search=&limit=` — global,
newest first, mistaken inspections never, `limit` default 50, max 100.
`search` matches the issue's title (catalog or `other_title`, ignoring
capitals) or the ticket id. Rows: `{id, ticket_issue {id, ticket_id, title,
store {id, store_number}|null, other_store}, technician {id, name}|null,
status, status_label, done_at, scheduled_date, estimated_cost, paid}` —
`paid` = a line of a non-mistaken payment has `issue_inspection_id` = this;
`unpaid=1` keeps the ones that are not.

Technician purchases (dashboard): `GET technician-purchases?technician_id=&unpaid=1`,
`POST technician-purchases` (same body as the public one + technician_id,
trip_id?), `POST technician-purchases/{p}/mistaken`.
Presented: id, technician {id,name}, trip_id, ticket_issue {id, ticket_id,
title, store_number}|null, part {id,name}|null, description, quantity,
total_cost, supplier {id,name}|null, serial_number, bought_at, paid (bool),
payment_id|null, receipts (attachments), mistaken.

---------------------------------------------------------------------------

## 5. Storage

Movement types (`App\Enums\StockMovementType`) and direction:
bought +1, used −1, returned +1, moved (line says), taken (shelf → technician),
brought_back (technician → shelf), opening_stock +1,
stock_count (line says), damaged_lost −1, undone (line says).
`POST stock-movements` accepts used, returned, moved, taken, brought_back,
opening_stock, damaged_lost, each with an optional `technician_id` (who did it; presented as
`technician {id, name, user_id}`). Recorded by one of our technicians signed in
(§1 `account_email`), it is always his and as of now: `technician_id` and
`moved_at` in the body are ignored. `GET stock-movements?done_by_technician_ids[]=`
filters by who did it (without the undos). bought only comes from a parts payment line; stock_count
only from applying a count; undone only from `/mistaken` (and `/edit`). `used` may carry
`ticket_issue_id` (from the ticket page or storage page); serial-tracked
parts need `serials[]` on the line (units must be in_stock at that location;
used → installed on that issue; damaged_lost → damaged_lost; returned →
in_stock).
**With a technician.** What a technician carries is stock at a storage location
of his own (`storage_locations.technician_id`), made the first time he takes a
part and named after him. `taken` and `brought_back` need `technician_id`; their
lines name only the shelf, and the server writes both sides. From what he
carries, parts are `used` or `damaged_lost` with his location on the line; any
other type there is a 422, and so is a signed-in technician using somebody
else's. `GET storage-locations` leaves these locations out; every presented
location carries `technician_id|null`; stock totals include them.
`GET stock-held` → per technician `{technician {id, name, user_id},
storage_location_id, items: [{part, quantity, serials, last_taken_at}]}`.

Presented movements add `type_label`, `ticket_issue`, `payment` {id,
paid_to name}, `stock_count_id`, line `serials`, and the revision fields
`revision_of_id`, `replaced_by_id`, `edited_by {id, name}|null`.

`POST stock-movements/{m}/edit` — same body as create. Edit = the old movement
is marked mistaken and undone (exactly as `/mistaken`) and the new version is
recorded in its place with `revision_of_id` + `edited_by`; its notes and files
move to the new version. → `{data: new, replaced: old}`. Only used, returned,
moved, taken, brought_back, opening_stock, damaged_lost movements not already mistaken (422
`status`). The advisory "only N here" check counts what the old version took
out as there. Every sum keeps leaving the old one out, as for any mistake (the
ledger nets it with its undo; datasets and ticket `stock_used` skip mistaken).

Stock counts:
- `GET stock-counts?storage_location_id=&status=`
- `POST stock-counts` `{storage_location_id, storage_place_value_id?}` → draft
  with a line per part that has a balance there (or in that place), expected
  = current balance, counted null.
- `GET stock-counts/{count}` → lines {id, part {id,name,unit}, expected,
  counted, difference, unit_cost (average cost), value_difference}, totals
  {missing_quantity, missing_value, extra_quantity, extra_value,
  counted_lines, total_lines}. While the count is a draft, `expected` (and
  so difference and totals) is the balance there NOW — what apply will use —
  so stock moved after the sheet was made never shows as a correction.
- `PATCH stock-counts/{count}` `{lines: [{part_id, counted|null}], notes?}`
  (also adds parts not on the sheet) — draft only.
- `POST stock-counts/{count}/apply` — one stock_count movement with a line per
  difference (expected recomputed at apply time; difference vs counted);
  status applied; values frozen.
- `DELETE stock-counts/{count}` — drafts only.

Existing storage-locations, place-levels, stock-balances keep their routes.

---------------------------------------------------------------------------

## 6. Analytics

`GET maintenance-analytics/{section}` adds sections `finances`, `coverage` and `issues`.

finances (`from`, `to` required, any range; `stores[]`, `category_id`,
`technician_id`, `supplier_id` optional; mistaken excluded; refunds net
`spent` and every breakdown on the date the money came back, and are not
counted in `payments` / `lines`):
`{ totals {spent, previous_spent, change_pct, payments, lines},
by_type [{type, label, amount}], trend [{period (YYYY-MM or ISO week start), amount, by_type {…}}],
by_store [{store_number|other, amount}], by_technician [{id, name, category, amount}],
by_supplier [{id, name, amount}], by_category [{id|null, name, amount}],
stock {on_hand_value, bought_value, used_value, count_losses, count_gains, damaged_lost_value},
tickets {cost_per_ticket_avg, top_tickets [{ticket_id, store_number, title, amount}],
by_issue [{issue_id, title, amount, tickets}], estimate_vs_actual [{ticket_issue_id, title, estimated, actual}],
approvals_by_level [{level, label, count, amount}], recurring_costly [{store_number, issue_id, title, tickets, amount}]},
unpaid {sessions, paid_minutes, purchases, purchases_total} }`

coverage (`stores[]`, `issue_ids[]`, `category_id` optional):
`{ kpis {technicians_for_stores, technicians_for_issues, technicians_for_both,
emergency_available}, cells [{store_number, issue_id, title, technicians,
emergency, average_rating|null, gap: technicians <= 1}], gaps (count) }`

issues (`from`, `to` required, any range; `stores[]`, `issue_ids[]` optional):
the ticket issues REPORTED in the range (created_at; deleted tickets out) and
everything they have cost so far, paid later included -- the issue-centric
view, where finances is the payment-date view. Cost of a ticket issue = its
payment lines, each shared evenly between the issues it names (mistaken
payments out, refunds net) + inspection fees no live line covers yet + parts
used from storage on it (line cost, else the part's average cost; mistaken
movements out). The rows are read once and summed in PHP.
`{ range {from, to, trend_by week|month}, totals {reported, tickets, stores,
issue_types, open, closed, cancelled, avg_days_to_close, median_days_to_close,
cost_total, cost_per_issue|null, parts_value, parts_quantity, repeat_pairs},
cost_by_type {labor, inspection, parts, gas, fixed, other, stock_used, total},
by_issue [{issue_id|null (typed in), title, reported, tickets, stores, open,
closed, cancelled, avg_days_to_close, cost {…as cost_by_type}, cost_per_report,
parts_quantity, last_reported_at, repeat_stores [{store, count}]}],
by_store [{store_id|null, store (number, storage location or place), reported,
open, closed, cancelled, avg_days_to_close, cost_total, parts_value, top_issue
{issue_id, title, count}}], matrix [{store, issue_id, title, count, cost}],
trend [{period, reported, closed}], by_status / by_priority / by_impact /
by_resolution [{value|null, label, count}], parts (top 25 by value) [{part_id,
name, quantity, value, ticket_issues, issue_types, top_issue {issue_id, title}}] }`
Days to close = closed_at − created_at of issues closed now. Money as
2-decimal strings.

summary / activity / watchlist: as today, with the new statuses.
`GET tickets/analytics`: status breakdown uses the new statuses.

## 7. Editing (revisions): notes, files, issue records, purchases

A note or a file is never changed in place. **Edit** marks the old version
`mistaken` and writes a new row in its place with `revision_of_id` (the
version it replaces) and `edited_by` (who edited it). Replaced versions are
left out of every query by a global scope (`Note::LIVE_SCOPE`,
`Attachment::LIVE_SCOPE`, like soft deletes), so no list, count or "has an
invoice" check ever sees them; only `history` reads them back.

- `POST notes/{note}/edit` `{body}` — the MOS, any note.
- `POST [stores/{store}/]tickets/{ticket}/notes/{note}/edit` `{body}` — whoever
  may add notes on the ticket; the note must be on the ticket (404) and not
  private (403: the MOS uses the global route).
- The new note keeps the owner, type, privacy, author (`created_by`) and
  `created_at` (its place in the list); its files move to it. Unchanged body →
  422 `body`.
- `POST attachments/{attachment}/edit` multipart `{file}` — the MOS, any file;
  `POST [stores/{store}/]tickets/{ticket}/attachments/{attachment}/edit` —
  whoever may add files on the ticket (a file on a private note: 403). The
  upload goes on the same record; a before/after photo keeps its prefix.
- A replaced version is never bound (404): only the current one can be edited.
- Presented notes add `edited_by {id,name}|null`, `edited_at`, `history [{id,
  body, written_by {id,name}, replaced_at}]` (newest first); files add
  `edited_by` and `history [{id, url, original_name, mime_type, uploaded_by,
  replaced_at}]`. Both are empty/null for a version never edited.

### Editing an issue's records and technician purchases

Same idea, without the global scope (these tables already had `mistaken`,
and every read, count and sum already leaves mistaken rows out):
`Revisable::reviseWith()` copies the row with the changes, sets
`revision_of_id` + `edited_by`, keeps the old `created_at` (its place in the
timeline), marks the old row mistaken and moves its notes and files. The
issue's status NEVER moves on an edit. Already edited or mistaken → 422
`status`; nothing changed → 422 on the first field. Presented rows add
`revision_of_id`, `replaced_by_id`, `edited_by {id,name}|null` (info
requests, inspections, approvals, schedules and their delays, warranties,
technician purchases). All answer with the issue's full read except the
purchase (the purchase).

Under `[stores/{store}/]tickets/{ticket}/issues/{ticketIssue}/` (scoped like
the workflow steps; the storeless twin for tickets at no store):
- `info-requests/{infoRequest}/edit` `{question, answer?, answered_by_name?}` —
  the answer only once answered (422 `answer`); answered_at stays.
- `inspections/{inspection}/edit` `{inspection_fee?, findings?,
  recommended_repair?, parts_needed?, estimated_cost?}` — only the fields sent
  change; result fields only once done (422 `findings`). Its booking
  (`assignments.issue_inspection_id`), approvals and payment lines are
  re-pointed to the new version, so "paid" and "which quote" hold.
- `approvals/{approval}/edit` — same body as recording one, no files; the level
  follows the amount; decided_at stays.
- `schedules/{assignment}/edit` `{technician_id?, date, time?, time_to?,
  expected_completion_date?}` — the issue leaves the old trip (pending tasks
  only, as for a move) and goes on the technician's trip for that day
  (`trip_link` when a new trip was made); the booking's reschedules follow
  it; an inspection booking moves its inspection's technician and time; the
  old technician leaves the issue unless still booked on it. No reschedule is
  written: the booking was simply wrong. An ended booking → 422.
- `schedules/{assignment}/delays/{delay}/edit` `{reason}` — only the reason.

`[stores/{store}/]tickets/{ticket}/warranties/{warranty}/edit` `{body,
expiry_date}` — stays on the same issues (404 when not on the ticket).

`POST technician-purchases/{p}/edit` — same body as create (multipart,
`receipt[]` adds receipts; the old ones move); technician and bought_at stay
unless sent; the trip stop follows the ticket issue. A purchase paid back by a
live payment → 422 `status`: edit the payment instead.

## Changes 2026-11-04

- Tickets can no longer be deleted (`DELETE stores/{store}/tickets/{ticket}` removed).
- `GET maintenance-analytics/finances` takes `technician_ids[]` (several technicians together); `technician_id` still works for one.

---------------------------------------------------------------------------

## 8. Store profile (providers, equipment, issue history)

What each store has: who provides its utilities, and every piece of equipment
that is or was there. Paths use the store number, as everywhere.

**How issues reach equipment.** Nothing is picked per ticket. A catalog issue
("Oven") is linked to the equipment types it affects ("Conveyor Pizza Oven");
the links are seeded once and the MOS edits them. A unit's issues are the
ticket issues at its store whose catalog issue is linked to its type, reported
while the unit was there. So old tickets count from the first day, and changing
a link changes the history straight away. When a store has several units of a
type at the same time, a ticket shows on each of them: `shared_with` names the
others, and a store total counts it once.

**Stays.** `equipment_stays` is one row per period a unit spent at a store
(`from_date`, `to_date`; null from = since before we recorded it, null to = still
there). It gives the store's past equipment, keeps the history of a moved unit,
and stops a new machine taking the problems of the one it replaced. The first
stay's `from_date` follows the installation date.

An issue belongs to a stay when `from_date <= its day <= to_date` (null = open
end). Issues of deleted tickets never count. Cancelled ones are listed with
their status and are not in the counts.

### Tables
- `utilities`: code (internet, water, gas, power, waste to start; made from the
  name for a new one, never changes), name (unique, ignoring capitals and
  repeated spaces), sort_order, created_by, soft deletes. The `utility` of the
  next two tables is its code. A deleted one leaves every store's profile;
  adding the name again brings it back with its providers and the stores' picks.
- `utility_providers`: utility, name (unique within the utility, ignoring
  capitals and repeated spaces), created_by, soft deletes.
- `store_providers`: store_id, utility, utility_provider_id; unique
  (store_id, utility).
- `equipment_groups`: name (unique, same rule), sort_order, soft deletes.
- `equipment_types`: code (nullable, EQ001… from the blueprint), name (unique,
  same rule), equipment_group_id, sort_order, created_by, soft deletes.
- `equipment_type_issue`: equipment_type_id, issue_id; unique pair.
- `equipment_type_fields`: equipment_type_id, name, created_by, soft deletes. An
  extra field ("Voltage") that every unit of the type has, in every store.
- `equipment_unit_values`: equipment_unit_id, equipment_type_field_id, value.
- `equipment_units`: store_id (where it is now), equipment_type_id, name,
  manufacturer, model_number, serial_number (strings, kept exactly as typed),
  location_in_store, installed_on, warranty_until, status
  (active|out_of_service|in_storage|replaced, default active), notes (text),
  created_by, soft deletes.
- `equipment_stays`: equipment_unit_id, store_id, from_date, to_date, created_by.
- Photos are `attachments` on the unit with a nullable `photo_type`
  (full_view|serial_tag|connections|additional).

### Catalog
- `GET utilities` → `[{utility, label, providers [{id, name, stores_count}]}]`
  (`utility` is the code)
- `POST utilities` `{name}`; `PATCH utilities/{code}` `{name}`; `DELETE utilities/{code}`
- `PATCH equipment-groups/{g}` `{name}`; `DELETE equipment-groups/{g}` (422
  `group` while types are in it). A group is added by naming it on a type.
- `GET utility-providers?utility=` → `[{id, utility, name}]`
- `POST utility-providers` `{utility, name}`; `PATCH utility-providers/{p}`
  `{name}`; `DELETE utility-providers/{p}` (stores that use it keep showing it)
- `GET equipment-types` → `{data: [{id, code, name, group {id,name}, issues
  [{id,title}], fields [{id,name}], units_count}], groups: [{id,name}]}` in group then sort order
- `POST equipment-types` `{name, group_id | group_name, issue_ids?: []}` (a new
  `group_name` makes the group); `PATCH equipment-types/{t}` (same fields, all
  optional; `issue_ids` replaces the list, and so does `fields: [{id?, name}]`:
  with its id a field is kept and renamed, a removed one hides its values until
  the name is added again); `DELETE equipment-types/{t}` (422
  `type` while units use it)

### One store
- `GET stores/{store}/profile` →
  `{store_number, address|null, photo_url|null, providers: [{utility, label, provider {id,name}|null}] (every
  utility, in order), equipment: [unit row] (there now), past_equipment: [unit row
  + stay] (stays that ended), other_issues: [{issue_id, title, count,
  last_reported_at}], issues_total}`.
  Unit row: id, name, type {id,name}, group {id,name}, manufacturer,
  model_number, serial_number, location_in_store, status {value,label},
  installed_on, warranty_until, photo_url|null (full view first),
  issues_count, open_issues_count, last_issue {ticket_id, title, reported_at}|null,
  stay {from_date, to_date, moved_to|null}.
  `other_issues`: this store's reported catalog issues not covered by any unit
  it has or had (no type linked, or the equipment is not entered yet).
- `POST stores/{store}/profile` (multipart) `{address?, photo?, remove_photo?}`:
  only what is sent changes. `address` is `stores.address`; the photo is an
  attachment of the store with `photo_type` "store", and a new one replaces it.
- `PUT stores/{store}/providers/{utility}` `{utility_provider_id|null}`
- `POST stores/{store}/equipment` `{equipment_type_id, name, …standard fields,
  details?: [{field_id | name, value|null}]}` — a `name` the type does not have
  becomes a field of every unit of the type; a null value clears; fields not
  sent are left alone
- `GET stores/{store}/equipment/{unit}` → unit row + notes, details [{field_id, name,
  value|null}] (every field of its type), photos [{id, url,
  original_name, photo_type, created_at}], stays [{store_number, from_date,
  to_date}], linked_issues [{id,title}], shared_with [{id,name}]. Readable at any
  store the unit is or was at.
- `PATCH stores/{store}/equipment/{unit}` — standard fields and `details`, only where it is now
- `POST stores/{store}/equipment/{unit}/move` `{store, date}` (`store` = its number) — ends the
  stay, starts one there. `POST …/replace` `{date}` — ends the stay, status
  replaced. A date before the stay began or in the future → 422 `date`.
- `DELETE stores/{store}/equipment/{unit}` — entered by mistake
- `POST stores/{store}/equipment/{unit}/photos` `{photo_type, files[]}` (images,
  10 MB each); `DELETE …/photos/{attachment}`
- `GET stores/{store}/equipment/{unit}/issues?open_only=&per_page=&page=` →
  paginated, newest first: {ticket_issue_id, ticket_id, title, description (160),
  status {value,label}, priority {value,label}, reported_at, closed_at,
  work_performed, technicians [{id,name}]}
- `GET stores/{store}/equipment/{unit}/costs` — MOS: `{total, by_issue:
  [{ticket_issue_id, total}]}`, the same cost rules as §6 issues. Its own path so
  the read a store manager gets never carries money.

No account numbers, passwords or access codes are stored here.

### Settled while building
- **Store-scoped reads.** Everything under `stores/{store}` counts and lists
  only that store's tickets, during the unit's stays there. A moved unit shows
  its earlier issues and costs on the earlier store's URL (see `stays`).
- **Writes** (PATCH, move, replace, delete, photos) are 404 anywhere but the
  store the unit is at now (for a replaced unit, the one it was last at).
- **Responses.** Reads are the shapes above, unwrapped. Every write answers
  `{data: …}` (201 on create): the provider, the type, the store's
  `{utility, label, provider}`, the unit as `GET …/{unit}` gives it (after a
  move, as the store it left sees it), or the new photos. Deletes are 204.
- Every unit row has `stay` (the open stay here, else the latest one that
  ended). `past_equipment` has each unit once: those with no open stay here.
  A unit that left and came back is in `equipment` only.
- `issues_total`: non-cancelled ticket issues at the store that have a catalog
  issue, each once (= those on any unit + the `other_issues` counts). Typed-in
  "other" issues are in neither. `other_issues` is per ticket issue, so one
  reported before a machine was installed appears there.
- `shared_with`: units that list at least one of the same ticket issues at
  this store, of any type (Walk-in and Upright Freezer both take "Freezer").
- `priority` on an issue row is the assigned priority, else the submitted one.
  `per_page` is 1–50 (default 10); the page is Laravel's flat paginator
  (`data`, `total`, …), as the store's issue history.
- `costs` covers every listed ticket issue, cancelled ones included, zeros too.
  A ticket shared by two units shows its full cost on each.
- `installed_on` cannot be in the future, nor after the unit left its first
  store. `status` cannot be set to `replaced` by POST/PATCH; PATCHing a
  replaced unit to another status undoes the replacement (its stay reopens). PATCH also takes `equipment_type_id`.
- Move and replace of a replaced unit → 422 `status`.
- Deleted providers and types have no restore route: adding the same name again
  brings the old one back. A new `group_name` that already exists reuses that
  group. `units_count` counts every unit not deleted, replaced ones included.
- A replaced photo (`attachments/{a}/edit`) keeps its `photo_type`.
