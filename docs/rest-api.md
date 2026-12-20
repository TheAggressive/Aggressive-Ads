# REST API

Namespace `aggr/v1`. Hand-rolled, not `wp/v2` — the five post types are `show_in_rest => false` precisely so no generic CRUD surface exists.

## Rules

**Every route has a real `permission_callback`.** `'__return_true'` is banned and `bin/ci/check-permission-callbacks.sh` fails the build on it. It is a thing people write while debugging and then commit.

**Every route declares an `args` schema** with `type`, `sanitize_callback`, `validate_callback`, and `required`. Write controllers then extract only a named field allowlist before calling the workflow. A field outside that allowlist has nowhere to land, which makes mass assignment structurally impossible rather than dependent on a denylist staying current.

**Every route touching an object checks ownership**, via `current_user_can( 'edit_aggr_campaign', $id )` — never by comparing IDs in the controller. One implementation of ownership, in `Ownership::map()`.

**`org_id` is never a parameter.** Not in any route, ever. It is derived from the authenticated user.

**Unauthorized reads return 404, not 403.** A `403` on a real ID and `404` on a fake one is a working object-ID oracle. Writes may return 403, since the caller already knows the object exists.

**Nonce required for browser requests.** The `wp_rest` nonce, verified by core's cookie authentication. Routes do not additionally hand-roll nonce checks; they rely on `is_user_logged_in()` inside the permission callback, which is only true for cookie auth once the nonce has validated.

**Controllers contain no business logic.** They validate input, call a workflow or repository service, and shape the response. A controller that decides anything is a controller that has to be tested through HTTP.

## Routes

Routes marked “planned” remain contracts for later phases. Every other row is implemented and covered through the real WordPress REST server.

