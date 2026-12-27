# Data schema

Post types and their meta live in [domain-model.md](domain-model.md). This document covers the custom tables, the options, and how schema changes ship.

## Audit table

`{$wpdb->prefix}aggr_audit_log`

On a network that is `wp_{blog_id}_aggr_audit_log`. One WordPress site is one
publisher tenant; these tables
are never network-global.

```sql
CREATE TABLE {$wpdb->prefix}aggr_audit_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at    DATETIME        NOT NULL,
  created_at_ts BIGINT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  actor_role    VARCHAR(60)     NOT NULL DEFAULT '',
  actor_ip_hash CHAR(64)        NOT NULL DEFAULT '',
  request_id    CHAR(36)        NOT NULL DEFAULT '',
  event         VARCHAR(64)     NOT NULL,
  object_type   VARCHAR(32)     NOT NULL DEFAULT '',
  object_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  org_id        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  from_state    VARCHAR(32)     NOT NULL DEFAULT '',
  to_state      VARCHAR(32)     NOT NULL DEFAULT '',
  outcome       VARCHAR(16)     NOT NULL DEFAULT 'ok',
  message       VARCHAR(255)    NOT NULL DEFAULT '',
  context       LONGTEXT        NULL,
  PRIMARY KEY  (id),
  KEY object (object_type, object_id, id),
  KEY actor (actor_user_id, id),
  KEY org (org_id, id),
  KEY event (event, id),
  KEY created (created_at_ts)
) {$wpdb->get_charset_collate()};
```

### Why each unusual choice

**Both `created_at` and `created_at_ts`.** The `DATETIME` is for humans reading the table and for `BETWEEN` reporting; the integer is for cheap comparison and matches the UTC-integer rule. Storing both costs 8 bytes and removes every timezone question from every query.

**`actor_ip_hash`, never a raw IP.** `sha256( $ip . wp_salt( 'aggr_audit' ) )`. A raw IP is personal data carrying a retention obligation; a salted hash still answers "was this the same client?", which is the only question the log is actually asked. The salt means the hashes are not comparable across installs, which is fine and slightly desirable.

**`request_id`.** One `wp_generate_uuid4()` per request. A single approval writes four or five rows; the request ID is what proves they were one action rather than a coincidence.

**`outcome` carries `denied`.** Denials are the interesting records. An audit log that only records successes cannot show you an attack — it can only show you that the attack did not succeed, which you learn by its absence, which is not a thing you can query for. Every failed capability check, illegal transition, and rejected upload writes a row.

**Every index leads with its selective column and ends in `id`.** `ORDER BY id DESC LIMIT n` is then satisfied from the index alone. The audit table is append-only and grows without bound; the query pattern is always "most recent N for this object / actor / org", and these indexes make that O(N) in the rows returned rather than in the rows stored.

**`context` is `LONGTEXT`, JSON-encoded, and nullable.** It must never contain a file path, a nonce, a session token, a password, or a raw IP. When in doubt, leave it out — the log is read by more people than write it.

### Writes

All writes go through `Audit_Repository`, using `$wpdb->insert()` with an
explicit format array. Direct database access for this table is confined to
that repository.

## Organization identity and access table

`{$wpdb->prefix}aggr_org_access`

This table stores three deliberately small row kinds:

| Kind | Purpose | Active state |
|---|---|---|
| `identity` | Unique canonical organization-name reservation | `active` |
| `invite` | Owner/staff-issued, email-bound bearer invitation | `pending` → `processing` → `accepted|revoked` |
| `request` | Possible duplicate-name signup awaiting approval | `pending` → `processing` → `accepted|denied` |

`token_hash` and `active_key` are 64-character salted HMAC-SHA-256 digests.
Raw bearer tokens are returned only to the mail workflow and never persisted.
`token_hash` is unique, while `active_key` atomically prevents duplicate
canonical identities and duplicate pending rows for the same organization,
kind and normalized email. Organization rename reserves the destination
`active_key` before deleting the previous identity row for that organization,
so a concurrent signup cannot claim the new name and a failed rename can roll
the registry back without wiping both keys. A terminal invitation/request
transition replaces `active_key` with a random digest, permitting a later
legitimate invitation without deleting the history.

Invitations expire after three days; duplicate-name requests expire after
seven. All timestamps are UTC Unix integers. Reads are bounded to 100 pending
rows per organization and use `(org_id,status,id)`, `(email,status,id)`,
`(request_user_id,status,id)`, and `(status,expires_at_ts)` indexes.
While a row is `processing`, `resolved_at_ts` holds when that began; after an hour
the claim is taken as abandoned and the row returns to `pending`. An accepted
invitation records the account in `request_user_id`. Conditional
`pending → processing` updates claim a row before membership side effects so
two requests cannot consume it. Failure restores the claim and compensates only
the membership or role introduced by that attempt.

An expired duplicate-name request may be submitted again only by the same
subscriber email for the same canonical organization. This narrow retry keeps
expiry from permanently stranding the WordPress address while preserving the
ordinary rule that existing-email signup sends no mail.

All access-table SQL lives in `Org_Access_Repository`; every query uses
`$wpdb->prepare()` or a format array, except fixed prefix-derived schema
statements.

## Native fill events and rollups

`{$wpdb->prefix}aggr_events` is append-only. `(token_hash, event)` is unique, so a
replay of the same event is a database refusal, while one fill may still
record both an impression and a click. `ip_hash` is `HMAC(IP + daily salt)`, never a
raw address. House fills store campaign_id and creative_id as 0.

`{$wpdb->prefix}aggr_rollups` is the pacing counter and the lifetime-tile source,
unique `(placement_id, campaign_id, line_item_id, creative_id, day_utc)`.
Org-scoped reports read `{$wpdb->prefix}aggr_report_buckets` so a local day
can be summed without moving the serving clock. The daily unique key cannot
grow an hour — that would turn `delivered_today` into a twenty-four-row sum.
Fifteen-minute buckets preserve half-hour and 45-minute midnight boundaries.
They are written live, and the reconciler rebuilds each closed day from the
event and conversion ledgers; history the ledger has purged is not invented
from daily rows. UTC reports continue reading daily history. Install records
non-autoloaded `aggr_report_buckets_since`, where local-day history starts;
retention moves it forward as it purges, and a local-day report before it says
so. `aggr_conversions.occurred (occurred_at_ts,id)` lets the reconciler seek
occurrence-time ranges without scanning every conversion.
A `day (day_utc)` index on daily rollups bounds historical ownership recovery.
Advertiser tiles appear only when the reporting module is on.

