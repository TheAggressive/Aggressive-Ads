# Campaign workflow

## Statuses

Registered with `register_post_status()` as non-public, non-internal, protected, excluded from search.

| Slug | Label | Meaning |
|---|---|---|
| `aggr_draft` | Draft | Advertiser is editing. Not in the staff queue. |
| `aggr_submitted` | Submitted | In the queue, unclaimed. |
| `aggr_review` | In Review | Claimed by a named reviewer. |
| `aggr_changes` | Changes Requested | Back with the advertiser, editable. |
| `aggr_approved` | Approved | Passed review; publication pending. |
| `aggr_scheduled` | Scheduled | In the live set; start date is in the future. |
| `aggr_live` | Live | In the live set; inside the window. |
| `aggr_paused` | Paused | Occupies the live set; fill skips it. |
| `aggr_complete` | Completed | Past end date. **Terminal.** |
| `aggr_cancelled` | Cancelled | Terminated early. **Terminal.** |
| `aggr_rejected` | Rejected | Review refused. |

### Why the slugs are short

`wp_posts.post_status` is `varchar(20)`. `aggr_scheduled` is 14 characters. A longer invented slug (`aggr_changes_requested` is 26) would truncate on write and then never match on read, producing campaigns that exist in no status at all.

## Transitions

`Domain\Transition_Table` is the single source of truth. An edge absent from this table cannot happen.

