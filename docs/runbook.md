# Production rollout runbook

Deploying Aggressive Ads to a live site, verifying it, and getting back if it
goes wrong.

Written as steps with checks rather than prose, because the value of a runbook
is entirely in being followed at 2am by somebody who did not write it. Every
step that can fail silently has an explicit verification; if a step has no
check, it cannot fail silently.

Day-to-day operation is [administration.md](administration.md).

---

## 0. Before you touch production

| Requirement | Why it is not optional |
|---|---|
| PHP 8.4+ | The floor guard in `aggressive-ads.php` refuses to boot below it |
| Pretty permalinks | The portal is a rewrite rule. Plain permalinks 404 it, and the plugin does not change `permalink_structure` for you |
| A real cron | WordPress cron is request-driven. Without traffic or a real cron, approved campaigns never go live |
| A writable uploads directory | Two-stage private creative storage lives there |
| An outbound mail path | Submission, approval, rejection and ending-soon notifications are the workflow, not extras |
| A tested database backup | Activation writes tables, roles and rewrite rules |

**If the site runs nginx, prepare the deny rule now**, before creative can be
uploaded:

```nginx
location ~ ^/wp-content/uploads(?:/sites/[0-9]+)?/ads-uploads(?:/|$) {
    return 404;
}
```

nginx reads none of the `.htaccess`, `web.config` or `index.php` files the
plugin writes. Adapt the prefix if `upload_url_path` or the uploads directory
is customized. Step 4 verifies this, and it is the one check that must block a
launch.

---

### Organization lookup storage failures

`aggr_org_access_unavailable` means the durable organization lookup key could
not be read or initialized. Restore Options API/database availability and retry;
identity/invitation writes do not proceed and the migration marker does not
advance on a reindex failure. If the stored key is malformed, restore its known
value from backup before retrying. Do not delete the registry, reset the key or
rotate auth salts as a workaround: existing lookup keys must remain reproducible.

### Delivery policy read failures

The staff decision trace reports `eligibility_policy_unavailable` when a
candidate's line item is missing, unreadable, malformed or exceeds the 16 KiB
per-policy / 32-level JSON limits. Other eligible candidates can still serve.
Restore database/schema availability first; then repair the affected policy
through its authorized editor or restore the correct record from backup.
Failed reads are not cached, so restored sources are retried immediately.
Database diagnostic output is suppressed around the schema and policy reads;
the caller's prior setting is restored afterward. Keep public debug display off
and use the bounded staff trace rather than exposing SQL to visitors.

On rollback to code predating this boundary, pause affected campaigns before
invalidating their fill caches. Older code can interpret missing policy data
as unrestricted delivery. No schema migration is introduced by these guards.

The destination link checker also needs host egress rules that deny private and
special-use networks. URL/DNS checks do not pin the HTTP connection address;
see the accepted DNS-rebinding risk in the threat model.

## 1. Verify the artifact before it reaches the server

The archive is the product; the repository is not. Verify the bytes you are
about to install.

```bash
sha256sum -c aggressive-ads-<version>.zip.sha256
node bin/release/sign-package.mjs verify <version> <directory-holding-all-three-assets>
```

The second command checks the `.zip.sig` against the key pinned in this
checkout, exactly as the built-in updater does. The release also carries build
provenance attestation. A ZIP whose checksum or signature you cannot verify does
not get installed — rebuild it rather than deploying it and hoping.

---

## 2. Install and activate

Install the ZIP, then activate **once**.

Activation is doing four things that must all happen: migrate schema, install
tables and roles, seed options, and **hard-flush rewrite rules**. Activating is
therefore the reliable path; copying files over an existing installation is not.

```bash
wp plugin install aggressive-ads-<version>.zip
wp plugin activate aggressive-ads
```

**Check.** No fatals, and the version is what you shipped:

```bash
wp plugin list --name=aggressive-ads --fields=name,status,version
wp option get aggr_db_version
```

### If you deployed files without reactivating

That is the supported path for updates, and it covers itself: schema upgrades
run at `plugins_loaded` priority 5, and rewrite rules re-flush once when a
declared rewrite version moves.

The gap is a **route change shipped without a version bump**. Symptom: the
portal 404s and it looks like a broken deploy rather than a stale cache. Step 3
catches it.

---

## 3. Verify the portal resolves

```bash
curl -sI https://example.com/advertiser/ | head -1
```

Expect a redirect to the portal sign-in or a 200 — **not** a 404.

Then open **Tools → Site Health** and confirm **The advertiser portal is
reachable**. If it is critical, use its repair button; if it reports plain
permalinks, fix permalinks first, because flushing without a permalink
structure writes nothing and reports success.

---

## 4. Verify private creative is not publicly readable

**This is the gate that blocks a launch.** Do not accept uploads until it passes.

