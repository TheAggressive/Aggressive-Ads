# P19 — Billing domain

## Status

- Phase: **P19 — Billing domain**; tracking: #263.
- Roadmap state: `[x]` — complete; #263 closed 2026-12-13.
- Owner: plugin maintainers.
- Last audited: 2026-12-13.
- Authoritative environments: the CI lanes in
  [build and release](build-and-release.md), with Stripe simulated; one
  recorded run against a real Stripe sandbox for provider behaviour; real MySQL
  for ledger and lock evidence.

This is the phase contract. The phase is complete. Built: currency exponents and the
zero-decimal correction, the ledger, commercial accounts and orders, the
eligibility projection with its guard, override and grandfathering, the
billing switch, the Stripe connection, invoices issued in Stripe, the signed
webhook and payments (a paid invoice releases its campaign), write-offs of
invoices Stripe marks uncollectible, daily reconciliation, billing health,
staff credits and refunds through Stripe credit notes with
`aggr_money_movements`, settling a package change on a sold campaign
([below](#package-changes)), staff write-offs and an overdue filter on the
Billing screen, the advertiser's billing page in the portal, and the screens
marked (built) below. The closeout evidence and decision are recorded
[below](#exit-evidence-and-decision). The shared boundaries this must respect are in the
[inventory and commerce contract](platform-inventory-commerce-contract.md).

## Decisions taken before implementation

The commerce contract requires these to be settled first. They were decided on
2026-12-07 and are the scope this phase implements.

| Question | Decision |
|---|---|
| When an advertiser pays | **Per-advertiser terms.** The default is *prepay*: an approved campaign does not go live until its invoice is paid. Staff may give an organization *invoice terms* (net N days): its campaigns go live on approval and are invoiced. A capability-gated, expiring override can release a held campaign under either. |
| Tax and legal invoicing | **Stripe issues them.** The legal invoice, receipt and any tax calculation (Stripe Tax, if the publisher enables it in their Stripe account) are Stripe's. The plugin records amounts and references and never calls its own pages tax invoices or receipts. |
| Currencies | **The campaign's own currency.** Each order bills in the currency snapshotted on its campaign. The ledger keeps balances per currency and never converts. Only currencies with a declared exponent (below) and Stripe support can be billed. |
| Revenue recognition | **Not claimed.** The ledger records what was billed, collected, credited and refunded. It does not recognise revenue over a flight, and no screen says it does. |
| Payment provider | **Stripe first, hosted only.** Stripe-hosted invoice pages collect payment. No card data, payment-method form or Stripe.js in the plugin. |

## Outcome

A publisher can sell a direct campaign and be paid for it inside the same
workflow that approves it. An approved campaign produces an order and a Stripe
invoice; the advertiser pays on Stripe's hosted page; the payment reaches the
plugin through a signed webhook; and the campaign goes live when its terms
allow, without delivery ever calling Stripe. Staff see what each advertiser
owes and has paid, can credit or refund through Stripe, and can prove every
balance from an immutable ledger.

## Scope boundary

This phase owns:

- a commercial account per organization: billing terms, provider customer
  reference;
- an order per approved campaign: what was bought, at what amount, in what
  currency, under which terms;
- Stripe invoices, payments, credit notes and refunds as provider-correlated
  records;
- an immutable, balanced, per-currency ledger;
- durable, signed, replay-safe webhook intake and reconciliation;
- a local commercial-eligibility projection that the lifecycle reads before a
  campaign goes live, with an expiring, audited override;
- currency exponents, and correcting stored zero-decimal amounts; and
- the staff and advertiser screens for the above.

This phase does not own:

- renewals, underdelivery and make-goods (P20, #264), which build on these
  records;
- proposals, quotes and insertion orders (#282);
- sales and revenue dashboards (#283);
- tax calculation, legal invoice numbering or receipts (Stripe's);
- revenue recognition, accounting exports or general-ledger integration;
- usage-based billing (CPM/CPC actuals) — an order bills the campaign's fixed
  price; metered billing would be a later decision;
- choosing a Stripe account per site for site administrators: on a multisite
  network each site has its own keys, and only a super admin sets them; and
- any card, bank or payment-method handling inside the plugin.

**Compatibility:** billing is off until an administrator turns it on.
While it is off, every campaign is commercially eligible and nothing in this
phase changes behaviour. Campaigns already approved when billing is turned on
are grandfathered (see *Schema and compatibility contract*).

## Entry criteria

- The P0 regression baseline is green on master.
- Campaign price and currency are snapshotted at package selection (#281 and
  the package model): `_aggr_budget_cents`, `_aggr_currency`.
- The lifecycle has one writer and clock guards (`Campaign_State_Machine`,
  `Transition_Guards`), which this phase extends rather than bypasses.
- **Currency exponents are fixed first** (see *Currency*): no amount may be
  sent to Stripe until stored zero-decimal amounts are correct.
- Stripe is simulated in automated tests (WordPress's `pre_http_request`), so
  CI needs no Stripe account or keys. A publisher's keys are entered on the
  Settings screen (see *Provider integration*).

## Canonical model and ownership

Every table is per site (`$wpdb->prefix`), created by `Installer` under the
schema version that introduces it. Amounts are signed integers in the
currency's **minor units** (see *Currency*), always beside an ISO 4217 code.

### Commercial account — `aggr_commercial_accounts`

One row per organization that has been billed or given terms.

`org_id` (unique) · `terms` (`prepay` | `invoice`) · `net_days` (1–90, only
with `invoice`) · `provider` (`stripe`) · `provider_customer` (Stripe customer
id, nullable until first invoice) · `revision` · `updated_by` · timestamps.

Writer: `Workflow\Commercial_Accounts`. Terms changes are audited and affect
orders created afterwards only; an order snapshots its terms.

### Order — `aggr_orders`

What one approval sold. One open order per campaign; a campaign re-approved
after rejection reuses its order if the amount and currency are unchanged.

`id` · `kind` (`sale` | `charge` | `credit`) · `parent_id` (a change's sale)
· `org_id` · `campaign_id` (unique among non-void sales) · `currency` ·
`amount_minor` · `terms` · `net_days` · `state` (`open` | `invoiced` | `paid` |
`credited` | `void`) · `created_by` · timestamps.

Writers: `Workflow\Orders` for sales, called from the approval transition's
effects; `Workflow\Package_Change_Billing` for a package change's `charge` or
`credit`. Amounts come from the campaign's snapshot or the package prices,
never from the request.

#### Package changes

An approved package change on a campaign with a recorded sale is settled through Stripe.
The amount is the new package's value still to run less the old
one's still unused, each price prorated on its own flight
(`Domain\Package_Change_Settlement`): a fixed-length package can move the end
date. A flight not yet begun, or open-ended, counts in full.

- **Prices are the ones the advertiser was shown.** They are stored with the
  proposal at submission (`_aggr_proposed_prices`). If the package's price
  has changed by approval, approval is refused (`409
  aggr_live_edit_price_changed`) and the advertiser asks again, so the
  campaign's new price, what was shown and what is billed always agree.
- **An upgrade** is a `charge` order invoiced like any sale under the
  organization's terms, described *Package change: {campaign}*. It never holds
  the campaign: stopping a running campaign for money is P20's decision.
- **A downgrade** is a `credit` order given as a Stripe credit note on the
  sale's invoice: on the customer balance once paid (used by the next
  invoice), off what is owed while open. Never a refund, and never more than
  Stripe says is left to credit. A credit that cannot be given yet (invoice
  not issued, Stripe unreachable) waits, and an hourly run
  (`aggr_settle_package_credits`) gives it once, under an idempotency key
  per order. If the sale's invoice is no longer owed, the credit is voided.
- **Not settled, audited instead:** billing off, a campaign with no recorded
  sale (`order.change_unbilled`), or a change between currencies
  (`order.change_not_settled`, for staff to settle by hand).
- **A campaign that never ran** voids what its changes had not settled with
  its sale: an unpaid upgrade, an ungiven credit. A voided invoice reverses
  its total less what credit notes already took off it.

### Invoice — `aggr_invoices`

A provider invoice for an order, and the advertiser's link to pay it.

`id` · `order_id` (unique: one invoice per order) · `org_id` · `campaign_id`
· `provider_invoice` (unique, NULL until Stripe has a draft) · `provider_item`
· `hosted_url` · `number` (Stripe's, for display) · `currency` ·
`amount_due_minor` · `amount_paid_minor` · `due_at` · `state` (`pending` until
issued, then `open`, `paid`, `uncollectible` or `void`; `cancelled` when its
order was voided first) · `attempts` · `next_attempt_at` · `last_error_code`
· `emailed_at` · `provider_updated_at` · timestamps. Keys: `state_due`
for the worker, `campaign`, and `org (org_id, id)` for the advertiser's page.

Writer: `Workflow\Invoices` for issuing; webhook processing for state. The
plugin never edits an invoice's amount after Stripe finalises it. Every state
change is guarded by the state it leaves.

### Payment, credit and refund — `aggr_money_movements`

One row per provider money movement (built): `kind` (`payment` |
`credit` | `refund` | `out_of_band`) · `org_id` · `invoice_id` ·
`provider_ref` (charge, credit note or refund id; unique per kind) ·
`provider_note` (the credit note behind a credit or refund) · `currency` ·
`amount_minor` · `state` (`pending` | `succeeded` | `failed` | `void`) ·
`occurred_at`.

Writer: projection of what Stripe holds, never a staff request.
`Workflow\Credit_Notes::sync()` reads an invoice's credit notes from Stripe
and records each: its refund (posted when the refund has `succeeded`,
reversed by a correction if it then fails) and the rest as account credit
(posted at once, reversed if the credit note is voided); the part Stripe
records as settled outside it (`out_of_band_amount`) is recorded and never
posted, because no money moved through the provider. The credit note
webhook, the refund webhook, the daily check of refunds still `pending`, and
the staff action after Stripe answers all call it; it is idempotent, so a
webhook racing the action records the credit note once.

Credits and refunds are both credit notes on a paid invoice. **Credit** puts
the amount on the organization's Stripe customer balance (`credit_amount`),
which Stripe applies to the next invoice it finalises; **refund**
(`refund_amount`) sends it back to the card. An invoice therefore keeps its
total (`total_minor`) apart from what was left to pay (`amount_due_minor`):
finalisation and a void post the total (Stripe gives back credit a voided
invoice used), the payment posts what was paid, and a write-off what was left
less any credit note made before payment. One covered in full by credit is
paid at finalisation, is not emailed, and posts no payment.

### Ledger — `aggr_ledger_entries`

Immutable, double-entry, per currency.

`id` · `transaction_id` · `account` · `org_id` · `currency` · `amount_minor`
(signed) · `source_kind` · `source_ref` · `idempotency_key` · `created_at`.

Accounts are a closed list: `receivable` (per organization), `billed` (the
contra account for amounts invoiced), `cash_provider` (settled through Stripe),
`credits_issued`, `refunds_paid` and `write_off`. Postings:

| Event | Debit | Credit |
|---|---|---|
| Invoice finalised | `receivable` | `billed` |
| Payment succeeded | `cash_provider` | `receivable` |
| Credit note issued | `credits_issued` | `receivable` |
| Refund succeeded | `refunds_paid` | `cash_provider` |
| Marked uncollectible | `write_off` | `receivable` |
| Invoice voided (nothing paid) | `billed` | `receivable` |

`billed` keeps every transaction balanced without claiming revenue: it records
that an amount was invoiced, not that it was earned. Writer: `Workflow\Ledger::post()`, the only code that
inserts entries. No update or delete path exists; a correction is a new
transaction that references the one it corrects.

A balance (what an organization owes, per currency) is the sum of its
`receivable` entries — a projection, rebuildable at any time.

### Provider events — `aggr_provider_events`

The durable inbox.

`provider` · `event_id` (unique with provider) · `type` · `object_ref` ·
`received_at` · `payload` (encrypted with the plugin's existing private-storage
key) · `payload_hash` · `state` (`received` | `processed` | `ignored` |
`failed`) · `attempts` · `last_error_code` · `processed_at`.

Writer: the webhook route (insert) and the event worker (state).

### Commercial eligibility — `aggr_commercial_eligibility`

The projection the lifecycle reads. One row per campaign that has an order,
was grandfathered, or was given an override.

`campaign_id` (primary key) · `state` (`eligible` | `held`) · `basis` ·
`override_until` · `override_by` · `override_reason` · `updated_at`.

**Stored versus effective.** The row stores what the order says:
`invoice_terms` and `paid` are eligible, `awaiting_payment` (an unpaid prepay
order) is held, `grandfathered` is eligible for good, and `unrecorded` (a
priced campaign whose sale failed to record) is held. `make_good` (P20) is
eligible with no order: a make-good flight is delivery owed, so nothing is
sold. `prepaid` is eligible with no order too: a
[prepaid code](platform-codes.md#prepaid-codes) says the publisher already has the
money. Anything that depends on
the moment is decided when read (`Domain\Commercial_Standing::effective()`):
`billing_off` releases everything without a query, an unexpired override
releases a held row as `override`, and a campaign with no row is `not_billed`
when it has no price and held as `unrecorded` when it has one. So an override
expires by itself, and turning billing off and on restores the stored holds.

Writer: `Workflow\Commercial_Eligibility`, recomputed from the order on
approval and, in the invoice slice, on payment; `Workflow\Commercial_Overrides`
writes only the override columns. A write that fails fails towards held: a
standing that cannot be saved drops the row (so a priced campaign is held as
`unrecorded`) and audits `billing.standing_not_saved`, and an override that
cannot be saved is refused (`500 aggr_override_not_saved`), not audited as
given. A grandfathered row is never rewritten: the
upsert's own SQL leaves it as it was. Rebuild path: recompute every row from
orders and keep the override columns; the result must be identical.

## Currency

`Money::format()` divides every amount by 100. That is wrong for zero-decimal
currencies the package screen already offers (JPY, KRW): a ¥50,000 package is
stored as 5,000,000 and shown as "JPY 50,000.00". Display is consistent, but
Stripe reads JPY amounts in yen, so sending the stored value would charge 100
times the price.

This phase introduces `Core\Currency::exponent( string $code ): int`, a closed
ISO 4217 table covering every code `Currency_Options::names()` offers, and:

- `Money::format()` and every amount input use the exponent;
- the Stripe adapter refuses any currency Stripe does not support or whose
  Stripe minor units differ from the table, by name.

## Lifecycle and eligibility

Approval is unchanged for a reviewer. When billing is on:

1. **Approve** (`review → approved`) creates the order and queues its
   invoice; it never calls Stripe. A worker (`aggr_issue_invoices`, run at
   once and hourly) issues it: the organization's Stripe customer (created
   once, with its name and its owner's email), a draft invoice
   (`send_invoice`, due in one day for `prepay` and in `net_days` for
   `invoice`, with the campaign's title), its one line at the order's amount,
   finalise, then Stripe's email. Each step's Stripe id is recorded before the
   next and each write carries an idempotency key from the local record and
   the site, so an interrupted run resumes without a second invoice or line;
   a finalise whose answer was lost is found finalised by reading the invoice.
   The key carries a generation that moves on after Stripe's definite answer
   (a refusal or a 5xx, which Stripe replays for 24 hours under the same key),
   and stays after a timeout, whose outcome is unknown. The site is identified
   by an id generated once (`aggr_stripe_site_id`), not by its address, so
   moving the site keeps its invoices its own. A recorded customer the current
   key cannot see (deleted, or from another account or mode) is replaced.
   Issuing posts `invoice_finalised` first, then moves the order to
   `invoiced`; an order paid meanwhile stays paid, and one voided meanwhile
   has the invoice voided and the posting reversed. A
   failure keeps its error code and is retried after 5 min, 30 min, 2 h, then
   daily; the order stays `open` and a prepay campaign stays held. Only the
   currencies the plugin offers are billed, each checked to have the same
   minor unit in Stripe; another is refused by name. An order voided before
   its invoice is issued has the invoice cancelled and any Stripe draft
   deleted (one Stripe finalised meanwhile is voided there instead, and the
   invoice stays pending until that succeeds); one voided after (a campaign that ended without running) has it
   voided in Stripe and the posting reversed (`invoice_voided`). If Stripe
   refuses the void, the order stays `invoiced` and `invoice.void_failed` is
   audited.
2. A new guard, **`GUARD_COMMERCIALLY_ELIGIBLE`**, sits on both edges into
   live (`approved → live`, `scheduled → live`). They are the only ones: a
   person never puts a campaign live directly, and resuming a paused campaign
   returns it to `scheduled` for the clock to settle. `settle()` and the
   hourly sweep already attempt only edges whose guards pass, so a held
   campaign stays `approved` or `scheduled` and nothing is audited as a
   refusal. Resume used to go straight to live, and a reviewer could pause a
   held campaign and resume it, releasing it without the administrator's
   override.
3. A held campaign shows **Awaiting payment** to staff and the advertiser.
   Staff see where the invoice is (being created, not created yet and why, or
   its number and due date with a link to it); the advertiser sees its number,
   due date and a *Pay the invoice* button to Stripe's page (built). A link is
   shown only when it is `https` on `stripe.com`.
4. The payment webhook makes the campaign eligible and settles it: if its start
   date has arrived it goes live then, through `apply_system()`, without waiting
   for the hourly sweep (built). The invoice and order become `paid` and the
   payment is posted (`payment`, keyed on the Stripe invoice, so two events
   about one payment post once). A payment that lands before the issuing
   worker moved the order to `invoiced` moves it from `open`, and the
   invoice's finalisation is posted first if it is not already (a replay
   returns the posting already there), so a payment or a void always has the
   debit it settles. The payment is also recorded as a `payment` movement,
   keyed on its charge.

Eligibility is checked when a campaign goes live, not on every fill. A live
campaign whose override expires, or whose invoice-terms invoice becomes overdue,
keeps serving; it is flagged to staff, who may pause it with the existing pause
action. Stopping a live campaign automatically for money is a P20 decision.

**Override:** `aggr_override_commercial_hold` may mark a held campaign eligible
until a date (at most 30 days ahead) with a reason of up to 500 characters. It
is audited (`billing.hold_overridden`), shown on the campaign and expires by
itself; it does not create a payment or a ledger entry, and it does not change
the stored standing. Only an `approved`, `scheduled` or `paused` campaign can
be given one: a live campaign is not stopped for money, so there is nothing to
release. A paused one stays paused until staff resume it, and then goes live
if its start date has arrived. One whose end date has passed is refused
(`aggr_campaign_ended`): released then, it would go live for dates already gone.
Giving another replaces it, which is how one is shortened. Granting it settles
the campaign at once (`POST /campaigns/{id}/commercial-override`).

**Never paid.** A held campaign whose end date passes completes without going
live: the clock tries `approved → complete` and `scheduled → complete`
(`GUARD_ENDED`) before the edges into live, so it is not left waiting for a
live it can no longer reach.

**A campaign that never ran owes nothing.** When a campaign completes or is
cancelled without ever having gone live (`_aggr_first_live_at` unset), its
unpaid open order is voided (`order.voided`). A paid one is left as it is for
staff to refund, and recorded (`order.paid_unrun`). One that ran — under
invoice terms, a release, or before billing was on — still owes what it was
sold for. This runs whether billing is on or not, so an order left from when it
was on is never invoiced later for a campaign that did not run. Once invoices
exist, voiding an unpaid order also voids its Stripe invoice.

**Re-approval.** A grandfathered campaign approved again records no order: it
was sold before billing, and re-approving it is not a new sale. A campaign
re-approved with nothing left to bill (made free, or its currency no longer
valid) has its open order voided, so it is not held for a sale that no longer
exists; one already invoiced is left as billed.

## Invariants

- Every ledger transaction balances per currency (sum of entries = 0); this is
  checked inside `Ledger::post()` before insert and by a database-level sweep.
- Ledger entries are never updated or deleted. The plugin has no code path that
  does either, and uninstall is the only thing that drops the table.
- Every provider-caused posting is idempotent on the provider's object id and
  event type; replaying an event, or receiving two events for one object, posts
  once.
- An order's amount and currency come from the campaign's snapshot at approval
  and never from client input.
- Fill and delivery never call Stripe, never read a provider table and never
  wait on billing. The only billing read on the go-live path is one
  `aggr_commercial_eligibility` row by campaign id.
- No card number, CVC, bank detail or payment-method token is received, stored
  or logged. The plugin renders no payment form.
- Tenant integrity: an advertiser reads only their own organization's orders,
  invoices and balance; every read is scoped by `org_id` through `Ownership`.
- A refund, credit note or write-off never removes the original invoice,
  payment or ledger history.
- Webhook signature, timestamp tolerance and event-id uniqueness are checked
  before the event is stored; an unsigned or stale request stores nothing.

WordPress tables carry no foreign keys. `Orders`, `Invoices` and `Ledger`
verify their parents in the same transaction, and deletion tests prove that
deleting a campaign or organization never deletes commercial rows (both are
already soft-deleted in this plugin).

## Provider integration (Stripe)

- **Keys** are entered under *Settings → Billing → Stripe* by someone holding
  `aggr_manage_billing` (on a multisite network, a super admin), and are
  write-only: no route or screen returns one, only whether it is set, where
  from, its mode and its last four characters (`GET|POST|DELETE
  /settings/billing/stripe`, `Workflow\Stripe_Connection`). A secret key is
  checked with Stripe (one customer listed) before it is stored; a signing
  secret only by shape. They are stored in the non-autoloaded
  `aggr_stripe_credentials` option, sealed by `Storage\Secret_Box`
  (XChaCha20-Poly1305) with a key that is not in the database:
  `AGGR_SECRETS_KEY` from `wp-config.php` when defined, otherwise derived from
  the site's `SECURE_AUTH` key and salt. Each value is bound to its credential
  and site, so one copied elsewhere does not open. Rotating the salts makes
  them unreadable; the screen says so and they are entered again.
  `AGGR_STRIPE_SECRET_KEY` and `AGGR_STRIPE_WEBHOOK_SECRET` in `wp-config.php`
  replace the stored values for hosts that keep secrets in the environment.
  Keys are never logged, audited or exported. The mode is the key's own
  (`sk_test_` / `sk_live_`) and is shown beside it.
- **Outbound calls** (create customer, create and finalise invoice, create
  credit note, create refund, retrieve an object) go through one
  `Billing\Stripe_Client` with a timeout, an idempotency key derived from the
  local record, and no retries inside a request. Only workers and staff actions
  call it.
- **Webhook route:** `POST /aggr/v1/billing/stripe/events` (built), public by
  design, listed in the authorization-surface inventory, and absent (`404`)
  until a signing secret is set. `Domain\Stripe_Signature` verifies
  `Stripe-Signature` (HMAC-SHA256 of `t.body`, any `v1` while a secret is
  rolled, constant-time, five-minute tolerance); the body is capped at 256 KiB
  (`413`). The event is stored in `aggr_provider_events` with its payload
  sealed and answered `200` before any processing; a duplicate event id answers
  `200` and stores nothing; a failed store answers `500` so Stripe retries. The
  Settings screen shows the endpoint URL and the events to send to it
  (`invoice.paid`, `invoice.payment_succeeded`, `invoice.voided`,
  `invoice.marked_uncollectible`, and for credits and refunds
  `credit_note.created`, `credit_note.updated`, `credit_note.voided` and
  `charge.refund.updated`).
- **Processing** is a worker (`aggr_process_stripe_events`, at once on receipt
  and hourly) over `received` events, oldest first, 50 per run. Stripe does not
  guarantee order, so it **retrieves the current invoice** from Stripe and
  projects that; an invoice only moves forward (open → paid, void or
  uncollectible; uncollectible → paid or void), so a late event cannot undo a
  newer state. Events of other types, for invoices this site did not issue, or
  whose invoice carries another site's `aggr_site` (a copy of the database
  elsewhere) are `ignored`. An event for an invoice the issuing worker has not
  yet recorded as issued is retried rather than settled, so the payment is not
  lost. Stripe unreachable: retried after 5 min, 30 min, 2 h, then daily, and
  after six attempts `failed` with `billing.stripe_event_failed` audited.
  Payloads are emptied after 90 days; the rows are kept. An invoice marked
  uncollectible in Stripe is written off (`write_off` for what was due and
  unpaid); if it is paid or voided afterwards, the write-off is reversed first
  by a `correction` mirroring it exactly, so the receivable is never credited
  twice. Staff write an invoice off from the Billing screen, which asks Stripe
  first and posts what it answers, or in Stripe's dashboard, which the plugin
  follows.
- **Reconciliation** runs daily (`aggr_reconcile_stripe`, built): every issued
  invoice in `open`, `uncollectible`, `paid` or `void` is retrieved (up to 1,000 a run,
  carrying on from where the last run stopped and wrapping round, so a
  backlog larger than that is still covered within days and the newest are
  not starved) and projected through the same code as an event; a correction is audited
  (`billing.reconciled`, from and to). Its outcome (when, checked, corrected,
  failed) is kept for the health check. Terminal invoices are revisited to repair missing order, eligibility, movement, ledger and credit-note effects.

## Workflows and API

Staff routes sit beside the resource they change: `POST /settings/billing`,
`GET|POST /organizations/{id}/terms` and
`POST /campaigns/{id}/commercial-override`. Each checks its capability in the
route and again in the workflow, and audits the change; like the plugin's other
staff routes they are not rate-limited. The advertiser-facing routes the
invoice slice adds (invoices, pay links) will require a nonce for cookie
authentication, be rate-limited per user, and answer non-enumerating `404` for
missing and foreign-tenant objects.

| Operation | Who | Notes |
|---|---|---|
| Set an organization's terms | `aggr_manage_billing` | Optimistic revision; audited; affects new orders only. |
| See an organization's orders, invoices, balance | `aggr_manage_billing`; the organization's members (own only) | Advertisers see invoice number, amount, due date, state and the hosted link. Never the customer id, ledger rows or other organizations. |
| Resend or reopen an invoice link | `aggr_manage_billing` | Calls Stripe; the email is Stripe's. |
| Issue a credit note | `aggr_manage_billing` | Paid invoices only. Amount ≤ what Stripe says was paid less earlier credit notes; reason required; 30 an hour per person; posted from what Stripe then holds (built: `POST /billing/invoices/{id}/credit-notes`, `kind: credit`). |
| Refund a payment | `aggr_manage_billing` | The same route and bound with `kind: refund`; posted when the refund has succeeded (built). |
| Mark uncollectible | `aggr_manage_billing` | Open invoices only; reason required; counted with credit notes, 30 an hour per person. Stripe is asked first (`POST /billing/invoices/{id}/write-off`, built) and what it answers is posted through the event projection; marking it in Stripe's dashboard posts the same on webhook. |
| Override a hold | `aggr_override_commercial_hold` | Expiring, reasoned, audited. |
| Reconcile now | `aggr_manage_billing` | Queues the reconciliation worker. |

New capabilities `aggr_manage_billing` and `aggr_override_commercial_hold` are
granted to administrators on install and upgrade, not to `aggr_reviewer`:
approving a campaign does not entitle a reviewer to move money. Both appear in
[roles and capabilities](roles-and-capabilities.md).

## Screens

- **Settings → Billing** (`aggr_manage_billing`): the on/off switch and the
  Stripe keys (built: see *Provider integration*), then the default terms for
  new organizations, and a read-only health panel (keys present, webhook last received, reconciliation
  last run, events failed). The switch is a section of its own, not one of the
  autosaved module toggles: it asks for confirmation in both directions, saying
  what will happen, and calls `POST /settings/billing`, which goes through
  `Workflow\Billing_Switch`. That checks the capability, reads the switch back
  (a failed grandfathering is a `500 aggr_billing_not_switched`, not a silent
  success) and audits `billing.switched_on` / `billing.switched_off`. While no
  payment provider is connected, the section says that a held campaign goes
  live only if an administrator releases it. It is drawn only for those who
  hold `aggr_manage_billing`.
- **Organizations**: a *Billing terms* row action for `aggr_manage_billing`
  (built): prepay, or invoice with 1–90 days to pay, saved under the revision
  the modal read so a concurrent change is refused (`409`). Later, balance and
  invoices per organization.
- **Campaign review**: an *Awaiting payment* panel while billing holds an
  approved, scheduled or paused campaign, saying why (unpaid prepay, or a sale
  that failed to record), and *Released without payment* with the end and
  reason while an override stands (built). Holders of
  `aggr_override_commercial_hold` get the release control: 1, 3, 7, 14 or 30
  days and a reason, sent as `days` so the end is counted on the server's
  clock. Later, the order and its invoice state and link.
- **Billing** (staff, built for invoices): invoices across organizations,
  newest first, paged and filtered by state on the server
  (`GET /billing/invoices`), each with Stripe's page linked, what was paid,
  credited and refunded, and a *Package change* mark on an upgrade's invoice.
  A paid invoice offers *Credit or refund*: account credit or a refund to
  the card, an amount the screen bounds by its own estimate of what is left
  (the route then bounds it by Stripe's), and a reason for the audit log; the
  button names the amount it moves. In the sidebar for `aggr_manage_billing`
  while billing is on, and after it is switched off for as long as invoices
  exist, so money taken can still be given back. *Overdue* filters to open
  invoices past their due date (by the server's clock) and marks them so in
  the list; an open invoice offers *Write off*, which says what Stripe will
  stop asking for, takes a reason and names the amount on its button (built).
- **Portal → Billing** (advertiser, built): the organization's issued
  invoices, newest first (at most 100): number, campaign, amount, paid, due
  date and state (*To pay*, *Overdue*, *Paid*, *Closed unpaid*, *Void*), with
  *Pay {number}* opening Stripe's hosted page in the same tab for an open one,
  and the page saying how many are waiting. Shown to the organization's
  members, and to staff acting for it who hold `aggr_manage_billing`; in the
  rail while billing is on. The campaign screen also says when an approved
  campaign is waiting for payment and links its invoice. The advertiser never
  sees the basis, an override or a Stripe id.

No screen labels a plugin page an invoice or receipt; the invoice is Stripe's
page, linked.

## Schema and compatibility contract

- **Schema:** the tables above plus the eligibility projection are part of the
  schema baseline (see [data schema](data-schema.md#migrations)). Install and
  repair create them; multisite creates them per site on activation and on new
  sites; site deletion drops them with the site.
- **Grandfathering:** whenever billing is switched on, every campaign already
  `approved`, `scheduled`, `live` or `paused` that has no row gets eligibility
  `grandfathered` and no order, in batches of 500 by post ID (a page of IDs,
  then one multi-row `INSERT IGNORE`). It runs on the settings option itself,
  before the new value is stored (`pre_update_option_aggr_settings`, and
  `add_option_` for an option added directly), so it holds for any writer of
  the switch. If any batch fails, billing is stored off and
  `billing.grandfather_failed` is audited; switching on again resumes, because
  a campaign with a row keeps it. Success audits `billing.grandfathered` with
  the count. Only approvals after enablement create orders.
- **The switch belongs to billing.** `Settings::save()` keeps the stored
  billing flag: the settings screen has no billing control, and a save that
  stored it off would release every held campaign. The Billing section of
  Settings switches it (see *Screens*).
- **Turning billing off** leaves every commercial record intact and makes every
  campaign eligible (`billing_off`); turning it on again restores the stored
  states.
- **Rollback:** a rollback to a build without billing leaves the tables in
  place and unread, and releases every held campaign; turn billing off first.

## Security, privacy and abuse cases

- **Forged or replayed webhooks:** signature, timestamp tolerance and event-id
  uniqueness before storage; tests with a wrong secret, a stale timestamp, a
  replayed id and a body edited after signing.
- **Tenant crossing:** every advertiser read scoped by organization; tests
  read another organization's invoice by id and through list filters.
- **Price tampering:** order amount from the snapshot; a test posts an amount.
- **Money-moving abuse:** credits and refunds bounded by what was paid,
  reason-required, capability-gated, rate-limited and audited; tests at the
  bound and one minor unit over it. A reviewer approving a package change
  triggers a credit or charge without `aggr_manage_billing`, but chooses
  neither its amount nor where it goes: the amount comes from package prices
  the advertiser was shown, and a credit only reduces this campaign's own
  sale.
- **Privacy:** Stripe receives the organization's name and its billing contact's
  email, and nothing about visitors. The privacy policy text the plugin offers
  publishers gains a billing paragraph. Encrypted event payloads are deleted
  after 90 days; ledger and invoice rows are kept (financial records).
- **Secrets and logs:** keys only as constants; audit and logs carry local ids
  and Stripe object ids, never payloads, emails or amounts in error messages.
- **Resource exhaustion:** webhook body cap, signature checked before any
  write, bounded worker batches. Not rate-limited per address: an unsigned
  request costs one HMAC and stores nothing, and Stripe delivers from a small
  set of addresses, so a per-address bucket would throttle the real
  deliveries first.

## Failure, recovery and rollback

| Dependency fails | Behaviour |
|---|---|
| Stripe unreachable at approval | Approval succeeds; order `open`; invoice creation retried with backoff (5 min, 30 min, 2 h, then daily); staff see *Invoice not created yet*. Prepay campaigns stay held. |
| Stripe unreachable for a staff credit or refund | Explicit error. Retry the same operation identity. Review the provider credit note before authorizing a new compensation. |
| Stripe unreachable for a downgrade's credit | The approval succeeds; the `credit` order stays `open` and the hourly run gives it, once. |
| Webhook not delivered or a projection was interrupted | Daily reconciliation revisits issued invoices, including terminal states, and projects provider facts again. |
| Event processing throws | Event `failed` with an error code; retried with backoff; after the last attempt it stays `failed` and is shown in the health panel with a *Retry* action. |
| Ledger post fails or its expected entries cannot be read back | The event remains retryable and is marked failed only after exhausting its attempts. An interrupted header is completed under its original key. |
| Fill during any outage | Unaffected: fill reads neither Stripe nor billing tables. |

The event is stored before receipt is acknowledged. Invoice projection uses
a site-scoped invoice advisory lock acquired before reading Stripe. Payment,
void and write-off postings are replayed using their stable ledger keys.
Payment movement and ledger entries must exist before updating paid commercial
standing. Order transition and standing failures keep the event retryable.
Reconciliation repeats the required effects even for terminal invoices.

Credit and refund states are re-read under the same lock. A successful
movement must have its ledger posting, and a failed or voided movement that
previously posted must have the matching correction. Staff requests carry a
stable operation id, bound to site and invoice. Computed compensation uses
the decision's stable key. Provider credit-note metadata preserves that
identity across the provider's API idempotency-key retention period. Recovery
reads the notes before determining a new available amount. Ambiguous
shortfall credit outcomes retain the original resolution claim and only
that credit can be retried. See [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests)
and [event ordering](https://docs.stripe.com/webhooks#event-ordering).

Commit points are the verified local accounting and commercial effects.
Provider calls run outside database transactions. Audits describe verified
provider facts and completed local projections independently. A failed
projection remains actionable in billing health.

## Performance and scale contract

- Expected cardinality: tens of organizations, hundreds to low thousands of
  orders per year per site; events roughly 5× invoices.
- Fill hot path: **zero** added queries.
- Go-live transition: one indexed read of `aggr_commercial_eligibility`.
- Webhook route: signature check plus one insert; p95 under 100 ms on CI
  hardware.
- Worker: at most 50 events per run, bounded provider reads per event, under the
  existing cron budget.
- Indexes: `aggr_ledger_entries (org_id, currency, account)`,
  `(transaction_id)`, unique `(idempotency_key)`; `aggr_provider_events` unique
  `(provider, event_id)` and `(state, received_at)`; `aggr_invoices`
  `(order_id)`, unique `(provider_invoice)`, `(state, due_at)`.
- Large fixture: 5,000 orders, 25,000 ledger entries; balances and lists within
  the screen query budgets.

## Observability and operations

Site Health: billing mode, keys present (yes/no only), last webhook received,
failed events, last reconciliation, ledger balance check. Audit events for terms changes, overrides, credits, refunds,
write-offs, reconciliation corrections and failures. The runbook gains: rotate
Stripe keys and webhook secret, replay failed events, run reconciliation,
recover from a webhook outage, and what turning billing off does. Never logged:
payloads, keys, customer emails, hosted URLs.

**Built:** `Install\Billing_Health`, a Site Health test (`aggr_billing`) and
the *Billing health* panel under *Settings → Billing → Stripe*: keys set (yes
or no only), last Stripe event received, events given up on (with *Retry
them*, `POST /settings/billing/stripe/events/retry`, `aggr_manage_billing`,
audited `billing.stripe_events_retried`), invoices waiting to be created,
last reconciliation, and the ledger balance check. Critical only when money
may be wrong: an unbalanced ledger or events given up on, or saved Stripe
keys that no longer open because the site's security keys in
`wp-config.php` changed (named as such, with the fix: enter them again). Missing keys, an
invoice backlog or a reconciliation older than two days are recommendations.

## Accessibility and internationalization

New staff and portal screens follow [admin UI](admin-ui.md) and the portal
design system; amounts are formatted with the currency exponent and the site's
locale; invoice states use text, not colour alone; *Pay* opens Stripe's page in
the same tab with a stated destination. Every new string is translatable, and
the release checklist gains rows for the billing screens.

## Required executable evidence

- Pure tests: ledger posting rules, balance per currency, currency exponents,
  eligibility state from (terms, invoice, override, mode).
- Schema and index tests on real MySQL; fresh install, multisite and new-site
  creation.
- Webhook: valid, wrong secret, stale, replayed, oversized, unknown object,
  out-of-order (paid before finalised), duplicate payment events.
- Stripe simulated in CI (`Simulated_Stripe`): approval → invoice → payment →
  webhook → campaign goes live; credit note; partial refund; uncollectible.
  Because CI holds no Stripe keys, the same path is also run once against a
  real Stripe sandbox, and the run is recorded on the tracking issue.
- Idempotency and concurrency: two workers on one event, a staff refund racing
  its webhook, approval retried while invoice creation is in flight.
- Outages: Stripe unreachable at approval, during processing, and during a
  staff refund — each with its stated behaviour.
- Tenant isolation and capability tests for every route; the authorization
  surface inventory includes the event route.
- Proof that fill makes no billing query (query log assertion during a fill).
- Browser and axe coverage for every new screen; keyboard paths for credit,
  refund and override dialogs.
- The complete P0 baseline, packaging and installed-artifact acceptance.

## Documentation deliverables

`domain-model.md`, `data-schema.md`, `rest-api.md`, `roles-and-capabilities.md`,
`threat-model.md`, `administration.md`, `runbook.md`, `testing-strategy.md`,
`campaign-workflow.md` (eligibility guard), the publisher privacy text, the
release checklist, and `platform-implementation-progress.md`.

## Exit criteria

P19 may move to `[x]` only when:

1. An approved campaign is invoiced, paid and goes live from the webhook, end
   to end, against simulated Stripe in CI and once against a real Stripe
   sandbox.
2. Prepay holds, invoice terms release, and overrides expire, as stated.
3. The ledger is immutable, balanced per currency and replay-safe, proven by
   tests and by the balance sweep.
4. Zero-decimal currencies are billed at the right amount, and existing amounts
   are corrected exactly.
5. Fill is proven to make no billing or provider call.
6. Every outage has its stated behaviour, proven.
7. Tenant isolation, capabilities and webhook authenticity are proven.
8. The P0 baseline, packaging and installed-artifact acceptance are green.
9. Documentation describes the shipped scope, including what Stripe — not the
   plugin — provides.

## Exit evidence and decision

Recorded 2026-12-13. Decision: **complete** — the maintainers closed #263 on
2026-12-13.

| Criterion | Evidence |
|---|---|
| 1. Invoiced, paid, live from the webhook | CI: `InvoicesTest`, `StripeEventsTest::test_a_paid_invoice_releases_its_campaign_and_is_posted`, `CommercialEligibilityTest::test_a_prepay_sale_is_held_on_approval_and_goes_live_once_paid`. Sandbox: [run on #263](https://github.com/TheAggressive/Aggressive-Ads/issues/263#issuecomment-7686932791) — approve, invoice, pay with the test card, both payment events delivered signed and processed once, campaign live; then a credit and a partial refund through the staff route, and an over-limit refund refused before Stripe. Stripe's records (invoice, credit notes, customer balance) matched the ledger. |
| 2. Holds, terms, overrides | `CommercialEligibilityTest`: prepay held, invoice terms and free campaigns released, override expiry, pause/resume, billing off and on, grandfathering. |
| 3. Ledger immutable, balanced, replay-safe | `LedgerTransactionTest` (pure), `LedgerTest::test_a_replayed_event_posts_once`, `StripeEventsTest::test_a_redelivered_event_is_stored_and_posted_once`, `CreditNotesTest::test_the_staff_action_its_webhook_and_the_daily_check_record_it_once`; the repository has no update or delete; `unbalanced()` empty after the sandbox run. |
| 4. Zero-decimal currencies | `CurrencyMinorUnitsTest`. The correction of stored amounts was a migration and was retired with the schema 44 baseline (#428). |
| 5. Fill makes no billing or provider call | `FillSelectionTest::test_a_fill_with_billing_on_asks_no_billing_table_and_calls_no_provider`: both fill routes, cold and warm cache, no query on a billing table and no outbound request. |
| 6. Outages | `InvoicesTest::test_approval_queues_the_invoice_without_waiting_on_stripe` and `…_a_retry_after_stripe_answered_uses_a_new_key_and_after_a_timeout_the_same`, `StripeEventsTest::test_stripe_unreachable_while_processing_retries_then_gives_up_loudly`, `CreditNotesTest::test_stripe_unreachable_during_a_refund_posts_nothing`, `WriteOffsTest::test_a_refusal_or_timeout_from_stripe_posts_nothing`; reconciliation catches a lost event (`StripeEventsTest::test_reconciliation_catches_a_payment_whose_event_never_arrived`). |
| 7. Tenancy, capabilities, webhook authenticity | `AuthorizationSurfaceTest`, `StripeSignatureTest`, `StripeEventsTest::test_an_unsigned_stale_or_oversized_request_stores_nothing` and `…_another_sites_or_unknown_objects_and_other_types_are_ignored`, `CreditNotesTest::test_only_a_billing_manager_may_credit_or_refund`, `StripeKeysNetworkTest` (multisite). |
| 8. Baseline, packaging, installed artifact | Full CI on every P19 PR (#413–#431), including installed-artifact acceptance. |
| 9. Documentation | This contract, `data-schema.md`, `rest-api.md`, `roles-and-capabilities.md`, `threat-model.md`, `runbook.md`. Stripe, not the plugin, provides the hosted payment page, card handling, tax and invoice emails; the plugin stores Stripe object ids and hosted links, never card data. |

Not covered by this evidence: a payment completed on Stripe's hosted page in a
browser (the sandbox run paid through the API with Stripe's test card), and a
live-mode payment.
