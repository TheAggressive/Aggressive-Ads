# Sales opportunities (#284)

## Status

- Feature: **deterministic renewal and sales suggestions**; tracking: #284
  (parent #258).
- State: built, in two slices.
- Owner: plugin maintainers.
- Last audited: 2026-12-19.
- Authoritative environments: the CI lanes in
  [build and release](build-and-release.md); SQLite through the browser tests.

## Outcome

Staff see, in one list, which campaigns and advertisers are worth following up
today, and why. Every row shows the facts and the rule that produced it, and
links to the screen where the work is done. No score, no model, and nothing
done on anyone's behalf.

## Decisions taken before implementation

Proposed to the maintainer on 2026-12-19, who said to go ahead:

1. **One staff-only screen**, *Advertising → Opportunities*, most urgent first.
   Advertisers never see a suggestion.
2. **Slice 1** covers campaigns ending soon (with availability for the next
   flight), under-delivery needing a decision, and advertisers who have not
   rebooked. **Slice 2** adds creative performance warnings and upsells, which
   need more rules.
3. **A performance warning needs evidence**: at least 1,000 impressions in each
   of two consecutive 7-day periods and a click-rate fall of 30% or more. Both
   numbers are starting points, not measurements, so they are settings.
4. **Dismissing takes a reason**, and a suggestion returns only when the fact
   behind it changes.
5. **A larger package is suggested** only when the advertiser's last campaign
   met its delivery goal, an active package holds everything they bought and at
   least one placement more, and its placements are free for the next period.
   The row shows both prices and leads to a proposal.

Two things were settled while building slice 2:

- **A fall must also be more than chance explains.** Impressions alone are not
  evidence: at a click rate of 0.3%, a thousand impressions is three clicks, and
  two the next week is a 33% fall. The rule adds the usual test of two
  proportions, one-sided at 1 in 20. It can only remove warnings the agreed
  rule would have made.
- **A larger package is offered in the first 30 days after a campaign**, then
  the advertiser becomes *Not rebooked*. Nobody is in both lists.

## Scope boundary

In scope: the list, its rules, dismissal, and a link from a suggestion to a new
proposal for that organization.

Out of scope: emails or reminders about suggestions; making an offer, proposal,
booking, make-good or credit from this screen; revenue reporting (#283);
predicted value or likelihood (#278 may add it later, on top of these rules).

## Rules

`Domain\Sales_Opportunity_Rules` holds the kinds, their order and the windows.
A page is a slice of the kinds laid end to end in this order:

| Kind | Stands while | Fact | Within the kind |
|---|---|---|---|
| Under-delivered | a shortfall is `underdelivered`, so undecided | when it was found | oldest first |
| Behind pace | a shortfall is `at_risk` | when it was flagged | oldest first |
| Ending soon | a campaign is live or paused, ends within 14 days, is not a make-good, and has no renewal made or declined | its end | nearest first |
| Fewer clicks | a running campaign's current ad had at least 1,000 impressions in each of the last two whole weeks, and its click rate fell by 30% or more and by more than chance explains | the end of those weeks | in ad order |
| Larger package | an advertiser's last completed campaign ended less than 30 days ago and met its goal, nothing is booked, no proposal is open, and a larger package is free | that end | most recent first |
| Not rebooked | an advertiser's last completed campaign ended 30 to 365 days ago, nothing is booked and no proposal is open | that end | most recent first |

- Fourteen days is a week more than the automatic renewal notice gives the
  advertiser, so staff can talk to them first.
- **Weeks** run Monday to Sunday in UTC and count only once every day in them is
  reconciled. Whole weeks rather than the last seven days: a window that moved
  daily would be a new fact daily, and a dismissal would last one night.
- **The two numbers are settings** (*Settings → Delivery and tracking*): 100 to
  1,000,000 impressions and a fall of 10% to 90%, clamped rather than refused.
- **A replaced or deleted ad is not judged**, and neither is delivery counted
  before ads were measured separately.
- **A larger package** holds every placement the advertiser bought and at least
  one more, is active, has a price, and is in the currency they paid in. The
  cheapest one that is free is named. A last campaign that was a make-good does
  not count: the one it made up for fell short.
- **Free** means every placement of the package has room in the period the
  Outlook forecasts, which is the 30 days from tomorrow: its forecast, less the
  whole quantity of every booking that shares a day with the period, covers an
  even share of the package's impressions goal, or one impression when it has
  none. A placement with no forecast is not free. Before the day's forecast has
  run, yesterday's is used.
- *Booked* is any campaign submitted, in review, sent back for changes,
  approved, scheduled, live or paused, read from the campaign: one waiting for
  review still has a draft line item. A draft is not booked.
- An open proposal is one requested, in draft, sent or sent back for changes:
  somebody is already on it.
- A suspended organization is never a lead for a renewal, a larger package or a
  booking.
  Delivery owed to one is still listed.

**Facts shown.** Delivery against goal; end dates; whether a renewal was
offered and how it was answered; the next flight's dates and price, as
`Campaign_Renewals::terms()` gives the advertiser; whether the same placements
are free then, as the advertiser's own availability check answers it; and how
the organization answered earlier renewals. For an ad, where it runs, its
alternative text, and each week's click rate with its clicks and impressions.
For a larger package, what they paid, what it costs, the placements it adds and
the days it is free. A campaign that cannot be renewed
says why and leads to a proposal instead. A fact that could not be read says
*Could not be checked*.

## Invariants

- **Suggestions act on nothing.** No route here reserves inventory, changes
  delivery, issues a credit, charges, renews or contacts an advertiser.
- **The list is the current answer, not a projection.** Renewals, shortfalls,
  campaigns and proposals stay owned by their own workflows and are read when
  the list is; there is nothing to fall out of date and no job to fail.
- **A failed read is an error**, never an empty list.
- **Dismissing hides one suggestion and nothing else.** A dismissed
  under-delivery still waits on its own screen and in Site Health.

### Dismissal — `aggr_sales_dismissals`

One row per kind and subject, holding the fact it was dismissed on. The query
leaves a suggestion out only while its fact equals the stored one, so changing
a campaign's end, finishing short after being behind pace, another week of a
falling click rate, or completing another campaign brings a new suggestion. The request names the fact the person
saw; if it no longer stands the answer is `409` and nothing is stored. Two
staff dismissing at once store one row; the audit log keeps both reasons.

## Authorization

The screen, the list and dismissal need `aggr_review_campaigns`, checked by the
menu, the route and the workflow. The linked screens check their own. The
advertiser's campaign history does not include `opportunity.dismissed`.

## Failure and recovery

- A dismissal that fails to store answers `500` and audits nothing; trying
  again is safe.
- To bring back a suggestion dismissed by mistake before its fact changes,
  delete its row from `aggr_sales_dismissals`; nothing else refers to it.

## Exit evidence

Slice 1:

| Criterion | Evidence |
|---|---|
| Each rule, its window and its exclusions, through the real writers | `SalesOpportunitiesTest` |
| In-review and other booked statuses close *Not rebooked*; drafts do not | `SalesOpportunitiesTest::test_anything_booked_means_the_advertiser_has_not_lapsed` |
| Facts are shown, and an unread one is an error | `test_the_list_runs_the_kinds_in_order_with_their_facts`, `test_a_failed_read_is_an_error_and_never_an_empty_list` |
| A dismissal lasts until its fact changes, and changes nothing else | `test_a_dismissed_suggestion_stays_away_until_its_fact_changes`, `test_dismissing_changes_nothing_else` |
| Every row is on exactly one page | `SalesOpportunityRulesTest` |
| A full page stays within a query budget | `SalesOpportunitiesTest::test_a_full_page_stays_within_a_query_budget` |
| Staff only | `SalesOpportunitiesTest::test_the_routes_are_for_staff`, `AuthorizationSurfaceTest` |
| A site at schema 51 upgrades | `UpgraderTest::test_a_site_at_51_gains_dismissals_and_the_renewal_index` |
| The screen, its dialog and the link to a proposal, accessible, on SQLite | `tests/e2e/opportunities.spec.ts` |

Slice 2:

| Criterion | Evidence |
|---|---|
| A warning needs the impressions, the fall and more than chance | `SalesOpportunitiesTest::test_a_click_rate_warning_needs_a_real_fall` |
| Whole, final weeks only | `ClickRateRulesTest`, `test_nothing_is_judged_before_any_day_is_final` |
| Staff's limits decide, and stay in bounds | `test_the_staffs_own_limits_decide_the_warning`, `ClickRateRulesTest`, `SettingsAdminTest` |
| A dismissed warning returns with another week | `test_a_click_rate_warning_shows_both_weeks_and_lasts_until_the_next` |
| What counts as larger, and the smallest step | `SalesOpportunityRulesTest` |
| Free means free, whatever dates others booked | `test_a_larger_package_is_suggested_only_while_every_placement_is_free`, `test_no_forecast_is_not_a_free_placement` |
| One list or the other, never both | `test_a_larger_package_is_only_for_an_advertiser_just_well_served` |
| A failed availability read is an error | `test_a_failed_availability_read_is_an_error_and_not_a_sold_out_list` |
| Query cost does not grow with advertisers | `test_larger_packages_cost_the_same_however_many_advertisers_there_are` |
| Both kinds on the screen, on SQLite | `tests/e2e/opportunities.spec.ts` |