Open **Tools → Site Health** and read **Unapproved advertising creative is
protected**. It creates a random probe, requests it through the public uploads
URL, requires a 401/403/404/410, and removes it.

- **Good** — the server refuses direct requests. Proceed.
- **Critical** — unreleased creative is downloadable by anyone with the URL.
  Apply the nginx rule from step 0 (or confirm Apache is reading `.htaccess`),
  then re-run the check. **Do not let advertisers upload until this is good.**
- **Recommended** — the probe could not be created or the site could not request
  itself. Neither proves protection. Treat it as unresolved and verify by hand.

This re-runs daily and raises an admin notice if it ever regresses.

---

## 5. Verify cron

Without this, campaigns freeze at approval and nobody gets a notification. It is
the most common way a correct installation looks broken a week later.

```bash
wp cron event list --fields=hook,next_run_relative | grep aggr_
```

Recurring hooks include `aggr_reconcile_campaigns`, `aggr_notify_ending_soon`,
`aggr_reconcile_fill_rollups`, `aggr_purge_fill_events`,
`aggr_purge_private_creatives`, `aggr_purge_audit_log`,
`aggr_forecast_inventory`, and `aggr_send_scheduled_reports`.
`aggr_verify_private_storage` is retired.

`aggr_migrate_line_items` and `aggr_migrate_creative_assignments` appear while
their respective backfills remain unfinished. Their absence after completion
is expected — see steps 5a and 5b.

If `DISABLE_WP_CRON` is set — and on any site with real traffic it should be —
confirm the system cron actually runs:

```bash
*/5 * * * * cd /path/to/site && wp cron event run --due-now --quiet
```

**Check.** Run one by hand and confirm it completes:

```bash
wp cron event run aggr_reconcile_campaigns
```

---

### Rate-limit storage recovery

The shared limiter returns `aggr_rate_limit_unavailable` with status 503 when
its counter cannot be read or persisted. Restore database/cache health and retry;
do not disable the limiter or reset counters to bypass the refusal. The database
fallback releases its lock even on failure and preserves previously consumed
attempts. This differs from an exhausted allowance (429), which requires waiting
for its reset. The inventory form displays a generic retry message on refusal;
the draft is not created when its creation counter is unavailable.

### Advertiser inventory requests

Advertiser inventory requests follow the
[storefront operating contract](advertiser-inventory-storefront.md). Limited
availability requires staff confirmation; it is not a reservation or a capacity
quote. SQL check failures are displayed separately. A failed draft save retains
the created campaign for recovery through its editor. Restoring older code does
not require dropping tables or lowering a schema marker; this flow adds no
schema migration or automatic reservation writer.

### Scheduled report recovery

Campaign goal summaries use schema 34 indexes on the existing line-item and
projection tables. Failed index creation leaves the schema marker behind;
restore database DDL permissions and let the next upgrade check retry. Plan
index builds using actual table sizes and a suitable maintenance window.
Summary scan limits produce Not measured totals with a disclosure; they do not
truncate a number and claim it is complete. See the
[campaign summary contract](campaign-report-summaries.md).

Schema 33 adds personal report preferences, all initially Off. A refused table
creation leaves the migration pending and records `plugin.upgrade_failed`;
restore database schema permissions and the next upgrade check retries it.
Test opt-in and
transport on a disposable account with mail interception first. In Account,
verify the next run, last queued time, and last result. Queued means transport
acceptance, not inbox receipt. Missing cron displays an unavailable-scheduling
message; the next normal initialization retries schedule repair. Verify both
the scheduled hook and the system runner before investigating mail transport.

The worker takes at most 20 indexed due subscriptions per pass and checks a
20-second budget between messages. Configure transport timeouts in the mail
provider; a blocking transport can exceed that between-message budget. Failures
retry after 5 minutes, 30 minutes, then 2 hours, with four attempts per period.
Audit events use `report.*` with the `report_subscription` object type. Do not
copy report contents, addresses, or transport exceptions into support logs.

An interrupted send or failed completion write becomes uncertain. Do not reset
its state or force a resend without checking the provider's submission records;
a prior submission may already have been accepted. Later periods still run.
A late cron sends the latest released period once; it does not replay a backlog.
Reporting-off pauses delivery; personal Off stops it. Deactivation removes cron
while preserving preferences; reactivation restores polling. On rollback to
older code, deactivate this version first and retain the additive subscription
table for forward recovery. Site deletion/uninstall remove their scoped table.
See [scheduled report delivery](scheduled-advertiser-reports.md) for scope.

---

## 5a. Let the line-item backfill finish (upgrades only)

Skip this on a fresh install: there is nothing to migrate, and both markers are
set by the installer.

