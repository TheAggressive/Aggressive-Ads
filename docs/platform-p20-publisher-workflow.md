# Platform P20 — Publisher workflow

## Status

- Phase: **P20 — Publisher workflow**; tracking: #264.
- Roadmap state: `[x]` — complete; decided by the maintainer on 2026-12-15.
- Owner: plugin maintainers.
- Last audited: 2026-12-15.
- Authoritative environments: the CI lanes in
  [build and release](build-and-release.md), with Stripe simulated; real MySQL
  for uniqueness and claim evidence.

This is the phase contract. Built: the campaign message log (schema
47), replacing the two notes fields; the account owner and the review queue's
safe bulk actions; renewal offers and one-click acceptance (schema 48);
approval without review for an unchanged renewal; and under-delivery
detection with the waive decision (schema 49); make-good flights and
make-good credits (no schema change); and the staff *Under-delivery* screen.
The exit evidence is below. It extends the
campaign lifecycle ([campaign workflow](campaign-workflow.md)) and the P19
commercial model ([P19](platform-p19-billing-domain.md)); it may coordinate
both but never rewrites a ledger entry, an invoice, a delivery event or an
audit row.

## Decisions taken before implementation

Taken with the maintainer on 2026-12-13:

1. **Renewal is an offer the advertiser accepts in one click.** Before a
   campaign ends the advertiser is emailed and sees *Renew* in the portal.
   Accepting makes the next flight on the same package and creatives, starting
   when the current one ends. Unchanged creatives on an unchanged package skip
   re-review; anything changed goes through review as now. The renewal is
   billed like any approval, so a prepay renewal waits for payment.
2. **Make-goods are chosen per case by staff**: either a free make-good flight
   linked to the original, which delivers the shortfall and is never invoiced,
   or an account credit through Stripe for the undelivered share. The original
   sale, invoice and ledger entries are never changed.
3. **Under-delivery** is measured only for line items with an impressions or
   clicks goal. A flight is flagged *at risk* while it runs when pacing says it
   is behind, and recorded *under-delivered* when it ends below a threshold of
   its goal — 90% by default, a setting.
4. **Messages are a threaded log.** Each campaign has one append-only log of
   messages, each either internal or advertiser-visible. The two existing
   notes fields are carried into it once.

   *Refined when built (2026-12-14):* the review feedback and staff-only
   notes fields are carried; the advertiser's own notes for the reviewer
   (`_aggr_advertiser_notes`) stay a campaign field. They are part of what was
   submitted, edited with the campaign and its revision and proposed changes,
   not a turn in a conversation.

## Outcome

Publisher staff can run the commercial life of a campaign without leaving the
plugin: they own their accounts' campaigns, act on many at once where that is
safe, renew what is ending, notice what is under-delivering, and make it good,
while every commercial, delivery, audit and communication fact stays exactly
as it happened.

## Scope boundary

In scope:

- staff ownership of campaigns (an account owner), separate from the reviewer
  who claims a review;
- bulk staff actions limited to the safe set below;
- the renewal offer, acceptance and its expiry;
- expiry notices: the existing seven-day ending notice gains the renewal offer,
  and an ended notice summarises delivery;
- under-delivery detection, the at-risk and under-delivered lists, and their
  resolution;
- make-good flights and make-good credits;
- the campaign message log, its authorization and its notifications.

Out of scope:

- automatic make-goods without a staff decision;
- renewal at a negotiated price (a changed price is a new campaign through
  review, or a staff-issued credit afterwards);