| Method | Path | Capability | Notes |
|---|---|---|---|
| `GET` | `/campaigns` | `aggr_access_portal` | Own org only, always. Paged, server-side. `impressions` / `clicks` / `ctr` / `conversions` only while Reporting is on. `ctr` is a ratio, or null when impressions are 0. `conversions` is null when no day of the campaign was measured — every campaign that ran before conversion tracking — and that is not the same as 0 |
| `POST` | `/campaigns` | `aggr_submit_campaign` | Creates a draft |
| `GET` | `/campaigns/{id}` | `read_aggr_campaign` | 404 when not owned. Same metric fields as the list, same module gate |
| `PATCH` | `/campaigns/{id}` | `edit_aggr_campaign` | Autosave; allowlisted fields; `_aggr_autosave_rev` for optimistic concurrency |
| `POST` | `/campaigns/{id}/copy` | `aggr_submit_campaign` | New draft; source is read, not edited. No `org_id`. Rate-limited |
| `GET` | `/campaigns/{id}/line-items` | `aggr_access_portal` + `read_aggr_campaign` | The campaign's delivery strategy. Creates the default row on first read. Omits `organization_id` and the timestamps |
| `PATCH` | `/campaigns/{id}/line-items/{line_item_id}` | `aggr_review_campaigns` + `edit_aggr_campaign` | Whole-number fields reject decimal and exponent forms. `revision` is required. `budget_cents` is not accepted |
| `POST` | `/campaigns/{id}/transitions` | varies by target | Body carries `to`; the state machine authorizes the specific edge. Submitting may send `total_minor` and `total_currency`, the total the client showed; when the package's price has moved since the draft was saved they are required, and `409 aggr_price_changed` returns the pair to show and send back |
| `POST` | `/campaigns/{id}/commercial-override` | `aggr_override_commercial_hold` | Releases a campaign held for payment. Body: `until` (ISO 8601, at most 30 days ahead) or `days` (1–30, counted on the server's clock; exactly one of the two), `reason` (required, ≤ 500 characters). 409 when billing is off, the campaign is not held, or its end date has passed; 422 for a date or reason out of range. Settles the campaign at once and returns its standing and status (P19) |
| `POST` | `/campaigns/{id}/link-check` | `aggr_submit_campaign` + `read_aggr_campaign` | Fetches the campaign's **stored** destination and reports `works`/`missing`/`private`/`broken`/`unreachable` with the status code. Takes no URL. Rate-limited. The plugin's only outbound fetch — see the SSRF section of `threat-model.md` |
| `POST` | `/campaigns/{id}/creatives` | `aggr_upload_creative` | Multipart. Rate-limited |
| `GET` | `/creatives/{id}/file` | `read_aggr_creative` | **Streams bytes. Never redirects** |
| `DELETE` | `/creatives/{id}` | `delete_aggr_creative` | Removes private bytes and the record only while advertiser-editable and unpublished |
| `GET` | `/placements` | `aggr_access_portal` **or** `edit_posts` **or** `edit_theme_options` | Active placements only; includes public `slug` for the slot block; no AdSanity ad-group IDs, and no `aggr_placement_group` terms either — a group is the publisher's own filing and an advertiser has no business reading it. `candidates`, the number of creatives live in the slot now, is sent only to `edit_posts` or `edit_theme_options` for the same reason |
| `GET` | `/campaigns/{id}/bookings` | `aggr_manage_placements` | The campaign's inventory panel: one row per placement with its forecast, what others hold, the default hold and the campaign's own bookings, for the campaign's dates. Refused (409) unless the campaign is submitted and not finished, and when it has no dates |
| `POST` | `/campaigns/{id}/bookings` | `aggr_manage_placements` | Holds `quantity` (whole number, at least 1) on `placement_id`, one of the campaign's placements, for its dates. 409 `aggr_booking_exists` when that placement is already held for those dates; 409 `aggr_booking_oversell` past the forecast unless `reason` (at most 500 characters) is given, which is audited. Returns the panel |
| `POST` | `/bookings/{id}/confirm` · `/bookings/{id}/release` | `aggr_manage_placements` | A held booking can be confirmed or released, a confirmed one released. Any other move is 409 `aggr_booking_state`. Audited |
| `GET` | `/placements/{id}/bookings` | `aggr_manage_placements` | Bookings that still hold the placement and overlap `from`–`to` (`Y-m-d`, UTC, both required), for the Outlook. 400 for an impossible range |
| `GET` | `/placements/{id}/decision` | `aggr_review_campaigns` | Staff-only replay of one fill decision and trace for a placement. Optional `at` (UTC seconds) and `seed`. Missing and forbidden are both 404. Never cached |
| `GET` | `/packages` | `aggr_access_portal` | Active, completely configured packages only; includes advertiser-facing placement labels, duration and integer-cent price |
| `POST` | `/packages/catalogue` | `aggr_manage_packages` | Creates a package through `Package_Manager`. Optional `line_item_terms`: the delivery strategy campaigns on it start with (below) |
| `PATCH` | `/packages/{id}` | `aggr_manage_packages` | Changes the catalogue fields sent and keeps the rest as stored, so one setting can be changed without sending back a price read earlier. The result is validated as a whole. `line_item_terms`: `{}` clears them |
| `GET` | `/conversion-definitions` | `aggr_manage_settings` | Every definition, unpaged and bounded at 200. **`no-store`** — the response carries the public keys pages report against |
| `POST` | `/conversion-definitions` | `aggr_manage_settings` | Creates one. `public_key`, `id` and `revision` are server-owned and ignored if sent. `no-store` |
| `PATCH` | `/conversion-definitions/{id}` | `aggr_manage_settings` | `revision` is required; a stale one is `409`. A missing definition is `404`, not enumerable. `no-store` |
| `GET` | `/organizations/{id}/terms` | `aggr_manage_billing` | The organization's billing terms: `{terms, net_days, revision}`; prepay with revision 0 when none were set. `404` for a missing organization (P19) |
| `POST` | `/organizations/{id}/terms` | `aggr_manage_billing` | Sets them. Body: `terms` (`prepay` \| `invoice`), `net_days` (0 for prepay, 1–90 for invoice), `revision` (the one read). A stale revision is `409 aggr_billing_terms_conflict`; a failed write `500`. Audited `billing.terms_changed`; returns the refreshed page like the screen's other writes (P19) |
| `GET` | `/billing/invoices` | `aggr_manage_billing` | One page of invoices across organizations, newest first, for the Billing screen. Query: `page`, `per_page` (1–100), `filter_state` (`pending`, `open`, `paid`, `uncollectible`, `void`, `cancelled`, `overdue` for open invoices past their due date, or empty for all), `search` (at most 100 characters: invoice number, organization or campaign name). Each row: number, Stripe's hosted link (only an `https` Stripe page, else empty), organization and campaign names, the campaign's review page for a caller who may open it, whether it is a package change, currency, total, paid, what succeeded credit notes credited and refunded, an estimate of what is left to credit on a paid invoice, what is still owed on an open one (what a write-off would take), due date, `overdue` and state. No Stripe object ids. Returns `{view: {rows, total, page, perPage}}` (P19) |
| `POST` | `/billing/invoices/{id}/credit-notes` | `aggr_manage_billing` | Credits or refunds a paid invoice through a Stripe credit note. Body: `kind` (`credit` puts it on the organization's Stripe balance for its next invoice; `refund` sends it to the card), `amount` (minor units, ≥ 1), `reason` (required, ≤ 500 characters, audited), `operation_id` (required, random 128-bit hex or UUID, reused when retrying the same action). `409 aggr_invoice_not_paid` for an unpaid invoice; `400 aggr_credit_too_large` with `creditable` when the amount is more than Stripe says was paid less what was already credited; `404` for a missing invoice or another site's; `429` after 30 an hour per person; `502` when Stripe refused or did not answer, `503 aggr_credit_projection_failed` when local compensation projection is incomplete. Retrying the same operation retrieves its existing provider credit note. Returns `201 {credit_note, creditable}` after required accounting effects complete (P19) |
| `POST` | `/billing/invoices/{id}/write-off` | `aggr_manage_billing` | Marks an open invoice uncollectible in Stripe and writes off what was left to pay, through the same projection as the `invoice.marked_uncollectible` event. Body: `reason` (required, ≤ 500 characters, audited `invoice.written_off`). `409 aggr_invoice_not_open` unless the invoice is issued and unpaid; `404` for a missing invoice or another site's; `429` after 30 money actions an hour per person (shared with credit notes); `502` when Stripe refused or did not answer, posting nothing (`invoice.write_off_failed`). A payment that arrives later reverses the write-off first. Returns `{state}` (P19) |
| `POST` | `/billing/stripe/events` | Public; Stripe's signature | Stripe's webhook. `404` until a signing secret is set. Verifies `Stripe-Signature` (HMAC-SHA256, five-minute tolerance): `400 aggr_stripe_signature` otherwise, storing nothing. Body at most 256 KiB (`413`). Stores the event once per id and answers `{received: true}` before processing; a redelivery answers the same and stores nothing (P19) |
| `POST` | `/settings/billing/stripe/events/retry` | `aggr_manage_billing` | Puts every Stripe event given up on back to be processed from its first attempt. Returns `{retried}`. Audited `billing.stripe_events_retried` (P19) |
| `GET` | `/settings/billing/stripe` | `aggr_manage_billing` | Whether each Stripe credential (`secret_key`, `webhook_secret`) is set, its `source` (`stored` or `constant`), whether it is `readable`, its `mode` and `last4`; `encryption` (`constant`, `salts`, `invalid`) and `may_change`. Never a key (P19) |
| `POST` | `/settings/billing/stripe` | `aggr_manage_billing`; a super admin on multisite | Stores `secret_key` and/or `webhook_secret`, sealed. A secret key is checked with Stripe first: `422 aggr_stripe_unauthorized` / `aggr_stripe_forbidden` when Stripe refuses it, `502 aggr_stripe_unreachable` when it cannot be asked. A value of the wrong shape is `422 aggr_stripe_key_invalid`; one set in `wp-config.php` is `409 aggr_stripe_set_in_config`. Returns the status. Audited `billing.stripe_keys_saved` without the key |
| `DELETE` | `/settings/billing/stripe` | `aggr_manage_billing`; a super admin on multisite | Removes a stored credential: `credential` (`secret_key` or `webhook_secret`). Audited `billing.stripe_key_removed` |
| `POST` | `/settings/billing` | `aggr_manage_billing` | Turns billing on or off. Body: `enabled` (boolean). Returns `{enabled}`. The same state again changes and audits nothing; a switch on that could not grandfather what was already sold is `500 aggr_billing_not_switched` and leaves billing off. Audited `billing.switched_on` / `billing.switched_off` (P19) |
| `POST` | `/settings` | `aggr_manage_settings` | Autosave for the Settings screen. Replaces the whole document except the billing switch, which it keeps as stored; shares `Settings_Input` and `Settings::save()` with the admin-post form, so the WCAG contrast gate applies identically. Rejects the whole payload on any schema error |
| `GET` | `/review/queue` | `aggr_review_campaigns` | Queue page plus tab counts. `filter` is a tab; `all` covers every status, last changed first, and an unknown one falls back to the default rather than erroring. `search` (at most 100 characters) matches words in the campaign title or text in its organization's name, within the tab |
| `GET` | `/review/campaigns/{id}` | `aggr_review_campaigns` | The staff view: the newest page of messages (internal and advertiser-visible), private creative previews, audit timeline. **The capability check on this route is the only gate** — `Review_Data` holds none |
| `GET` | `/review/campaigns/{id}/messages` | `aggr_review_campaigns` + `edit_aggr_campaign` | An older page of the conversation: `before` (message id). Returns `{items, has_older}`, oldest first, 25 per page (P20) |
| `POST` | `/review/campaigns/{id}/messages` | `aggr_review_campaigns` + `edit_aggr_campaign` | Posts a message. Body: `visibility` (`internal` or `advertiser`), `body` (plain text, at most 2,000 characters). Rate limited per user (30 an hour). Returns the refreshed campaign (P20) |
| `POST` | `/review/campaigns/bulk` | `aggr_review_campaigns`, then each campaign's own workflow | One safe action over up to 50 campaigns. Body: `action` (`assign_owner`, `claim`, `release`, `pause`, `resume`, `offer_renewal`), `campaigns` (ids), `owner` (for `assign_owner`; `0` clears). Returns `{results: [{id, outcome, code, message}], done, refused, failed}`; `outcome` is `done`, `refused` or `failed`, and nothing is rolled back because another campaign was refused. A campaign whose status the action does not apply to is `refused` with `aggr_bulk_not_applicable`. 20 requests an hour per user (P20) |
| `POST` | `/review/campaigns/{id}/messages/{message}/redact` | `aggr_review_campaigns` + `edit_aggr_campaign` | Blanks a message's text once, keeping the row with who removed it and why. Body: `reason` (required, at most 500). Audited `message.redacted` without the text. `409 aggr_message_already_redacted` the second time (P20) |
| `GET` | `/delivery/shortfalls` | `aggr_review_campaigns` | Under-delivered and at-risk flights, newest first, 25 a page. `state` filters to one state (default: `at_risk` and `underdelivered`); `page`. Returns `{rows, total, page, perPage}`; each row has `id`, `campaignId`, `campaign`, `organization`, `metric`, `goal`, `delivered`, `thresholdPct`, `state`, `detectedAt`, `resolvedAt`, `reason`, `makeGoodId`, and `owed`, `campaignUrl`, `makeGoodUrl` (review-screen links, empty for a deleted campaign) (P20) |
| `POST` | `/delivery/shortfalls/{id}/waive` | `aggr_review_campaigns`, then `aggr_publish` in the workflow | Closes an under-delivered flight with no compensation. Body: `reason` (required, at most 500 characters). `409 aggr_shortfall_not_open` if it is already resolved or still running (P20) |
| `POST` | `/delivery/shortfalls/{id}/make-good` | `aggr_review_campaigns` and `aggr_publish` | Makes and submits a free make-good flight: the original's package, placements and ads, a goal of what was not delivered, from tomorrow for the original's length. Body: `reason` (optional, at most 500). `201 {state: "made_good", make_good_campaign_id, make_good_url}`, the address of the flight in Review. `409 aggr_shortfall_not_open` if already resolved; a flight refused part-way (for example at submission) returns that error, removes the half-made campaign and leaves the shortfall open (P20) |
| `GET` | `/delivery/shortfalls/{id}/credit` | `aggr_manage_billing` | What a credit would give, before anything is sent: `{amount, currency}`. Reads only; Stripe may give less if the invoice has less left. The same refusals as the `POST` (P20) |
| `POST` | `/delivery/shortfalls/{id}/credit` | `aggr_manage_billing` | Credits the undelivered share of the sale's invoice total through a Stripe credit note, rounded down and capped at what is left to credit. Body: `reason` (optional, at most 500). `200 {state: "credited", amount, currency}`. `409 aggr_shortfall_no_invoice` without an open or paid invoice; Stripe failures leave the shortfall open (P20) |
| `GET` | `/sales/opportunities` | `aggr_review_campaigns` | Campaigns and advertisers worth following up, most urgent first, 25 a page. `kind` filters to `under_delivered`, `behind_pace`, `ending_soon`, `click_rate_fell`, `larger_package` or `lapsed`; `page`. Returns `{rows, total, page, perPage}`; each row has `id`, `kind`, `subjectId`, `fact`, `organization`, `campaign`, `campaignUrl`, `rule`, `facts` (`{label, value}`), `actionLabel` and `actionUrl` (a staff screen). `500 aggr_opportunities_unavailable` when it cannot be read (#284) |
| `POST` | `/sales/opportunities/dismiss` | `aggr_review_campaigns` | Hides one suggestion until its fact changes, and does nothing else. Body: `kind`, `subject_id` and `fact` as listed, `reason` (required, at most 500). Audited `opportunity.dismissed`. `409 aggr_opportunity_changed` if it no longer stands on that fact (#284) |
| `GET` | `/codes` | `aggr_manage_billing` | Codes of both kinds, newest first, 25 a page (`page`), with `search` (at most 100 characters) looking in the code as listed, its note, how a prepaid one was paid and the organization it is for: each with what it is worth, what it covers, how often it was used, its dates and where it stands; a discount code's `terms` as well, for making another like it. `503` when they could not be read |
| `POST` | `/codes` | `aggr_manage_billing` | Makes a code. Body: `code` (4–40 letters, digits and hyphens, stored in capitals), `percent` (1–99) or `amount_minor` with `currency`, `end_date` and optional `start_date` (`Y-m-d`, whole days in the site's timezone), `max_uses` and `max_per_org` (0 for no limit), `first_only`, `package_ids` (at most 50; none covers every package), `note` (at most 500). `201 {id}`. `422 aggr_code_invalid` names the field in `data.field`; `409 aggr_code_exists`, also for an ended code. Audited `code.created`, without the code |
| `POST` | `/codes/prepaid` | `aggr_manage_billing` | Makes a [prepaid code](platform-codes.md#prepaid-codes) for a payment made outside Stripe. Body: `package_id` (on sale), `amount_minor` (the amount paid, in the package's currency), `payment_ref` (how it was paid, at most 190), `paid_on` and `end_date` (`Y-m-d`), optional `org_id` (an active organization; 0 for anyone) and `note` (at most 500). `201 {id, code}`; **`code` is returned only here**. `422 aggr_code_invalid` names the field in `data.field`. Audited `code.prepaid_created`, without the code or the reference |
| `POST` | `/codes/{id}/end` | `aggr_manage_billing` | Stops a code working. Campaigns already submitted keep their price. `409 aggr_code_not_active` when it has ended or does not exist. Audited `code.ended` |
| `GET` | `/proposals` | `aggr_review_campaigns` | Proposals, most recently changed first, 25 a page. `state` filters to one state; `search` (at most 100 characters: organization name, or a number such as `12` or `#12`); `page`. Returns `{rows, total, page, perPage}` (#282) |
| `POST` | `/proposals` | `aggr_review_campaigns` | Starts a proposal. Body: `org_id` (required), `owner_id` (a reviewer; default the caller). `201` with the proposal view (#282) |
| `GET` | `/proposals/{id}` | `aggr_review_campaigns` | The proposal and its current version: `proposal`, `version` (`version`, `currency`, `total_minor`, `terms_hash`, `note`, `lines` with `start_date`/`end_date` in the site timezone, `discount_reason`, `expires_at_ts`, `sent_at_ts`, `decision`), `needsDiscountApproval`, `discountApproved`. Each line also carries `campaign_id`, `converted_at_ts`, `conversion_error` and `campaign_url` (the staff campaign view, or empty) (#282) |
| `PUT` | `/proposals/{id}/draft` | `aggr_review_campaigns` | Saves the draft's terms. Body: `version` and `terms_hash` as last read, `note`, and up to 20 `lines` of `package_id`, `start_date` (site-local `YYYY-MM-DD`), `end_date` (custom-length packages only), `price_minor`, `goal_type` (`impressions`, `clicks` or empty), `goal_amount`. Revising a sent, expired or change-requested proposal starts the next version. `409 aggr_proposal_stale` if it changed since it was read; `422 aggr_proposal_line_invalid` names the line (#282) |
| `POST` | `/proposals/{id}/discount-approval` | `aggr_manage_billing` | Approves a below-list price for exactly the terms read. Body: `version`, `terms_hash`, `reason` (required, at most 500). Any later change to the terms, including a package's list price, needs approving again (#282) |
| `POST` | `/proposals/{id}/send` | `aggr_review_campaigns` | Freezes the draft and sends it. Body: `version`, `terms_hash`, `expires_days` (1–90). `409 aggr_proposal_discount_unapproved` for an unapproved discount; a changed package price must be saved again first (#282) |
| `POST` | `/proposals/{id}/withdraw` | `aggr_review_campaigns` | Withdraws a requested, draft, sent or change-requested proposal (#282) |
| `POST` | `/proposals/{id}/convert` | `aggr_review_campaigns` | *Retry conversion*: turns any accepted line without a campaign into its locked draft now, instead of waiting for the hourly sweep. Returns the proposal view, as `GET /proposals/{id}`; a line that still fails keeps its error code in its `conversion_error`. `404` for an unknown proposal, `409 aggr_proposal_not_accepted` unless accepted (#282) |
| `POST` | `/review/campaigns/{id}/decision` | `aggr_review_campaigns`, then the claim's and the decision's own capabilities | Claims a submitted campaign and approves or rejects it in one step. Body: `to` (`aggr_approved` or `aggr_rejected`), `revision` (the one being shown), `review_notes` (required to reject). Returns the refreshed campaign. `409 aggr_campaign_changed` when a newer version was submitted, `409 aggr_not_waiting` when it is no longer submitted. Counts once against the transition limit |
| `POST` | `/review/campaigns/{id}/changes` | `aggr_review_campaigns` | `approve` or `reject` the advertiser's proposed campaign edits |
| `POST` | `/review/campaigns/{id}/request` | `aggr_review_campaigns` | Closes an advertiser's action request with an explanation they will read |
| `GET` | `/audit` | `aggr_view_audit_log` | **Planned as REST.** Current staff timeline is org-filtered **in SQL** |
| `POST` | `/creatives/{id}/replacement` | `aggr_upload_creative` + object ownership | Stages a private replacement for a scheduled/live ad; multipart `file`, `click_url`, and optional `alt_text` |
| `GET` | `/fill/{slot}` | public (always registered) | Public, same-origin. Uncached. One live creative from weighted assignment selection, or house. Mints a token bound to that campaign **and the current `blog_id`**. Response omits internal ids and never lists candidates |
| `POST` | `/conversions` | public (always registered) | **Not same-origin**, unlike `/i` — a conversion is reported by the advertiser's site. Carries the fill token, a definition `public_key` and an idempotency key. Duplicate is `200`, first is `201`, every refusal is one identical `400`. Own rate-limit bucket. `no-store` |
| `POST` | `/conversions/server` | bearer credential (route always registered) | The credentialed twin of `/conversions`. `Authorization: Bearer <secret>`; unknown, malformed and revoked all answer one `401`. **The only route that may state `value_micros` and `currency`**, both or neither, and the currency must match the definition's. Rate limited per credential |
| `GET` | `/conversion-credentials` | `aggr_manage_settings` | Every credential, live and revoked, without any secret |
| `POST` | `/conversion-credentials` | `aggr_manage_settings` | Issues one, scoped to an organization. **The response is the only place the secret ever exists** — `no-store`, and there is no read path back to it |
| `DELETE` | `/conversion-credentials/{id}` | `aggr_manage_settings` | Revokes one. Revoking an already-revoked credential is `200`, not a conflict |
| `POST` | `/i` | public (always registered) | Public same-origin beacon. Prefetch 400, replay 409, cross-origin 403, success 204 |
| `DELETE` | `/creative-replacements/{id}` | `aggr_upload_creative` + object ownership | Withdraws the caller's pending replacement |
| `POST` | `/creative-replacements/{id}/decision` | `aggr_review_campaigns`; approval also requires `aggr_publish` | Staff `approve` or `reject`; rejection requires `review_notes` |

Replacement routes call the same `Creative_Change_Manager` as the HTML forms.
They never accept a campaign, organization, placement, provider-ad, or current
creative relationship from the caller; every relationship is derived from the
authorized creative record. Approval busts fill cache and swaps our creative
records; there is no downstream ad to rewrite.

## Conversion definitions

One capability for reading and writing, unlike packages. A definition is not a
catalogue an advertiser browses: it carries the `public_key` a page presents to
report a conversion, so reading one is as sensitive as writing one. An
advertiser and a reviewer are both refused every verb.

Value, currency and the attribution window live here rather than on a report,
which is what stops an anonymous browser declaring what an outcome was worth.

`public_key` is minted by the server and cannot be chosen. Three layers refuse a
supplied one — the field allowlist, the domain validator's fixed return shape,
and the repository — and only the repository is load-bearing, which is where the
assertion lives.

A denied request never reaches the workflow, because `permission_callback`
answers first. That is deliberate: an unauthenticated probe that wrote an audit
row on every attempt would be an unbounded write anybody could drive. The
workflow keeps its own capability check and its own denial audit for internal
callers, and those are asserted where they actually run.

## Draft creation and autosave

`POST /campaigns` accepts an optional `title`. The organization and author are
derived from the authenticated user; an account without an active organization
cannot create an unowned draft.

`PATCH /campaigns/{id}` accepts only `title`, `package_id`, `placement_ids`, `start_ts`,
`end_ts`, `advertiser_notes`, `default_click_url`, and `wizard_step`, plus the required
`autosave_rev` concurrency token. Placement references must still be active,
the date window must be internally ordered, `default_click_url` must be empty
(which clears it) or a link a creative could be saved with
(`422 aggr_default_click_url_invalid` otherwise), and only advertiser-editable
statuses may be changed. A stale revision returns `409 aggr_edit_conflict`
with the current revision and does not overwrite the newer draft. Successful
writes return the newly incremented `autosave_rev`.

Selecting `package_id` is one validated editor operation: `Campaign_Editor` validates that the package,
all of its placements, fixed or explicitly custom duration, integer-cent price,
and ISO currency are
currently usable, then copies the package id, placement set, price and currency
onto the draft. Later catalogue edits do not silently reprice or reshape that
campaign. Inactive or malformed packages are omitted from `GET /packages` and
are still rejected if their ids are posted directly. Catalogue rows expose
`custom_duration` and `is_default` booleans alongside `duration_days`; consumers
must not infer a custom schedule merely from a zero duration.

`line_item_terms` is an object of line-item strategy fields: `pricing_model`,
`goal_type`, `goal_amount`, `pacing_mode`, `daily_cap`, `lifetime_cap`,
`priority`, `weight`, `targeting_rules`, `frequency_policy` and
`delivery_settings`. `Line_Item_Validator` judges them exactly as it judges a
line-item edit, against the line-item defaults for anything left out, so a
package cannot store a strategy a line item would refuse. `name` and
`budget_cents` are refused: the campaign owns both. A refused set is
`aggr_invalid_package_terms` with nothing written.

The server-rendered form calls the same `Campaign_Editor` workflow. It converts
HTML dates from the WordPress timezone to UTC Unix integers before saving, so
progressive enhancement and REST autosave cannot develop different rules.
`wizard_step` accepts `details`, `creative`, and `review`; the retired
`package`, `destination`, and `submit` are refused, and a stored `package` or
`destination` reads back as `details`. When a save moves `package_id` or
`start_ts` without supplying `end_ts`, a fixed-duration package's end is
derived — 23:59:59 on the last of its days, counting the start day as the
first — and an unset start derives no end. A supplied `end_ts` is kept only from
staff: the price is the package's, so an advertiser's is replaced by the derived
one. For the same reason an advertiser's `placement_ids` must be placements the
package sells (`422 aggr_placement_unavailable`); staff may add others. While
a campaign still carries the wizard's name (placeholder or automatic), the
same save renames it after the package and start month; a posted `title` ends
that for good.

Setting `wizard_step` to `creative` together with a non-zero `start_ts` is
leaving details, and applies the submission-grade date window to the candidate
dates — a future (or today's) start at local midnight and an end at 23:59:59.
Staff are exempt from the past-start rule, as they are at review.

Setting `wizard_step` to `review` is the creative-step completion boundary: both
deliveries require a creative for every selected placement, a future
start at `00:00:00` in the WordPress site timezone, and either no end or an end
at `23:59:59` after the start. The inclusive end is the last second before the
following midnight, preserving the inclusive calendar-day contract. Partial-day REST
timestamps are rejected when advancing to review and by submission/approval
validation. Validation runs only after object authorization and the optimistic
revision check, so readiness failures cannot be used to probe another tenant's
campaign.

`GET /campaigns/{id}` also returns `readiness`; collection rows deliberately do
not, avoiding a full submission validation for every item in a paginated list.
The detail shape is `{ ready, problems }`, where each problem contains only
`code`, localized `message`, wizard `step`, and in-page `target`. Validator
context is never serialized because it may contain destinations or internal
object identifiers. This is presentation guidance, not a submission claim:
the transition endpoint revalidates immediately before changing status.

The review step's submit form is a second delivery of that transition contract,
not a second implementation. It posts a campaign-bound nonce to `admin-post`,
uses the transition rate limiter, and calls the same state machine with
`aggr_submitted`. There is no separate `submit` step to select, and
`PATCH /campaigns/{id}` cannot persist one as `wizard_step`. Replayed form or
REST submissions are refused by the current-state edge check and recorded as
denied transitions.

## Line items

`GET /campaigns/{id}/line-items` returns the campaign's delivery strategy. Every
campaign has exactly one line item today — the compatibility row — and the route
creates it on first read rather than 404ing, so a campaign predating P1 answers
the same as one created after it. The response omits `organization_id` and both
timestamps: the tenant is already implied by the campaign the caller reached
through, and re-stating it only widens what a leak would carry.

**Delivery terms are the publisher's to set.** An advertiser can read their
strategy but not change it: `priority` is a strict tier, so one who wrote their
own would outrank every other campaign, and a goal they raised would earn a
make-good nobody sold. `PATCH` needs `aggr_review_campaigns`, checked by the
route and again by `Line_Item_Editor`; an advertiser gets `403` for any campaign.

`PATCH` takes a `revision` and the fields to change. It refuses an empty update
(`aggr_line_item_fields_required`), and a stale revision is a `409` carrying
`current_revision` so a client can reconcile without a second request.

Two refusals are worth stating, because both look like the route being awkward:

**Whole-number fields reject decimal and exponent forms.** `goal_amount`,
`daily_cap`, `lifetime_cap`, `priority`, `weight` and `revision` are whole-number
domain values, and `is_numeric()` is the wrong gate for them — it accepts `1.5`,
`"1e3"` and `" 12 "`, which `absint()` then turns into 1, 1000 and 12. A client
sending a cap of `10.99` would get 10 stored and a `200` back, which is a lossy
write reported as a successful one. So the raw value is checked before anything
coerces it: an integer passes, a string passes only if it is digits and nothing
else, and a float never passes — `1.0` included, because JSON that meant a whole
number would have sent one. The refusal is `422 aggr_line_item_value_invalid`.

**Delivery policy is validated by the code that evaluates it.** `targeting_rules`,
`frequency_policy` and `delivery_settings` are accepted as an object or as JSON
text, and each shape is checked by its own Domain class — `Targeting_Rules`,
`Frequency_Rules`, `Schedule_Rules` — so the accepted vocabulary has one
definition rather than a REST schema that can drift from the evaluator. A
refusal is `422 aggr_line_item_policy_invalid` naming the problem.

The save is strict because serve time is not. An unrecognised targeting node
passes during a fill, since refusing there would blank live inventory over a
typo — which means a malformed rule targets nobody, silently and indefinitely.
`field` instead of `dimension` is the natural mistake and is refused here.

**`budget_cents` is not accepted here.** It is a projected field, and
`data-schema.md` names its writer: the Campaign. The route used to take it
anyway, so an advertiser could set a line-item budget, get a `200`, see it
stored, and lose it on their next unrelated save when a schedule or package edit
re-projected — with nothing reporting the loss. Sending it alone is refused as
an empty update; sending it beside an accepted field is ignored rather than
smuggled through.

Unauthorized and non-existent are the same answer. A campaign belonging to
another organization returns the same `404` body as one that does not exist, and
a line-item id belonging to a different campaign is `404` rather than `403`, so
neither can be used to enumerate.

## Creative assignments

Three routes, nested under the campaign so tenancy is decided by the campaign the
caller reached through rather than by an id they supplied.

| Route | Method | Capability |
|---|---|---|
| `/campaigns/{campaign_id}/creative-assignments` | `GET` | `aggr_access_portal` |
| `/campaigns/{campaign_id}/creative-assignments/{id}` | `PATCH` | `aggr_submit_campaign` |
| `/campaigns/{campaign_id}/creative-assignments/{id}/assignment` | `DELETE` | `aggr_submit_campaign` |

`PATCH` accepts `weight`, `start_at_ts`, `end_at_ts` and `status`, and takes a
`revision` like every other write here — the same optimistic-concurrency
mechanism, checked in the SQL `WHERE` rather than read-then-written.

**`weight` is a share of the placement, 1–100**, and the rest of that
placement is rebalanced around it in the proportions the other creatives
already had — the same `Workflow\Share_Editor` the portal's slider reaches,
so the two cannot mean different things. A number above 100 is **refused**,
not clamped. It was the raw weight column until then: any value to 10000,
meaning nothing on its own, which left a placement written through the API
adding to something other than a hundred while the portal kept it exact. The
response carries the share that was stored, which is what the rebalance
decided, and every row on the placement is written together or not at all.

`DELETE` withdraws the creative from its placement and keeps the creative. It
retires the assignment and frees the compatibility slot rather than removing the
row, so the history of what ran there survives the withdrawal. Withdrawing an
already-withdrawn assignment is refused rather than answered `200`: a status may
legally stay itself, so the "is this a legal transition?" question alone would
have accepted a second withdrawal.

Two refusals worth knowing:

**A window may only narrow the campaign's.** Widening is `422`, not a clamp, for
the reason `domain-model.md` gives — a silently different date is worse than a
rejection.

**A status change must be a legal edge.** `completed` and `cancelled` are
terminal, so nothing leaves them.

The response omits `organization_id` and `compat_key`. The tenant is implied by
the campaign, and `compat_key` is a migration detail no client has any business
knowing — removed by subtraction rather than allowlisted in, matching the
line-item presenter.

Unauthorized and non-existent are again the same answer: a campaign belonging to
another organization and an assignment id belonging to a different campaign both
return the same `404`, so neither can be used to enumerate. Both write routes are
rate limited on the autosave bucket.

## Conversions

`POST /aggr/v1/conversions` is the only public write besides the beacon and the
click hop, and it is the only one that is **deliberately not same-origin**. A
conversion is reported from the advertiser's own site; the cross-origin refusal
that protects `/i` would refuse every real report. Origin was never what
protected this — the request carries a signed token it cannot forge, spends one
outcome exactly once against a database unique key, and can only credit a
definition the campaign's organization owns.

**Nothing a client sends decides attribution.** The token is signed, the
interaction is a row the server wrote, the window and the value come from the
definition, and the organization comes from the campaign. The only client input
that survives is *which* definition and *when* the outcome happened, and the
second is bounded to a day either side of now.

### Server-to-server reporting

`POST /aggr/v1/conversions/server` is the same operation under a scoped,
revocable organization credential. It is **a second route rather than a mode of
the first**, and that separation is the security property rather than tidiness:
this route accepts a value and a currency, and `/conversions` has no such
parameter at all — so "an anonymous browser may never state what its outcome was
worth" is a fact about the URL space instead of a conditional somebody can widen
later. `Conversion_Recorder` mirrors it, with a `record()` that cannot carry a
value and a `record_from_server()` that can.

The credential is verified in the callback rather than in `permission_callback`.
A permission callback answers before the workflow does, so refusing there would
never reach `Conversion_Credential_Manager` and never write the audit row saying
a revoked secret is still being presented — which is the one signal an operator
wants after revoking one.

**Value and currency are stated together or not at all.** Defaulting a missing
currency is how a shop denominated in euros silently reports dollars, and nothing
downstream could detect it because the row would look exactly like a correct one.
A currency that disagrees with the definition is refused rather than converted:
this plugin holds no exchange rate, and two currencies under one definition make
every total it produces a meaningless sum.

**Two more refusals join the indistinguishable set.** A definition that does not
permit server reporting, and one belonging to another organization, answer the
same `400` as an unknown definition. A credential holder is authenticated, so
telling it "not yours" leaks less than telling an anonymous browser — but it
still separates a definition that exists from one that does not, which is exactly
the enumeration `public_key` is unguessable to prevent.

**Organization 0 is not a wildcard for a credential.** An org-0 definition is the
publisher's own and accepts a conversion from any campaign, because the visitor
reporting it is anonymous. A credential never is, so one scoped to org 0 could
report against every advertiser on the site — issuing one is refused, and so is
reporting into an org-0 definition with an advertiser's credential.

Credentials are stored as `hash_hmac( 'sha256', $token, wp_salt( 'auth' ) )` and
never in the clear. Rotating auth salts therefore invalidates every outstanding
credential, which is intended: that is how an operator cuts off everything at
once, and it is the opposite of the `active_key` decision in schema v10 for the
reason recorded there.

**Expired tokens are accepted, and must be.** `Fill_Token::TTL_SECONDS` is five
minutes and bounds when reporting may *start*; an attribution window is days.
Refusing an expired token would refuse every conversion that is not immediate.
Authenticity is the HMAC, not the clock.

**Every refusal is one answer.** An unknown definition, an archived one, one
belonging to another organization, a token that never clicked, and a report past
its window are five different reasons internally — `Conversion_Attribution` keeps
them apart for the operator — and one identical `400` externally. Distinguishing
them would turn the endpoint into an oracle for which definitions exist and who
owns them, which is why `public_key` is unguessable in the first place.

**A duplicate is `200`, not `409`.** A retried beacon and a reloaded thank-you
page are the normal way this endpoint is used; answering with a conflict would
make every correct integration look broken.

The accepted response body is `{"ok": true}` and says nothing about what was
credited — not the campaign, not the value, not the definition's name.

### The click-through carrier

`Click_Hop` appends the signed token to the destination as `aggr_ct`. It has to:
the hop sets `Referrer-Policy: no-referrer`, so the advertiser's landing page
learns nothing about the click otherwise. `add_query_arg` replaces an existing
parameter rather than appending a second, so a destination already carrying one
ends up with this click's token and no other; existing query strings and
fragments survive.

**Tracking templates.** A destination may carry macros, which `Domain\Click_Macros`
fills in on the hop — `{campaign_id}`, `{creative_id}`, `{placement_id}`,
`{timestamp}`, `{cachebuster}` and `{click_id}` — so one stored link reports
which ad in which placement earned the visit, the way an ad server's click
macros do. `Click_Hop::landing_url()` composes the final address: macros first,
then the token, so no macro can displace `aggr_ct`. Every value is one this
plugin produced and is URL encoded, so nothing between braces can change the
host, the scheme or the query it sits in. A macro the plugin does not know is
**removed**: a stray `{mistake}` would otherwise be counted by the advertiser's
analytics as a real value. The portal's link check expands the same macros
before fetching, with the campaign's own id and zeros for what only a click
knows, so a link written as a template is still checkable.

## The impression beacon

`POST /aggr/v1/i` takes a signed fill token and records one measurement event.
`event` is optional and allowlisted to `served`, `viewable`, `native_vid_start`
and `native_vid_end`. Playback facts require an authorized version-3 native
video revision; image/house tokens are refused. They are client-attested,
deduplicated and excluded from commercial impression/click projections. A start
implies served; completion implies served/start, including reordered delivery. `request`, `fill` and `no_fill` are the server's own account
of what it did, and `conversion` belongs to a later phase; a client able to write
any of them could rewrite the funnel it is measured by. Absent means `served`, so
a page cached with an older script keeps reporting.

**A view implies a delivery.** One arriving before its own `served` records both
rather than being refused: the two beacons are independent and nothing orders
them, and `sendBeacon` reports nothing back, so a refusal was lost permanently.
This grants no leverage — a client wanting to inflate impressions could always
beacon the delivery directly, the token must still be ours, and each event is
spent once against `(token_hash, event)`.

**A view may arrive after the token has expired; a delivery may not.** An ad
below the fold is delivered at page load and becomes viewable when somebody
scrolls to it, routinely past the five-minute window. Refusing those dropped
exactly the inventory viewability measures while the impression stayed in the
denominator.

Viewability is client-attested and cannot be otherwise — the browser is the only
thing that knows what was on screen. See
[threat-model.md](threat-model.md) for what the server does and does not control.

## The file-stream route

The highest-value endpoint in the system, so its contract is explicit.

```
GET /wp-json/aggr/v1/creatives/{id}/file
```

1. `read_aggr_creative` — which resolves through org-scoped `map_meta_cap`.
2. Resolve `_aggr_private_path` and confirm it stays inside the private root after `realpath()`.
3. `readfile()` the bytes with:
   - `Content-Type` from a strict allowlist, never from the stored value
   - `X-Content-Type-Options: nosniff`
   - `Content-Disposition: inline; filename="…"` with a sanitized name
   - `Cache-Control: private, no-store`

**It never redirects to the raw file.** A redirect hands the caller a URL that outlives their session and can be pasted anywhere — the authorization becomes a one-time check on a permanent capability. Streaming keeps every request authorized.

## Creative writes

`POST /campaigns/{id}/creatives` and the server-rendered form share
`Creative_Manager`. A write requires a selected active placement, valid HTTP(S)
destination without credentials, non-empty alternative text, and
server-detected dimensions exactly matching the placement. JPEG, PNG, GIF,
WebP, and AVIF are allowed up to the placement's own `max_bytes` — 150 KB by default,
never above the 2 MB ceiling — and SVG remains denied regardless of site-wide
MIME plugins. One creative may cover each placement.

Responsive image uploads add optional multipart `renditions[]` alongside the
required base `file`. The same shape is accepted for artwork replacements.
Each rendition must have a different size from the placement's current size map;
the base must match the stored placement size. Limits are six images including
the base, 2 MiB aggregate, and the existing per-file byte/pixel limits. Kind,
dimensions, hashes, approval and organization remain server-derived. An absent
base does not turn supplied renditions into a text-only update.

The authorized image file route accepts `size=WIDTHxHEIGHT` for an image set,
defaulting to its base. It streams only the chosen raster, never the encrypted
container. The preview document shows all set members for review and retains the
image-only sandbox/CSP. Missing/foreign sizes return the same unavailable answer.
Staff may instead submit a static HTML5 ZIP as `file` with a separate raster
`fallback` on the same routes. Review authority is checked by the shared workflow
in addition to upload/object capabilities, nonces and the existing limiter.
`renditions[]` cannot accompany this profile. The compressed ZIP and compiled
document each meet the placement limit; the fallback must match the base size.
Scripts, unsafe archives and unsupported local/external resources are refused.
No request may supply a kind, manifest, checksum, approval or tenant identity.
The private preview shows compiled content and fallback under empty sandboxes;
`/file` still returns only an authorized raster. Approved native descriptors use
`format: "html5-static"`, `formatVersion: 1`, `document` (generated inert public
JSON URL), `documentHash` (reviewed compiled SHA-256), and the usual raster fields.
No archive or document body is copied into fill JSON. See [P18 limits/profile](platform-p18-rich-creative-types.md).

Staff native video uses an XML `file` and reviewed raster `fallback` through
the same upload/replacement endpoints. It requires review authority in addition
to existing upload/object guards. Only local Media Library inputs in the
[P18 profile](platform-p18-rich-creative-types.md) are accepted. Fill emits
`format: "video-native"`, `formatVersion: 1`, raster/display fields, `media`,
`mediaMime`, `mediaBytes`, `mediaHash`, `durationMs`, `captions`, `captionBytes`,
`captionHash`, `captionLanguage` and translated `videoLoadLabel`, `videoVisitLabel`, `videoLoadingLabel`,
`videoUnavailableLabel`. Empty captions
have zero bytes. Media and XML are never embedded in fill JSON; the native
player verifies frozen bytes before starting and preserves the poster identity.

Native paid image descriptors include `format: "image"` and `formatVersion: 1`;
the server chooses the rendition using the placement's existing viewport map.
The client refuses unsupported descriptors before painting or firing a beacon.

`GET /placements` reports each placement's `max_bytes` so a client can say what
to prepare rather than what went wrong. `PATCH /placements/{id}` accepts it
under `MANAGE_PLACEMENTS`. A `PATCH` changes only what it names: every omitted
key keeps its stored value, so `{"is_active": false}` switches a placement off
and nothing else. A refresh policy or house advertisement sent in part is
completed from what is stored; a size is not, and half of one is refused. A
`POST` to `/placements/catalogue` without a `slug` makes one from the name.
The value is clamped where it is stored and again where it is read, so the
number a client sends is never the number that gets enforced.

Validation after private staging compensates by deleting staged bytes on
failure. Persistence failure removes both the partial record and its file.
`DELETE /creatives/{id}` removes the private file before its record and refuses
another tenant, a locked campaign, or attached/published creative. Upload and
removal write campaign-scoped audit events without logging filenames, paths,
destination URLs, or alternative text.

## Responses

Advertiser-facing responses never include: internal messages, `_aggr_adgroup_term_id`, raw file paths, `_aggr_private_token`, reviewer identities, or provider ids. Response shaping is explicit per-route — never `get_post_meta( $id )` serialized wholesale, which is how internal fields leak the moment someone adds one.

Errors use `WP_Error` with a `aggr_` code prefix and a message safe to show a user. Diagnostics go to the audit log, not the response body.

## Rate limits

| Endpoint | Limit |
|---|---|
| `POST /campaigns/{id}/creatives` | 30 per hour per user |
| `PATCH /campaigns/{id}` | 120 per hour per user |
| `POST /campaigns/{id}/transitions` | 20 per hour per user |

Deliberately generous. The goal is to bound the cost of abuse, not to police normal use — an advertiser correcting a rejected campaign at 11pm should never meet a limit. Exceeding one returns 429 with `Retry-After` and writes an `outcome=denied` audit row.