Upgrading gives every existing campaign a line item — the delivery strategy that
sits beneath it — and then makes a second pass working out which line-item names
were chosen by a person and which were inherited from the campaign title. Both
run in batches on cron so neither holds a request open.

**Nothing waits for this.** Serving, editing, reporting and review all read
campaigns, and a campaign with no line item yet behaves exactly as it did
before. That is the migration's central promise, and it is asserted rather than
assumed. So this step is a check, not a gate: you can complete the rest of the
rollout while it runs.

```bash
wp option get aggr_line_item_migration_done
wp option get aggr_line_item_name_done
```

Both returning `1` means it is finished. While it is running, watch it move:

```bash
wp option get aggr_line_item_migration_cursor   # rises toward your highest campaign id
wp cron event list --fields=hook,next_run_relative | grep aggr_migrate_line_items
```

**If the cursor is not moving and no event is scheduled**, cron is not running —
go back to step 5. The next admin request repairs the schedule by itself once
cron works again, so there is nothing to re-run by hand.

**Do not delete the four options to "start over."** Clearing the cursors makes
the backfill re-walk everything from zero, and on a large catalogue that costs
hours for no benefit.

It will not corrupt anything, and it is worth knowing why, because the reason is
what makes an interrupted migration safe to resume at all. Creating a line item
for a campaign that already has one is a no-op the unique
`(campaign_id, default_key)` key enforces. The name pass only ever *clears* the
derived flag on a row whose name has diverged from its campaign title — it never
sets the flag and never writes a name — so a line item a publisher renamed stays
renamed however many times the pass visits it.

---

## 5b. Let the creative-model backfill finish (upgrades only)

Also skippable on a fresh install, and for the same reason.

Database versions 14 and 15 give every creative two rows beside it: an **asset**,
which is its identity across revisions, and an **assignment**, which is its
weight, window and status on one placement. Version 14 creates the tables;
version 15 walks the existing catalogue in cron batches.

Under P3, native fill is assignment-driven. While the backfill runs, placements
with unbackfilled creatives serve house creative when configured or empty fill
until the backfill completes. The portal and review screens heal any campaign
the walk has not reached the moment somebody opens it.

```bash
wp option get aggr_creative_assignment_done
wp option get aggr_creative_assignment_cursor
wp cron event list --fields=hook,next_run_relative | grep aggr_migrate_creative_assignments
```

`aggr_creative_assignment_done` returning `1` means finished. The cursor is
**deleted** on completion rather than left at the last id, so an absent cursor
beside a set marker is the finished state, not a lost one.

Tools → Site Health gives the same answer without a shell. **"Every creative has
a delivery assignment"** and **"Native ad serving path is active"** confirm the
backfill state and serving readiness.

If the cursor is not moving and no event is scheduled, cron is not running — go
back to step 5.

---

## 5c. Reading per-creative counters after an upgrade (upgrades only)

Delivery counters carry the creative that served them from v30 onward. Rows
written before the upgrade keep `creative_id = 0` and are **not** backfilled.

So on an upgraded site a per-creative breakdown begins at the upgrade, and
anything earlier appears as one unattributed row per line item per day. Totals
are unaffected — the parts still sum to the same whole, which is what every
existing report reads.

This is deliberate. The event ledger is retained for a window, so a backfill
could attribute only the days still inside it and would leave everything older
unattributed, producing a chart whose meaning changes partway along its own
x-axis. An unattributed row says "not measured at this grain", which is true; a
partially backfilled one would say something false about the shape of the data.

Nothing to run. If a publisher asks why an old campaign shows no variant
breakdown, this is the answer.

**How it reads on the campaign screen.** The **Compare your ads** panel shows
those rows as *Before per-ad counting*, beside the variants rather than hidden —
hiding them would make a placement's rows sum to less than it delivered. A
window that falls entirely before the upgrade therefore shows the variants at
zero, with dashes for their rates, and all the delivery on that one row. That is
correct, not a fault: the delivery happened, and nothing recorded which variant
it was. A creative removed after it delivered appears the same way, as *An ad no
longer on this placement*.

## 6. Configure, then verify the configuration took

Advertising → Settings.

1. **Brand** — product name, logo, colours. Save. A WCAG AA failure is rejected
   at save; that is the check, and there is no override.
2. **Modules** — decide Reporting and Public signup deliberately. Off means the
   surface is absent, so switching Reporting on later is safe and reversible.
3. **Placements** — create the placements that match the slots in the theme.
4. **Packages** — create what advertisers may buy.

**Check.** `wp option get aggr_settings` returns what you set.

---

## 7. Place the slots in the theme

Editors place a **slot**, never a campaign: the `aggr/ad-slot` block, the
`aggr_placement( 'header-728x90' )` helper, or the shortcode.

