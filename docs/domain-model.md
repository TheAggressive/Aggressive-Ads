# Domain model

Five business records are stored as private custom post types. Line Item, the
delivery strategy beneath Campaign, is stored in a dedicated custom table. All
six are reached through repository classes; custom tables also hold the audit
log, organization access, events, and rollups.

```
Organization 1 ──── * Campaign
     │                   ├── * Line Item
     │                   ├── * Creative ──── 1 Placement
     │                   ├── * Placement
     │                   └── 1 Package ──── * Placement
     └── * member users
```

## Registration baseline

All five share these `register_post_type()` arguments:

```php
'public'              => false,
'publicly_queryable'  => false,
'exclude_from_search' => true,
'show_ui'             => false,   // staff use the constrained Phase 5 review screen
'show_in_menu'        => false,
'show_in_nav_menus'   => false,
'show_in_admin_bar'   => false,
'show_in_rest'        => false,   // portal REST is hand-rolled, not wp/v2
'has_archive'         => false,
'rewrite'             => false,
'query_var'           => false,
'hierarchical'        => false,
'delete_with_user'    => false,
'map_meta_cap'        => true,
'supports'            => array( 'title', 'author', 'revisions' ),
```

`show_in_rest => false` combined with `rewrite => false` and `query_var => false` is what makes these genuinely private, not merely hidden. No `wp/v2` route is generated, no permalink exists to guess, and no front-end `?post_type=` query can reach them. Hiding a CPT with `show_ui => false` alone leaves all three doors open.

`delete_with_user => false` because deleting a WordPress user must not cascade-delete campaigns. An advertiser's account going away does not erase the record of what they ran.

## Post types

| Slug | Length | `capability_type` | Notes |
|---|---|---|---|
| `aggr_org` | 12 | `['aggr_org','aggr_orgs']` | Registered first — every other entity resolves ownership through it |
| `aggr_placement` | 18 | `['aggr_placement','aggr_placements']` | Seeded on install; `supports` drops `author` |
| `aggr_package` | 16 | `['aggr_package','aggr_packages']` | `supports` drops `author` |
| `aggr_campaign` | 17 | `['aggr_campaign','aggr_campaigns']` | Carries the custom post statuses |
| `aggr_creative` | 17 | `['aggr_creative','aggr_creatives']` | Belongs to a campaign via meta, not `post_parent` |

**Every slug is ≤ 20 characters, and that is a hard constraint, not a style preference.** `wp_posts.post_type` is `varchar(20)`. A longer slug does not error — it truncates on write and then fails to match on read, producing posts that exist but cannot be queried. `tests/php/Unit/Core/PostTypesTest.php` asserts the lengths so nobody discovers this the slow way.

Creative uses a meta reference rather than `post_parent` because `post_parent` carries WordPress semantics we do not want: hierarchical permalink construction, `wp_delete_post()` cascade behaviour, and admin list-table nesting. A plain `_aggr_campaign_id` says exactly what it means and nothing more.

A published-ad update is another `aggr_creative` revision linked through
`_aggr_replaces_creative_id`. While `_aggr_change_state` is `pending`
or `rejected`, it is excluded from the campaign's active creative set and has
no provider-ad id. Approval moves the existing provider-ad id to the revision,
clears the replacement link, and marks the predecessor with
`_aggr_replaced_by_creative_id`. This preserves every reviewed artifact and
keeps one unambiguous current creative per placement without creating a second
campaign.

## Meta keys

All meta is `_aggr_`-prefixed and leading-underscore. The underscore is load-bearing: it marks the key protected, which hides it from the custom-fields UI and excludes it from `WP_REST_Post_Meta_Fields`. Every key is declared with `register_post_meta()` carrying an explicit `type`, `single`, `sanitize_callback`, and an `auth_callback` that returns `false` by default — meta is written by repositories, never by a generic API.

### Campaign — `aggr_campaign`

