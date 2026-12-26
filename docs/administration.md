# Administering Aggressive Ads

For the person who runs the site, not the person who changes the code. It
covers what the screens do, who can reach them, what runs on a schedule, and
what to do when something looks wrong.

Deploying it for the first time is a different job — see [runbook.md](runbook.md).

## The two audiences

The plugin serves two groups who never share a screen, and that separation is
deliberate rather than cosmetic.

**Advertisers** live entirely at `/advertiser/`. They never see wp-admin —
`Security\Admin_Guard` closes it to them — so everything they can do, including
changing their own password and email, has a portal screen. If you find
yourself telling an advertiser to "go to Users → Profile", something is wrong;
there is a portal route for it.

**Staff** work in wp-admin under a single **Advertising** menu. They do not use
the portal.

## The Advertising menu

Each screen is gated by its own capability. A person sees only what their
capability grants — there is no "advertising manager" role that unlocks the
whole menu. How the screens are built, and the design contract they follow, is
in [admin-ui.md](admin-ui.md).

| Screen | Capability | What it is for |
|---|---|---|
| Review | `aggr_review_campaigns` | The queue. Approve, reject, pause, resume, cancel; the advertiser's submission notes; the campaign's messages (staff-only notes and messages to the advertiser); its account owner; bulk start or release review, pause, resume and assign owner from the queue; audit history |
| Under-delivery | `aggr_review_campaigns` | Campaigns behind on, or short of, their delivery goal; make good, credit or waive each (P20) |
| Opportunities | `aggr_review_campaigns` | Campaigns ending soon, delivery that needs a decision, ads losing clicks, and advertisers to offer a larger package or win back, each with the facts behind it; dismiss one with a reason (#284) |
| Proposals | `aggr_review_campaigns` | Offers to advertisers: draft, price, send, withdraw; an accepted one's campaigns, *Retry conversion* and its insertion order. A price below list needs `aggr_manage_billing` to approve (#282) |
| Placements | `aggr_manage_placements` | The catalogue of slots a campaign can be bought into |
| Outlook | `aggr_manage_placements` | Forecast, booked and remaining impressions per placement, and which are oversold |
| Packages | `aggr_manage_packages` | What advertisers may buy, and at what price |
| Organizations | `aggr_manage_orgs` | Tenants, membership, suspension; billing terms for `aggr_manage_billing` |
| Billing | `aggr_manage_billing` | Every organization's invoices: credit, refund or write one off. Listed while billing is on or invoices remain (P19) |
| Sales | `aggr_manage_billing` | What was sold, invoiced, paid and is owed, by month, with the renewals, shortfalls and inventory that need attention. Listed while Billing is ([sales dashboard](platform-sales-dashboard.md)) |
| Codes | `aggr_manage_billing` | Codes advertisers can enter before submitting: discount codes with dates and limits, and prepaid codes for an advertiser who has already paid you directly. See how often each was used, open the campaign a prepaid one paid for, end one |
| Reports | `aggr_view_reports` | Fill rate, and why a slot stayed empty |
| Conversions | `aggr_manage_settings` | What counts as a conversion, and the credentials advertisers report them with |
| Settings | `aggr_manage_settings` | Modules, brand, live edits, delivery, tracking, retention, reviewer access; billing and Stripe for `aggr_manage_billing` |

`aggr_access_staff` is **derived**, never granted on a role. It is what the menu
itself tests, and it becomes true when a user holds any of the capabilities
above. Granting it directly will not do what you expect.

The parent slug is `aggr` and is stable; the menu's visible name follows the
Brand product name you set in Settings.

## Reports

Advertising → Reports answers one question: **when this slot was asked for, how
often did it fill, and when it did not, why.**

Choose a window — 7, 30 or 90 days — and either a single placement or the whole
site. The days are **UTC**, and the screen says so, because the counters behind
it are stored per UTC day and have no hour dimension; a report cannot be
re-cut into your local timezone without changing what it counts. If any day in
the window has not yet been reconciled against the event ledger, the screen
names the first one that may still move.

Read the reason table as a diagnosis rather than a fault list. Some reasons are
the system working:

- **The visitor had already seen it enough times** — frequency capping doing
  its job.
- **Held back to spread delivery across the day** — pacing, on a campaign with
  a daily goal.
- **The visitor did not match the targeting rules** — targeting, working. If
  this dominates a slot that should be busy, the targeting is probably narrower
  than intended.

Others are worth acting on:

- **No advertisement was assigned to this slot** — the slot is unsold. Nothing
  is wrong with delivery; there is nothing to deliver.
- **Every assigned advertisement was ineligible** and **Outside every assigned
  campaign's schedule** — there is demand, and none of it can run right now.
- **The decision failed and no advertisement was served** — a defect. Check the
  error log for that period.

If the screen reports requests with **no recorded outcome**, that is a defect
worth reporting: every request should end as either a fill or a reason.

Figures appear only while the Reporting module is on, exactly as the advertiser
tiles do.

**Download (CSV)** gives one row per day, placement and outcome — long format,
so it pivots without the columns moving as new reasons appear. Each row carries
both the sentence and the underlying code. The download caps at 31 days even
when the screen is showing 90, because the file is assembled in memory before
it is sent; the button always names the number of days you will actually get.

## Settings

One option, `aggr_settings`, behind one screen.

### Modules

Kill-switches. **Off means absent, not hidden** — the routes, menu entries and
fields genuinely do not exist, so switching a module off is not something a
determined user can navigate around.

| Module | Off means |
|---|---|
| Reporting | No impression, click or CTR figures anywhere: no tiles, no daily chart on the dashboard or a campaign's page, no table column, no REST fields, no CSV export. Delivery keeps counting; you are choosing not to show the numbers |
| Public signup | `/advertiser/signup/` returns 404 unless the URL carries a valid invitation token |
| Billing | No sale is recorded and nothing waits for payment: every campaign is eligible to go live. Orders, invoices and the ledger stay as they are, and turning billing on again restores each campaign's stored hold. See [P19](platform-p19-billing-domain.md) |

**Native delivery is always on and is not a checkbox.** It is how ads are
served, not a feature.

### Brand

Product name, logo, tagline, and the accent and surface colours written as
`--aggr-*` custom properties onto `.aggr-portal` and the staff screens.

The colours do different jobs. **Primary buttons** are the **text** colour,
labelled in whichever of the surface and white reads better on it — graphite
with white on the shipped palette. **Accent** marks where you are and what is
live: the current step, the active tab and navigation item, selected choices,
the chart line and the focus ring, plus the rail's own "New campaign" button,
where graphite would disappear against the dark rail; anything set on the
accent is labelled in whichever of the text colour and white reads better.
**Accent for links** is the accent as text and must read on the surface. The
shipped palette is Graphite `#111214`, Signal orange `#F05A28` (links `#B5401A`)
and Soft white `#F7F7F5`.

Buttons moved off the accent because orange works best as a marker. Graphite on
Signal orange passes AA at 5.53:1 but reads heavy on every button, and white on
it fails at 3.39:1; graphite with white is 18.7:1. The staff screens use the
same graphite primary and the same palette, but these Brand settings do not
recolour them: a rebrand is for advertisers, not for staff. See
[admin-ui.md](admin-ui.md).

Campaign statuses have fixed colours, not brand colours, so a status means the
same thing on every site: grey draft, amber with the review team, orange sent
back, blue approved or scheduled, green live, purple paused, slate completed,
red rejected or cancelled. Each pill carries its word and a dot as well, and
every pair is asserted at AA.

A site that saved brand colours before a palette change keeps what it saved:
stored settings always win over the plugin's defaults. Re-save the Brand
section to pick up new defaults.

Without a logo the product name is the mark, and a two-word name sets its last
word in the accent.

**Save rejects colour combinations that fail WCAG AA.** This is not advisory and
there is no override. A contrast failure saved once is a contrast failure on
every advertiser's dashboard until somebody notices, and nobody notices their
own brand colours.

The advertiser-facing default product name is **Advertising**, not "Aggressive
Ads". Advertisers are your customers, not the plugin's.

### Changes to running campaigns

Per-field checkboxes controlling what an advertiser may ask to change on a
campaign that is already scheduled, live or paused: campaign name, advertiser
notes, schedule, destination URL, placements.

**Every one ships off.** Tick nothing and the feature is absent — no button, no
form, and a refusal in the workflow if somebody hand-builds the request.

Nothing here takes effect on its own. A proposal is stored beside the campaign
and the campaign keeps serving exactly what you approved until a reviewer
accepts it, at **Advertising → Review**, on the campaign's own screen.

**Placements is not like the others.** A different placement means a different
required creative size, so approving one stops the campaign serving until the
advertiser uploads a correctly sized creative and it is reviewed again. Turn it
on only if you want advertisers to be able to restart a campaign, not adjust one.

### Delivery and Tracking

Fill cache TTL, house-ad policy, beacon behaviour, the under-delivery threshold,
the click-rate warning's two limits and retention. The defaults
are the tested configuration; change them only with a reason you could write
down.

## What runs on a schedule

Thirteen recurring events. If
none of them are firing, the symptom is that campaigns stop changing status by
themselves — which looks like a bug in approval, not a cron problem.

| Hook | Runs | Does |
|---|---|---|
| `aggr_reconcile_campaigns` | hourly | scheduled → live → complete as dates arrive. Approval already settles a campaign whose start date has arrived. **Without this, a scheduled campaign never goes live.** The same run approves unchanged renewals, lapses proposals past their expiry and retries accepted proposal lines that have not become campaigns |
| `aggr_notify_ending_soon` | hourly | One reminder per end date, seven days out, which also offers the renewal |
| `aggr_detect_shortfalls` | hourly | Flags running flights behind pace and measures finished ones against their goal once their last day is repaired (P20) |
| `aggr_issue_invoices` | hourly, and at once on approval | Creates each recorded sale's invoice in Stripe; retries one Stripe refused (P19) |
| `aggr_process_stripe_events` | hourly, and at once on receipt | Applies the Stripe events the webhook stored, oldest first, with backoff (P19) |
| `aggr_reconcile_stripe` | daily | Checks every open or uncollectible invoice against Stripe and corrects any drift (P19) |
| `aggr_settle_package_credits` | hourly | Gives a package downgrade's Stripe credit once its invoice can take it (P19) |
| `aggr_reconcile_fill_rollups` | hourly | Rebuilds closed UTC days exactly from the event ledger |
| `aggr_purge_fill_events` | hourly | Bounded deletion past the delivery log retention, never beyond the last reconciled day: raw events, conversions, the quarter-hour report buckets and the per-day decision counters. Daily rollups are kept |
| `aggr_purge_private_creatives` | daily | Deletes private creative bytes for terminal campaigns older than ninety days. Records, checksums and Media Library attachments remain |
| `aggr_purge_audit_log` | daily | Deletes audit rows older than the audit retention setting; does nothing while it is set to keep everything |
| `aggr_forecast_inventory` | daily | Writes forecast snapshots, matures closed windows, expires holds whose window has passed and purges snapshots older than the delivery log retention |
| `aggr_send_scheduled_reports` | every five minutes | Sends advertiser reports that have come due |

WordPress cron is request-driven. On a low-traffic site these fire late; on a
site with `DISABLE_WP_CRON` and no real cron they never fire at all. See
[runbook.md](runbook.md).

## Site Health

Twelve checks under **Tools → Site Health**. Each states a fact about this
installation rather than a recommendation.

**Unapproved advertising creative is protected.** Creates a harmless random
probe, requests it through the public uploads URL, and requires a 401/403/404/410.

A 2xx is reported as a **recommendation, not a failure**, because stored creative
is encrypted at rest: a server that hands out the file hands out an authenticated
blob, and the key is not in the directory. It is a missing layer rather than an
open door, and WordPress itself serves the media of unpublished posts from the
same directory with no deny rule at all. A red banner on every admin page of
every nginx site — usually in front of somebody with no server access — teaches
people to dismiss Site Health, and that cost is paid by the next warning that
matters.

The rule is still worth adding. The check prints the one for the server it
detects, with the alternatives underneath; for nginx it is:

```nginx
location ~ ^/wp-content/uploads(?:/sites/[0-9]+)?/ads-uploads(?:/|$) {
    return 404;
}
```

Adapt the prefix if `upload_url_path` or the uploads directory is customized. On
Apache the plugin already wrote a `.htaccess` that says this, so a site reaching
this state has a server told to ignore it — the fix there is `AllowOverride`, not
a new rule.

**The advertiser portal is reachable.** Reads the installed rewrite rules and
names any path that would 404. Offers administrators a button to reinstall them.
It deliberately does not trust the recorded rewrite version, because a restored
database leaves that version current and the rules gone.

**Delivery dependencies.** The tables and services native fill needs, plus how
far reporting has been reconciled — the last fully rebuilt UTC day, or that none
has been. A projection stalled three days back otherwise looks identical to one
that is caught up.

It also names the projector versions present when there is more than one.
That is normal while an upgrade reconciles older days and is reported rather
than flagged, because a check that always has something to say is one nobody
reads. If it persists, those days were written by code that is no longer
running and can be reprojected.

**Advertising viewability is being measured.** Reports the viewable-to-served
ratio for the last closed UTC day, and is the only place that can tell a dead
measuring script from a day nobody looked — the portal tile shows `0.0%` for
both. Four answers and one warning: nothing delivered and nothing measured are
ordinary states, a real rate is reported as the number, and a whole day of
impressions with no views at all is the one worth chasing. Across a day that is
almost never "nobody looked"; it is usually JavaScript being stripped by a cache
or an optimizer.

**Every creative has a delivery assignment.** Counts creatives with no assignment
row. A creative with no campaign or placement is expected there; anything else is
worth investigating.

**Advertising serving path.** Whether the creative assignment table that native
fill reads from exists. If it is missing, that is critical and the repair is to
deactivate and reactivate the plugin, which reinstalls the schema.

**Static HTML5 runtime** and **Native video import.** Whether this server can
take those creative formats (PHP's ZIP and HTML5 parser; the XML parser and
media files). Image delivery is unaffected either way. See
[P18](platform-p18-rich-creative-types.md).

**Advertising billing is connected to Stripe.** Good while billing is off.
With it on: critical when the ledger does not balance, when the saved Stripe
keys can no longer be read (the site's security keys changed: enter them
again), or when Stripe events were given up on after every retry;
recommended when a key or the webhook secret is missing, invoices are waiting
to be created, a downgrade credit has waited over a day, or reconciliation
has not run in two days. It lists when Stripe last sent an event and when
reconciliation last ran.

**Under-delivered advertising has been dealt with.** Warns when a campaign
that finished short of its goal has waited more than 14 days for a make-good,
a credit or a waiver.

**Campaign renewals are completing.** Warns when a renewal an advertiser
accepted failed to make its campaign; the audit log's `renewal.failed` names
the reason.

**Advertising conversions are being recorded.** The check that answers "why is
this integration recording nothing", which is otherwise a question nobody can
answer from the outside. It separates the states that look identical from a
report: no conversion defined at all, no clicks yesterday to attribute against, a
day that predates conversion tracking, and — the one worth chasing — clicks
yesterday with no conversions recorded.

That last one is usually not "nobody converted". It is usually the reporting key
missing from the advertiser's page, or the `aggr_ct` parameter being stripped
from the destination URL before it arrives; a redirect service or a link
shortener in front of the landing page will do that silently. Check that a click
lands on a URL still carrying `aggr_ct`.

The check also names, in words, why reports were **refused** — a key this site
does not have, a conversion since archived, one belonging to another advertiser,
a report carrying no click this site recorded, one that arrived after the window
closed, a server report for a conversion that does not accept them, or a
credential scoped to another advertiser. Those counts are approximate and
deliberately so: they inform the description and never the status, because a
status is what makes somebody act and the exact record is the ledger.

## When something looks wrong

**Advertisers get 404 at `/advertiser/`.** Site Health → "The advertiser portal
is reachable", then its repair button. If the site uses plain permalinks, that
is the cause and the button cannot fix it: set any other permalink structure
first.

**An advertiser says they cannot edit their live campaign.** By design — the
approval describes what is being served. Either enable the fields you are happy
for them to propose under Settings → Changes to running campaigns, or have them
use the creative replacement flow. A campaign still awaiting review can be
pulled back with **Withdraw to edit** until a reviewer opens it.

**A campaign was approved but never went live.** `aggr_reconcile_campaigns` is
not running. Approval sets the campaign up for the clock; it does not transition
it. Check cron.

**All numbers are zero.** Either Reporting is off (then there would be no tiles
at all, not zeros) or delivery is not being counted. Zeros with tiles present
mean the beacon is not reaching `POST /aggr/v1/i` — check for a page cache in
front of the REST route, which must never be cached.

**Reviewers cannot see the Review screen.** Check the capability, not the role.
`aggr_access_staff` is derived and cannot be granted.

**A campaign's delivery settings show a name nobody chose.** Every campaign has
one line item — its delivery strategy — and by default the line item's name
follows the campaign title. Renaming the line item breaks that link on purpose:
from then on it keeps the publisher's name and stops following the campaign.
There is no way to re-link it from the UI, because a rename is a deliberate act
and silently undoing it would be worse than leaving it.

**Translations are not appearing.** A plugin's catalog must be named
`aggressive-ads-<locale>.mo`. The unprefixed `<locale>.mo` naming is correct for
themes and produces a file WordPress silently never opens here — see
[i18n.md](i18n.md).

## Uninstalling

Deleting the plugin removes its tables, roles, scheduled jobs (including email
retries still waiting), options, and what it stored against WordPress accounts.
Deleting one site of a network leaves the account records, which the other sites
still use.

**It does not delete campaigns, creatives or organizations unless you opt in.**
That is deliberate: an accidental deactivate-and-delete would otherwise destroy
every advertiser's history irreversibly. To opt in, set the
`aggr_delete_data_on_uninstall` option to a truthy value before deleting.

Private creative files and Media Library attachments follow WordPress's normal
rules for the posts they belong to.