Cached HTML holds a reserved box and a placement id. Fill happens after paint,
so a creative is never frozen into a page cache.

All three surfaces take the same three settings. The block offers them in the
inspector; the other two take them as attributes:

| Block attribute | Shortcode / helper | Default | What it does |
|---|---|---|---|
| `rotate` | `rotate` | `false` | Requests a new ad on an interval, while the slot is on screen. |
| `rotateSeconds` | `rotate_seconds` | `10` | The interval. Floored at 1; there is no ceiling. |
| `collapseWhenEmpty` | `collapse_when_empty` | `true` | Whether an unsold slot removes itself. |

```
[aggr_placement slot="header-728x90" collapse_when_empty="false"]

aggr_placement( 'header-728x90', array( 'collapse_when_empty' => false ) );
```

A visitor with **no JavaScript** sees the house advertisement where one is
configured, and nothing at all where one is not — the slot removes itself rather
than leaving an empty box. A slot with `collapse_when_empty="false"` keeps its
space for them too, because reserving the box is a layout decision. Advertising
→ Placements says which placements have no house advertisement.

**Turn collapsing off only where the layout needs the space held.** An unsold
slot that keeps its space is an empty box the size of the ad, on every page it
is on, for as long as the placement stays unsold — so give the block a border
or a background, or the reader sees an unexplained gap. It earns its keep in a
fixed-layout template region, where a header slot that removes itself moves the
whole page up.

**Check.** Load a public page and confirm the reserved box appears with the
right dimensions, then confirm `GET /aggr/v1/fill/{slot}` returns a payload.

> An empty reserved box on every page usually means the theme has not been
> updated to embed `aggr/ad-slot` yet. That is a theme change, not a plugin
> fault.

---

## 8. Verify the cache boundary

Two routes must never be cached, and a CDN in front of the site is the usual
place this goes wrong:

- `POST /aggr/v1/i` — the impression beacon. Cached, it counts once, forever.
- `/ads/c/{token}` — the click hop. Cached, every click credits one campaign.

Fill (`GET /aggr/v1/fill/{slot}`) may be cached only for its short TTL, and
state-machine transitions delete that placement's fill key in the same request —
so a paused campaign must not ride out a CDN TTL. If your CDN ignores origin
cache headers, exclude these paths explicitly.

**Check.** Load a page twice and confirm the impression count increments twice.
If it increments once, the beacon is being cached.

---

## 9. Smoke test the real workflow

Do this on production, once, with a real advertiser account. Every step above
verifies a component; this verifies the product.

1. Create an advertiser and organization.
2. Sign in at `/advertiser/`. Create a campaign, upload creative, submit.
3. As staff, open Review. Confirm the private creative preview renders and the
   advertiser cannot reach the file directly.
4. Approve. Confirm the advertiser receives the email.
5. Wait for `aggr_reconcile_campaigns`, or run it by hand. Confirm the campaign
   goes live and fills its slot.
6. Click the ad. Confirm it lands on the destination and the click is counted.
7. If Reporting is on, confirm the dashboard tile moves and the CSV export
   downloads.

---

## Revoking a server-to-server conversion credential

A credential is a bearer secret: whoever holds it can report conversions for one
organization. Revocation is the only tool against a leaked one, so it is written
down here rather than left to be worked out during the incident.

```bash
# What exists, live and revoked. No secret is ever returned.
wp eval 'echo wp_json_encode(
  Aggressive\Ads\Plugin::instance()->container()
    ->get( Aggressive\Ads\Repository\Conversion_Credential_Repository::class )
    ->all()
);'
```

`last_used_at_ts` is what identifies the one in use. Then revoke it by id through
`DELETE /aggr/v1/conversion-credentials/{id}` as a user holding
`aggr_manage_settings`.

**Revoking twice is success, not an error.** The intent — "this secret must not
work" — is already satisfied, and the original `revoked_at_ts` is preserved so
the answer to "when did we cut this off" does not move.

**To cut off every credential at once, rotate the auth salts.** The digests are
derived from `wp_salt( 'auth' )`, so a rotation invalidates all of them — along
with every session, which is the usual reason to do it. That is deliberate rather
than incidental; see `docs/data-schema.md` on `aggr_conversion_credentials`.

**After revoking, watch the audit log.** A revoked secret that is still being
presented writes `Revoked conversion credential was presented.` on every attempt.
Its absence means the integration has been updated; its continuation means it has
not, or that the leak is still in use. An *unknown* secret is deliberately not
audited — that is something anybody can cause on a public endpoint, and recording
it would be an unbounded write an attacker chooses.

---

## The update signing key

Installed sites install only releases signed by the key whose public half is
pinned in `inc/Update/class-update-signature.php`. The private half is the
`AGGR_UPDATE_SIGNING_KEY` secret on the `production` GitHub environment, and
the release job fails without it rather than publishing an unsigned release.