- recurring subscriptions or automatic renewal without the advertiser's click;
- sales intelligence and renewal forecasting ([#284](platform-opportunities.md));
- bulk approve or reject: each needs its own review and advertiser feedback;
- changing P19's ledger rules, invoice lifecycle or eligibility guard.

## Entry criteria

- P19 is complete: [exit evidence](platform-p19-billing-domain.md#exit-evidence-and-decision)
  recorded and #263 closed. Make-good credits use P19's credit notes; renewals
  use its order, invoice and hold.
- Line-item goals and pacing state (P6) and campaign goal progress
  (`Domain\Report_Goal`) are stable; under-delivery reads them and does not
  re-derive them.
- `Workflow\Campaign_Copier` is the only way a campaign is copied.
- The complete P0 regression baseline is green before implementation starts.

## Canonical model and ownership

### Account owner — campaign meta `_aggr_account_owner`

The staff user responsible for the campaign's commercial life. Distinct from
the reviewer a review claim records (`reviewed_by`), which stays as it is.
Set by staff with `aggr_review_campaigns` and the right to edit the campaign;
written by `Workflow\Campaign_Owners` and audited (`campaign.owner_changed`,
with the owner it replaced). A renewal or make-good inherits it. An
advertiser's messages are emailed to the owner; with no owner, to every
reviewer.

*Refined when built (2026-12-14):*

- The owner must hold `aggr_review_campaigns`, not merely `aggr_access_staff`:
  the owner is who answers the advertiser's messages, so they must be able to
  read and reply to them. An owner who later loses it owns nothing — the
  review screen shows no owner and messages fall back to every reviewer.
- Assignment changes nothing the advertiser submitted, so it neither takes
  nor bumps the campaign's revision. Two people assigning at once is resolved
  by the later write, and the audit shows both changes.

### Message — `aggr_campaign_messages`

| Column | Notes |
|---|---|
| `id` | |
| `campaign_id`, `org_id` | the org is copied at write, so a tenant check never needs the campaign |
| `visibility` | `internal` or `advertiser` |
| `kind` | `message`, or `feedback`: the reason behind a review decision, which the portal also shows as the current feedback |
| `author_id`, `author_kind` | `staff`, `advertiser` or `system` |
| `body` | plain text, at most 2,000 characters |
| `origin` | NULL for what a person writes; a stable key, unique, for a row the plugin writes on someone's behalf, so a retry cannot duplicate it |
| `created_at_ts` | |
| `redacted_at_ts`, `redacted_by`, `redaction_reason` | redaction blanks `body` once; the row stays |

Append-only: no edit, no delete except with the campaign's own deletion and
uninstall. An advertiser can write only `advertiser` messages, on campaigns of
their own organization. Required feedback on *changes requested* and
*rejected* is written by the transition as an `advertiser` message, so the
advertiser sees the reason where they see every other message.

### Renewal — `aggr_renewals`

| Column | Notes |
|---|---|
| `id` | |
| `source_campaign_id` | unique: one renewal per flight |
| `renewal_campaign_id` | null until accepted |
| `org_id` | |
| `state` | `offered`, `accepted`, `declined`, `expired`, `failed` |
| `price_minor`, `currency` | the package price shown when the advertiser clicked |
| `offered_at`, `expires_at`, `decided_at`, `decided_by` | |
| `last_error_code` | for `failed` |

The renewal campaign is a normal campaign made by `Campaign_Copier`, starting
when the source ends (or at acceptance if the source has already ended) and
lasting the package's duration.

*Refined when built (2026-12-14), `Workflow\Campaign_Renewals`:*

- **Who offers.** The hourly ending-soon sweep offers every live or paused
  campaign ending within seven days, before it sends the ending email, which
  then links to the offer. Staff offer through the bulk route
  (`offer_renewal`); there is no separate per-campaign route.
- **Lifetime.** An offer is shown until 14 days after the source ends, then
  the sweep marks it `expired`. A finished campaign can still be renewed from
  its own page for as long as its package is offered: the row is made at
  acceptance if there was no offer. A declined or expired offer is not shown
  again on a campaign that is still running.
- **Dates.** The renewal starts at the midnight after the source's last day
  (whatever time its end was stored at, so the two never share a day), or
  today if that has passed. It lasts the package's duration; for a package
  whose length the advertiser chooses, the source's own length.
- **Price.** The price the page showed is posted with the click and compared
  with the package's current price; a difference is refused (409) and the page
  shows the new price. The accepted price is recorded on the row and is the
  renewal campaign's price snapshot, which billing invoices at approval.
- **One renewal, even under two clicks.** Acceptance is claimed with a
  conditional update, then the campaign is made and recorded. A claim whose
  request died is free again after 10 minutes. If any step fails, the copy is
  discarded and the row is `failed` with its error code, retryable.
- **Deletion.** Deleting the source deletes its row. Deleting the renewal
  campaign makes the source renewable again (`failed`,
  `aggr_renewal_deleted`).
- **Review.** The renewal is submitted like any campaign; the review screen
  shows *Renewal of* with the source's title. An unchanged one approves itself
  at once (below).
- **Unchanged renewals skip review.** The renewal is recorded on its row
  before it is submitted, so the state machine can take a system-only edge,
  `aggr_submitted → aggr_approved`, in the same request. The edge carries
  `GUARD_UNCHANGED_RENEWAL`, the reviewer's own `GUARD_APPROVABLE` and
  `EFFECT_PUBLISH`, so approval publishes exactly as a reviewer's would and
  billing records the sale (a prepay renewal still waits for payment). The
  advertiser hears *approved* once; no reviewer is emailed. The portal says
  *approved without review* or *in the review queue* accordingly.
  `Workflow\Renewal_Approval_Guard` reads repositories only (the renewal
  workflow depends on the state machine, so the guard cannot depend on it),
  and `Domain\Renewal_Match` decides "unchanged". Built 2026-12-14.
- **What "unchanged" means.** All of: the row is `accepted` for this
  campaign; the source still exists in a renewable status; the same package,
  still offered, at the price and currency accepted; the same placements,
  default link and click tracker; the same ads, compared by placement, size,
  kind, stored file checksum, link and alt text; the same flight, meaning it
  starts no earlier than the day after the source ends, lasts the package's
  length (or the source's, for a custom-length package) and has the accepted
  price as its budget; and no reviewer has ever
  sent this campaign back (redacted feedback still counts). A source ad
  with no stored checksum cannot vouch for its copy. Anything else goes to
  review.
- **The clock also checks submitted campaigns.** The hourly sweep settles
  every status with a system exit, which now includes `aggr_submitted`. For a
  campaign that is not a renewal this is one indexed lookup that finds no row.
  A renewal that missed approval at submission is approved by a later sweep
  only if every condition above then holds.
- **Owner.** The renewal inherits the source's account owner, audited as
  `campaign.owner_changed` with `carried_from`.
- **The plain copy stays.** The portal's *Duplicate campaign* and the campaign
  list's *Run again* still copy into a new draft with no dates; the
  More-actions label no longer says *Renew* for a finished campaign.

### Shortfall — `aggr_delivery_shortfalls`

| Column | Notes |
|---|---|
| `id` | |
| `campaign_id`, `line_item_id`, `org_id` | unique on `line_item_id` |
| `metric` | `impressions` or `clicks` |
| `goal`, `delivered`, `threshold_pct` | as measured when the flight ended |
| `state` | `at_risk`, `underdelivered`, `met`, `made_good`, `credited`, `waived` |
| `detected_at`, `resolved_at`, `resolved_by`, `resolution_reason` | |
| `make_good_campaign_id`, `credit_movement_id` | what resolved it |

`at_risk` rows are a projection and may be deleted when pacing recovers;
`underdelivered`, `met` and every resolved row are facts and are never deleted.

*Built (2026-12-14), with refinements:*
- **`met` is recorded too.** A finished flight at or above the threshold gets
  a `met` row, so the catch-up sweep can tell a measured flight from one it
  missed without rescanning every finished flight.
- **Measured once its delivery is final.** A finished flight is measured
  after the rollup reconciler has rebuilt its last UTC day
  (`aggr_rollups_reconciled_through`), not at the moment it completes, so an
  event recorded late still counts. The same hourly sweep is the catch-up.
- **Only flights that end after measuring starts.** `aggr_shortfalls_since`
  is set when the table is installed; earlier flights are never measured, so
  a site's history is not turned into a backlog. With no marker nothing is
  measured.
- **The threshold is stored with the row**, so changing the setting later
  does not reinterpret past decisions. The setting is Settings → Delivery,
  50–100%, clamped like the viewability threshold.
- **At-risk sweep.** Running goal flights are read 100 at a time from a
  cursor that wraps, so every flight is revisited however many there are.
- **Waive** needs `aggr_publish` and a reason (at most 500 characters),
  audited `shortfall.waived`. `GET /delivery/shortfalls` needs
  `aggr_review_campaigns`.

### Make-good flight

A campaign copied from the original with `_aggr_make_good_of` set, a goal equal
to the shortfall and the same creatives. Its commercial standing is a new
`Commercial_Standing` basis, `make_good`: eligible with no order, because
nothing is sold. A priced campaign without a recorded sale stays held as
`unrecorded`, so only the make-good workflow may set this basis.

*Built (2026-12-15), with refinements:*
- **`Workflow\Make_Goods`.** Claims the shortfall, copies the original
  (`Campaign_Copier::AS_MAKE_GOOD`, titled "(make-good)"), marks it, carries
  the account owner over, sets its line item's goal to `goal − delivered` in
  the same metric, dates it from tomorrow for the original's length (the
  package's days, as a renewal is), and submits it to the review queue. A
  reviewer approves it like any campaign.
- **Nothing is sold.** The copy keeps the original's budget because a
  campaign needs one; `Orders::sale()` returns nothing for a marked campaign,
  so approval records no order and no invoice, and `Commercial_Eligibility`
  stores the `make_good` basis.
- **Staff only change it.** `Security\Ownership` refuses `edit_` and
  `delete_` on a marked campaign to anyone without `aggr_review_campaigns`, so
  every editor, creative, line-item and withdraw path refuses the advertiser
  through the capability it already checks. The copier refuses a make-good as
  a source and renewals never offer one. The portal derives its controls from
  the same capability.
- **The marker** is `Repository\Make_Good_Repository`, protected post meta
  (underscore-prefixed, not registered for REST), written once by the
  workflow and never copied.
- **Failure** part-way removes the copy and releases the claim
  (`shortfall.make_good_failed`); the shortfall stays `underdelivered`.

### Make-good credit

*Built (2026-12-15).* `Workflow\Shortfall_Credits`, `aggr_manage_billing`
only. The amount is `Shortfall_Rules::credit_amount()`: the undelivered share
of the **sale invoice's total**, in integer arithmetic, rounded down. (The
contract said "paid"; the total is what was sold, and Stripe's cap below
already limits a paid invoice to what was paid and an open one to what is
still owed.) Issued through `Credit_Notes::credit_against()`, the same
computed-credit path as a package downgrade, capped at what Stripe says is
left, keyed `aggr-shortfall-{site}-{id}` and tagged `aggr_shortfall` in the
note's metadata. The shortfall's `credit_movement_id` is the recorded credit's
money movement. Needs an open or paid invoice for the campaign's sale;
otherwise `409 aggr_shortfall_no_invoice`.

### Resolving once

`Shortfall_Repository::claim()` moves the row out of `underdelivered` before
any campaign is made or any money moves; `settle()` fills its link;
`release()` returns an unsettled claim to `underdelivered` when the work
failed. A claim left unsettled for 10 minutes (the request died) may be
retaken, but only as the same resolution: a credit that may already have
reached Stripe is retried as a credit under the same key, never also made
good.

## Invariants

- No P20 workflow updates or deletes a ledger entry, invoice, order, money
  movement, delivery event, rollup or audit row. Compensation is always a new
  fact (a make-good campaign or a credit) linked to the shortfall.
- One renewal per flight, enforced by a unique key; one shortfall per line
  item, enforced by a unique key.
- A shortfall is resolved at most once: the resolving update is conditional on
  `state = 'underdelivered'`.
- A make-good credit is bounded by P19's creditable amount for the original
  invoice, and its idempotency key is the shortfall id.
- A shortfall is claimed before it is compensated, and a dead claim is retaken
  only as the same resolution, so it is never both made good and credited.
- An internal message is never shown to, emailed to or exported for an
  advertiser. Tenant and visibility are checked in the repository query, not
  only in the controller.
- Bulk actions run each item through the same workflow, authorization and
  revision check as a single action; a bulk request is never a separate path.
- Renewal auto-approval happens only when every condition holds: same package,
  package still active, its current price equals the price accepted, no
  placement, link or ad differs from the source, the flight starts after the
  source ends with the same length and budget, the source is still in a
  renewable status, and no reviewer has sent the renewal back. Otherwise the
  renewal is submitted for review.

## Migration and compatibility contract

- Schema 47 (built) adds `aggr_campaign_messages` and schema 48 (built)
  `aggr_renewals`, on install, repair and every site of a network; uninstall
  and site deletion drop them. The shortfall table arrives with its slice.
- The old `_aggr_internal_notes` and `_aggr_review_notes` fields are not
  carried into the log. The only site that held them ran a one-time move
  during development, and every other install starts from the 2.0.0 baseline,
  which never had them (decision 2026-12-14). The `origin` column stays as the
  idempotency key for anything the plugin writes on someone's behalf.
- `Campaign_Copier` keeps its current renew/duplicate behaviour for staff;
  the advertiser's *Renew* uses the renewal workflow instead.
- Rollback before release is a revert. After release, the new tables are
  additive and older code ignores them.

## Workflows and API

| Workflow | Who | Route |
|---|---|---|
| Assign account owner (one or many) | `aggr_review_campaigns` | `POST /review/campaigns/bulk` with `assign_owner` (built) |
| Post a message | staff: either visibility; advertiser: `advertiser` only | staff: `POST /review/campaigns/{id}/messages`; advertiser: the portal form (built) |
| Read older messages | `aggr_review_campaigns` | `GET /review/campaigns/{id}/messages?before=` (built) |
| Redact a message | `aggr_review_campaigns` | `POST /review/campaigns/{id}/messages/{mid}/redact` (built) |
| Offer a renewal (also sent by the ending sweep) | system; staff with `aggr_review_campaigns` | `POST /review/campaigns/bulk` with `offer_renewal` (built) |
| Accept or decline a renewal | advertiser of the org | portal form (built) |
| List at-risk and under-delivered | `aggr_review_campaigns` | `GET /delivery/shortfalls`; the *Under-delivery* screen (built) |
| Resolve with a make-good flight | `aggr_publish` | `POST /delivery/shortfalls/{id}/make-good` (built) |
| See what a credit would give | `aggr_manage_billing` | `GET /delivery/shortfalls/{id}/credit` (built) |
| Resolve with a credit | `aggr_manage_billing` | `POST /delivery/shortfalls/{id}/credit` (built) |
| Waive, with a reason | `aggr_publish` | `POST /delivery/shortfalls/{id}/waive` (built) |
| Bulk action | as each item's action | `POST /review/campaigns/bulk` (built) |

The safe bulk set: assign owner, claim or release review, pause, resume, send
a renewal offer. A bulk request carries at most 50
campaigns and returns a result per campaign (`done`, `refused` with its
reason, or `failed`); nothing is rolled back because another item failed.

*Built (2026-12-14):* `Workflow\Campaign_Bulk_Actions`. Each campaign goes
through its own workflow — the state machine for claim, release, pause and
resume, `Campaign_Owners` for the owner — and a campaign whose status the
action does not apply to is refused (`409 aggr_bulk_not_applicable`) before
the workflow is asked, so a bulk *release* can never resubmit a campaign
waiting on the advertiser. One request counts once against a limit of 20 an
hour per person. A campaign whose workflow throws is reported `failed`
without the error's text and audited `campaign.bulk_failed`. Assigning one
campaign's owner is this route with one campaign: there is no second path.

**Detection.** A new hourly sweep, `aggr_detect_shortfalls`, marks a running line item `at_risk`
when `Report_Goal` says `behind` after half its flight; a recovered one is
cleared. Once a finished flight's last day is final (see the refinements
above), a line item with an impressions or clicks goal is recorded
`underdelivered` when delivered is below the threshold, otherwise `met`; an
`at_risk` row becomes that fact.

**Make-good credit amount.** `floor(invoice total × shortfall ÷ goal)` in the
invoice's currency, capped at what is still creditable on the original invoice
(see [Make-good credit](#make-good-credit)). Issued
through `Credit_Notes` as a `credit`, so P19's webhook, ledger and
reconciliation apply unchanged.

## Security, privacy and abuse cases

- Advertisers read messages only through a query restricted to their
  organization and `visibility = 'advertiser'`; tests assert an internal
  message never appears in portal HTML, REST, emails or exports.
- Message bodies are plain text, escaped on output, length-bounded and rate
  limited per user with the existing limiter.
- A renewal acceptance is a nonce-protected portal form by an org member; the
  price shown is stored and the acceptance refused if the package price has
  changed since the page was rendered.
- Make-good and credit are separate capabilities, so a reviewer cannot move
  money and a billing manager cannot create delivery.
- Bulk requests are capability-checked per item and size-capped.
- Threat model additions: message disclosure across tenants, internal note
  leakage by email, duplicate compensation, and renewal at a stale price.

## Failure, recovery and rollback

- **Renewal copy fails part-way:** the renewal is `failed` with its error, the
  copy's own draft is removed, and staff or the advertiser can retry; the
  unique key prevents a second renewal campaign.
- **Make-good campaign creation fails:** the shortfall stays `underdelivered`;
  nothing is half-resolved.
- **Stripe unavailable for a make-good credit:** P19's behaviour — nothing is
  posted, the request reports the failure, and the shortfall stays
  `underdelivered` until a retry succeeds.
- **Notification failure** never reverses a message, renewal or resolution;
  P5's bounded retry applies.
- **Detection missed** (cron down): the sweep records shortfalls for flights
  that completed while it was not running, so nothing ends unmeasured.

## Performance and scale contract

- Nothing in this phase runs on the fill path; it reads no P20 table.
- The shortfall sweep reads goals and totals in batches of 100 through the
  rollup repository; it never scans raw events.
- Message lists and the shortfall list are paginated (25 per page) and indexed
  by campaign and by state.

## Observability and operations

- Site Health: shortfalls left `underdelivered` for more than 14 days, and
  renewals in `failed` (built: `Install\Publisher_Health`).
- Audit entries: `campaign.owner_changed`, `message.redacted`,
  `renewal.offered|accepted|declined|failed` (an accepted renewal that
  approved itself carries `auto_approved: true`; refined 2026-12-14),
  `shortfall.recorded|made_good|credited|waived`.
  Expiry is one bounded update by the sweep and is recorded in the row's
  state, not audited per offer (refined 2026-12-14).
- The runbook gains: retrying a failed renewal, resolving a shortfall, and
  what the ended notice reports.

## Accessibility and internationalization

New staff screens use the existing admin components; dialogs follow the P19
credit dialog's focus and Escape behaviour.

*Built (2026-12-15):* *Advertising → Under-delivery* (`Admin\Shortfall_Screen`,
`aggr_review_campaigns`), in DataViews like the Billing screen. With no filter
it lists what needs attention (behind pace or finished short); a state filter
shows the rest, and a made-good row links to the flight that was made. Each
action is offered only to those who may take it: *Make good* and *Waive* need
`aggr_publish`; *Credit* needs `aggr_manage_billing` and billing on or
invoices left. The credit dialog asks the server for the amount when it opens
(`GET …/credit`, which sends nothing to Stripe) and names it on the button;
a flight with no invoice says why there is nothing to credit. Waiving needs
a reason; the other two take an optional one. Portal additions (messages, renew)
are server-rendered forms with labelled fields and announced results. Every
new string is translatable; amounts use `Money::format()`.

## Required executable evidence

- Pure tests: make-good credit amount, renewal auto-approval conditions,
  shortfall classification at the threshold boundary.
- Integration: one renewal per flight under two concurrent accepts; stale
  price refused; changed creative goes to review; prepay renewal held until
  paid.
- Integration: shortfall recorded at completion and by the catch-up sweep;
  resolved once under two concurrent resolutions; make-good flight eligible
  with no order; credit through simulated Stripe with the shortfall as key;
  Stripe outage leaves it unresolved.
- Ledger, invoices and delivery rows byte-identical before and after every
  resolution.
- Message privacy across REST, portal HTML, email and export, for another
  organization and for internal visibility.
- Migration of the two notes fields, idempotent and on multisite.
- Bulk: per-item authorization, partial failure, cap.
- Browser and axe coverage for the shortfall list, resolution dialogs, the
  message thread and the portal renew flow.
- The complete P0 baseline, packaging and installed-artifact acceptance.

## Documentation deliverables

`domain-model.md`, `data-schema.md`, `rest-api.md`, `roles-and-capabilities.md`,
`threat-model.md`, `campaign-workflow.md` (renewal and make-good), `runbook.md`,
`administration.md`, the advertiser-facing renewal text, and
`platform-implementation-progress.md`.

## Exit criteria

P20 may move to `[x]` only when:

1. An advertiser renews in one click; an unchanged renewal is approved without
   review and billed as a sale; a changed one is reviewed.
2. Under-delivery is flagged in flight and recorded at completion at the
   configured threshold, including flights that ended while cron was down.
3. A shortfall is resolved exactly once, by a make-good flight or a credit,
   and no earlier commercial or delivery record changes.
4. Internal messages are proven private across every surface; advertisers see
   and reply to visible ones.
5. Bulk actions are per-item authorized and report partial failure.
6. Every failure above has its stated behaviour, proven.
7. The P0 baseline, packaging and installed-artifact acceptance are green.

## Exit evidence and decision

Collected 2026-12-15, against the exit criteria above.

1. **Renewal.** `CampaignRenewalsTest`: renewed once under two accepts, a
   changed price refused, an unchanged renewal approved without review, sold
   at the accepted price and, for a prepay organization, held for payment; a
   changed one, or one sent back, reviewed. Browser:
   `campaign-renewal.spec.ts`. #438, #440, #441.
2. **Detection.** `ShortfallsTest`: at risk in flight and cleared on
   recovery; recorded once at the threshold, which is the setting, after the
   last day is final, whenever the sweep next runs (it looks back to when
   measuring began, not to its last run). #441.
3. **Resolved once, nothing earlier changed.** `MakeGoodsTest`: two
   resolutions at once, a dead claim retaken only as itself, a credit quoted
   then given through simulated Stripe keyed by the shortfall, a Stripe
   refusal leaving it open, and orders, invoices, money movements, ledger and
   rollups identical before and after. Browser: `shortfalls.spec.ts`. #446
   and the screen.
4. **Message privacy.** `CampaignMessagesTest`: another organization can
   neither read nor write; an internal message never reaches the portal or
   an email; a removed one is not emailed on retry. The plugin has no
   personal-data export that includes messages, so there is no export
   surface to prove. #437.
5. **Bulk.** `CampaignOwnersBulkTest`: each campaign authorized by its own
   workflow, one failing never undoes the others, the cap and rate limit.
   #438.
6. **Failures.** A renewal copy failing part-way, or refused at submission,
   leaves nothing behind and can be retried (`CampaignRenewalsTest`); a
   make-good that fails, or a credit Stripe refuses, leaves the shortfall
   open (`MakeGoodsTest`); flights that ended while the sweep was not running
   are measured on its next run (`ShortfallsTest`). Notification failure is
   proven only for messages (a removed message is not sent on retry). Renewal
   and make-good mail goes out from the state machine's notification hook
   after the status is saved, which catches and audits a failure, so a send
   cannot undo the change; no P20 test forces one.
7. **Baseline.** CI on each PR: unit, integration, multisite, browser shards
   with axe, packaging and installed-artifact acceptance.

**Not covered:** a make-good credit against a real Stripe sandbox (it uses
the `Credit_Notes` path proven in P19's sandbox run, #263), and translations
of the new strings, which wait for the next translation run.

Decision: **complete** — decided by the maintainer on 2026-12-15; #264 is
closed with this record.