**`viewables` is schema 17, and it is nullable on purpose.** NULL means nobody
was measuring — every row written before P11 — while zero means we were and saw
none. Projecting zero onto history would make an unimplemented feature look
identical to a day on which not one ad was seen, which is the more alarming
reading and the wrong one. An impression sets the column to zero, so a delivery
is what marks a day as measured.

**`conversions` is schema 18, and it is nullable for the same reason one phase
later.** A day before conversions were measured did not convert nobody; nobody
was counting. P14 renders that `NULL` as "Not measured" on every surface — tile,
table, campaign detail, REST field and an empty CSV cell — because zero is a
real answer that a measured campaign can have and an unmeasured one cannot. See [Attributed conversions — P12](#attributed-conversions--p12)
for why a conversion is not an `aggr_events` row.

**`line_item_id` is schema 16, and it exists because a cap belongs to a line
item.** Counting deliveries per campaign was correct only while a campaign had
exactly one line item — true then, and not a property to build on: a second
would have spent its sibling's impressions against its own cap and stopped
delivering early with nothing reporting why. The event ledger records the
creative rather than the line item, so the live counter resolves it from the
assignment that served the fill, and the daily reconcile recovers the same
attribution with a join. That join is durable because withdrawal retires an
assignment rather than deleting it.
House rows
(`campaign_id = 0`) are never attributed to an organization. Org totals are
filtered in SQL against campaign `_aggr_org_id`.

## Decision outcomes

`{$wpdb->prefix}aggr_decision_rollups` answers "why is this slot empty". Unique
`(placement_id, day_utc, outcome)`, where `outcome` is `request`, `fill`, or one
of `No_Fill_Reason`'s codes — one column rather than three tables, because the
reader's questions (how often was this asked for, how often did it fill, and
when it did not, why) are one grouped read.

**`requests` equals `fills` plus every no-fill reason**, and that invariant is
what makes any rate computed from these meaningful. It holds because the engine
records exactly one request and one outcome per opportunity. Per-candidate
exclusions are deliberately not counted here — counting every losing candidate
alongside the slot's own result meant a placement that filled every time still
accumulated reasons, so the totals summed to nothing. Why an individual
candidate lost is `REST\Decision_Trace_Controller`'s question.

**This replaced an option, and the option was the defect.** `Decision_Metrics`
used to `get_option()`, mutate a nested array and write all of it back on the
public fill path: 228 KB at a thousand placements when measured, growing
linearly and pruned by nothing, and — being a read-modify-write — losing
concurrent increments, so counts were lowest exactly when traffic made them
worth reading. The unique key fixes both halves: `ON DUPLICATE KEY UPDATE
events = events + VALUES(events)` is atomic, and a per-day row is something
retention can prune and a reconciler can rebuild.

Counts are buffered per request and flushed once on `shutdown`, so a page with
six slots writes once per placement rather than once per count, and the fill
path the client waits on performs no counter query at all —
`DeliveryScaleTest` asserts that, because the query budgets around it are
ceilings with headroom that an inline write could hide under.

`outcome` is `varchar(32)` against a longest code of 19. Cardinality is bounded
by `Domain\Decision_Outcome`, so no caller can grow the table by inventing a
code. Decision SQL lives in `Decision_Rollup_Repository`. See db version 23 and
[platform-p13-event-analytics-schema.md](platform-p13-event-analytics-schema.md).

**`org_id` is schema 24, and it is a frozen fact rather than a lookup.** Org
totals used to be produced by joining `_aggr_org_id` off the campaign at read
time, which made tenancy a *current* fact about the campaign instead of a
historical fact about the delivery: moving a campaign between organizations
moved its past totals with it, in both directions, with nothing recording that
it had. Tenancy decides who may read a number, so it is the one label that
cannot be re-resolved.

It is written by `Event_Recorder` from the campaign **the event names**, not the
one on the matching assignment. Those differ exactly where it matters: a house
fill carries `campaign_id = 0` while still matching an assignment whose campaign
belongs to somebody, so keying on the assignment credited house inventory to
that advertiser. House rows stay at `org_id = 0` and are never attributed.

The value is filled when absent and never changed once set — by the live write
and by the reconciler alike. The reconciler is the one that
matters: it rebuilds closed days on a schedule, so re-deriving tenancy there
would silently undo the freeze every night, in the code whose purpose is to
guarantee accuracy.

**`projector_version` is schema 24 too**, stamped on every write so a day
rebuilt by a later projector and a day written live are distinguishable.
`aggr_events.schema_version` is its counterpart on the ledger: a row's meaning
depends on the vocabulary in force when it was written — P10 already redefined
`impression` as `served` once — and rows predating the column read 0, which is
the honest answer rather than a guess.

Event SQL lives in `Event_Repository`; daily rollup SQL in `Rollup_Repository`;
bucket writes and rebuilds in `Report_Bucket_Repository`. Org-scoped reporting
reads live in `Rollup_Report_Repository` and take a bounded
`Domain\Report_Period` (calendar days in a named timezone, defaulting to the
site zone, with UTC as a staff/export option) rather than aggregating all of
history.
The event row is the durable ledger; the synchronous rollup upsert is a
low-latency projection. An hourly restartable reconciler rebuilds closed UTC
days exactly after a ten-minute midnight grace period and stores its non-autoloaded watermark in
`aggr_rollups_reconciled_through`. Retention runs hourly in bounded 10,000-row
deletes and never purges beyond that watermark. The conversions ledger, the
quarter-hour buckets and the decision counters are purged at the same cutoff,
because none of them can be rebuilt once the events are gone; purging buckets
moves `aggr_report_buckets_since` up to the cutoff, so reports say where
local-day history now starts. Daily rollups are not purged: they are the
permanent reporting history, and what older periods are reported from. See [delivery-performance.md](delivery-performance.md).

## Campaign line items

`{$wpdb->prefix}aggr_line_items` stores delivery strategy beneath a Campaign.
It is a dedicated table because line items are selected and updated on the
serving path; representing them as postmeta would turn bounded indexed reads
into meta joins and make optimistic updates unnecessarily fragile.

Every row carries its campaign and organization, lifecycle status, UTC
schedule, pricing and goal models, integer-cent budget, daily and lifetime
caps, priority, pacing mode, weight, JSON policy fields, revision, and UTC
timestamps. The public repository normalizes policy JSON to arrays and never
exposes the internal compatibility key.

The P1 compatibility row has `default_key = 1`. A unique
`(campaign_id, default_key)` index guarantees exactly one default even when two
reads race to create it. Future non-default line items use
`NULL`, which MySQL permits more than once in a unique index. Campaign/status,
organization/status and schedule indexes support the next serving phases
without putting those phases into P1.