**First setup** (`bin/release/signing-key.mjs` pins the public key for you):

```bash
node bin/release/signing-key.mjs /secure/path/update-signing-key.pem
gh secret set AGGR_UPDATE_SIGNING_KEY --env production < /secure/path/update-signing-key.pem
shred -u /secure/path/update-signing-key.pem   # after the secret is stored
```

Commit the pinned public key and release it. Keep no other copy of the private
key: GitHub never returns a secret's value, and a lost key is recovered by the
rotation below, not by a backup.

**Rotation** (scheduled, suspected compromise, or a lost key). Sites running a
release trust only the key that release pins, so a new key reaches them inside
a release they already trust:

1. Generate the new pair with `--rotate`, which rewrites the pinned public key.
2. Merge that change and publish it **while the secret still holds the old
   key**: sites verify this release against the key they have and install it,
   and from then on trust only the new key.
3. Replace the secret with the new private key before the next release.

If the old key is lost or compromised, step 2 cannot be signed with it. Sites
then need the new release installed by hand once (section 1 and 2 above), after
which automatic updates resume. A compromised key should be rotated this way
immediately: until it is, whoever holds it can sign an update.

---

## Billing

Billing is off on every site until an administrator turns it on. With it on,
approving a priced campaign records an order; for an organization on prepay
terms, the campaign then waits for payment before it can go live. Payments are
not collected by the plugin yet, so a waiting campaign goes live only when an
administrator releases it. Read [P19](platform-p19-billing-domain.md) for the
rules.

**Connecting Stripe.** *Settings → Billing → Stripe*, as an administrator (a
super admin on a multisite network). Paste a secret key — or a restricted key
with write access to customers, invoices, invoice items and credit notes, and
read access to refunds — and the webhook
endpoint's signing secret. The key is checked with Stripe before it is saved;
the screen then shows only its mode and last four characters. Nothing needs
configuring. Keys are stored encrypted (libsodium, bundled with WordPress)
with a key derived from the security keys WordPress writes to `wp-config.php`
when it is installed, so a copy of the database alone cannot open them. If
those security keys are ever changed (some security plugins do this on a
schedule), the stored Stripe keys can no longer be opened: *Settings → Billing
→ Stripe* says so, and pasting them in again is the whole fix. Hosts that keep
secrets in `wp-config.php` may instead define `AGGR_STRIPE_SECRET_KEY` and
`AGGR_STRIPE_WEBHOOK_SECRET` there; this is optional. To rotate a key, roll
it in Stripe and paste the new one; the audit log records
`billing.stripe_keys_saved` (never the key).

**Invoices.** Approving a priced campaign queues its invoice; a worker
issues it in Stripe within a minute or two and Stripe emails it to the
organization's owner. The campaign's *Awaiting payment* panel says where it
is. *Not created yet* names the reason: connect Stripe or replace a refused
key under *Settings → Billing → Stripe*, and the next retry (5 min, 30 min,
2 h, then daily) picks it up. The audit log has `invoice.issued`,
`invoice.issue_failed` (with the code), `invoice.not_emailed` (the link on
the campaign still works), `invoice.voided` and `invoice.void_failed`. An
invoice voided in error cannot be reopened from the plugin; issue a new one
in Stripe and release the campaign. A paid invoice releases its
campaign by itself once the webhook is set up (below). The site's identity in
Stripe (`aggr_stripe_site_id`) is generated once and survives a change of
domain. A copy of the database shares it: never give a staging copy
production Stripe keys or `wp-config.php` constants, or it can act on real
invoices.

**Receiving payments.** In Stripe → Developers → Webhooks, add the endpoint
shown under *Settings → Billing → Stripe*, sending the events listed there,
and paste its signing secret into the same section. A paid invoice then
releases its campaign within a minute: it goes live at once if its start date
has arrived. Each event is recorded once in `aggr_provider_events`. Events
that could not be processed after six attempts (Stripe unreachable) audit
`billing.stripe_event_failed` with the event id; resend it from Stripe's
dashboard once Stripe is reachable, or release the campaign. An invoice voided
in Stripe closes its order and leaves the campaign held: approve it again to
bill it anew, or release it.

**Webhook events after an upgrade.** Each release that handles a new kind of
Stripe event lists it under *Settings → Billing → Stripe*. Schema 43 adds
`credit_note.created`, `credit_note.updated`, `credit_note.voided` and
`charge.refund.updated`: add them to the endpoint in Stripe → Developers →
Webhooks. Until then, credits and refunds made from the plugin are still
recorded (the action reads them back from Stripe), and a refund still
settling is picked up by the daily check; ones made in Stripe's dashboard wait
for that check only if they are still settling.

