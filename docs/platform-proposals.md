# Proposals, quotes and insertion orders

## Status

- Feature: **proposal, quote and insertion-order workflow**; tracking: #282
  (competitive roadmap parent #258).
- Roadmap state: `[ ]` — in progress. Built: slice 1 (schema 50, the staff
  workflow and REST).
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
| `amends_id` | A correction to an accepted proposal is a new proposal pointing at it. |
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
| `decided_by`, `decided_at_ts`, `decision` | Accept, decline or change request, by an organization member. |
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
  it has not expired; and the `terms_hash` the advertiser was shown matches.
  The state change is conditional on `state = 'sent'`, so two accepts, or an
  accept racing a withdrawal, produce one outcome.
- **Ask for changes** records the advertiser's message in the proposal's
  history and returns it to staff; the sent version is never edited.
- **Expiry** is enforced when accepting and recorded by the hourly campaign
  clock (`aggr_reconcile_campaigns`); an expired proposal can be re-sent only
  as a new version.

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

Each line converts independently and at most once. A line that fails (for
example, its package was deleted after acceptance) is left unconverted and
reported to staff, and the hourly sweep retries it; the other lines are not
rolled back. Conversion is a workflow action, not an advertiser draft request,
so it does not consume the advertiser's 20-drafts-per-hour budget; it is
bounded by the 20-line limit instead.

On a converted campaign the **commercial terms are locked for everyone**:
package, placements, dates, price snapshot, currency and goal. Creative, links
and messages stay editable by the advertiser. The lock is enforced:

1. in `Campaign_Editor`, which refuses a change to a locked field;
2. by a transition guard on approval, which refuses a campaign whose terms no
   longer match its accepted line; and
3. by the live package change workflow, which refuses a proposal campaign.

A duplicate or renewal of a proposal campaign is a new sale and is priced at
the package's current list price, never at the agreed price, so a discount
cannot be copied into another campaign.

A correction to accepted terms is a new proposal with `amends_id` set; the
accepted version and the campaigns it created are not rewritten.

## Insertion order

A printable page rendered on the server from an accepted version: the
publisher's site name, the organization, the version number and acceptance
record (who, when), each line's package, dates, goal and agreed price, and the
total. It is available to staff and to members of the organization, is
escaped like any other template, and carries no staff-only data (list prices,
discount reasons, internal notes). Printing to PDF is the browser's job; no
PDF library is added.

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
network; uninstall and site deletion drop them. Nothing existing is migrated.
Older code ignores the tables. Existing campaigns have no proposal link and
are unaffected by the lock.

## Security, privacy and abuse cases

- Another organization's proposal is not found, not forbidden, on every
  surface (REST, portal, insertion order).
- The accepted price is never taken from the request; acceptance reads the
  stored version.
- List price, discount reason and the approver are staff-only fields.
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