### Who owns the name

Every projected field is campaign-owned: `sync_default_from_campaign()` copies
organization, lifecycle status, schedule and budget from the Campaign, and
nothing else may write them. The line-item REST route once accepted
`budget_cents` anyway, which made this paragraph and the code disagree — and the
Campaign won in the end regardless, because any later edit touching the schedule
or the package re-projects over it. An advertiser could set a budget, get a 200,
and lose it on their next unrelated save. The route refuses it now. `name` is the one field with two possible owners —
derived from the campaign title by default, and renameable on the line item
itself — so provenance is a stored fact rather than an inference.
`name_is_derived` starts at 1, and `Line_Item_Repository::update()` clears it the
moment a write includes `name`. The projection re-derives the name only while
the flag is set.

This exists because a campaign renamed after its first detail view kept the
placeholder title the wizard invented. The default line item is created on that
first view, while the title is still "Untitled campaign", and nothing re-derived
it afterwards — so the advertiser's Delivery strategy panel showed a name they
had already changed. The browser suite caught it.

**Provenance is not inferrable from `revision`.** Any edit increments it, so a
line item whose pacing somebody adjusted would have its name frozen forever;
that heuristic was written, rejected, and is pinned against by
`test_an_edit_that_is_not_a_rename_leaves_the_name_derived`.

Reads create the default row idempotently, so a campaign never waits for one
before it can be viewed.

## Options

| Option | Type | Autoload | Purpose |
|---|---|---|---|
| `aggr_db_version` | int | yes | Schema version; drives the migration walker |
| `aggr_plugin_version` | string | yes | Mirrors the plugin header |
| `aggr_roles_version` | int | yes | Bumped when the capability matrix changes |
| `aggr_rewrite_version` | int | yes | Bumped when routes change; triggers one flush |
| `aggr_seed_version` | int | yes | Bumped once placements are fully seeded and mapped |
| `aggr_upgrade_lock` | int | **no** | Transient-ish concurrency guard; see below |
| `aggr_settings` | array | yes | The settings schema's storage |
| `aggr_delivery_rewrite_version` | int | yes | Bumped when the click-hop rule changes; triggers one flush |
| `aggr_rollups_reconciled_through` | `Y-m-d` | **no** | Last closed UTC event day exactly projected into rollups |
| `aggr_delete_data_on_uninstall` | bool | yes | Opt-in; default off |
| `aggr_org_lookup_salt` | string | **no** | Plugin-owned salt for the organization name index |
| `aggr_creative_key` | string | **no** | Base64 key encrypting creative at rest, when `AGGR_CREATIVE_KEY` is not defined |

Version options autoload because they are read on every request. `aggr_upgrade_lock` does not, because it is written and deleted rather than read, and an autoloaded option that churns is a cache-invalidation cost for nothing. `aggr_creative_key` does not, because an autoloaded secret is one that sits in the object cache of every request on the site, including requests that will never touch a creative.

### The creative key

Creative awaiting review is encrypted at rest. The key is read from the `AGGR_CREATIVE_KEY` constant when wp-config.php defines it — 32 bytes, base64 or hex — and otherwise from `aggr_creative_key`, which is generated on first use.

Defining the constant is the stronger arrangement, and the reason is narrow: it removes the database from the set of things that carry the means to decrypt. A leaked dump, a support copy, or a SQL injection then yields ciphertext and no key. Without the constant the key travels with the database, which still defeats a server that serves the uploads directory, a filesystem backup, or a copy of `wp-content` — but not a full dump.

**It is deliberately not derived from `wp_salt()`.** Salts rotate; that is what they are for. This plugin has already paid for keying durable data with one — the organization name registry was orphaned by a rotation and had to be rekeyed in db version 10 — and a rotation that silently makes every creative awaiting review undecryptable is the same defect over bytes that cannot be rebuilt from anything else the site holds.

**Losing the key means losing the artwork.** Whatever holds it belongs in the backup: the database, or `wp-config.php`, or both. Changing it does not re-encrypt anything; existing files keep the fingerprint of the key that wrote them and report as unreadable, which is why the fingerprint is in the header at all.

Nothing calls `get_option( 'aggr_settings' )` outside `inc/Core/class-settings.php`. The shape is declared once in `Domain\Settings_Schema` and written only through `Core\Settings::save()`, which rejects the whole payload on any error. The WordPress Settings API (`register_setting` / `options.php`) is not used: that screen is gated on `manage_options`, and ours is `aggr_manage_settings`.

## Migrations

`Schema::BASELINE` (44) is the oldest stored schema this code adopts. The
upgrade history before it was retired: `Installer::install()` builds the whole
schema at once, so a fresh install needs no migration, and `Migration_Map`
holds only the changes since. `Schema::DB_VERSION` is 51:

