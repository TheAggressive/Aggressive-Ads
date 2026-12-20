# Codes

## Status

- Feature: **codes an advertiser enters before submitting a campaign**; no
  tracking issue.
- State: built. Discount codes lower a price; [prepaid codes](#prepaid-codes)
  stand for a payment already made outside Stripe.
- Owner: plugin maintainers.
- Last audited: 2026-12-19.
- Authoritative environments: the CI lanes in
  [build and release](build-and-release.md); SQLite through the browser tests.

## Outcome

Staff make a code under *Advertising → Codes* and give it to advertisers. An
advertiser enters it on the review step, sees what it saves, and submits at the
lower price. Orders, invoices and credits then use that price.

When an advertiser has already paid directly, staff make a prepaid code instead.
The campaign it is used on is not billed again.

## Decisions

These are for discount codes. [Prepaid codes](#prepaid-codes) follow them except
where that section says otherwise.

Agreed with the maintainer on 2026-12-19:

1. A discount is a percentage or a fixed amount. A fixed amount applies only in
   its own currency.
2. A code has a first and last day, a number of campaigns in total, a number per
   organization, and optionally only certain packages or only an advertiser's
   first campaign.
3. People who hold `aggr_manage_billing` make and end codes. They already
   approve discounts on proposals.
4. A code is checked when entered and again at submission, which takes one use.
   The use is returned when the campaign is withdrawn, rejected or cancelled
   before it runs.
5. One code per campaign. None on a proposal, whose price is already agreed, on
   a make-good, which is not sold, or on a renewal, which is charged at the
   package's current price.
6. Changing the package of a running campaign ends its code. The advertiser
   asking for the change and the person approving it are told first.
7. No code makes a campaign free. Billing cannot tell a campaign priced at zero
   from one that was never priced.

Chosen while building:

8. **A draft keeps its code when its package changes**, at the new package's
   price, if the code covers that package. Otherwise the code comes off and the
   advertiser is told.
9. **A code cannot be edited.** Campaigns were sold with what it said. Staff end
   it and make another under a different name.

## How a price is decided

A campaign's price is the copy made when its package is chosen
(`_aggr_budget_cents`). Orders, invoices, package changes and make-good credits
all read that copy. A code lowers the copy and nothing else computes a discount,
so no two screens can disagree on what was charged.

| | Price copied to the campaign |
|---|---|
| No code | the package's price |
| Percentage | the price less the percentage, rounded down to a whole minor unit, in the advertiser's favor |
| Fixed amount | the price less the amount |
| Prepaid | the amount already paid |

`Campaign_Code_Rules::price()` is the only place this is computed. Saving a
package writes its list price over the copy, so `Campaign_Editor` asks
`Campaign_Codes` for the price each time it saves one. A copied campaign starts
at the package's price without the code.

## Codes — `aggr_codes`

Columns are in the [data schema](data-schema.md#codes--schemas-53-and-54). A
discount code is stored as staff typed it, in capitals, because it is meant to be
given out. Advertisers may type it in any case and with spaces. Names are never
reused, even after a code ends.

A code cannot be changed, because campaigns were sold with what it said. Staff
can make another like it: the form opens with the same terms and no name or
dates. Every package the first one named is listed in that form, including one
no longer sold, because leaving it out could turn a code for one package into a
code for all of them.

## Uses — `aggr_code_uses`

One row per campaign, enforced by a unique key. It records the list price, the
price and the package the code was applied to.

| State | When | Counts |
|---|---|---|
| `entered` | on a draft, or returned to one | no |
| `held` | submitted, or sent back for changes | yes |
| `used` | went live | yes, for good |
| `dropped` | the package changed, so the price no longer includes it | no |

**Taking a use is part of submitting.** It is a
[failable effect](campaign-workflow.md#what-every-transition-does) on both edges a
campaign is submitted by, so it runs before the status is written and a refusal
leaves the draft as it was. `Campaign_Codes::take()`:

1. refuses when the campaign's price or package differs from what the row
   records, so a write that stopped half-way never sells an uncounted discount;
2. lets a use already held through, even if the code has since expired;
3. checks again that the code is active, inside its dates and open to this
   organization; and
4. counts and takes the use under one advisory lock per code
   (`aggr_code_{site}_{id}`), so two advertisers submitting the last use cannot
   both have it.

If the status write then fails, the use stays `held` by a draft. When a code
looks full, uses held for more than five minutes by a campaign that is a draft,
rejected or cancelled are returned before anyone is refused.

A read that fails is never treated as "no code": the submission is refused and
can be retried.

## Authorization and abuse

- Making, ending and listing codes needs `aggr_manage_billing`, checked by the
  menu, the routes and `Campaign_Code_Manager`.
- A reviewer sees the code on a campaign that uses it, because it explains the
  price they approve. They cannot list, make or end codes.
- Entering or removing one needs edit access to that campaign, a nonce for that
  campaign and button, and the revision the page showed. `Campaign_Codes` checks
  the first and last itself.
- No amount is read from an advertiser's request. The price comes from the
  package and the code.
- Attempts are limited to 20 an hour per person and per organization. A code
  that is wrong, expired, used up, or for another package or advertiser gets one
  answer, so guessing learns nothing.
- Every code made and ended, and every use entered, taken, returned, dropped and
  removed is audited by the code's id. The log never holds the code itself.

## Failure and recovery

| What an advertiser sees | Why | What to do |
|---|---|---|
| *That code cannot be used for this campaign* | unknown, not started, expired, ended, used up, or for other packages or advertisers | Check its row on *Advertising → Codes* |
| *Your code can no longer be used* at submission | it ended, expired or ran out after it was entered | Remove it to submit at full price, or make another code |
| *This code paid for a different package* | a prepaid code entered on another package | Choose the package that was paid for |
| *This campaign is already paid for, so its package cannot be changed here* | a package change on a campaign a prepaid code paid for | Agree the difference directly, then cancel and make a new campaign |
| *The price changed after your code was entered* | the price and the code's record differ | Remove the code and enter it again |

## Prepaid codes

For an advertiser who has already paid the publisher directly, by check, transfer
or cash. Staff record the payment and get a code to give them. The advertiser
enters it on the review step like any other code and sees *Already paid*.

Agreed or chosen on 2026-12-19:

1. **It stands for the full payment of one package, once.** The campaign's price
   becomes the amount paid, whether that is below, equal to or above the
   package's price. Nothing is left over and nothing more is owed.
2. **Nothing is sent to Stripe.** The campaign gets no order, invoice or ledger
   entry. The code's row is the record of the payment, and the publisher's own
   receipt is the receipt. The campaign is eligible to run on the
   [commercial basis](platform-p19-billing-domain.md) `prepaid`.
3. **The code is worth money, so it is a secret.** It is 16 characters from 80
   random bits, shown once and stored only as a SHA-256 hash. Staff then see its
   last four characters. A lost code is ended and made again.
4. **It can be kept for one organization.** Anyone else gets the same answer as
   for a code that does not exist.
5. **On the wrong package it says so**, unlike a discount code: nobody guesses
   80 random bits, so whoever typed it paid for something.
6. **A submitted or running campaign paid for this way keeps its package.** No
   order exists to settle the difference, so a change would be an upgrade nobody
   pays for. On a draft, choosing another package takes the code off and frees
   it.
7. **It comes back like any other use** when the campaign is withdrawn, rejected
   or cancelled before it runs. Refunds are settled outside the plugin, which
   never held the money.

Characters people confuse are read as one: `O` as `0`, `I` and `L` as `1`. Case,
spaces and hyphens do not matter (`Prepaid_Code::normalize()`).

**Billing never guesses.** If it cannot read whether a campaign was already paid
for, it records no sale, audits `order.not_recorded` on the campaign and holds
the campaign as `unrecorded`. Invoicing somebody who paid would be worse than a
hold staff can release.

## Scope boundary

Out of scope: codes on proposals or renewals; more than one code on a campaign;
automatic discounts; part payment; a Stripe invoice marked paid for money
received directly; gift cards or balances. An advertiser who pays directly for a
renewal copies the campaign and enters a prepaid code on the copy.

## Exit evidence

| Criterion | Evidence |
|---|---|
| What a code is worth, its dates, limits and terms | `CampaignCodeRulesTest` |
| The price is lowered everywhere, and a draft counts nothing | `CampaignCodesTest::test_entering_a_code_lowers_the_price_everywhere_and_counts_nothing_yet` |
| Saving a package again neither loses nor doubles the discount | `test_saving_the_package_again_keeps_the_discount_and_follows_the_price`, `test_a_package_the_code_does_not_cover_ends_it_at_the_full_price` |
| One answer for every code that will not work | `test_every_code_that_will_not_work_gets_one_answer` |
| The last use goes to one submission | `test_the_last_use_goes_to_whoever_submits_first`, `test_counting_and_taking_happen_under_the_codes_own_lock` |
| Per-organization and first-campaign limits | `test_an_advertisers_own_limit_is_counted_apart_from_others`, `test_a_first_campaign_code_is_for_the_first_campaign` |
| Returned when it did not run, kept when it did | `test_a_campaign_that_does_not_run_gives_its_use_back`, `test_a_campaign_that_ran_keeps_its_use_when_it_is_cancelled` |
| Failures refuse rather than discount | `test_a_use_that_cannot_be_counted_stops_the_submission`, `test_a_price_that_does_not_match_its_code_is_refused`, `test_a_use_stranded_by_a_failed_submission_is_found_when_it_matters` |
| Nothing is submitted without counting its code | `test_every_submission_takes_the_code` |
| None on proposals, renewals or make-goods; none on a copy | `ProposalConversionTest::test_an_agreed_price_takes_no_discount_code`, `test_a_price_already_agreed_takes_no_code`, `test_a_copy_starts_without_the_code_at_the_full_price` |
| A package change on a running campaign ends it and says so | `test_moving_a_running_campaign_to_another_package_ends_its_code_and_says_so` |
| Own campaigns only; guesses limited; billing staff only | `test_only_the_campaigns_own_people_may_use_a_code_and_only_before_submission`, `test_guesses_are_limited_per_person_and_per_organization`, `test_only_billing_staff_make_and_end_codes`, `AuthorizationSurfaceTest` |
| A prepaid code's form, and that only its hash is kept | `PrepaidCodeTest`, `PrepaidCodesTest::test_only_billing_staff_make_one_and_it_is_shown_once` |
| A prepaid campaign costs what was paid, on its own package | `test_the_advertiser_enters_it_and_the_campaign_costs_what_was_paid`, `test_paying_the_full_price_or_more_is_still_paying`, `test_it_pays_for_its_own_package_only` |
| Used once, over when ended, and no hint to another organization | `test_one_payment_runs_one_campaign`, `test_an_ended_or_expired_one_is_over`, `test_one_kept_for_an_organization_tells_anyone_else_nothing` |
| Not billed, and held when that cannot be read | `test_billing_does_not_sell_what_was_already_paid_for`, `test_billing_holds_a_campaign_it_cannot_tell_was_paid_for` |
| Its package stays | `test_a_running_campaign_already_paid_for_keeps_its_package` |
| A site at schema 52 or 53 upgrades | `UpgraderTest::test_a_site_at_52_gains_the_code_tables`, `test_a_site_at_53_keeps_its_codes_as_discounts` |
| Found by code, note, payment or organization; repeated with every package it named | `test_codes_are_found_by_what_staff_know_of_them`, `test_a_code_can_be_repeated_with_every_package_it_named` |
| Both screens, accessible, on SQLite | `tests/e2e/campaign-codes.spec.ts` |
