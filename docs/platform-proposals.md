# Proposals, quotes and insertion orders

## Status

- Feature: **proposal, quote and insertion-order workflow**; tracking: #282
  (competitive roadmap parent #258).
- Roadmap state: `[x]` — complete; decided by the maintainer on 2026-12-15,
  on the exit evidence recorded [below](#exit-evidence). Built: slice 1 (schema 50, the staff workflow and REST), slice 2 (the
  portal's Proposals screens, answers, *Ask for a quote* and the emails),
  slice 3 (conversion into locked drafts and the lock on every writer),
  slice 4 (the staff Proposals screen, *Retry conversion* and the printable
  insertion order) and slice 5 (this evidence).
- Owner: plugin maintainers.
- Last audited: 2026-12-15.
- Builds on: P19 billing ([P19](platform-p19-billing-domain.md)), the
  inventory storefront ([storefront](advertiser-inventory-storefront.md)) and
  package presets (#281, [domain model](domain-model.md)).

This is the contract for the commercial step before a campaign exists. A
proposal records the terms a publisher offers an organization, the
organization accepts a specific version of them, and acceptance turns each
line into an ordinary campaign draft whose commercial terms are locked to what
was accepted. From there review, billing and delivery work exactly as they do
for any other campaign.

## Decisions taken before implementation

Taken with the maintainer on 2026-12-15:

1. **Staff draft and send proposals; an advertiser can ask for one.** The
   portal's Inventory screen gains *Ask for a quote*, which creates a proposal
   in the `requested` state for staff to price and send. The advertiser
   accepts, declines or asks for changes in the portal.
2. **A proposal has several lines** (at most 20). Each line is one package,
   one flight, an optional impressions or clicks goal and a negotiated price.
   Accepting creates one campaign per line, so a multi-flight deal is one
   proposal and one insertion order.
3. **Acceptance creates campaign drafts with the terms locked.** The advertiser
   adds creative and submits through the existing review. The order is
   recorded at approval as today, at the agreed price. Inventory stays
   staff-booked, as the storefront policy already says; acceptance places no
   reservation.
4. **A price below the package's list price needs a billing manager.**
   Reviewers draft and send at list price or above. A lower price must be
   approved, with a reason, by someone holding `aggr_manage_billing` before
   the version can be sent.

## Scope boundary

In scope: proposals, their versions and lines; discount approval; sending,
expiry, acceptance, decline and change requests; conversion of an accepted
version into locked campaign drafts; the staff Proposals screen; the portal
Proposals screens; *Ask for a quote*; the printable insertion order.

Out of scope:

- A second price, order, invoice, payment or ledger model. The agreed price
  becomes the campaign's ordinary price snapshot, and P19 records the sale
  when the campaign is approved.
- Inventory holds on acceptance (decision 3).
- Electronic signatures, PDF generation libraries or a document store. The
  insertion order is a server-rendered printable page.
- CRM synchronisation (#285) and sales dashboards (#283).

## Canonical model and ownership

### Proposal — `aggr_proposals`

One row per deal, owned by one organization.

| Column | Notes |
|---|---|
| `id` | |
| `org_id` | The buying organization. Never taken from advertiser input; *Ask for a quote* uses the caller's current membership. |
| `owner_id` | Staff user responsible for it; the campaign account owner of every converted line. |
| `state` | `requested`, `draft`, `sent`, `changes_requested`, `accepted`, `declined`, `expired`, `withdrawn`. |
| `current_version` | The version staff are editing or the one last sent. |
| `sent_version` | The version members see: set when a version is sent, so a draft staff are revising is never shown. 0 until the first send. |
| `requested_by`, `request_note` | The member who asked for a quote and what they asked for; 0 and empty when staff started the proposal. |
| `created_at_ts`, `updated_at_ts` | |

### Version — `aggr_proposal_versions`

The unit that is sent and accepted. A version is editable only while it is a
draft; sending freezes it, and every later change starts a new version.

| Column | Notes |
|---|---|
| `proposal_id`, `version` | Unique together. |
| `currency` | One currency per version; a line whose package is priced in another currency is refused. |
| `total_minor` | Sum of line prices, in the currency's minor unit. |
| `terms_hash` | SHA-256 of the canonical terms: each line's package, list price, agreed price, dates and goal, plus the currency and note. Expiry is checked separately and is not part of it. |
| `lines_json` | The version's lines. Saving a draft is one conditional `UPDATE` of this row; the lines table is written from it when the version is sent. |
| `discount_approved_by`, `discount_approved_at`, `discount_reason`, `discount_hash` | Set only by a billing manager. `discount_hash` is the `terms_hash` approved, so any later change, including a list-price rise, needs approving again. |
| `expires_at_ts` | Chosen when sending, 1–90 days ahead. |
| `sent_by`, `sent_at_ts` | |
| `decided_by`, `decided_at_ts`, `decision`, `decision_note` | Accept, decline or change request, by an organization member, with their message (required when asking for changes). |
| `note` | Text shown to the advertiser with this version. Plain text, escaped on output. |

### Line — `aggr_proposal_lines`

| Column | Notes |
|---|---|
| `version_id`, `line_no` | Unique together; at most 20 per version. |
| `package_id` | Must be an active, selectable package when the version is sent. |
| `list_price_minor` | The package's price when the line was last saved, kept to prove whether it was a discount. |
| `price_minor` | The agreed price for the line. |
| `start_ts`, `end_ts` | Site-local whole days, validated with the same rule as the campaign editor (fixed packages derive the end date). |
| `goal_type`, `goal_amount` | Optional `impressions` or `clicks` goal; absent means the package preset applies. |
| `campaign_id` | Set once on conversion; unique, so a line converts at most once. |

## Lifecycle

```
requested ─▶ draft ─▶ sent ─▶ accepted ─▶ (lines converted)
               ▲        │
               │        ├─▶ changes_requested ─▶ draft (new version)
               │        ├─▶ declined
               │        ├─▶ expired      (hourly sweep, or on read)
               └────────┴─▶ withdrawn    (staff, before acceptance)
```

- **Send** requires: at least one line; every package active and in the
  version's currency; dates valid and in the future; any line priced below
  its list price carries a discount approval bound to the current
  `terms_hash`; the expiry in range.
- **Accept** requires: the caller is a current member of the organization who
  may create campaigns; the version is the proposal's current sent version;
  it has not expired; and the terms token the advertiser was shown matches
  that version's `terms_hash`.
  The state change is conditional on `state = 'sent'`, so two accepts, or an
  accept racing a withdrawal, produce one outcome.
- **Ask for changes** records the advertiser's message as the answered
  version's `decision_note` and returns the proposal to staff; the sent
  version is never edited. A decline may carry a message too.
- **Expiry** is enforced when accepting and recorded by the hourly campaign
  clock (`aggr_reconcile_campaigns`); an expired proposal can be re-sent only
  as a new version.

### In the portal

*Proposals* (`/advertiser/proposals/`) lists the organization's proposals that
were sent at least once or that a member asked for; a staff draft is not shown
until it is sent. A proposal shows its `sent_version`, so while staff revise an
offer the member sees the version they were sent, marked *Being revised*, and
cannot answer it. Staff acting for an organization can read its proposals but
never answer them. An offer past its expiry shows as expired before the sweep
records it.

Accept, decline and ask for changes post the version and the terms token the
page showed. The token is an HMAC of the proposal, version and `terms_hash`,
keyed with a site secret: the unkeyed hash covers list prices, which members are
never shown, so handing it out would let a member test guessed prices offline.
`Workflow\Proposal_Responses` checks them and the repository records
the answer and its accepting member, timestamp, and version evidence in one
guarded MySQL statement. The statement rechecks membership and suspension.
Conversion and insertion orders require durable agreement evidence. *Ask for
a quote* on Inventory posts
the checked package and dates and an optional message; the request starts at
list price for the caller's own organization, with no owner, and is charged to
the same 20-per-hour budget as preparing a campaign request. The first staff
member to save it turns it into a draft and becomes its owner, so the answer
to the offer they send comes back to them.

Emails (`Notification\Proposal_Mailer`) carry a link, never the terms: a sent
offer goes to the organization's members who can submit campaigns; an answer
goes to the proposal's owner, or every reviewer when it has none who still
reviews; a quote request goes to every reviewer. Each email follows a
conditional state change, so it is sent once; a failure is audited as
`proposal.notification_failed` and never changes the proposal.

## Conversion and locked terms

Acceptance converts each line into a campaign draft owned by the organization:

- package, placements, dates and currency from the line, through the same
  validation the campaign editor uses;
- the price snapshot (`_aggr_budget_cents`) set to the line's agreed price,
  which is what P19's order reads at approval;
- the goal written to the default line item through the existing line-item
  writer;
- the proposal's owner as the campaign's account owner; and
- a link from the line to the campaign.

Conversion takes a site-scoped proposal lock and checks the accepted version,
member, timestamp and frozen terms hash. Each line uses a deterministic internal
draft reference recorded with the post insert. Until the line is linked, the
draft has no organization, so it cannot be used by an advertiser. A failed link
write leaves that draft available for the next conversion attempt. Linking
uses a conditional write on `campaign_id IS NULL`. The campaign lifecycle lock
then protects ownership and terms persistence. A line is finished only when
`converted_at_ts` is written. Approval also checks the durable agreement. The draft opens on the wizard's creative step, is
authored by the member who accepted and is in the buying organization, which
must still be active.

A line that fails (for example, its package was withdrawn, or is now sold in
another currency) is left unconverted with its reason in `conversion_error`
and audited as `proposal.line_not_converted` when the reason first appears or
changes, not on every retry. The hourly sweep retries it, ten proposals a run
from a cursor (`aggr_proposal_conversion_cursor`) that wraps, so one stuck
proposal never holds back the rest; the other lines are not rolled back. A
linked campaign the advertiser deleted, or one already past draft, is never
recreated or rewritten. Conversion is a workflow action, not an advertiser
draft request, so it does not consume the advertiser's 20-drafts-per-hour
budget; it is bounded by the 20-line limit instead.

On a converted campaign the **commercial terms are locked for everyone**:
package, placements, dates, price snapshot, currency and goal. Creative, links
and messages stay editable by the advertiser. `Workflow\Proposal_Terms` owns the
lock, and it is enforced:

1. in `Campaign_Editor`, which refuses a change to a locked field and drops one
   posted unchanged, so re-saving the agreed package never re-prices it at list;
2. in `Line_Item_Editor`, which refuses any change to the goal or budget,
   adding a goal included: a goal nobody sold would otherwise count as
   under-delivered and earn a make-good;
3. in the live package change workflow, which refuses a change request that
   moves the package or dates (`live_edit_terms_locked`); and
4. by `GUARD_PROPOSAL_TERMS` on both edges into approved, which refuses a
   campaign whose stored terms no longer match its accepted line, however they
   changed (`aggr_proposal_terms_changed`).

A duplicate or renewal of a proposal campaign is a new sale and is priced at
the package's current list price, never at the agreed price, so a discount
cannot be copied into another campaign.

Accepted terms are never rewritten. A correction is a new proposal; linking it
to the one it corrects is left until a slice needs it, so no column is stored
for it now.

## Insertion order

A printable page rendered on the server from an accepted version: the
publisher's site name, the organization, the version number and acceptance
record (who, when), each line's package, dates, goal and agreed price, and the
total. It is available to staff and to members of the organization, is
escaped like any other template, and carries no staff-only data (list prices,
discount reasons, internal notes). Printing to PDF is the browser's job; no
PDF library is added.

Both surfaces render the same partial, `templates/partials/insertion-order.php`,
from `Proposal_Responses::insertion_order()`, which reads the *sent* version
and answers not-found unless the proposal and that version's decision are both
accepted, and to anyone who could not read the proposal:

- Portal: `/advertiser/proposals/{id}/?view=order`, linked from an accepted
  offer.
- Staff: `admin.php?page=aggr-proposals&insertion_order={id}`, linked from the
  proposal's editor.

The print stylesheet hides the portal's and wp-admin's navigation, notices and
page header, so the printed page is the document alone.

## Invariants

- A sent version is never edited; its `terms_hash` is stable.
- A discount approval is valid only for the exact terms it approved.
- A proposal is accepted at most once, and only the version the advertiser
  was shown.
- A line converts to at most one campaign (unique `campaign_id`).
- The agreed price reaches billing only through the campaign's price
  snapshot; no proposal row is read by P19.
- No proposal workflow updates or deletes an order, invoice, ledger entry,
  delivery event or audit row.
- Organization and visibility are checked in the repository query for every
  advertiser read, not only in the controller.

## Capabilities

| Action | Who |
|---|---|
| Create, edit, send, withdraw | Staff with `aggr_review_campaigns` |
| Approve a discount | `aggr_manage_billing` |
| View, accept, decline, ask for changes | Current members of the organization who may create campaigns |
| Ask for a quote | Same, from the Inventory screen; rate-limited with the storefront's request budget |
| View the insertion order | Staff, and members of the organization |

## Migration and compatibility

Schema 50 adds the three tables on install, repair and every site of a
network; uninstall and site deletion drop them. Schema 51 re-runs the same
install so a site that installed 50 before conversion's columns existed gains
them. Nothing existing is migrated.
Older code ignores the tables. Existing campaigns have no proposal link and
are unaffected by the lock.

## Security, privacy and abuse cases

- Another organization's proposal is not found, not forbidden, on every
  surface (REST, portal, insertion order).
- The accepted price is never taken from the request; acceptance reads the
  stored version.
- List price, discount reason and the approver are staff-only fields. Members
  receive a keyed terms token, never the `terms_hash`, which covers list prices
  and could otherwise be matched offline against guessed prices
  (`ProposalResponsesTest::members_never_receive_the_terms_hash`).
- *Ask for a quote* cannot set a price, an organization or an owner.
- Notification emails carry links, not terms.
- Bulk-free: every action is per proposal.

## Failure, recovery and rollback

- A conversion that fails part-way leaves the proposal accepted with some
  lines unconverted; the sweep and a staff *Retry conversion* action finish
  it, each line at most once.
- Email failure never changes proposal state.
- Rollback before release is a revert; after release the tables are additive.

## Required executable evidence

- Pure tests: `terms_hash` canonicalisation; discount detection; state
  transitions.
- Integration: send refused without a bound discount approval, and after an
  edit that invalidates it; accept once under two concurrent accepts; accept
  refused for an expired, withdrawn, stale or other organization's version;
  conversion creates locked drafts at the agreed price, once per line, with
  partial failure retried; the approval guard refuses a changed campaign;
  P19 records the order at the agreed price; duplicates and renewals price at
  list.
- Ledger, invoice and order rows unchanged by every proposal action.
- Privacy across REST, portal HTML, email and the insertion order.
- Multisite: proposals per site.
- Browser and axe coverage of the staff screen, portal accept flow, *Ask for a
  quote* and the printable insertion order.

## Delivery slices

1. Tables, workflow (draft, versions, lines, discount approval, send,
   withdraw, expiry) and staff REST.
2. Portal: list, detail, accept, decline, ask for changes, emails, and *Ask
   for a quote*.
3. Conversion into locked drafts, the editor lock, the approval guard and
   list pricing for duplicates and renewals.
4. Staff Proposals screen and the printable insertion order.
5. Exit evidence and documentation.

## Exit criteria

#282 may close only when:

1. Staff send a multi-line proposal, a discount is sendable only after a
   billing manager approves those exact terms, and the advertiser accepts it
   once.
2. Acceptance creates one locked draft per line at the agreed price, and P19
   bills the agreed price at approval with no other money model involved.
3. Accepted terms cannot be changed through any surface; corrections are new
   proposals.
4. An advertiser can ask for a quote and ask for changes.
5. The insertion order shows the accepted terms and no staff-only data.
6. Every failure above has its stated behaviour, proven.
7. The P0 baseline, packaging and installed-artifact acceptance are green.

## Exit evidence

Recorded 2026-12-15 against master `5c7febfe` (#458). Every test named here
runs in CI; the integration tests run against MySQL.

| # | Criterion | Evidence |
|---|---|---|
| 1 | Multi-line send; a discount sendable only once a billing manager approves those exact terms; accepted once | `ProposalsTest`: `staff_draft_and_send_at_list_price`, `a_discount_needs_a_billing_manager_for_exactly_those_terms`, `an_approval_does_not_survive_a_list_price_rise`, `a_sent_version_is_revised_never_edited`. `ProposalResponsesTest`: `accepting_records_the_answer_once`, `the_database_records_only_one_answer_under_a_race`. `ProposalRulesTest` for the terms hash and discount detection |
| 2 | One locked draft per line at the agreed price; P19 bills that price at approval | `ProposalConversionTest`: `accepting_turns_each_line_into_a_draft_on_the_agreed_terms`, `a_converter_that_loses_the_link_race_deletes_its_own_draft`, `billing_records_the_agreed_price_at_approval_and_no_proposal_action_writes_money` (the order is the agreed 450.00, not the 500.00 list price; a one-cent change to the billed amount fails it) |
| 3 | Accepted terms cannot change on any surface | `ProposalConversionTest`: `the_editor_keeps_the_agreed_terms`, `the_goal_and_budget_cannot_be_changed_or_added`, `a_change_request_cannot_move_the_terms`, `approval_is_refused_once_the_terms_have_changed`, `a_linked_campaign_past_draft_is_never_rewritten`, `a_copy_is_charged_the_list_price_and_carries_no_lock` |
| 4 | Ask for a quote; ask for changes | `ProposalResponsesTest`: `a_quote_request_starts_at_list_price_for_the_callers_own_organization`, `a_quote_request_is_refused_without_a_membership_or_a_valid_plan`, `quote_requests_share_the_campaign_request_budget`, `asking_for_changes_needs_a_message_and_returns_the_offer_to_staff`; browser: `portal-proposals.spec.ts` |
| 5 | The insertion order shows the accepted terms and no staff-only data | `ProposalResponsesTest`: `the_insertion_order_exists_only_once_accepted_and_only_for_its_parties`, `a_declined_offer_has_no_insertion_order`, `an_answer_cut_off_before_its_decision_has_no_insertion_order`, `staff_print_the_insertion_order_only_for_an_accepted_offer`; browser: `staff-proposals.spec.ts` |
| 6 | Every failure has its stated behaviour | Refused answers (stale hash or version, another organization, staff, expired, withdrawn): `an_answer_is_refused_for_anything_but_the_open_offer_shown`, `a_revision_in_progress_closes_the_offer_shown`. Partial conversion and retry: `a_line_that_cannot_convert_is_audited_once_and_retried_by_the_sweep`, `the_sweep_moves_past_a_stuck_proposal_and_wraps_around`, `staff_can_retry_an_accepted_offer_that_did_not_convert`, `retry_is_refused_for_an_offer_that_was_not_accepted`. Interrupted send: `an_interrupted_send_is_finished_by_sending_again`. Email failure never changes state: `a_failed_email_never_changes_a_proposal`. Expiry once: `lapsed_offers_expire_once` |
| 7 | Baseline, packaging and installed-artifact acceptance green | CI on #458 (run 49716371377): every lane, including *Package* and *Artifact Acceptance*, passed on the code now on master |

The rest of [required executable evidence](#required-executable-evidence):

- **Privacy across surfaces.** REST: `only_staff_manage_proposals`,
  `the_rest_list_and_detail_carry_what_the_screen_draws`, and
  `AuthorizationSurfaceTest` for every route. Portal HTML:
  `a_member_reads_the_sent_offer_without_staff_only_terms`,
  `a_member_sees_only_their_organizations_sent_or_requested_proposals`.
  Email: `emails_carry_links_and_reach_the_right_people`.
- **Money untouched.** No order, invoice or ledger row is written by drafting,
  approving a discount, sending, accepting or converting
  (`billing_records_the_agreed_price_at_approval_and_no_proposal_action_writes_money`).
- **Multisite.** `SiteScopedTenancyTest` creates and drops the three tables
  per site.
- **Schema.** `the_tables_have_the_declared_shape`;
  `schema_51_adds_the_conversion_columns_to_a_site_installed_before_them`.
- **Cost.** `the_list_reads_the_same_number_of_queries_however_many_offers`
  (portal) and `the_staff_screen_costs_the_same_queries_however_many_organizations`
  (staff), each from a cold cache.
- **Browser and axe.** `portal-proposals.spec.ts` (offer, accept, *Add your
  ads*, *Ask for a quote*), `staff-proposals.spec.ts` (list, opening by the
  email link, the accepted offer's campaign, the insertion order, drafting,
  saving and sending) and the staff-screen sweep, which now visits all eleven
  screens.
- **Mutation tests.** Each slice's PR records its safeguards broken one at a
  time. Slice 4: 14 safeguards, 13 caught; the survivor is the menu's own
  capability check, which `add_submenu_page()` repeats.

Not covered:

- A real Stripe run of an invoice issued for a proposal campaign. Billing
  reads only the campaign's price snapshot, which the test above proves, and
  the P19 sandbox run covers invoicing from there.
- Screen readers (NVDA, VoiceOver), which #388 tracks for the release.
- Translations of the proposal text, until the next translation run.