| From | To | Actor | Capability | Guard |
|---|---|---|---|---|
| `aggr_draft` | `aggr_submitted` | advertiser | `aggr_submit_campaign` + `edit_aggr_campaign` | Validator passes; the total sent is what the campaign costs now ([below](#the-price-a-draft-is-submitted-at)) |
| `aggr_draft` | `aggr_cancelled` | advertiser | `delete_aggr_campaign` | — |
| `aggr_submitted` | `aggr_draft` | advertiser | `edit_aggr_campaign` | Unclaimed (`_aggr_reviewed_by` is `0`) |
| `aggr_submitted` | `aggr_review` | staff | `aggr_review_campaigns` | Sets `_aggr_reviewed_by` |
| `aggr_submitted` | `aggr_changes` | staff | `aggr_review_campaigns` | Non-empty review notes, recorded as a feedback message |
| `aggr_review` | `aggr_submitted` | staff | `aggr_review_campaigns` | Unclaim; clears `_aggr_reviewed_by` |
| `aggr_review` | `aggr_changes` | staff | `aggr_review_campaigns` | Non-empty review notes |
| `aggr_review` | `aggr_rejected` | staff | `aggr_review_campaigns` | Non-empty review notes |
| `aggr_review` | `aggr_approved` | staff | `aggr_review_campaigns` + `aggr_publish` | Validator passes again; a proposal campaign still carries its accepted terms (#282) |
| `aggr_submitted` | `aggr_approved` | **system** | — | Unchanged renewal (P20), validator passes again and accepted proposal terms unchanged; same publish effect as a reviewer's approval |
| `aggr_changes` | `aggr_submitted` | advertiser | `aggr_submit_campaign` | Validator passes; a total sent must be the price it carries; increments `_aggr_revision` |
| `aggr_changes` | `aggr_cancelled` | advertiser | `delete_aggr_campaign` | — |
| `aggr_rejected` | `aggr_draft` | staff | `aggr_review_campaigns` | Reopen |
| `aggr_approved` | `aggr_scheduled` | **system** | — | `start_ts > now` |
| `aggr_approved` | `aggr_complete` | **system** | — | `now > end_ts`; tried before going live |
| `aggr_approved` | `aggr_live` | **system** | — | `start_ts <= now` |
| `aggr_scheduled` | `aggr_complete` | **system** | — | `now > end_ts`; tried before going live |
| `aggr_scheduled` | `aggr_live` | **system** | — | `now >= start_ts` |
| `aggr_scheduled` | `aggr_paused` | staff | `aggr_review_campaigns` | — |
| `aggr_scheduled` | `aggr_cancelled` | staff or advertiser | `delete_aggr_campaign` | Busts fill cache |
| `aggr_live` | `aggr_paused` | staff | `aggr_review_campaigns` | — |
| `aggr_live` | `aggr_cancelled` | staff | `aggr_review_campaigns` | Busts fill cache |
| `aggr_live` | `aggr_complete` | **system** | — | `now > end_ts` |
| `aggr_paused` | `aggr_scheduled` | staff | `aggr_review_campaigns` | Resume. Busts fill cache; `apply()` then settles it, so a started campaign goes live at once |
| `aggr_paused` | `aggr_cancelled` | staff | `aggr_review_campaigns` | — |

**Only the clock puts a campaign live.** Every edge into `aggr_live` is a system edge guarded by the start date and, with billing on, by commercial eligibility. Resuming returns a paused campaign to `aggr_scheduled` and lets the clock decide: one paused before its start date waits for it, and one already started goes live in the same request. Resume used to go straight to `aggr_live`, which skipped the start date and was a second way into live for billing to guard. `TransitionTableTest::test_only_the_clock_puts_a_campaign_live` pins this.

`aggr_complete` and `aggr_cancelled` have no outgoing edges. A completed campaign is duplicated into a new draft, never reopened — renew and duplicate are the same copy operation, not a transition. Nothing re-enters `aggr_draft` except a staff reopen from `aggr_rejected`. An advertiser who wants to change a submitted campaign either withdraws it (only while unclaimed) or waits for changes to be requested.

### Acting for an advertiser

Staff do not silently operate inside a client's portal. They enter an
**acting-as session** from the review screen, and leave it explicitly from the
rail, which shows the organization's name on every portal screen for as long as
one is open. Both ends are audited (`onbehalf.session_started`,
`onbehalf.session_ended`).

**A session changes scope, never permission.** It tells `Portal\View_Data`
which organization the screens are about; it grants nothing. Every capability
check and every `Security\Ownership` decision is unchanged while one is open,
so a staff member acting for a client can do exactly what their own
capabilities already allowed against that client's objects. If entering a
session granted anything, it would be a privilege-escalation primitive any
reviewer could point at any organization.

The session is re-authorized on **every read**, not trusted from the moment it
started: stored state outlives the grant that allowed it, so a reviewer whose
capability is withdrawn stops acting immediately rather than at the next
expiry. Sessions also lapse on their own after four hours, enforced on read
rather than by cron, because a sweep running late would leave one live.

It is explicit at both ends deliberately. The failure mode of an implicit
session is a staff member editing a client's live campaign believing it is
their own — and the portal looks identical either way.

### Editing a finished campaign

Editing a completed campaign is not reopening it, and the two must not be
confused. Staff may correct the record of a campaign in any status (see below),
but the campaign stays where it is: a corrected `aggr_complete` campaign is
still complete, and running it again is still a copy into a new draft. What an
edit changes is the stored campaign, never its position in the workflow.

This has a consequence worth stating plainly, because it is a deliberate
trade-off rather than an oversight. `aggr_rollups` already holds impressions
and clicks for a campaign that has run. Editing that campaign afterwards
changes the stored configuration but not the recorded numbers, so the two can
describe different things: the rollups belong to the configuration that
actually served, which may no longer be the one on screen. The audit row for
each on-behalf edit records who changed what and when, which is what makes the
divergence explainable after the fact.

### Make-good flights (P20)

Staff resolve an under-delivered flight with a free *make-good* flight:
`Workflow\Make_Goods` copies the campaign (titled "(make-good)"), marks it
`_aggr_make_good_of`, aims its line item at what was not delivered, dates it
from tomorrow for the original's length and submits it as staff. It is then
reviewed and approved like any campaign. Billing records no sale for it
(commercial basis `make_good`), and only staff may change, withdraw, copy,
renew or delete it; the advertiser reads it in the portal. See
[P20](platform-p20-publisher-workflow.md#make-good-flight).

## Editing, and the edit window

Capability answers *whether* a user may touch a campaign. The edit window
answers *when*. They fail differently on purpose — a capability failure is a
403 and means the user should not be here, a window failure is a 409 and means
not right now.

| Actor | May edit in |
|---|---|
| advertiser | `aggr_draft`, `aggr_changes` |
| staff (`aggr_review_campaigns`) | every status |

`Workflow\Edit_Window` is the single answer. Six call sites gate editing — the
campaign editor, both creative-manager paths, and the `editable` flag on the
portal row and the REST detail — and they only agree because they all ask it.
A screen that computed the rule itself would eventually offer a button that
409s.

Staff editing outside their own organization is an **on-behalf edit**:

- it is audited as `campaign.edited_on_behalf`, not `campaign.draft_updated`,
  because a timeline is read to answer "who changed this" and an unfamiliar
  name against an ordinary edit event reads the same whether staff fixed a typo
  or an account was misused;
- it busts fill cache when the campaign is serving, so the correction reaches
  the page immediately rather than after a TTL;
- it drops the future-start rule, for the same reason approval does: staff edit
  campaigns that have already started, and moving the date to satisfy the rule
  would rewrite when the campaign actually ran;
- it shows the advertiser's own wizard with a banner naming the organization,
  because otherwise the only clue the edits land on someone else's live
  campaign is an org name that reads as your own.

Membership decides whether an edit is on-behalf, not capability. A reviewer who
genuinely belongs to the organization is editing their own work, and recording
that as on-behalf would make the timeline read as though an outsider reached in.

Widening the window did not widen anyone's reach: `Security\Ownership` still
decides which campaigns a user can address at all, so an advertiser from
another organization is refused in every status.

Editing a campaign that is already serving re-checks creative coverage on
**every** save, not only when a wizard step advances. Coverage used to be
verified only on the way out of a wizard step, which was safe while the only editable
statuses were draft and changes — an incomplete draft is expected, and
submission catches it later. Once staff could edit a `live` campaign that
stopped holding: the save busts fill cache, so a placement left without a
creative would reach the page immediately and serve nothing.

The check judges the placements the save *leaves in place*, not the stored
ones. A single request can change `placement_ids` and advance the step
together, and reading the stored value there validates the set the campaign is
moving away from.

### Creating for an advertiser

Staff also create campaigns on an advertiser's behalf, from the review queue.
This is the **only** place in the plugin where organization identity comes from
input rather than from an object that already carries one — everywhere else the
org is read off the campaign being acted on. That makes it the one place the
rule "advertiser input must never be trusted for organization identity" has to
be enforced rather than inherited.

It has its own route — `POST /aggr/v1/campaigns/for-advertiser`, gated on
`aggr_review_campaigns` — rather than an `org_id` parameter on the ordinary
create. Overloading create would leave `org_id` ignored on update and
authoritative on creation, which is the kind of asymmetry nobody remembers at
the call site; `POST /aggr/v1/campaigns` still derives the tenant from the
caller, and that is asserted.

`Campaign_Editor::create_for_org()` checks the capability again anyway. That is
not redundant: the admin screen reaches the editor through the same method, and
a rule enforced at one door only holds until somebody adds another.

Both gates refuse with 403, which makes them hard to tell apart in a test — the
permission callback answers `rest_forbidden` and the editor `aggr_forbidden`,
so the route test asserts the code rather than the status. A status-only
assertion passes with the route's gate downgraded to any advertiser, which is
how that test was first written. It refuses an id that
names no organization, and an id naming a post of the wrong type — a campaign
id and an org id are both post ids, so a transposed parameter is a plausible
mistake, and the result would be a campaign owned by nothing that no org-scoped
query returns and no advertiser can reach.

The draft is audited as `campaign.created_on_behalf` and opens in the
advertiser's own wizard, from which point it is an ordinary on-behalf edit.

**A copy belongs to the organization it was copied from, never the caller's.**
For an advertiser those are the same thing, since they can only read their own
organization's campaigns. For staff they are not: reading a client's campaign
is allowed, so deriving the target from the caller filed the copy, its snapshot
and its private creative bytes under whichever organization the staff member
happened to belong to.

**A copy or a renewal is a new sale at the package's price today.** Its price
snapshot is the package's current price and currency, not the source's, which
may be an older price or one agreed in a proposal. Billing invoices that
snapshot at approval, so a renewal is invoiced at the price the advertiser was
shown and accepted, and a negotiated discount cannot be copied into another
campaign. A make-good flight keeps its source's figure: it is owed delivery on
the original sale and is never invoiced.

## What every transition does

`Campaign_State_Machine::apply( int $campaign_id, string $to, array $context ): true|WP_Error`

```
1. verify the edge exists in TRANSITIONS
2. verify the actor holds the required capability
3. verify ownership (org-scoped, via map_meta_cap)
4. run the guard
5. run side effects that can fail   ← native fill cache bust, and taking a campaign's code, happen HERE
6. write post_status
7. write the transition's meta (timestamps, reviewer, revision)
8. write the audit row
9. dispatch the domain event
10. notifications (fire-and-forget; failure never reaches the caller)
```

Three properties this ordering buys:

**It never partially applies.** The native publisher's cache bust runs at step 5, *before* the status write at step 6. If a failable effect returns an error, the campaign is still `aggr_review` and the reviewer sees it — not a campaign marked approved with stale fill. A campaign is submitted only once its [code](platform-codes.md) has been counted, on both edges it is submitted by.

**It never throws for a merely illegal transition.** An advertiser POSTing `aggr_approved` is an expected event, not an exceptional one. `apply()` returns a `WP_Error`, writes an `outcome=denied` audit row, and the REST layer turns it into a 403. Exceptions are reserved for genuine faults.

**Notifications cannot roll back a business fact.** Step 10 is last and its failure is swallowed and logged. A submitted campaign stays submitted when the mail server is down. Recipient resolution, per-user receipts, and retry behavior are specified in [notifications.md](notifications.md).

## Nothing else may write `post_status`

`Campaign_State_Machine::apply()` is the only writer. To make that enforceable rather than merely stated, a `transition_post_status` listener watches for campaign status changes that did not originate from `apply()` and writes an `outcome=denied` audit row naming what it saw.

This is cheap defence against another plugin's bulk-edit, a WP-CLI script, or a future us reaching for `wp_update_post()` in a hurry. It does not prevent the write — you cannot veto `transition_post_status` — but it means the divergence is visible in the audit log instead of being discovered months later as an inexplicable state.

## System transitions are derived, not scheduled

`aggr_scheduled → aggr_live → aggr_complete` are pure functions of the clock. There is no moment at which something must run for them to be true.

Delivery serves only `aggr_live`, so the status has to be written, and two paths write it. Both walk the same `Campaign_State_Machine::settle()`, so there is exactly one implementation of "this campaign is now live":

- **A person's transition settles at once.** `apply()` settles the campaign after every successful transition. Approving a campaign whose start date has arrived puts it live in the same request, and its fill cache is busted by that transition, so "Approve and publish" shows on the site straight away. One starting later becomes `aggr_scheduled`; one whose whole window has passed ends `aggr_complete`. Resuming works the same way from `aggr_scheduled`, and the advertiser gets one notice for the whole move.
- **The hourly `aggr_reconcile_campaigns` sweep** moves the rest as their dates arrive: scheduled to live, live to complete. WP-Cron runs on site traffic, so a quiet site can lag past the hour; a real system cron removes that.

`settle()` only attempts an edge whose guards already pass. A campaign that is not due yet is the normal case, not a refusal, and is not audited as one.

**Held for payment (P19).** With billing on, both edges into `aggr_live` carry `GUARD_COMMERCIALLY_ELIGIBLE`. They are the only ways into live, so pausing and resuming a held campaign returns it to `aggr_scheduled`, still held, and only payment or an administrator's override releases it. An unpaid prepay campaign waits in `aggr_approved` or `aggr_scheduled` exactly as a not-yet-started one does, and goes live when it is paid or released by an override, either of which settles it at once. One never paid before its end date completes without going live, because the clock tries the edges to `aggr_complete` first. With billing off the guard passes without a query. See [P19](platform-p19-billing-domain.md#lifecycle-and-eligibility).

## Validation

Draft edits from the server-rendered wizard and REST autosave both pass through
`Campaign_Editor`. Package selection is not a client-side convenience: the
editor re-resolves the posted id, refuses inactive or incomplete packages,
checks every child placement, and persists a commercial/placement snapshot
under the same optimistic revision claim as every other draft edit.

Creative writes similarly converge in `Creative_Manager`. It authorizes the
campaign and placement, validates destination and alternative text, delegates
hostile-byte inspection to `Creative_Uploader`, enforces exact placement
dimensions, and deletes staged bytes if a later check or record creation fails.
Removal is limited to unpublished creative on an advertiser-editable campaign
and deletes the private file before its record.

Scheduled and live campaigns use a separate reviewed-replacement workflow.
An advertiser uploads a replacement against one current creative; the same
MIME, pixel, exact-dimension, URL, alternative-text, tenant, and upload-rate
rules apply. The revision remains private and is excluded from the campaign's
active creative set, so native fill keeps serving the current creative. Only one
pending revision may target a current creative, guarded by a short-lived
atomic metadata lock. The advertiser may withdraw it before a decision.

Staff see pending revisions in the dedicated **Ad updates** queue and compare
the current and proposed destinations, alternative text, dimensions, and
artwork. Rejection requires advertiser-facing feedback and never touches
delivery. Approval requires review capability, promotes the checksum-verified
revision, and busts fill cache. The repository then makes the revision current
and archives its predecessor. Every outcome is campaign-audited.

Leaving the creative step is another `Campaign_Editor` operation, not a
display-only step change. After authorization and optimistic concurrency, the
editor verifies a creative covers every selected placement and applies
`Campaign_Rules::validate_window()` to the stored dates; a successful write
advances `_aggr_wizard_step` to `review`. Leaving details with a start date
applies the same window rule to the candidate dates first, so a past start is
refused beside the field rather than after the uploads. REST and the
progressive form therefore cannot disagree about whether a step is complete.

The review step does not invent a second definition of complete.
`Review_Readiness` runs `Campaign_Validator`, converts every problem into a
localized advertiser-facing message and exact wizard edit destination, and
removes the validator's raw context before returning data to the portal or REST
detail response. The screen is a read-only snapshot; it never advances status
and it never substitutes for transition-time validation.

Submission is also delivery-only: it does not persist a `submit` resume point.
From the confirmation at the end of review, its campaign-bound form nonce and the REST
transition route both call `Campaign_State_Machine::apply( ..., aggr_submitted )`
under the same per-user transition rate limit. The machine decides the edge,
reauthorizes the campaign, runs the validator against current stored data, and
only then commits status, submission metadata, audit, domain event, and
notification. A double post sees `aggr_submitted` as its current state, fails the
edge check, and is audited without repeating the successful transition.

### The price a draft is submitted at

A draft carries the price its package had when it was chosen and may be
submitted months later. **Nobody is billed a price they were not shown, or sold
one no longer offered** (`Draft_Price`):

- Every wizard step says when the package's price has moved, with both prices,
  and the totals show the new one.
- Submitting sends the total that was on screen (`total_minor`,
  `total_currency`). A total that is not today's price, or none when the price
  has moved, is refused with `409 aggr_price_changed` and the total to show.
  The button names the new price, so pressing it is the agreement.
- The new price is written inside the transition, after every guard, and
  audited as `campaign.price_accepted`. A submission refused for another reason
  leaves the old price alone.
- Saving the same package again never changes the price. The wizard posts the
  package with every save of its first step, so taking up a new price there
  would change what somebody pays because they edited a date. Choosing a
  different package does price the campaign again.

A discount code is worked out again from the new price, and ends if the new
price is one it cannot come off; a prepaid code still costs what was paid. A
campaign sent back for changes keeps the price it was submitted at, and a
withdrawn one is a draft again. Prices agreed in a proposal or renewal, and
make-goods, never move with the package.

The validator runs at every advertiser-triggered submission **and again at approval**. Re-running it is not redundant: a placement can be deactivated or an organization suspended while a campaign sits in the queue.

The submission validator requires:

- at least one creative
- every creative `image`-kind, with dimensions matching a placement selected on the campaign
- every creative carrying a valid `http`/`https` click URL
- `start_ts` in the future at local `00:00:00`; `end_ts` at local `23:59:59`
  after `start_ts`. Every campaign ends: `0` is refused (`end_date_missing`).
  Open-ended campaigns were once allowed, and one stored that way keeps running
  until it is ended; a live change may move its start without adding an end,
  but may not clear an end once one is set (`live_edit_end_missing`)
- a live change's placements are its package's: they change only with the
  package. A placement change staged before the placements switch was retired
  is still held to the package at approval (`live_edit_placement_not_offered`)
- on a fixed-length package the end follows the start; a live change naming
  any other end is refused (`live_edit_end_set_by_package`). Running longer
  means choosing a package that runs longer
- the owning organization `active`
- every selected placement `_aggr_is_active`

The approval validator re-runs the same checks with one exception: a start
date that has fallen into the past does not block approval. The date was in the
future when the advertiser chose it, and it passed into the past because review
took time. The advertiser cannot correct it — a campaign in review is no longer
theirs to edit — so enforcing it here would mean rejecting a campaign that was
never wrong, purely because of queue latency. Submission still enforces it,
where the advertiser owns the draft and can move the date.

The leniency is deliberately one rule wide. `validate_for_approval()` filters
that single problem code out of the full submission result rather than running a
shorter list of checks, so any rule added later is enforced at approval too
unless somebody names it here. The approval edge carries its own guard
(`GUARD_APPROVABLE`) instead of `GUARD_VALIDATOR` to keep the two paths
distinguishable in `Transition_Table`.

An approved campaign whose window already opened is not left behind: the clock
crosses more than one edge in a sweep, so it moves approved → live, or approved
→ live → complete if the window also closed.

There is no placement-mapping or third-party publisher check.

## Approval, end to end

```
reviewer clicks Approve
        │
        ├─ capability + ownership check
        ├─ validator re-run
        │
        ├─ for each creative:
        │     sha256 re-verify → sideload → attachment → alt text
        │
        ├─ native publisher busts fill cache
        ├─ status → aggr_approved (clock then moves scheduled/live)
        ├─ audit
        └─ notify the advertiser
```

Native fill reads campaign status. An approved campaign whose window has opened
goes live on the next clock sweep without a downstream ad CPT.

### Deciding without a separate claim

A reviewer can approve or reject a submitted campaign in one press.
`Workflow\Direct_Decision` takes the claim and the decision one after the other
through the state machine. The transition table has no staff edge from
`aggr_submitted` to `aggr_approved`: both moves keep their own capabilities,
guards, effects and audit rows.

- The caller names the `revision` it was showing. Any other one is refused
  (`aggr_campaign_changed`, 409), before the claim and again once it is held,
  because an advertiser can withdraw and resubmit until then.
- The decision's guards are asked before the claim, so a campaign that is not
  ready never leaves the queue.
- A campaign somebody else has claimed is refused (`aggr_not_waiting`, 409).
- If the decision still fails, for example because an ad cannot be published, the
  claim is released and the campaign is back in the queue.

## Changing a campaign that is already running

A campaign that is scheduled, live or paused was approved by staff as a
specific thing. Editing it in place would mean the approval no longer describes
what is being served, so an advertiser cannot: the wizard is gated on
`Post_Statuses::advertiser_editable()`, which is `draft` and `changes` only.

Two workflows exist instead, and both stage a change beside the campaign rather
than on it.

**Creative** — `Workflow\Creative_Change_Manager`. A replacement creative is
uploaded, validated and stored privately while the current one keeps serving.
Approval reconciles it with exact read-back and rollback.

**Campaign fields** — `Workflow\Campaign_Change_Manager`. The proposal is stored
as `_aggr_pending_edits` meta on the campaign; the campaign itself is not
touched until a reviewer approves. Approval writes the values, busts that
campaign's fill cache, and clears the proposal. Rejection requires
advertiser-facing feedback. The advertiser may withdraw their own proposal, and
only one may be pending at a time so a reviewer is never deciding a moving
target.

Field storage is meta rather than a shadow post, unlike a creative replacement,
because a replacement has *bytes* to hold and a post is what owns bytes here. A
handful of scalars does not need one.

### What may be proposed is site policy

`Settings_Schema::edit_keys()` — campaign name, advertiser notes, schedule,
destination URL (and the optional click tracker in front of it), package — each a checkbox under **Advertising →
Settings → Changes to running campaigns**. Every one ships **off**: a running campaign is
one staff already approved, and widening what an advertiser may change
underneath an approval is not a default anybody chose.

The allowlist is a permission boundary, not a UI hint. `Live_Edit_Rules::diff()`
drops any field outside it before validation — silently, because reporting it
would tell an advertiser which fields exist behind a switch the site owner
turned off — and `CampaignChangeTest` asserts a disabled field cannot be
smuggled in by hand-building the POST.

**Package is not a peer of the others.** It changes the price and the required
ad sizes, so an approved change can leave a size with no ad. It is
`Settings_Schema::structural_edit_keys()`, and the settings screen and the
review screen say so; the review screen also states the price moving
(`Campaign_Change_Manager::pending_review_facts()`).

**There is no placements switch.** There was, and it let an advertiser untick
placements their package sold — which creation never offers, because the
package decides them. Placements now change only with the package. A stored
`placements` setting is ignored.

### The edit flow is creation's screens

The edit flow draws creation's own partials — the package grid, the schedule
and calendar, the Destination card with its link check and tracking tags, the
size cards — so what differs is only what saving means: every save stages a
proposal. Three rules follow from reusing creation's cards rather than
imitating them.

**A package change is creation's purchase, applied at approval.** The new
package must pass `Campaign_Editor::package_snapshot()`, the test creation uses,
and approval writes that snapshot: package, placements, price and currency. The
campaign keeps running on its current package, at its current price, until
then (`Workflow\Live_Package_Change`). Both prices are recorded in the audit
context, as `package_change`, when the change is submitted and again when it
is approved — before approval overwrites the old one — for billing to settle
the difference from (#263). An upgrade brings its placements with it: a
placement change proposed alongside one is judged against the *new* package.

**A fixed package's end is derived, not chosen.** As at creation, the end field
is hidden for a fixed-length package and the last day is stated. Moving the
start or the package derives the end (`with_derived_end()`); putting either
back restores the stored end, so nothing is left to review. Where a site allows
package changes but not dates, the implied end is still validated and shown to
the reviewer (`implied()`) — a downgrade whose derived end has already passed
is refused as `live_edit_end_in_past` rather than approved into a campaign that
completes on the spot.

**The shared link moves the ads that use it.** Creation's Destination card sets
one link for every ad; changing it on a running campaign moves every ad whose
link is the shared one, and no other (`Workflow\Live_Link_Change`). Each moving
ad's destination is added to the proposal, so the reviewer sees exactly which
ads change. Its check reads the *staged* link — see the SSRF section of
[threat-model.md](threat-model.md).

**A size with no ad takes one, reviewed before it serves.** The single upload an
advertiser may make outside the edit window: the first ad on a size a running
campaign has none of, which is what an approved package or placement change
leaves. It is held private until `Creative_Approval` publishes it. A size a
proposal *would* add is shown on the Ads step and not offered an upload: the
placement is not the campaign's until the change is approved.

### Withdrawing a submission

Distinct from the above, and older: `submitted → draft` is a legal edge for the
advertiser while the `unclaimed` guard passes. The portal exposes it as
**Withdraw to edit**, which returns the campaign to an editable draft at the
first wizard step. Once a reviewer claims the campaign its status is `review`,
and there is no `review → draft` edge at all.
