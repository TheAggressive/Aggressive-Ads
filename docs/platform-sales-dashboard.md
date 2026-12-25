# Sales dashboard (#283)

## Status

- Feature: **publisher sales and revenue dashboard**; tracking: #283 (parent #258).
- State: built.
- Owner: plugin maintainers.
- Last audited: 2026-12-24.
- Authoritative environments: the CI lanes in
  [build and release](build-and-release.md); SQLite through the browser tests.

## Outcome

Billing staff see on one screen what was sold, invoiced and collected each
month, who bought it, which campaigns end soon and what happened to their
renewal, what under-delivery could cost, and how much inventory is left to
sell. Every figure comes from a record another feature owns, and each section
links to the screen where that work is done.

## Decisions taken before implementation

The maintainer approved building the dashboard on 2026-12-24. These were
decided while building it, and each can be revisited:

1. **One staff screen**, *Advertising → Sales*, for `aggr_manage_billing`,
   listed exactly when *Billing* is: while billing is on, or invoices are left
   from when it was. Before that there is nothing for it to count.
2. **Money from billing and prepaid codes only.** The issue's guardrail: no
   amount is inferred from a package's list price, a campaign's label or a
   forecast.
3. **Months are the site's months.** A month starts at local midnight on the
   first (`Domain\Sales_Periods`), so a payment at 23:30 on the 31st in New
   York belongs to that month although UTC already calls it the 1st. The screen
   shows the current month and the eleven before it.