**Credits and refunds.** From *Advertising → Billing*: find the invoice
(filter by state *Paid*), then *Credit or refund* in its row. Only on a paid invoice, by someone holding
`aggr_manage_billing`, with a reason, at most 30 an hour per person. Each is a
Stripe credit note: *credit* puts the amount on the organization's Stripe
balance, which Stripe takes off its next invoice (one it covers in full is
paid without an email); *refund* sends it back to the card. The amount is
bounded by what Stripe says was paid less what was already credited or
refunded. Nothing is posted until Stripe has it: a refund still settling is
posted when it succeeds, and reversed (`invoice.refund_failed`) if the card
network returns it. A credit note voided in Stripe reverses its credit
(`invoice.credit_voided`). The audit log has `invoice.credit_issued` /
`invoice.refund_issued` with the reason, `invoice.credited` /
`invoice.refunded` when posted, and `invoice.credit_failed` when Stripe
refused or did not answer (nothing posted; ask again). A credit note settled
outside Stripe (its out-of-band amount) is recorded but not posted
(`invoice.credit_out_of_band`): the money did not move through Stripe, so
record it by hand. Refund a payment from Stripe's dashboard through a credit
note on its invoice, not from the payment itself: a refund with no credit note
is not tied to an invoice and is not recorded.

**Package changes.** When a reviewer approves an upgrade or downgrade on a
campaign whose sale was recorded, billing settles the difference by itself:
the new package's value still to run less the old one's unused, each on its
own flight. An upgrade is a separate invoice (*Package change: {campaign}*,
`order.change_charged`); a downgrade is account credit on the sale's invoice
(`order.change_credit_due`, then `order.change_credited`), never a refund. A
credit waits if the sale's invoice is not issued yet or Stripe did not answer,
and the hourly `aggr_settle_package_credits` run gives it; it is voided if
that invoice is no longer owed (`order.change_credit_void`). Approval is
refused with *The package price has changed since this was submitted* when
the package's price moved after the advertiser asked: they ask again. Settle
by hand, and note in the audit log, a change between currencies
(`order.change_not_settled`). A change on a campaign with no recorded sale
(`order.change_unbilled`) is not billed.

**Billing health.** *Tools → Site Health* (test *Advertising billing is
connected to Stripe*) and the *Billing health* panel under *Settings → Billing
→ Stripe* show the last event received, the last reconciliation, events given
up on and invoices waiting to be created. Events given up on are critical: a
payment may be among them. Fix the cause (usually Stripe unreachable or a
rolled key), then *Retry them*. Reconciliation runs daily and corrects any
invoice that changed in Stripe without its event arriving
(`billing.reconciled`). A newly connected site is not warned while the first
check is still to come; the warning appears when a scheduled check is more than
a day late or the last one is more than two days old, which means WordPress
cron is not running. If a billing table is ever missing a column (an
interrupted upgrade, or a development site that ran an unreleased build),
deactivate and reactivate the plugin: activation repairs every table without
touching data. An unbalanced ledger is critical and means the database was edited
directly: restore the ledger tables from a backup. An invoice marked
uncollectible in Stripe is written off in the ledger; if it is paid later, the
write-off is reversed by itself.

**Before turning it on.** Give invoice terms to every organization that should
not prepay: *Organizations → Billing terms*. Terms apply to campaigns approved
afterwards; an order keeps the terms it was sold under.

**Turning it on.** *Settings → Billing*, as an administrator. Every campaign
already approved, scheduled, live or paused is grandfathered first and never
held. Check the audit log for `billing.grandfathered` (with the count) and
`billing.switched_on`.

**If turning it on fails.** The screen says so and billing stays off; the audit
log has `billing.grandfather_failed`. The cause is a database error writing
`aggr_commercial_eligibility` (check the database error log and that the table
exists; a repair install creates it). Retrying is safe: campaigns already
grandfathered keep their rows.

**Releasing a campaign.** *Review → the campaign → Awaiting payment*, as an
administrator: 1 to 30 days and a reason. It is audited
(`billing.hold_overridden`) and ends by itself. A campaign whose start date has
arrived goes live at once; one that goes live keeps serving after the release
ends, because only going live is checked. A campaign whose end date has passed
cannot be released. If the release cannot be saved, the screen says so and the
campaign stays held; nothing is audited as released.

**A standing that could not be saved.** `billing.standing_not_saved` on a
campaign means a database error stopped the approval from recording whether it
waits for payment. Its old row is dropped, so a priced campaign is held rather
than released on stale information. Fix the database error, then release the
campaign if it should go live.

**Never paid.** A held campaign whose end date passes completes without running,
and its unpaid order is voided (`order.voided`); so is the order of one
cancelled before it ever went live. A campaign that never ran but had been paid
keeps its order and records `order.paid_unrun`: refund it in Stripe. A campaign
that ran, even briefly under a release, keeps its order open.