| Key | Type | Notes |
|---|---|---|
| `_aggr_org_id` | int | Owning organization. **Never accepted from client input.** |
| `_aggr_start_ts` | int | UTC Unix seconds |
| `_aggr_end_ts` | int | UTC Unix seconds; required at submission. `0` survives only on campaigns stored before that rule, and means open-ended |
| `_aggr_package_id` | int | |
| `_aggr_placement_id` | int | **Repeated** (`single => false`) |
| `_aggr_budget_cents` | int | Integer in the currency's minor unit (`Core\Currency`); never a float |
| `_aggr_currency` | string | ISO 4217 |
| `_aggr_submitted_at` | int | |
| `_aggr_first_live_at` | int | UTC Unix seconds the campaign first went live; never rewritten. Stamped by the clock's edges into live (`EFFECT_STAMP_FIRST_LIVE`); billing reads it to tell a campaign that ran from one that never did. Migration 40 backfilled it from the audit log, and with the upgrade time for a campaign live then |
| `_aggr_reviewed_by` | int | `0` = unclaimed |
| `_aggr_reviewed_at` | int | |
| `_aggr_account_owner` | int | The staff user responsible for the campaign, who receives the advertiser's messages; absent when none. Distinct from the review claim. Written only by `Workflow\Campaign_Owners` ([P20](platform-p20-publisher-workflow.md#account-owner--campaign-meta-_aggr_account_owner)) |
| `_aggr_notification_receipt` | string, repeated | Internal notification type/revision/recipient receipt for idempotent delivery |
| `_aggr_advertiser_notes` | string | What the advertiser told the reviewer with the submission; part of the campaign and its revision, not a message. Review feedback and staff-only notes are rows in `aggr_campaign_messages` (schema 47, [P20](platform-p20-publisher-workflow.md#message--aggr_campaign_messages)) |
| `_aggr_default_click_url` | string | The link new ads start from. Empty or a valid click URL; every creative still stores and validates its own `_aggr_click_url`, and delivery never reads this one |
| `_aggr_revision` | int | Increments on each resubmission |
| `_aggr_autosave_rev` | int | Optimistic-concurrency token for wizard autosave |
| `_aggr_wizard_step` | string | Resume point: `details`, `creative`, or `review`. Advancing to `review` requires complete creative coverage and a submission-grade date window; submit is a state transition from review, not another persisted edit step. Stored `package` and `destination` read as `details`. |
| `_aggr_title_is_automatic` | flag | Set while the title is one the wizard built from the package and start month. It follows the plan until a title is posted, which clears it; unlike `_aggr_title_is_placeholder` it does not block submission. |

Former `_aggr_adsanity_ad_id` metadata on campaigns and creatives is ignored.
Native publication uses attachments, revision-bound resource receipts and
assignments. No migration deletes the old values: they have no runtime reader
or writer, and removing them is unnecessary for upgrade compatibility.

### Line Item — `aggr_line_items` custom table

A Line Item is the delivery unit beneath a Campaign. P1 creates one default
line item for every existing and new Campaign without changing the serving
path. Its organization, status, initial schedule, and initial budget are
derived from the parent Campaign; no client may choose the organization id.

Statuses are `draft|ready|scheduled|live|paused|completed|cancelled`. Pricing
models are `flat|cpm|cpc|cpa|share_of_voice`; goals are
`none|impressions|clicks|conversions|spend|share_of_voice`; pacing is
`even|asap`. Amounts and caps are non-negative integers, priority and weight
are positive integers, a non-`none` goal needs a positive amount, and a daily
cap cannot exceed a non-zero lifetime cap.

Updates use an integer revision in the SQL `WHERE` clause, so two editors
cannot silently overwrite each other. The nested REST routes independently
verify the line-item id, parent Campaign id, organization ownership,
capability, and edit window. Targeting, frequency, and delivery settings are
schema-ready empty JSON objects in P1; later phases define their executable
semantics. Deleting a Campaign removes its line-item rows at the application
boundary.

A line item's name has two possible writers, which is why it carries
`name_is_derived` to record which one wrote last. A new line item's name follows
the Campaign title and keeps following it. The moment a person renames it, the
flag clears and the link is broken permanently: nothing re-derives a name that
somebody chose, and there is no way back from the UI, because a rename is
deliberate and silently undoing it would be the worse failure.

`budget_cents` is the field that is *not* shared. It is projected from the
Campaign and the Campaign is its only writer — the line-item route refuses it
outright. A projected field with two writers is not a merge conflict, it is
silent data loss: the projection wins on the next unrelated save, so an accepted
write disappears with nothing reporting it.

### Creative — `aggr_creative`

| Key | Type | Notes |
|---|---|---|
| `_aggr_campaign_id` | int | |
| `_aggr_org_id` | int | Denormalized from the campaign — see invariants |
| `_aggr_placement_id` | int | |
| `_aggr_size` | string | `{width}x{height}` with ASCII `x`; must match the placement |
| `_aggr_kind` | enum | `image` \| `code` \| `text` \| `html5`. **Advertisers may only set `image`** |
| `_aggr_private_path` | string | Relative to the private root. Never absolute, never a URL. The file it names is **encrypted at rest**; `_aggr_sha256` and `_aggr_filesize` describe the plaintext |
| `_aggr_private_token` | string | 32 hex chars |
| `_aggr_mime` | string | Server-detected, never the browser's claim |
| `_aggr_width` / `_height` | int | From `getimagesize()`, not from the client |
| `_aggr_filesize` | int | Bytes |
| `_aggr_sha256` | string | 64 hex chars — proves at approval that this is the file that was reviewed |
| `_aggr_click_url` | string | `http`/`https` only |
| `_aggr_target_blank` | int | Legacy metadata. Native paid advertisements open a new tab. |
| `_aggr_alt_text` | string | Becomes `_wp_attachment_image_alt` on promotion |
| `_aggr_attachment_id` | int | `0` until approval |
| `_aggr_image_source` | JSON | Versioned, bounded source snapshot: v1 raster manifest/upload, v2 static HTML5, v3 native video facts and reviewed raster fallback; absent for legacy images. |
| `_aggr_image_publication` | JSON | Site/parent/source/manifest-bound real resource references and durable staff approval proof for the complete revision; v2 includes the inert HTML5 JSON envelope; v3 includes frozen media, captions and inert XML metadata. |
| `_aggr_review_state` | enum | `pending` \| `approved` \| `rejected` \| `replaced`. A creative decision is separate from its campaign's status. |

The queue flag and publication evidence serve different readers. Legacy
coverage retains its review-state policy, while publication/freeze checks use
its real attachment. Image sets require `Image_Resource_Repository::ready()`:
the complete source, receipt, parentage and current text must match the durable
staff approval proof. Neither a queue flag nor an attachment alone makes an
image set eligible. Placement policy is revalidated before publishing a queued
set, so a map or file-limit edit cannot approve stale ingestion assumptions.

Static HTML5 (`kind=html5`) is supported only with a validated version-2 source
snapshot from the staff ingestion workflow. A legacy kind string cannot authorize
execution. Its compiled document, original archive and fallback are bound to one
encrypted source and human approval receipt. Published bytes are a raster plus
an inert base64 JSON envelope; raw HTML is never served from the site origin.
Text-only classification compares the complete HTML5 facts and source identity,
and cloned text still requires its own review proof. See the [P18 profile](platform-p18-rich-creative-types.md).

Native video (`kind=video`) requires a valid version-3 source and complete
publication receipt. Intrinsic media dimensions differ from placement display
size. Media, XML, caption and fallback hashes participate in source/review
identity; copying never re-resolves mutable import URLs. Unknown or historical
video kinds cannot authorize delivery. The [P18 profile](platform-p18-rich-creative-types.md)
defines the local-only importer and native measurement behavior.

### Creative Asset and Creative Assignment — custom tables

P2 splits what a Creative post used to hold into three owners, because a single
row could not answer both "is this the artwork a publisher approved?" and "where
is it running now?" without one of the answers being wrong after an edit.

| Owner | Owns | Table |
|---|---|---|
| **Asset** | identity across revisions | `aggr_creative_assets` |
| **Revision** | bytes, click URL, alternative text | the `aggr_creative` post |
| **Assignment** | weight, window, status on one placement | `aggr_creative_assignments` |

The rule that follows from it: **everything a publisher reviewed belongs to the
revision.** A revision is immutable once approved, so an approved creative is
never edited — it is superseded, and the superseded row keeps the text somebody
actually signed off. `Workflow\Revision_Policy::is_frozen()` is the single
authority, and every write site asks it rather than testing a status itself.

A revision whose bytes are unchanged is classified `text_only` and gets a
one-line diff review instead of the full creative screen. The classification is
derived server-side from comparing the source hashes and, for sets, the entire
canonical rendition manifest. It **is never
client-supplied** — that is the property that keeps it a review lane rather than
an exemption from review.

Assignment statuses are `draft|ready|live|paused|completed|cancelled`, and
`completed` and `cancelled` are terminal.

**Weight is the percentage of its placement**, and every writer goes through
`Workflow\Share_Editor`, which rebalances the rest of the placement around it
(`Domain\Assignment_Rules::rebalance()`: whole numbers summing to
`SHARE_TOTAL`, none below `MIN_WEIGHT`) and writes every row together or not
at all. The column still stores a weight and delivery still divides by the sum
of the weights it can serve, so a placement whose rows were written before this
— or by a future writer that skips the editor — still rotates in the right
proportions; what it loses is the guarantee that the numbers on screen add to
a hundred. `MAX_WEIGHT` remains the column's bound rather than the share's.

An assignment's delivery window **may only narrow its parent's, never widen it**,
and a widening is refused rather than clamped. A campaign sold for June must not
carry a creative running into July, and silently storing a date other than the
one submitted is how an advertiser finds out months later that their creative
never ran when they thought it did.

Reads take **structure from the assignment and values from the revision**. The
denormalized `click_url` and `alt_text` columns are a snapshot whose correctness
rests on the source being immutable — true for serving, and not yet true for
editing, because an advertiser editing a draft still updates post meta in place.

Withdrawing a creative retires its assignment and frees the compatibility slot
rather than deleting the row; a retired assignment stops covering its placement.
Removing a draft creative does the same (`retire_for_revision()`); it used not
to, and the row it left kept the slot, so every later upload to that placement
was saved and never assigned — invisible on the Ads step and to coverage.

**Every creative on a placement has a row of its own.** The compatibility slot
(`compat_key = 1`, unique per line item and placement) belongs to the first;
each further creative gets a row beside it with a NULL `compat_key`, which the
unique key permits any number of. `ensure()` looks for the creative's own row
first, and a slot still held by a creative that no longer exists is retired and
taken fresh, which heals data written before removal retired. A text revision
moves the superseded creative's own row (`point_at_revision(…, $from_revision)`),
never merely whichever row holds the slot.
Deleting a placement retires its assignments for the same reason: the row still
explains what ran there.

`Workflow\Coverage_Service` is the one definition of whether a creative can run,
and campaign validation reads it. It classifies an assignment as one of
`usable`, `unapproved`, `not_started`, `expired`, `wrong_size`, `wrong_kind`,
`wrong_parent`, `wrong_campaign`, `superseded`, `missing_revision` or `retired`.

Two of those are about time and are deliberately separate states rather than one
"outside its window": a campaign scheduled for next month is legitimate and still
covers its placements, while an assignment whose window has closed can never run
again and covers nothing. The end is exclusive, matching the P2 read contract. Classification and threshold are separate —
`classify()` names the state, `covers_for_submission()` says which states count
as present on a placement — because a wrongly sized creative should report
"wrong size" rather than "no creative". Telling somebody the second points them
at the wrong fix.

**One file on two placements is two creatives.** When a package sells two
placements of one size, `Workflow\Creative_Copies` puts the first's file on the
second by handing its bytes (`Creative_Source`: the private file, or the Media
Library copy once approved) to `Creative_Manager::upload()`, so the copy is
re-inspected, size-checked, rate limited, capped and reviewed like any upload.
A shared reference was rejected: a revision belongs to one placement throughout
— coverage, review, replacement and delivery read `placement_id` off it — and
sharing one would make replacing either silently replace both. Which creatives
share a file is derived from `_aggr_sha256` (`same_file_elsewhere()`), never
stored, so it also finds one image uploaded twice by hand. Removal of copies is
opt-in and narrowed server-side to that derived set.

A placement holds at most `Creative_Manager::MAX_CREATIVES_PER_PLACEMENT`
creatives. It is a backstop rather than a product rule: rate limiting bounds how
fast creatives arrive and nothing bounded the total, and the cost of a runaway
lands on whoever reviews them.

### Organization — `aggr_org`

`_aggr_owner_user_id` int · `_aggr_member_user_id` int **repeated** · `_aggr_canonical_name` string · `_aggr_billing_email` string · `_aggr_contact_phone` string · `_aggr_website_url` string · `_aggr_org_state` enum `active|suspended`

The post title is the uppercase display name. `_aggr_canonical_name` is an
uppercase, accent-free, punctuation-free comparison key; it is not shown to
customers. A unique digest of that key is also reserved in the organization
access table so two concurrent signups cannot create the same tenant. Exact and
unambiguous fuzzy matches create a pending access request rather than a second
organization or an automatic membership.

**An organization staff create has no owner until somebody joins it.** Most
organizations come from a signup, which creates the owner and the organization
together. Staff with `aggr_manage_orgs` can also create one by name for a
business that has not signed up — from "Create a campaign for an advertiser" —
so its campaigns can be run before, or without, anybody from it having an
account (`Workflow\Advertiser_Creation`, `POST /aggr/v1/organizations`). It is
active, its name is reserved exactly as a signup's, and a name matching an
existing organization exactly or unambiguously is refused with that
organization named. It has no `_aggr_owner_user_id` key at all. The first person
granted access — by invitation or an approved request — becomes its owner
(`Org_Repository::claim_ownership()`), after the grant commits; owner and member
lists still never share a user. Staff may give a contact email at creation, which
sends the ordinary invitation; a refused or undelivered invitation leaves the
advertiser in place and says so.

### Placement — `aggr_placement`

`_aggr_size` string `{width}x{height}` · `_aggr_position_label` string · `_aggr_max_concurrent` int · `_aggr_is_active` int `0|1` · `_aggr_sort_order` int · `_aggr_refresh_enabled` int `0|1` · `_aggr_refresh_seconds` int · `_aggr_refresh_max_per_view` int · `_aggr_house_attachment_id` int · `_aggr_house_click_url` string · `_aggr_house_alt` string · `_aggr_max_bytes` int

The public slot id is `post_name`. Size is a pixel pair from `Domain\Ad_Sizes` (common IAB list or custom WxH), not a slot identity. House creative is placement meta, not a sixth post type. Refresh policy is placement meta, owned by the publisher: it bounds what a block may ask for, never the reverse. A placement that has never been configured reads as refresh-off; create writes that default as a stored flag so a later backfill cannot mistake it for a pre-policy row. Former `_aggr_adgroup_term_id` mappings have no runtime reader or writer. Their stored values are left untouched; the placement-group taxonomy below is authoritative.

`_aggr_max_bytes` is the largest creative this placement accepts, owned by the
publisher for the same reason refresh is: it is the publisher's page that pays
for the bytes. `Domain\Upload_Rules` resolves it on every read and clamps it on
every write — unset or out of range becomes `DEFAULT_MAX_BYTES` (150 KB),
bounded by `FLOOR_MAX_BYTES` (10 KB) and `CEILING_MAX_BYTES` (2 MB). Resolving
on read is what lets a placement that predates the setting enforce something
safe without a backfill; create still writes the default as a stored value, so
the screen never shows a limit no row contains.

`_aggr_size_map` holds responsive breakpoints: minimum viewport width to size served at or above it. Empty means "not a map" and the single `_aggr_size` applies everywhere. See `Domain\Size_Map`.

#### Placement groups — `aggr_placement_group`

A flat, private taxonomy on `aggr_placement`. Slugs are normalised by `Domain\Placement_Groups`, which deliberately does not use `sanitize_title()`: the same label has to produce the same slug in the browser, in REST and in a roll-up, and core's filter chain is something a site can change.

**A group is not a package.** `aggr_package` is the sellable bundle — price, duration, placement list, snapshotted onto a campaign. A group carries none of that and **nothing in the decision path reads one**. It exists so a publisher can find and total their own inventory. A group that grows a price has become a package badly; a group that delivery reads has become targeting badly.

Flat rather than hierarchical on purpose: a nested group makes every roll-up ask whether a parent's number includes its children, and no single answer is right for both "how much of my sidebar sold" and "how much of my site sold".

### Package — `aggr_package`

`_aggr_placement_id` int **repeated** · `_aggr_duration_days` int · `_aggr_custom_duration` int `0|1` · `_aggr_price_cents` int · `_aggr_currency` string · `_aggr_is_active` int `0|1` · `_aggr_is_default` int `0|1` · `_aggr_line_item_terms` JSON · `_aggr_terms_version` int

**A package is the sales product, and its delivery terms are a preset, not a
second campaign model (#281).** `_aggr_line_item_terms` holds the line-item
strategy fields a campaign sold from the package starts with, validated by
`Line_Item_Validator`; absent means the package presets nothing.
`_aggr_terms_version` moves on every change to them and only on a change, so
re-saving a package for its price does not make every draft on it look out of
date. Nothing reads a package at serve time.

The terms' delivery goal (`goal_type`, `goal_amount`) is the package's
**reporting expectation**: it is what the campaign's dashboard, emailed summary
and pacing measure against (`Report_Goal`). The package screen offers only the
goals a report can measure (impressions, clicks, conversions); spend and share
of voice stay valid line-item goals but report as not measured. Its `targeting_rules` is a targeting preset in the
same `Targeting_Rules` tree a line item stores, validated the same way and
written onto the line item with the rest of the terms. Scheduled
report emails are not part of a package: they are each member's own opt-in
([scheduled advertiser reports](scheduled-advertiser-reports.md)).

`Workflow\Package_Terms` writes the terms onto a campaign's default line item
when a package selection is saved and the campaign has not already received
that package's current terms, recorded on the campaign as
`_aggr_applied_package_terms` (`package:version`). Re-saving the same package
therefore keeps a line-item edit; moving to another package, or to one whose
terms changed, rewrites the strategy; moving to a package that presets nothing
resets it to `Line_Item_Rules::STRATEGY_DEFAULTS`, so one package's caps do not
travel to the next. A package that has never had terms leaves a line item
alone. A copy starts with its package's current terms. A running campaign's
package change goes through `Live_Package_Change` and does not rewrite its
strategy.

`_aggr_duration_days = 0` is valid only when
`_aggr_custom_duration = 1`; this means the advertiser chooses the start
and end dates. Missing duration data does not silently become flexible terms.
The first active package carrying `_aggr_is_default = 1` is preselected for
a campaign that has no package snapshot yet. The package-management screen
clears every other default flag in the same save so duplicates cannot accumulate.

### Forecast — `aggr_forecasts` custom table

`placement_id` · `opportunity` · `window_start` · `window_end` · `version` ·
`estimate` · `optimistic` · `confidence` · `days_observed` · `days_forecast` ·
`made_at` · `actual` · `actual_at` · `daily`

**A forecast is a claim made at a moment, and the moment is the point.**
Re-forecasting the same window writes a new `version` rather than editing the
old one, so a figure quoted in March survives being told something else in
April — which is the only thing that makes the error recorded against the March
number mean anything. The unique key over
`(placement_id, opportunity, window_start, window_end, version)` is what makes a
version a version: two staff re-forecasting at once cannot both claim the same
one, so the loser fails its insert instead of silently overwriting a snapshot
somebody has already been given.

`actual` is the only column written after insert, and it is write-once. The
forecast half never changes; the outcome is appended when the window has
matured, guarded by an `actual IS NULL` predicate rather than a read-then-write
— a matured figure that can be rewritten is one an inconvenient error can be
edited out of. It is applied to *every* version of a window, because each
forecast the same days and each is right or wrong about the same outcome.

Null `actual` means the window has not been measured, never that it supplied
nothing. `Domain\Forecast_Error` reads the pair; `Domain\Supply_Forecast`
produces the estimate. **Every figure here is staff-only** — the
inventory-commerce contract puts forecast value, confidence, version and error
in one sentence, and none of them may reach an advertiser response, export or
email.

### Reservation — `aggr_reservations` custom table

`placement_id` · `opportunity` · `window_start` · `window_end` · `campaign_id` ·
`org_id` · `quantity` · `status` · `forecast_version` · `daily` ·
`created_at` · `updated_at`

A time-bounded claim on a placement's forecast supply. `status` is one of
`held`, `confirmed`, `released`, `expired`, and **which of them consume capacity
is the decision everything rests on**: held and confirmed do, released and
expired do not. `Domain\Reservation_Rules` owns that answer and the repository
asks rather than restating it — a hold that consumed nothing would let the same
inventory be promised to everyone who asked, and capacity that never returned
would ratchet a placement down to refusing everything.

`daily` is the claim's plan: one share per UTC day of the window, adding up to
`quantity`, split the way the line item's pacing will deliver it
(`Domain\Reservation_Plan`). Every capacity figure is read per day from these
plans over every overlapping reservation, and a row whose plan is missing or
does not add up counts its whole quantity on each of its days. A forecast's
`daily` is its estimate broken down the same way. See
[P16 slice 9](platform-p16-forecasting-reservations.md#slice-9--day-level-reservations-built-351).

The capacity check and the insert happen inside one MySQL advisory lock scoped
to the placement. That is the declared consistency model: it makes
the oversell bound zero by construction, where `INSERT … SELECT` with the sum in
a `WHERE` only reads as atomic — under `REPEATABLE READ` two concurrent bookings
see the same snapshot, both find room, and both insert.

`forecast_version` records which snapshot the claim was checked against, because
an oversell override has to be able to name the figure it overrode. `org_id` is
stored rather than resolved through the campaign, so a tenancy check is a
predicate on this table instead of a join a later query might forget.

## Repeated meta, not serialized arrays

`_aggr_placement_id` and `_aggr_member_user_id` are stored as multiple rows with `single => false`, never as one serialized array.

A serialized array is opaque to `meta_query`. "Which campaigns use placement 62?" and "which organizations is user 41 a member of?" are both day-one queries — the second runs inside `map_meta_cap` on every capability check. With repeated rows those are indexed lookups. With a serialized array they are a full scan plus `LIKE '%i:62;%'`, which is also wrong, because it matches `162` and `620`.

## Invariants

These hold at all times and are asserted in the repositories, not merely assumed:

1. **A Creative's `_aggr_org_id` equals its Campaign's `_aggr_org_id`.** Denormalizing the org onto the creative is what lets the file-stream endpoint authorize without loading the campaign — the hottest authorization path in the system. The denormalization is only safe because this invariant is enforced on write.
2. **A Campaign's placements are all `_aggr_is_active`.** Checked at submission and re-checked at approval, because a placement can be deactivated while a campaign sits in the queue.
3. **`org_id` is never read from client input.** It is derived server-side from the authenticated user on every request without exception. This one rule collapses most of the IDOR surface — see [threat-model.md](threat-model.md).
4. **A campaign's `post_status` is only ever written by `Campaign_State_Machine::apply()`.** See [campaign-workflow.md](campaign-workflow.md).
5. **Every Campaign has exactly one default Line Item after lazy self-healing.** Its organization always equals the Campaign organization, and its P1 lifecycle mirrors the Campaign lifecycle. A unique database key makes concurrent creation safe.

    Two consequences worth stating separately, because both are load-bearing during an upgrade. **A renamed Line Item never resumes following its Campaign title**, while a derived name keeps following it — `name_is_derived` is the record of which writer wrote last, and the migration that backfills it only ever clears the flag, never sets it. And **a Campaign with no Line Item yet still works**: it can be viewed, edited and served, because nothing on those paths reads the table. That is what lets the backfill run in batches on a live site instead of during activation.
6. **Timestamps are UTC Unix integers everywhere.** No date strings, no site-local times, no `DateTime` in storage. Formatting happens at the display layer via `wp_date()`.
7. **Package selection creates a campaign snapshot.** The selected package must be active and completely configured, and every included placement must be active. Its package id, repeated placement ids, integer-cent price, and currency are copied onto the campaign in one editor operation, and its delivery terms onto the default line item. Later package edits never mutate an existing campaign implicitly, and saving the same package again keeps the price it was chosen at; a draft takes up a new price only when its submission agrees to it ([campaign-workflow.md](campaign-workflow.md#the-price-a-draft-is-submitted-at)).
8. **An editable campaign has at most one creative per selected placement.** Upload validates exact dimensions before creating the record. Removal deletes private bytes before the record, and neither operation is allowed after the campaign leaves an advertiser-editable state.
9. **A portal account belongs to exactly one organization**, enforced by `Organization_Membership::eligible_for_org()`. Staff correct a mis-assignment by removing the member and inviting them to the other organization, and the screen says so rather than offering a "move" button.

    This is the invariant most likely to be mistaken for a missing feature, so it is worth being precise about what relaxing it would cost — because the cost is *not* where it looks. `Ownership::map()` already tolerates a list: it asks `in_array( $context['org_id'], $this->orgs->org_ids_for_user( $user_id ) )`, which answers correctly for a user in five organizations. Authorization is not the problem.

    The problem is everywhere that must name **one** organization, which today resolves it by taking the first membership and not looking further — `Campaign_Editor` when creating a campaign, `Portal\View_Data` for the top bar, `Portal\Report_Actions` for the figures, `Portal\Organization_Actions` for the tenant it writes members into. Each reads `$org_ids[0]` (or `reset()`). The list-shaped readers — the authorization test above, and the campaign list in `REST\Campaigns_Controller` — are already correct and are not the ones to worry about. Given a second membership those do not error; they silently pick one, so a campaign is filed against an arbitrary organization and a report shows an arbitrary organization's numbers. Multi-organization membership therefore means giving every one of those call sites an explicit acting organization, and giving the portal a way to choose it — a tenancy change threaded through creation, reporting and chrome, not a screen. See [roles-and-capabilities.md](roles-and-capabilities.md#ownership-is-the-organization-not-the-author). Do not add it as a convenience.

## Commercial ledger (P19)

An immutable, double-entry record of money owed, paid, credited, refunded and
written off, per organization and per currency, in minor units. It records what
was invoiced and settled, not revenue earned: invoicing credits `billed`, a
contra account, rather than a revenue account. `Workflow\Ledger::post()` is
the only writer; entries are never updated or deleted, and a mistake is
reversed by a `correction` transaction that mirrors it. What an organization
owes is its `receivable` balance. Each provider event posts once under its
idempotency key; the same key with different amounts is refused and audited.
Tables and atomicity: [data schema](data-schema.md#commercial-ledger--schema-37-p19).
Scope and the remaining billing model: [P19 definition](platform-p19-billing-domain.md).

### Commercial accounts and orders

An organization **prepays** unless staff holding `aggr_manage_billing` give it
**invoice** terms of 1–90 days (`Workflow\Commercial_Accounts`, revision-guarded
and audited). When the billing module is on, approving a campaign records an
**order** (`Workflow\Orders`, listening to the transition's domain event so an
approval is never refused for a billing reason): the campaign's own price and
currency and the organization's terms at that moment. Approving again keeps an
unchanged sale, voids and replaces a changed one, and never rewrites an order
already invoiced. A free campaign is not billed.

### Commercial eligibility

`GUARD_COMMERCIALLY_ELIGIBLE` sits on both edges into live (`approved → live`,
`scheduled → live`, after `GUARD_STARTED`). Only the clock puts a campaign
live: resuming returns a paused campaign to `scheduled`, so pausing and
resuming cannot stand in for an override. An unpaid prepay campaign therefore
stays `approved` or `scheduled`,
without a refusal being audited, until it is paid or released by an expiring
override (`aggr_override_commercial_hold`). Invoice terms, a free campaign, a campaign
sold before billing was switched on (grandfathered) and billing being off all
pass. `Workflow\Commercial_Eligibility` owns the approval listener: it records
the sale and then the standing, in that order, so a held campaign never reaches
the edge without its row. Only going live is checked; a live campaign keeps
serving. A held campaign whose end date passes completes without going live.

## Money

An integer in the currency's **minor unit** plus an ISO 4217 code. Never a float, never a formatted string. Nothing in Phase 1 charges anyone, but the fields exist now because retrofitting a currency onto data already stored as `19.99` is materially worse than carrying two unused columns.

The minor unit is the currency's own (`Core\Currency`): cents for USD and EUR, but the whole yen or won for JPY and KRW, which have no subdivision. The fields are still named `*_cents` for history. Every amount used to be treated as cents, so a ¥50,000 package was stored as 5,000,000 and shown as "JPY 50,000.00"; nothing looked wrong until a payment provider would have read the stored integer in yen (P19). Migration 36 divides stored package prices and campaign budgets in those currencies by 100 from a kept original (`_aggr_minor_units_legacy`), so an interrupted run cannot divide twice; an amount that does not divide exactly is marked `_aggr_minor_units_blocked`, audited and left for a person. The correction is one-way: a rollback shows those amounts a hundred times too small rather than charging a hundred times too much. `Money::format()` and the Packages screen read the same table, which the screen receives from the server.