4. **Campaigns paid directly count as sold.** A prepaid code
   ([codes](platform-codes.md#prepaid-codes)) never reaches Stripe, so leaving
   it out would hide every sale paid by check or transfer.
5. **The other parts follow their owners' capabilities.** The renewal pipeline
   and under-delivery are assembled only for `aggr_review_campaigns`, the
   inventory only for `aggr_manage_placements`, because those are the
   capabilities of the screens they summarise. An administrator sees all of it.
6. **No route.** The page carries every figure it shows. Nothing on it changes
   anything.

## Scope boundary

In scope: the screen, its figures, and links to *Billing* (searched for one
organization), *Packages*, *Opportunities*, *Under-delivery* and *Outlook*.

Out of scope: exports; choosing other periods; revenue recognition or
accounting exports (P19 leaves those out too); forecasts of future revenue;
anything that acts.

## Figures

`Domain\Sales_Figures` turns the sums `Repository\Sales_Figures_Repository`
reads into these. Each reads one source one way, so it can be checked against
the screen that owns it.

| Figure | Source | Dated by |
|---|---|---|
| **Sold** | Orders not void: sales and package upgrades, less downgrades (`aggr_orders`), plus campaigns paid with a prepaid code (`aggr_code_uses` held or used, at the price paid) | the order's creation, which is approval; the code's payment date |
| **Paid directly** | The prepaid part of Sold | the code's payment date |
| **Invoiced** | The ledger's `billed` account, negated: invoices finalised less those voided | ledger posting |
| **Collected** | The ledger's `cash_provider` account: payments less refunds | ledger posting |
| **Refunded** | `refunds_paid` | ledger posting |
| **Credited** | `credits_issued`: credit notes, whether for a downgrade or under-delivery | ledger posting |
| **Written off** | `write_off` | ledger posting |
| **Owed now** | Each organization's `receivable` balance, counting only those above zero | now |
| **Overdue** | Open invoices past their due date, as *Billing*'s *Overdue* filter counts them | now |

- **Currencies are never added together.** Each currency gets its own row in
  every month once anything happened in it; a tile lists one line per currency.
- **Owed is not netted.** One advertiser's credit does not pay another's
  invoice, so an organization holding credit adds nothing rather than
  subtracting.
- **A prepaid sale is counted by its use**, so a lost code made again for the
  same payment is one sale, and a code nobody has used yet is not a sale.
  A discount code's use also records a price, but its order already invoices
  that price, so only prepaid codes are read.
- **Sold is what billing recorded.** A campaign approved while billing was off
  has no order and is not in it.
- **Top advertisers and packages** rank the twelve months by Sold, ten per
  currency, largest first, ties to the lower id. Something that sold nothing
  or less in the span (only a downgrade, say) is not listed. Each advertiser
  shows its campaigns sold, what it paid through Stripe in the span, and what
  it owes now, and links to *Billing* searched for its name. A billed
  campaign's package is the one it has now, because a package change settles
  through orders on the same campaign. A campaign with no package, such as one
  sold through a proposal, is *No package*.

### Ending in the next 30 days

Running (live or paused) campaigns whose flight ends in the next 30 days, by
the default line item as the ending notice and *Opportunities* read it. A
make-good is left out: it is delivery owed, not something to renew. Each is
in one group:

| Group | Its renewal row |
|---|---|
| Renewed | has a renewal campaign |
| Offered, no answer yet | `offered` |
| Declined or expired | `declined` or `expired` |
| Not offered yet | none, or `failed` |

Each group shows how many campaigns and what they were sold for: the
campaign's orders, or its prepaid price.

### Under-delivery

Shortfalls still `underdelivered` (finished short, undecided) and those
`at_risk` (behind pace now). *Credit at most* is the sum of
`Shortfall_Rules::credit_amount()` over the invoice `Shortfall_Credits` would
credit: the campaign's open order's, while it is open or paid. That is what
the *Credit* action would offer; Stripe may give less if less is left to
credit. A shortfall with no such invoice can only be made good or waived, and
is counted apart.

### Inventory to sell

The Outlook's own totals (`Forecast_Data::view()`) for its default window:
forecast, booked, left to sell and oversold placements, with how many
placements are not forecast and so not counted.

## Invariants

- **Read-only.** Nothing here writes, reserves, credits or contacts anyone.
- **Nothing is projected.** Every figure is read when the screen is, so there
  is no copy to fall behind the ledger and no job to fail.
- **A failed read is an error**, never a zero. The screen says the figures
  could not be read rather than show a month that looks quiet.
- **Advertisers never see it.**

## Authorization

The menu, the render and every optional part check their capability on the
server. The links each go to a screen that checks its own.

## Performance

A fixed number of queries whatever the number of orders or advertisers
(`SalesDashboardTest::test_the_cost_does_not_grow_with_advertisers_or_sales`):
three grouped sums for the months, two for balances and overdue invoices, two
each for advertisers and packages, and a bounded few for the optional parts.
The ledger is summed by its posting time without an index on it; at P19's
scale (25,000 entries in the large fixture) that is a single pass.

## Exit evidence

| Criterion | Evidence |
|---|---|
| Each column's account and sign | `SalesFiguresTest::test_each_column_reads_its_own_account_with_its_own_sign`, `SalesDashboardTest::test_each_figure_is_what_its_writer_recorded` |
| Prepaid sales sold and paid directly, once | `test_a_prepaid_campaign_is_sold_and_paid_directly_and_never_invoiced` |
| Void orders out, downgrades taken off | `test_a_void_order_is_not_sold_and_a_downgrade_is_taken_off` |
| The site's month, across clock changes and a missing midnight | `SalesPeriodsTest`, `test_a_figure_belongs_to_the_sites_month_it_was_recorded_in` |
| Currencies apart | `SalesFiguresTest::test_currencies_are_never_added_and_each_gets_every_month`, `test_currencies_are_kept_apart` |
| Top sellers, owed not netted | `test_top_advertisers_rank_by_what_they_bought_with_what_they_paid_and_owe`, `SalesFiguresTest::test_the_top_sellers_are_per_currency_largest_first_and_only_ones_that_sold` |
| Packages, and campaigns without one | `test_top_packages_follow_the_campaigns_package_and_name_one_without` |
| Renewal groups, the window, make-goods out, a discount counted once | `test_the_pipeline_groups_campaigns_ending_soon_by_their_renewal` |
| Credit at most what *Credit* offers | `test_under_delivery_offers_at_most_what_the_credit_would` |
| Parts follow their capabilities | `test_parts_a_reader_may_not_open_are_not_assembled`, `test_each_part_needs_the_capability_of_the_screen_it_summarises`, `test_the_screen_is_for_billing_staff_while_billing_has_records` |
| A failed read is an error | `test_a_failed_read_is_an_error_and_never_a_quiet_month` |
| Query cost is flat | `test_the_cost_does_not_grow_with_advertisers_or_sales` |
| The screen, accessible, on SQLite | `tests/e2e/sales.spec.ts`, and the staff-screen sweeps it joins by being in the sidebar |