**Turning it off.** Waiting campaigns go live on their dates at the next hourly
sweep. Orders, terms, holds and releases are kept, and turning billing on again
holds any campaign that has not gone live. The audit log has
`billing.switched_off`. Saving the rest of *Settings* never changes billing.

**Upgrading to schema 39.** A billing flag left on by the old "Billing UI"
switch is turned off (`billing.stale_switch_cleared`). Turn billing on
deliberately afterwards if it is wanted.

## Rollback

Responsive image sets require database version 35 and their complete reviewed
publication receipt. Site Health reports image-schema/projection progress; a
completed migration is not a file-integrity audit. Check the per-site
`aggr_image_projection_error` and cursor when work stalls. A failed row/read
does not advance progress. After correcting the cause, initialization repairs
the missing `aggr_migrate_image_projection` event; run that due event through the
site's normal WordPress cron runner. Do not mark the migration complete manually.

On image publication failure, retry the existing review action. The private
source remains available and files created by the failed attempt are compensated.
Do not manufacture an attachment id, receipt or approval hash to restore service.
For an integrity mismatch or missing encryption key, preserve the failed source
for investigation and restore the correct key/backup or submit replacement
artwork for review. The last approved revision is not replaced by ingestion
failure. Text changes require their own new review proof.

Static HTML5 uses the same source lock, schema 35 projection and publication
recovery. Site Health's static HTML5 check requires PHP 8.4+ with ZIP and the
HTML5 DOM parser; it does not inspect every file or qualify script execution.
Unavailable ingestion returns `aggr_html5_unavailable`; invalid/unsupported input
returns `aggr_html5_invalid`. Check placement limits and the [supported static
profile](platform-p18-rich-creative-types.md) before retrying. Do not substitute
an HTML4 parser, relax the archive limits, add executable members, grant sandbox
permissions or override the retained STUN finding to make a package work.

The generated public JSON envelope and raster are both publication resources;
include both in backups/CDN preservation. All files in an approved package are
public, including original archive bytes encoded inside the inert envelope.
Never rename that envelope to `.html`, decode it into a served document, or
replace an approved file in place. Restore exact reviewed bytes from backup or
stage a replacement for new review. Failed integrity checks refuse reapproval
and copying. For emergency format shutdown, pause the affected assignments or
campaigns through the existing controls and invalidate their fill caches before
rolling back; preserve all source/receipt/history data. Older code refuses
version-2 source/projection rows. A browser that cannot prepare the compiled
content within four seconds uses its reviewed raster with the same measurement
identity; reduced motion does so without fetching the envelope.

Native video shares the source lock, schema 35 projection and publication
recovery. Site Health checks availability of DOM, core media inspection and the
actual assignment schema; it does not inspect every media file or certify a
publisher host. `aggr_video_unavailable` means those prerequisites need repair;
`aggr_video_invalid` means the closed [native profile](platform-p18-rich-creative-types.md)
was refused. Correct the input rather than relaxing parser or tracker guards.
Original URLs must be public local Media Library attachments at import; later
review/copy uses frozen resources. Include the poster, media, optional VTT and
inert XML JSON in backups/CDN preservation. All approved resource bytes are
public. Do not replace files in place or decode XML into an executable page.
A missing/tampered resource returns to the reviewed poster; replace and review
the creative or restore exact bytes. Pause affected assignments/campaigns and
invalidate fill caches before rollback to code without version-3 support; keep
source/receipt/history and schema markers. A reduced-motion user receives only
the poster. Playback facts are client-attested and are not commercial totals.

Before rolling back to code without image-set support, pause affected campaigns
and invalidate their fill caches. Preserve source/receipt metadata, attachments,
history and counters. A retained base attachment gives older code its legacy
image view, but it does not provide responsive rendition selection. Do not lower
the schema marker or delete the new metadata as a rollback mechanism.

**Deactivate first, and only deactivate.**

```bash
wp plugin deactivate aggressive-ads
```

Deactivation stops all behaviour and leaves every table, option and post intact.
Ads stop serving; nothing is lost; reactivating restores service.

**Do not "roll back" by deleting the plugin.** Deleting runs `uninstall.php`,
which drops the audit table, the event and rollup tables, the roles and the
options. It deletes campaigns, creatives and organizations only if
`aggr_delete_data_on_uninstall` was set — but everything else goes regardless,
and the audit trail is not recoverable from a page cache.

To return to a previous version, deactivate, install the older ZIP, and
reactivate. Note that **schema migrations are forward-only**: an older build
against a newer database is not a supported configuration, so restore the
database from backup if the version you are returning to predates a migration.