| Step | Change |
|---|---|
| 45 | `aggr_invoices` gains key `org (org_id, id)`, by re-running its `dbDelta` |
| 46 | Deletes `aggr_report_buckets_backfill_next` and `_until`, the retired report-bucket backfill's cursor |
| 47 | Installs `aggr_campaign_messages` (P20) |
| 48 | Installs `aggr_renewals` (P20) |
| 49 | Installs `aggr_delivery_shortfalls` (P20) |
| 50 | Installs `aggr_proposals`, `aggr_proposal_versions` and `aggr_proposal_lines` (#282) |
| 51 | Re-runs the proposal install so a site installed at 50 gains `converted_at_ts` and `conversion_error` on its lines (#282) |
| 52 | Installs `aggr_sales_dismissals`, and re-runs the renewal install for its `org_state` key (#284) |
| 53 | Installs `aggr_codes` and `aggr_code_uses` |
| 54 | Adds prepaid codes to `aggr_codes`: `kind`, `secret_hash`, `org_id`, `payment_ref`, `paid_at` |

**A database older than the baseline is never migrated or stamped.** The
upgrader does nothing, a reactivation does not install over it, and the plugin
starts no services; administrators see a notice to delete the plugin, which
drops its tables and options, and install it again. Releases up to 1.5.0
(schema 17) are in this position. `bin/ci/artifact.sh` proves it against the
published 1.5.0 package.

`Upgrader::maybe_upgrade()` runs on `plugins_loaded` priority 5. It reads
`aggr_db_version` and walks `Migration_Map::steps()` in version order. A
network-active install also runs on `wp_initialize_site` so a brand-new site is
not migrated by its first public fill request.

A new migration raises `Schema::DB_VERSION`, adds a step keyed by that version,
and changes the matching DDL so a fresh install builds the same shape. **Each
step is idempotent and bumps `aggr_db_version` itself on success.** A fatal
partway through the sequence therefore never replays completed work — the next
request resumes at the first unfinished step. A single bump after the whole loop
would mean any failure re-runs everything from the beginning, which for an
`ALTER TABLE` is how you turn one bad deploy into a corrupted schema.

Concurrency is guarded with `add_option( 'aggr_upgrade_lock', time(), '', false )`. `add_option` returns `false` when the row already exists, which is the closest thing to an atomic test-and-set WordPress offers without a direct query. Two simultaneous requests after a deploy do not both migrate. The lock is released in a `finally`, and a stale lock older than five minutes is force-cleared, because a fatal inside a migration would otherwise wedge the site permanently.

Every migration step writes an audit row with `actor_user_id = 0`.

### `dbDelta` traps

`dbDelta()` parses SQL with regular expressions and is unforgiving in specific ways:

- **Two spaces** after `PRIMARY KEY`. One space and it will not recognize the key, and will try to add it again on every run.
- `KEY`, not `INDEX`. `INDEX` is valid MySQL and invisible to `dbDelta`.
- Every key must be **named**. Anonymous keys cannot be diffed, so they get recreated forever.
- Field types must match `SHOW CREATE TABLE` output exactly, including MySQL's own normalizations — `bigint(20) unsigned` versus `BIGINT UNSIGNED` is a difference `dbDelta` will act on repeatedly.
- **`dbDelta` adds but never drops.** It will not remove a column, an index, or a table. Dropping anything requires an explicit `ALTER` in a numbered migration step. This is the one people forget, and it surfaces as "the old column is still there in production six months later."

Schema DDL methods return strings rather than executing them, so
`tests/php/Integration/InstallerTest.php` can compare every declared column and
index against live `SHOW COLUMNS` / `SHOW INDEX` results after install.

## Uninstall

`uninstall.php` runs only on a real uninstall, never on deactivation. It drops
every plugin table, removes the plugin's roles and all granted capabilities,
deletes every `aggr_*` option (`Installer::options()`), takes every plugin job off
the schedule (`Uninstaller::cron_hooks()`), and deletes the plugin's user meta
(`User_Repository::meta_keys()`; not when only one site of a network is deleted,
because accounts are shared). `UninstallTest` compares those lists with what the
source schedules and stores, and runs `uninstall.php` itself. Dropping access rows removes
outstanding bearer invitations and pending personal data. If business content
is preserved and the plugin is later reinstalled, canonical identities are
rebuilt idempotently from the retained organizations.

**It preserves campaign, creative, and organization content** unless `aggr_delete_data_on_uninstall` is explicitly set. Deleting a plugin should not silently destroy the record of what a business ran and billed for. Someone who genuinely wants that has to ask for it.


## Creative assets and assignments — P2

Database version 35 adds `image_version` (unsigned tinyint, default 0),
`image_sizes` (varchar(191), default empty) and `image_hash` (char(64), default
empty) to assignments. Version 0 normalizes existing single-image rows through
their attachment reader; version 1 requires a reviewed image-set manifest and
receipt. Version 2 uses the same columns for a staff-reviewed static HTML5
package and its raster fallback. Version 3 carries the native-video fallback
projection, with intrinsic media facts in versioned source/receipt metadata.
All four share these columns. Native playback
events `native_vid_start` and `native_vid_end` fit the existing varchar(16) event
column and do not increment impression/click rollups.
Malformed source records project to an ineligible sentinel rather than
being mistaken for legacy images. Historical ids, weights, windows, statuses
and counters remain in place.

Two tables: one asset per artwork and one assignment per creative and
placement.

Ownership of the fields is decided in
[platform-p2-creative-model.md](platform-p2-creative-model.md#decision-everything-reviewed-belongs-to-the-revision):
the revision owns bytes, click URL and alternative text; the assignment owns
weight, window and status; the asset owns identity.

### `aggr_creative_assets`

Tenant-owned identity, and nothing renderable. It exists so "the same artwork,
reused" has something concrete to point at, and so organization and site
ownership have one home rather than being re-derived from whichever revision
was asked about.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | |
| `root_creative_id` | bigint unsigned | Oldest creative in the replacement chain — the stable identity every revision of one artwork shares |
| `organization_id` | bigint unsigned | Owning tenant |
| `blog_id` | bigint unsigned | Site scope, matching the fill-token convention |
| `name` | varchar(191) | Advertiser-facing label |
| `created_at_ts` / `updated_at_ts` | bigint unsigned | UTC Unix seconds |

Indexes: `root_site (root_creative_id, blog_id)` UNIQUE,
`organization_site (organization_id, blog_id, id)`.

The unique key is what makes the backfill and lazy self-healing safe to run at
the same time: two requests resolving the same artwork race to insert, one wins,
and the loser reads the winner's row instead of failing.

### `aggr_creative_assignments`

The serving-path table. Its shape is derived from the query P3 will run —
placement, status, delivery window, with a stable id last so ordering and
pagination are deterministic — rather than from what a creative happens to look
like.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | |
| `line_item_id`, `campaign_id`, `organization_id` | bigint unsigned | Scope, all server-derived |
| `asset_id`, `revision_id`, `placement_id` | bigint unsigned | What is served, and where |
| `status` | varchar(16) | Assignment lifecycle |
| `weight` | int unsigned | Positive. P2 stores it; P3 defines how it competes |
| `start_at_ts` / `end_at_ts` | bigint unsigned | **0 means inherit the line item's window.** A non-zero value must fall *within* the parent and may only narrow it |
| `click_url`, `alt_text`, `width`, `height`, `attachment_id` | — | **Denormalized from the approved revision at approval time** |
| `revision` | bigint unsigned | Optimistic concurrency |
| `operator_paused` | tinyint unsigned | **Who paused this row.** Schema 22 |
| `compat_key` | tinyint unsigned **NULL** | Nullable-unique compatibility marker |
| `created_at_ts` / `updated_at_ts` | bigint unsigned | UTC Unix seconds |

`operator_paused` exists because `paused` alone cannot say who paused. A campaign
pause pauses every assignment under it and a resume brings them all back, which
is right for the ones the campaign paused and wrong for one a person stopped on
its own — that advertisement comes back serving with nothing saying it moved.
Both kinds leave the identical row, so protecting every paused assignment would
have stranded the campaign-paused ones instead, which is the worse failure.

It is written on the same statement as `status`, because it is the record of who
set that status: a row saying `paused` without it is resumed by the next
transition. `Assignment_Rules::project_status()` reads the pair, and a terminal
projection still wins — a completed or cancelled campaign takes its assignments
with it whoever paused them.

Indexes: `line_item_placement_compat (line_item_id, placement_id, compat_key)`
UNIQUE, `delivery (placement_id, status, start_at_ts, end_at_ts, id)`,
`line_item_status`, `campaign_status`, `organization_status`,
`revision_lookup`.

**Why the delivery columns are duplicated.** Native fill reaches the same facts
today through seven-plus postmeta joins per ad, which is exactly what the P3
read contract forbids. Copying them onto the assignment at approval collapses
that into one indexed row read.

Duplication is normally how data drifts, and here it cannot: the source is an
immutable revision. A revision's bytes, click URL and alternative text can never
change, so a copy taken at approval stays correct for as long as the assignment
points at that revision. Editing means a new revision, which means a new
approval, which writes a new copy.

**Why `compat_key` is nullable.** The same trick `campaign_default` uses on the
line-item table: NULL values do not collide in a UNIQUE index, so exactly one
row per (line item, placement) can be marked as the compatibility assignment
while every other row stays unconstrained. That is what allows many creatives
per placement — the P1 limitation P2 exists to remove — while still making
concurrent lazy creation and the background backfill idempotent by database rule
rather than by application care.


## Attributed conversions — P12

`{$wpdb->prefix}aggr_conversions` is append-only, schema 18, and it is
deliberately **not** a row in `aggr_events`.

That table is unique on `(token_hash, event)`. The key is what makes a replay a
database refusal for every other event type, and it is exactly wrong for a
conversion: it would permit **one conversion per fill for all time**, so a signup
and a purchase from the same click would see the second silently refused as a
duplicate — indistinguishable, in the code and in the logs, from correct
deduplication.

The obvious escape is worse. `aggr_events.event` is `varchar(16)`, and
`conversion_purchase` is nineteen characters, so a per-definition event type
would truncate on write and never match on read: the `varchar(20)` trap recorded
below, one size smaller.

So uniqueness here is `(definition_id, idempotency_key)` — the same atomic
duplicate refusal, on the key that actually identifies an outcome. Two
definitions from one click both count; the same outcome reported twice does not.
`ConversionLedgerTest` asserts both, and the first of those is the assertion that
fails if conversions are ever moved back.

| Column | Why |
|---|---|
| `created_at_ts` | Server receipt. What we observed. |
| `occurred_at_ts` | When the reporter says it happened. A server-to-server report arrives long after the outcome, and counting by receipt would move a Monday purchase into Thursday. Reporting counts on this one. |
| `definition_id` | Which conversion definition. Half the unique key. |
| `idempotency_key` | `varchar(64)`, and validated in `Domain\Conversion_Rules` before any write — outside strict mode MySQL truncates an over-long value rather than refusing it, which would collapse two different outcomes onto one key. |
| `token_hash` | The fill this is attributed to. Attribution derives from the signed token, never from a client-supplied campaign id. |
| `attributed_event` | `click` or `viewable`, the interaction that opened the window. |
| `value_micros` | Millionths of a currency unit. An integer, because money in a float loses cents; micros rather than cents, because a per-click value is routinely smaller than one cent. |
| `currency` | ISO 4217, or empty for a valueless conversion such as a signup. |
| `source` | `browser` or `s2s`. Each is authorized differently. |

The attribution **window is measured against the server-recorded interaction**,
never against the fill token's `exp`. `Fill_Token::TTL_SECONDS` is five minutes
and bounds when reporting may *start*; a window is days and bounds how long
attribution remains true. Reading one as the other would expire every conversion.

Conversion SQL lives in `Conversion_Repository`. `Workflow\Conversion_Recorder`
is the only thing that writes it, from `POST /aggr/v1/conversions`.

The rollup's `conversions` column is projected on the write and repaired by
`Rollup_Repository::reconcile_day()`, which runs a **second statement** against
this table rather than widening the event reconcile's join. Two ledgers with
different grains in one aggregate would multiply the impression counts by the
number of conversions — the classic fan-out, and it would silently inflate every
other column.

**That repair needs no measurement-boundary option, and the asymmetry with
viewability is worth knowing.** The event reconcile writes a row for every day
that has *events*, so a pre-P11 day was swept up and its `viewables` set to a
measured zero — hence `aggr_viewability_since`. The conversion reconcile selects
from the conversion ledger, so a day with none produces no rows, fires no
`ON DUPLICATE KEY UPDATE`, and leaves an existing NULL exactly as it was. A
boundary option was written and then deleted, because sabotaging it changed no
test: a guard that cannot fail is not protecting anything.

A conversion also leaves `viewables` NULL rather than 0, which is the subtle
half. It is attributed to the day the outcome happened, routinely days after the
click, so it can create a row for a day this site served nothing — and writing 0
there would invent a day of impressions nobody saw.

### `aggr_conversion_definitions`

Schema 19, and the trusted half of conversion tracking. Value, currency and the
attribution window are read from here and never from a request, which is what
stops an anonymous browser declaring what an outcome was worth or how long a
click stays creditable.

`public_key` is a random 128-bit hex identifier, **not** the row id. The
reporting endpoint is public, and a sequential id invites walking the table to
discover which definitions exist. Unique, so a lookup is one indexed read;
unguessable, so "no such definition" and "not your definition" can return the
same answer without either being a lie. It is minted by
`Conversion_Definition_Repository::create()` and is not in any write path a
client can reach — asserted directly, because it is the one guard that actually
holds: the REST field allowlist and the domain validator's fixed return shape
both refuse it too, and deleting either leaves the behaviour correct.

The key is deliberately absent from every audit context. It is a credential, and
an audit log is read by more people and kept longer than the screen that shows
it.

`status` is `varchar(16)`; its longest value is `archived`, at eight. Definitions
are archived rather than deleted, because `aggr_conversions.definition_id` points
here and deleting a row would strand every conversion it recorded.

`revision` is optimistic concurrency, the same mechanism line items use. The
check is part of the `WHERE` clause, never a read-then-write: two staff saving
one definition would both read revision 4 and both believe they were current.

`MAX_DEFINITIONS` bounds the table at 200. Not a licence limit — it is what makes
the unpaged staff listing and the per-request public lookup safe without either
growing a pagination story.

### `aggr_conversion_credentials`

Schema 21, and the authenticated half of conversion tracking. One row is one
bearer secret, scoped to one organization, that may report conversions
server-side.

**`token_hash` is a verifier, not an index over something already stored.** The
plaintext exists exactly once, in the response that issues it, and is written
nowhere — `Conversion_Credential_Repository` mints it, stores the digest, and
returns it to one caller. Nothing can produce it again, which is what makes "we
cannot show you the token again, issue a new one" a fact about the code rather
than a policy in the interface. The repository also strips `token_hash` on the
way out, so the verifier cannot be logged, serialized into a REST response, or
compared by a caller that forgot to use a constant-time comparison.

The digest is `hash_hmac( 'sha256', $token, wp_salt( 'auth' ) )`. That is the
opposite of the decision schema v10 made for `aggr_org_access.active_key`, and
the difference is the point: `active_key` is an index over `canonical_name`,
which sits in the clear beside it, and a salt rotation silently breaking every
lookup was a defect. This one *should* stop working when the salt rotates —
rotating auth salts is how an operator invalidates outstanding secrets, and a
bearer credential that survived it would be one nobody can revoke that way.

`revoked_at_ts` rather than a status column. It answers "is it revoked" and
"when" with one value, and it avoids inventing another short `varchar` status
after the `wp_posts.post_status` truncation this plugin has already been bitten
by. The revocation is written with `WHERE revoked_at_ts = 0`, so a second
revocation cannot move the answer to "when did we cut this off" — the question
that matters during an incident.

A credential is never deleted. `aggr_conversions.source` records that a row
arrived server-side, and an operator asking which credential reported it needs
the row to still be there. `MAX_LIVE_CREDENTIALS` bounds the live set at 50, for
the reason `MAX_DEFINITIONS` bounds definitions: revocation is the operator's
tool against a leak, and a list nobody can read through is a list nobody revokes
from.

## The P3 candidate read contract

`Creative_Assignment_Repository::candidates_for_placement( $placement_id, $now, $limit )`
is the query P3's decision engine consumes. It is documented here rather than
left to be inferred, so P3 does not grow a second definition of "deliverable".

**Inputs.** A placement id, an evaluation time in UTC seconds, and a limit
(clamped to 500). Nothing else — the caller supplies the clock so a decision can
be replayed.

**Output.** One row per candidate, carrying `id`, `line_item_id`, `campaign_id`,
`organization_id`, `asset_id`, `revision_id`, `placement_id`, `status`,
`weight`, `start_at_ts`, `end_at_ts`, `click_url`, `alt_text`, `width`,
`height`, `attachment_id`. Everything a decision needs is on the row, because
approval denormalized it from an immutable revision — P3 never fetches a
creative to learn its size or destination.

**Visibility.** Only `live` assignments whose window contains the given time. A
zero bound means "inherit the parent" and is open here; the end is exclusive, so
an assignment ending exactly now has stopped. Every other status — `draft`,
`ready`, `paused`, `completed`, `cancelled` — is excluded.

**Ordering.** Ascending `id`, which is stable across reads. P3 pages this, and
without a stable trailing key two rows sharing a window can swap between pages
so a candidate is seen twice or not at all.

**Cost.** One query, whatever the candidate count. `delivery
(placement_id, status, start_at_ts, end_at_ts, id)` serves the whole predicate
and the ordering; `EXPLAIN` is asserted to choose it. Measured against 1,000
rows: one query cold and one warm, with no per-candidate read.

**Wired.** Native fill reads this contract through `Workflow\Decision_Engine`.
Token validation still re-reads the
winning creative through `Delivery_Repository::candidate()`.

## Scheduled report preferences

`{prefix}aggr_report_subscriptions` contains one row per `(org_id,user_id)`,
enforced by `org_user`. `due(enabled,due_at,id)` bounds worker candidates to 20;
`recipient(user_id,id)` supports account deletion. Stored fields are cadence,
site timezone, enabled flag, due timestamp, delivery state, period dates, attempt
count, last queued timestamp, allowlisted error code, and preference revision.
No copied email address, message body, bearer token or report artifact is stored.

Installing the table opts nobody in. Settings writes increment the revision and reset
old work. Workers use site-scoped nonblocking database session locks and
compare-and-set state transitions. A persisted `sending` state after interruption
is uncertain, never automatically resent for that period. User/organization
deletion removes their rows; deactivation preserves them; uninstall/site deletion
drops the current site's table. See [delivery and recovery semantics](scheduled-advertiser-reports.md).

## Campaign report indexes

The line-item, daily rollup and quarter-hour bucket tables carry
`organization_report(organization_id,id)`,
`org_campaign_line_day(org_id,campaign_id,line_item_id,day_utc)` and
`org_campaign_line_bucket(org_id,campaign_id,line_item_id,bucket_utc)`. They
support bounded keyset candidates and bounded projection inputs for shared
campaign summaries. See
[campaign summary bounds and semantics](campaign-report-summaries.md).

## Commercial ledger (P19)

Two append-only tables, installed with the plugin and on every repair install,
created per site, dropped on uninstall and site deletion. Nothing reads them
on the delivery path. The rules are in the
[P19 definition](platform-p19-billing-domain.md); `Workflow\Ledger::post()` is
the only writer and `Repository\Ledger_Repository` has no update or delete.

### `aggr_ledger_transactions`

One row per commercial fact.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | |
| `idempotency_key` | varchar(191) | **Unique.** `{kind}:{provider object id}`, so a webhook delivered twice posts once |
| `org_id` | bigint unsigned | The organization every entry belongs to |
| `kind` | varchar(32) | `invoice_finalised`, `invoice_voided`, `payment`, `credit_note`, `refund`, `write_off`, `correction` |
| `source_ref` | varchar(191) | Provider object or local record |
| `corrects_id` | bigint unsigned | The transaction a `correction` reverses; otherwise 0 |
| `fingerprint` | char(64) | SHA-256 of what the transaction says; the same key with a different fingerprint is refused |
| `created_at` | datetime | UTC |

Indexes: `idempotency` (unique), `org_created (org_id, created_at)`.

### `aggr_ledger_entries`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | |
| `transaction_id` | bigint unsigned | Header |
| `line_no` | smallint unsigned | 1-based order within the transaction |
| `org_id` | bigint unsigned | Copied from the header for balance reads |
| `account` | varchar(32) | `Domain\Ledger_Account`: `receivable`, `billed`, `cash_provider`, `credits_issued`, `refunds_paid`, `write_off` |
| `currency` | char(3) | ISO 4217 |
| `amount_minor` | bigint (signed) | Minor units (`Core\Currency`); debit positive, credit negative |
| `created_at` | datetime | UTC |

Indexes: `transaction_line (transaction_id, line_no)` (unique), `org_balance
(org_id, currency, account)`.

**Atomic without a database transaction.** The header is inserted first
(`INSERT IGNORE` on the unique key, so a replay finds it), then every entry in
one multi-row `INSERT IGNORE`. A post interrupted between the two leaves a
header with no entries, which the next attempt completes; the unique line key
stops a retry or a racing writer from duplicating a line. `START TRANSACTION`
is avoided for the same reason as elsewhere: the test harness's outer
transaction would be committed by it.

Every transaction sums to zero per currency before it is written
(`Ledger_Transaction::problems()`); `Ledger_Repository::unbalanced()` is the
sweep that proves the stored ledger still does.

## Commercial accounts and orders (P19)

Installed with the plugin and on every repair install; per site; dropped on
uninstall and site deletion. Nothing writes an order until the billing module
(`modules.billing`) is on, which is no site yet.

### `aggr_commercial_accounts`

One row per organization given terms or billed; an organization without one
prepays. `org_id` (unique) · `terms` (`prepay` | `invoice`) · `net_days` (0 for
prepay, 1–90 for invoice) · `provider` · `provider_customer` (the provider's
customer id, set by the invoice slice) · `revision` (optimistic guard; a stale
editor is refused) · `updated_by` · `created_at` · `updated_at`.

### `aggr_orders`

What an approval sold. `org_id` · `campaign_id` · `open_campaign_id` ·
`currency` · `amount_minor` (the campaign's `_aggr_budget_cents` at approval,
in minor units) · `terms` and `net_days` (snapshotted from the account) ·
`state` (`open` | `invoiced` | `paid` | `void`) · `created_by` · timestamps.

**One open order per campaign, enforced by the database.** MySQL has no
partial unique index, so `open_campaign_id` holds the campaign id while an
order is not void and NULL once it is; the unique `one_open_per_campaign` key
over it lets void orders accumulate beside the one that counts. Orders are
never deleted.

## Commercial eligibility (P19)

Installed with the plugin and on every repair install; per site; dropped on
uninstall and site deletion. Nothing writes it while billing is off.

### `aggr_commercial_eligibility`

The one row the go-live guard reads, by primary key. `campaign_id` (primary
key) · `state` (`eligible` | `held`) · `basis` (`invoice_terms` | `paid` |
`awaiting_payment` | `grandfathered` | `unrecorded`) · `override_until` (UTC,
NULL for none) · `override_by` · `override_reason` · `updated_at`; key
`state` for the held-campaigns list.

A projection: recomputable from `aggr_orders`, except `grandfathered` rows and
the override columns, which are its own record and are never rewritten by a
recompute. See [P19](platform-p19-billing-domain.md#commercial-eligibility--aggr_commercial_eligibility).

## First went live (P19)

No table: campaign meta `_aggr_first_live_at`, stamped by the lifecycle the
first time a campaign goes live and never rewritten. A stamp is never 0: that
would read as "never went live" and could not be corrected.

## Invoices (P19)

### `aggr_invoices`

Installed with the plugin and on every repair install; per site; dropped on
uninstall and site deletion. One row per order (unique `order_id`), written
by `Workflow\Invoices` as it issues the invoice in Stripe:
`provider_invoice` (unique, NULL until Stripe has a draft) and
`provider_item` record each step so an interrupted run resumes; `state` is
`pending` until issued, then `open`, `paid`, `uncollectible` or `void`, or
`cancelled` when its order was voided first; `attempts`, `next_attempt_at`
and `last_error_code` (a code, never a message) drive the retries, and
`key_generation` moves the idempotency keys on after Stripe's definite
answer. `total_minor` is what was invoiced and `amount_due_minor`
what was left to pay once Stripe applied any account credit; the ledger posts
the total and the payment covers the rest. Key
`state_due (state, next_attempt_at)` serves the worker, and
`org (org_id, id)` the advertiser's billing page (migration 45). See
[P19](platform-p19-billing-domain.md#invoice--aggr_invoices).

## Stripe event inbox (P19)

### `aggr_provider_events`

Installed with the plugin and on every repair install; per site; dropped on
uninstall and site deletion. One row per provider event (unique
`provider, event_id`), inserted by the webhook route after its signature is
verified, with the raw payload sealed (`Storage\Secret_Box`) and its SHA-256.
`state` is `received`, then `processed`, `ignored` (with a reason code) or
`failed` after the last retry; `attempts`, `next_attempt_at` and
`last_error_code` drive retries (key `state_due`). Payloads of settled events
are emptied after 90 days; the rows are kept as the record of what arrived.

## Money movements (P19)

### `aggr_money_movements`

Installed with the plugin and on every repair install; per site; dropped on
uninstall and site deletion. One row per
provider object and `kind` (unique `kind, provider_ref`): `payment` (a charge,
or the invoice when no card paid), `credit` (account credit from a credit
note), `refund` (a refund, with its credit note in `provider_note`) and
`out_of_band` (part of a credit note settled outside Stripe, never posted).
`state` is `pending`, `succeeded`, `failed` or `void`, and changes only from
the state it was read in. Written only by projecting what Stripe holds
(`Workflow\Credit_Notes`, `Workflow\Stripe_Events`); the ledger is the
financial record. Keys `invoice` and `state` serve an invoice's history and
the daily check of refunds still settling.

## Package-change orders (P19)

Two columns on `aggr_orders`: `kind`
(`sale` by default, `charge` for an upgrade's difference, `credit` for a
downgrade's) and `parent_id` (the sale a change settles against, 0 for a
sale). A change order never takes `open_campaign_id`, so a campaign still has
one open sale. A `credit` order ends `credited` once Stripe has the credit
note, or `void`. The prices a package change was submitted at are post meta
`_aggr_proposed_prices` beside the proposal, cleared with it. See
[package changes](platform-p19-billing-domain.md#package-changes).

## Campaign messages — schema 47 (P20)

### `aggr_campaign_messages`

Installed by migration 47 and on every repair install; per site; dropped on
uninstall and site deletion; a deleted campaign takes its rows. One
append-only row per message: `campaign_id`, `org_id` (copied at write, so a
tenant check never needs the campaign), `visibility` (`internal` or
`advertiser`), `kind` (`message`, or `feedback` for the reason behind a review
decision), `author_id` and `author_kind` (`staff`, `advertiser` or `system`),
`body` (plain text, at most 2,000 characters) and `created_at_ts`. Redaction
blanks `body` once and fills `redacted_at_ts`, `redacted_by` and
`redaction_reason`; nothing else updates a row. `origin` is NULL for anything
a person writes and a stable key for a row the plugin writes on someone's
behalf, under a unique key, so a retried write cannot duplicate it. Keys
`campaign (campaign_id, id)` and `campaign_visible (campaign_id, visibility, id)`
serve the staff and advertiser pages.

`_aggr_advertiser_notes` stays a campaign field. See [P20](platform-p20-publisher-workflow.md#message--aggr_campaign_messages).

## Campaign renewals — schema 48 (P20)

### `aggr_renewals`

Installed by migration 48 and on every repair install; per site; dropped on
uninstall and site deletion. One row per flight that was offered or renewed:
`source_campaign_id` (unique, so a flight is renewed once),
`renewal_campaign_id` (unique, NULL until a campaign is made), `org_id`,
`state` (`offered`, `accepted`, `declined`, `expired`, `failed`),
`price_minor` and `currency` (the price accepted), `offered_at`,
`expires_at`, `decided_at`, `decided_by` and `last_error_code`. Every state
change is one conditional `UPDATE` naming the states it may leave. Key
`state_expires (state, expires_at)` serves the expiry sweep, and `org_state
(org_id, state)` an organization's earlier answers (#284). Deleting the
source deletes its row; deleting the renewal campaign returns the row to
`failed` with `aggr_renewal_deleted`. Nothing on the delivery path reads it.
See [P20](platform-p20-publisher-workflow.md#renewal--aggr_renewals).

## Delivery shortfalls — schema 49 (P20)

### `aggr_delivery_shortfalls`

Installed by migration 49 and on every repair install; per site; dropped on
uninstall and site deletion. One row per line item with an impressions or
clicks goal that was measured: `line_item_id` (unique, so a flight is
measured once), `campaign_id`, `org_id`, `metric`, `goal`, `delivered`,
`threshold_pct` (the setting when it was measured), `state` (`at_risk`,
`underdelivered`, `met`, `made_good`, `credited`, `waived`), `detected_at`,
`resolved_at`, `resolved_by`, `resolution_reason`, `make_good_campaign_id`
and `credit_movement_id`. `at_risk` is a projection of a running flight and
is deleted when it recovers; every other state is a fact and is never
deleted or rewritten. Resolving is one conditional `UPDATE` from
`underdelivered`. Keys: `state_detected (state, detected_at, id)` for the
staff list and Site Health, `campaign (campaign_id)`.

The option `aggr_shortfalls_since` records when the table was installed:
flights that ended earlier are never measured. `aggr_shortfalls_cursor` is
where the hourly at-risk sweep resumes. Nothing on the delivery path reads
either. See [P20](platform-p20-publisher-workflow.md#shortfall--aggr_delivery_shortfalls).

## Proposals — schema 50 (#282)

Three tables installed by migration 50 and on every repair install; per site;
migration 51 runs the same install again to add conversion's columns to a site
installed before them;
dropped on uninstall and site deletion. Nothing on the delivery path or in
billing reads them. See [proposals](platform-proposals.md).

- `aggr_proposals`: one row per deal: `org_id`, `owner_id`, `state`,
  `current_version`, `sent_version` (the version members see, set when it is
  sent; 0 until then), `requested_by` and `request_note` (the
  member who asked for a quote and what they asked; 0 and empty when staff
  started it), `created_at_ts`, `updated_at_ts`. Keys:
  `org_state (org_id, state, id)`, `state_updated (state, updated_at_ts)`.
- `aggr_proposal_versions`: `proposal_id` and `version` (unique together),
  `currency`, `total_minor`, `terms_hash`, `lines_json` (the version's lines),
  `note`, the discount approval (`discount_approved_by`, `discount_approved_at`,
  `discount_reason`, and `discount_hash`, the terms it approved), `expires_at_ts`,
  `sent_by`, `sent_at_ts`, and the organization's decision (`decided_by`,
  `decided_at_ts`, `decision`, and `decision_note`, the member's message). A
  decision first moves the proposal out of `sent` in one `UPDATE` conditioned
  on it still being sent at that version and on the version being unexpired
  and holding the terms hash the member was shown; only the winner
  then writes the decision onto the version. A draft is saved
  with one `UPDATE` conditioned on `sent_at_ts = 0` and the terms hash the
  editor read; sending sets `sent_at_ts` under the same condition, after which
  the row's terms never change. A send that stops after freezing the version
  is finished by sending again; the line rows are written before the proposal
  becomes `sent`.
- `aggr_proposal_lines`: a sent version's lines, written from `lines_json` by
  one multi-row `INSERT IGNORE` (unique `version_line (version_id, line_no)`,
  so a retry adds nothing): `package_id`, `list_price_minor`, `price_minor`,
  `start_ts`, `end_ts`, `goal_type`, `goal_amount`, `campaign_id` (unique,
  so a line converts to one campaign), `converted_at_ts`, set once the
  campaign carries every accepted term (until then the hourly sweep finishes
  it), and `conversion_error`, the last reason the line could not convert, so
  a failure is audited when it first happens or changes, not every hour.

## Dismissed sales suggestions — schema 52 (#284)

### `aggr_sales_dismissals`

Installed by migration 52 and on every repair install; per site; dropped on
uninstall and site deletion. One row per suggestion staff set aside: `kind`
and `subject_id` (unique together; a campaign, a shortfall or an
organization), `fact` (the Unix time the suggestion turned on), `org_id`,
`reason`, `dismissed_by` and `dismissed_at`. A later dismissal of the same
subject replaces the row; the audit log keeps each one. Suggestions themselves
are never stored. See [opportunities](platform-opportunities.md).

## Codes — schemas 53 and 54

Both tables are installed by migration 53, extended by 54, and checked on every
repair install; per site; dropped on uninstall and site deletion. Rules:
[codes](platform-codes.md).

### `aggr_codes`

One row per code: `code` (unique, in capitals; never reused), `percent` or
`amount_minor` with `currency` (one is zero), `package_ids` (comma-separated,
empty for every package), `first_only`, `starts_at` and `ends_at` (Unix time),
`max_uses` and `max_per_org` (0 for no limit), `note` (staff only), `state`
(`active` or `ended`), `created_by` and `created_at`. Only `state` ever changes.

`kind` is `discount` or `prepaid`. A prepaid row has `code` masked to its last
four characters, `secret_hash` (SHA-256 of the code; unique, null on a discount),
`amount_minor` as the amount paid, one package, `max_uses` 1, `org_id` (0 for
anyone), `payment_ref` (how it was paid) and `paid_at` (Unix time). The code
itself is stored nowhere.

### `aggr_code_uses`

One row per campaign with a code (unique `campaign`; a deleted campaign takes
its row): `code_id`, `org_id`, the `package_id`, `list_price_minor`,
`price_minor` and `currency` the code was applied to, `state` (`entered`,
`held`, `used` or `dropped`), `created_at` and `updated_at`. Uses are counted on
`code_state (code_id, state, org_id)`; only `held` and `used` count.