The line-item work is one such migration — database version 13. A build older
than it does not read `aggr_line_items` at all, so the table and its four
progress options simply sit unused; nothing breaks and nothing is lost. Coming
forward again resumes where the cursors left off rather than restarting, which
is the one reason not to clear them while a rollback is in progress.

The creative model is the other, database versions 14 and 15. A build older than
14 does not read `aggr_creative_assets` or `aggr_creative_assignments` at all, so
they sit unused the same way. This is the least eventful of the three rollbacks,
because nothing on the serving path has been cut over to them yet.

### Rolling back across the version-marker fix

**Expect the backfill to run again. It costs time, not data**, and there is
nothing the newer build can do about it, which is why it is written down rather
than fixed.

Reactivating an older ZIP runs *that build's* installer, and installers before
this fix stamped their own database version unconditionally — a version the
schema on disk has already passed, since dbDelta drops nothing and the newer
tables are still sitting there. Coming forward, every migration between the two
versions re-runs. They are idempotent, so nothing is corrupted; but a backfill
that had finished deleted its cursor when it completed, so starting it again
walks the whole catalogue from zero. On a large catalogue that is hours of cron.

You do not need to know which builds are affected. Read the marker before and
after reactivating the older ZIP:

```bash
wp option get aggr_db_version
```

**If the number dropped, the older build has the old behaviour** and the
backfill will re-walk when you come forward. If it held, it does not. Builds
carrying the fix never lower it, so a rollback between two of them re-runs no
migration at all.

Either way, use 5b to watch the backfill rather than assuming it has wedged — a
cursor climbing from zero on a site that was already migrated is this, not a
fault.

### Rolling back below schema 39 with billing on

A release before schema 39 has no payment hold, so a campaign waiting for
payment goes live on its dates. Turn billing off before rolling back, so the
audit log records that the waiting campaigns were let go.

### If the portal 404s after a deploy

Not a rollback. Tools → Site Health → reinstall the rewrite rules, or:

```bash
wp rewrite flush --hard
```

### If creative became publicly readable

Treat it as an incident, not a deploy problem. Apply the server deny rule,
re-run the Site Health check, and assume any private URL that existed during the
window was exposed.

---

## Deployment-specific qualification

The Phase 11 authorization review, audit-table volume test, and reference HTTP
load/soak qualification are complete. The recorded result in
[load-and-soak-testing.md](load-and-soak-testing.md) proves the reference stack,
not this deployment. Before launch, run the same fail-closed harness against an
isolated staging clone of the actual web tier, PHP worker pool, object cache and
database topology. Record that result with the release evidence, and do not
extrapolate the reference throughput to materially different hardware.


## Advertiser export limits

Advertiser CSV downloads also have resource budgets: at most 5,000 data rows,
1,024 bytes per campaign name, and 8 MiB of serialized CSV. The 31-day date cap
still applies. An over-budget report returns HTTP 422 without an attachment or
partial CSV. Choose a shorter window or export one campaign; if a name is too
long, shorten that name and retry. Existing campaign names are never truncated
or rewritten automatically. A failed report query returns HTTP 503; check
database availability and retry. No completion state is cached for a refusal.
See [capacity evidence](delivery-performance.md#advertiser-export-resource-budgets)
before changing these limits.

## Local-day reporting upgrades

Schema 32 adds `aggr_report_buckets` without changing UTC pacing counters.
The `aggr_reconcile_fill_rollups` job also resumes its historical backfill,
at most seven closed UTC days per invocation. The non-autoloaded options
`aggr_report_buckets_backfill_next` and `aggr_report_buckets_backfill_until`
are UTC Unix timestamps; absence of `backfill_next` means the initial backfill
is complete. Retention holds events needed by an unfinished backfill. Inspect
these options on the relevant site when reports say earlier delivery is still
being rebuilt; verify cron runs before changing the cursor.

If either ledger's initial history query fails, no history cursor is committed.
Local history remains unavailable, retention preserves its source events, and
the reconciliation job retries initialization. Check database availability and
the ledger tables when this state persists; do not manufacture a completion
option to silence it. UTC reports continue to use the existing daily history.

The oldest retained event/conversion timestamp is recorded in
`aggr_report_buckets_since`. Local reports and CSV headers disclose ranges
that predate it; their trend comparisons are withheld. Raw history that was
already purged cannot be reconstructed. The **View UTC days** option continues
to read the existing daily table, including older history. An upgrade during
a UTC day initially has partial current-day buckets; the closed-day reconciler
repairs that day after the midnight grace period. The backfill stays pending
until that repair, keeping local totals marked incomplete in the meantime.

Rollback leaves the additive bucket table in place. Daily pacing and lifetime
counters retain their old schema and semantics; do not delete their history to
roll back reporting. A forward upgrade can resume an unfinished backfill.
