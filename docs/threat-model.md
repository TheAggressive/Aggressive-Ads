# Threat model

Security is a release blocker, not a hardening pass. Every mitigation below names the test that proves it; a mitigation without a test is an intention.

## Assets worth attacking

1. **Unpublished creative files.** Commercially sensitive — an unreleased campaign, a competitor's artwork, an embargoed announcement. The highest-value target in the system.
2. **Campaign data across organizations.** Budgets, schedules, and destination URLs reveal a competitor's plans.
3. **The approval action.** Approving publishes to a public website and can bill a customer.
4. **The public site itself.** A creative renders on laartsonline.com. Anything that lets an advertiser control markup there is stored XSS against every visitor.
5. **Organization membership and the customer directory.** A spelling helper
   must not reveal which organizations advertise here or let a stranger attach
   themselves to one.

## Object-reference attacks (IDOR / BOLA)

Each of these gets a named test in `tests/php/Security/`.

| # | Surface | Attack |
|---|---|---|
| 1 | `GET /advertiser/campaigns/{id}` | Read another org's campaign |
| 2 | `PATCH /wp-json/…/campaigns/{id}` | Autosave into another org's campaign |
| 3 | `POST /wp-json/…/campaigns/{id}/creatives` | Upload attributed to another org |
| 4 | `GET /wp-json/…/creatives/{id}/file` | **The private creative stream — the highest-value target** |
| 5 | `DELETE /wp-json/…/creatives/{id}` | Destroy another org's work |
| 6 | `POST /wp-json/…/campaigns/{id}/transitions` | An advertiser POSTing `aggr_approved` |
| 7 | Any `org_id` in request input | Act as another organization |
| 8 | `placement_id[]` / `package_id` | Reference an inactive or other-tenant object |
| 9 | Differential errors | Enumerate valid IDs |
| 10 | Audit log reads | Read another org's history |
| 11 | Staff queue listing | Leak cross-org data to a user holding a staff-ish cap from an unrelated plugin |
| 12 | Organization access row IDs | Approve, deny, or revoke another tenant's pending access |
| 13 | `POST /wp-json/…/campaigns/{id}/copy` | Copy another org's campaign |
| 14 | Dashboard / campaign metrics | Read another org's impression or click totals |
| 15 | `POST /wp-json/…/campaigns/{id}/commercial-override` | An advertiser releasing their own unpaid campaign to run without paying. The route and the workflow both require `aggr_override_commercial_hold`, which only administrators hold; every release is reasoned, audited and expires within 30 days |
| 16 | `POST /wp-json/…/settings/billing` | A staff member without billing authority turning billing off to release every held campaign. The route and `Billing_Switch` both require `aggr_manage_billing` (administrators only); every change is audited, and the settings autosave cannot change billing at all |
| 17 | `POST /wp-json/…/organizations/{id}/terms` | Giving an organization invoice terms so its campaigns go live unpaid. Requires `aggr_manage_billing` in the route and in `Commercial_Accounts`; revision-guarded and audited |
| 18 | `GET\|POST\|DELETE /wp-json/…/settings/billing/stripe` | Reading the Stripe secret key, or replacing it with a key for an attacker's account so advertisers pay them. Requires `aggr_manage_billing` in the route and the workflow, and on a multisite network a super admin; no route returns a key (status only); keys are sealed with a key outside the database and bound to their site; a new key is checked with Stripe first; every change is audited without the key |
| 19 | `POST /wp-json/…/billing/stripe/events` | A forged or replayed "invoice paid" event releasing an unpaid campaign. Nothing is stored without a valid HMAC-SHA256 signature from this site's signing secret within five minutes; an event id is stored once; and the worker never trusts the event body: it reads the invoice from Stripe with the secret key and acts only on an invoice this site issued, carrying this site's `aggr_site` |
| 20 | `POST /wp-json/…/billing/invoices/{id}/credit-notes` | Giving money away: refunding or crediting more than was paid, repeatedly, or from a stolen session. Requires `aggr_manage_billing` in the route and in `Credit_Notes`; paid invoices of this site only; the amount is bounded by Stripe's own paid-less-credited figure (Stripe refuses more too); a reason is required and audited; 30 an hour per person; nothing is posted from the request, only from what Stripe then holds, so a refused or failed refund posts nothing |
| 20a | `POST /wp-json/…/billing/invoices/{id}/write-off` | Writing off money still owed, to hide a debt or from a stolen session. Requires `aggr_manage_billing` in the route and in `Write_Offs`; open invoices of this site only (a Stripe invoice carrying another site's key is refused); a reason is required and audited with the actor; counted in the same 30 money actions an hour per person as credit notes; Stripe is asked first under an idempotency key, and only what Stripe then holds is posted, through the same projection as its webhook; a later payment reverses the write-off first |
| 21 | Package change approval (`Campaign_Change_Manager::approve`) | A reviewer, who lacks `aggr_manage_billing`, moving money by approving an upgrade or downgrade. The amount is computed from the package prices stored when the advertiser submitted (approval is refused if the package's price changed since), prorated by `Package_Change_Settlement`; a downgrade is only ever account credit on this campaign's own sale invoice, bounded by what Stripe says is left to credit, under one idempotency key per order; never a refund. Audited as `order.change_*` |
| 22 | `GET /wp-json/…/billing/invoices` and *Advertising → Billing* | Reading every organization's invoices and payments. Requires `aggr_manage_billing` (administrators only) in the route and the menu; rows carry names and amounts but no Stripe object ids; the hosted link is passed on only when it is an `https` Stripe page, so a tampered column cannot become a link elsewhere |
| 23 | Portal `/billing/` (`Portal\Billing_View_Data`) | An advertiser reading another organization's invoices, or staff acting for a client reading its billing without the right. Rows are read by the viewer's own organization (`org_id`, keyed `org (org_id, id)`); shown to that organization's members, or to staff acting for it who hold `aggr_manage_billing`, anyone else gets an empty list; only number, campaign, amounts, due date and state are drawn, never a Stripe id or credit-note reason; *Pay* is linked only for an open invoice and only to an `https` Stripe page |
| 24 | `GET\|POST /wp-json/…/review/campaigns/{id}/messages`, `…/messages/{mid}/redact`, the portal message form | Reading another organization's conversation, or a staff-only note, as an advertiser; writing as staff; erasing the record. The staff routes require `aggr_review_campaigns` and `edit_aggr_campaign`; the portal form requires membership of the campaign's organization and can only write advertiser-visible messages. An advertiser's read is restricted to the organization and `visibility = 'advertiser'` in the SQL, not by the caller. An internal message is never emailed, to anyone. Redaction is staff-only, once, keeps the row and who removed it, and audits the reason without the removed text. 30 messages an hour per person (P20) |
| 25 | `POST /wp-json/…/review/campaigns/bulk` and the queue's bulk actions | Using one request to do what the single actions refuse: moving campaigns a reviewer cannot edit, releasing a campaign out of the advertiser's hands, approving without a look, or flooding transitions. Staff only at the route; every campaign then goes through its own workflow and authorization, and is refused unless its status is one the action applies to; approve and reject are not bulk actions; at most 50 campaigns a request and 20 requests an hour per person; an internal failure is reported without its text. An owner must be able to review campaigns, so an advertiser's messages are never routed to someone who cannot read them (P20) |
| 26 | Portal *Renew* and *No thanks* forms (`Portal\Renewal_Actions`) | Renewing another organization's campaign, renewing at a price the advertiser was never shown, or making two campaigns from one flight. Nonce per campaign and button; `Campaign_Renewals` requires `aggr_submit_campaign` and read access to the source; the posted price must equal the package's current price or the request is refused; one renewal per flight is a unique key and acceptance is a conditional claim; acceptance shares the copy rate limit. Offers are made by the plugin or by staff with `aggr_review_campaigns`, never by an advertiser. A renewal approves itself only through a system-only edge whose guard proves it identical to the approved source (package, accepted price, placements, links, ad checksums, and a flight of the same length and budget starting after the source ends) and never sent back; an advertiser cannot take that edge, or lengthen, move or enlarge a renewal and keep it, without review (P20) |
| 27 | `GET /delivery/shortfalls` and `POST /delivery/shortfalls/{id}/waive`, `/make-good` and `/credit` (`REST\Shortfalls_Controller`) | Reading other organizations' delivery as an advertiser; closing an advertiser's compensation without trace; compensating twice (two staff at once, a retry, a make-good and a credit together); a reviewer moving money; an advertiser turning a free flight into a different one or escaping billing. The list needs `aggr_review_campaigns`; waiving and make-goods need `aggr_publish`; credits need `aggr_manage_billing`, which reviewers do not hold. Every resolution is one conditional claim from `underdelivered` before any campaign is made or Stripe is called; a claim that died part-way is retaken only as the same resolution, and a credit is keyed by the shortfall at Stripe. The credit amount is computed (integer, rounded down) and capped by Stripe's creditable amount. A make-good is marked by protected post meta only the workflow writes; billing records no sale for it, and advertisers can read but not edit, withdraw, copy, renew or delete it. All audited. Detection reads only rollups and writes facts it never rewrites (P20) |
| 28 | `GET /sales/opportunities` and `POST /sales/opportunities/dismiss` (`REST\Sales_Opportunities_Controller`) | An advertiser reading other organizations' delivery, click rates, prices paid, renewal answers or lapse, or the publisher's unsold inventory; a suggestion being used to act (renew, credit, contact) without that action's own checks; hiding something owed without trace. Both need `aggr_review_campaigns`, checked by the route and the workflow. No route acts on a suggestion: each links to the screen that does, which authorizes as it always has. A dismissal must match a suggestion that stands on the fact the person saw, needs a reason, is audited and excluded from the advertiser's history, and leaves under-delivery waiting on its own screen and in Site Health (#284) |
| 29 | Portal *Apply* and *Remove* forms (`Portal\Code_Actions`), `GET` and `POST /codes` `POST /codes/prepaid` and `POST /codes/{id}/end` (`REST\Campaign_Codes_Controller`) | Guessing a code; learning which codes exist or whom they are for; using one past its limits, on another organization's campaign, on a price already agreed, or twice at once; paying less than the code gives; a reviewer giving money away. Nonce per campaign and button; `Campaign_Codes` requires `aggr_submit_campaign` and edit access, the revision the page showed, and at most 20 attempts an hour per person and per organization. Every code that will not work gets one answer. No amount is read from the request. Submission checks the code again, compares the campaign's price with the recorded one, counts uses uncached under a lock per code, and refuses when any of it cannot be read. Making, listing and ending codes needs `aggr_manage_billing` in the menu, the routes and the workflow; no code can make a campaign free. A prepaid code is worth money: it has 80 random bits, is returned once, and only its SHA-256 hash is stored; lists show four characters, and neither the code nor the payment reference is audited. It may be kept for one organization, pays for one package once, and locks that package afterwards, so it cannot become an unbilled upgrade. When billing cannot read whether a campaign was prepaid it neither invoices nor runs it. Audited by the code's id, never the code |
| 30 | `PATCH /campaigns/{id}/line-items/{line_item_id}` | An advertiser setting their own `priority` to outrank every other campaign, or raising a goal to earn a make-good nobody sold. Needs `aggr_review_campaigns` in the route and in `Line_Item_Editor`; the package writes these terms and only staff adjust them |
| 31 | `PATCH /campaigns/{id}` and the portal's plan form | Paying for the cheapest package and adding placements or days to it. `Campaign_Editor` refuses an advertiser's placement the package does not sell, and replaces an end date on a fixed package with the package's own. Staff may do both |
| 32 | `xmlrpc.php` (WordPress core) | Writing a status straight onto a campaign. Core checks only `edit_post` and accepts any registered custom status, so an advertiser's password alone would put an unreviewed draft live, or delete a campaign with its delivery history. `Security\Xmlrpc_Guard` refuses every capability over the plugin's post types in an XML-RPC request, for staff too; other content is untouched |
| 33 | `POST /wp-json/…/review/campaigns/{id}/decision` | Approving without a claim, a version nobody read, or a campaign another reviewer holds. Staff only at the route; the claim and the decision each go through the state machine with their own capabilities and guards, so approval still needs the publish capability; the revision on screen must be the one submitted, checked again after the claim stops the advertiser replacing it; only a submitted campaign is accepted; a decision that fails releases the claim; it counts against the same hourly transition limit |

### The mitigations

**`org_id` is never accepted from client input.** Not a body field, not a query arg, not a hidden input. It is derived server-side from the authenticated user on every request. This single rule collapses surfaces 1–7 into one enforcement point, which is the reason it is stated as an invariant in [domain-model.md](domain-model.md) rather than as a coding guideline.

**Every object reference is authorized through `map_meta_cap`.** Not by comparing IDs in the controller — controllers ask `current_user_can( 'edit_aggr_campaign', $id )` and the org-scoped filter answers. One implementation of ownership, used by every surface. See [roles-and-capabilities.md](roles-and-capabilities.md).

**Unauthorized reads return 404, never 403.** A `403` on a real ID and a `404` on a fake one is a working object-ID oracle: an attacker enumerates the ID space, learns which campaigns exist, and knows how many customers you have and when they onboarded. Write actions may return 403 — the caller already knows the object exists, because they are trying to modify it.

**Audit and reporting reads are filtered in SQL, not in PHP.** Audit uses `WHERE org_id = ?`. Rollup org totals join campaign `_aggr_org_id`. Fetching broadly and filtering the array afterwards works until someone adds pagination, at which point page 2 is empty for reasons nobody can explain and the fix is to remove the filter. `ReportingTest` proves org A cannot see org B's impressions.

**Placement and package IDs are validated against the repository** under the caller's ownership scope, and re-validated at approval, because a placement can be deactivated while a campaign waits in the queue.

## Uploads

Treat every uploaded file as hostile.

| Threat | Mitigation |
|---|---|
| Polyglot / GIFAR — a file that is both a valid image and a valid archive or script | `wp_check_filetype_and_ext()` **and** `getimagesize()` must agree. **If core "corrected" the extension, reject rather than accept the correction** — a correction means the claimed type and the real type differ, which is the attack |
| **SVG** | **Hard deny**, by MIME and by extension, in our own allowlist, independent of `upload_mimes` |
| Double extension, null byte, path traversal in the filename | The stored filename is always `{uuid}.{ext}` generated by us. The original name is kept as a sanitized display string and escaped on every output |
| Decompression bomb | Size and pixel caps enforced **before** any image processing. The pixel cap is fixed (`width × height ≤ 25,000,000`); the byte cap is the placement's own, defaulting to 150 KB and never exceeding a 2 MB ceiling whatever a publisher sets. Both the enforced limit and the stored one are clamped by `Domain\Upload_Rules`, so no request body and no edited meta row can raise a placement past the ceiling |
| Content swap after review | `sha256` recorded at upload, re-verified at promotion |
| Reading stored creative off the filesystem — a served uploads directory, a backup, a `wp-content` copy, a shared host | **Encrypted at rest.** XChaCha20-Poly1305 secretstream, chunked so reads stay constant-memory and truncation is detectable. A file that is served, copied or restored without the key is an authenticated blob |
| Substituting stored creative on disk | The same AEAD. A flipped byte, a truncation, a re-ordered chunk and a file written under another key are all read failures, not different artwork. **One exception, kept for migration:** a file without the cipher's header is read as plaintext, because `encrypt_existing_files()` has to be able to serve the queue while it works through pre-encryption files. A file *replaced* with plaintext therefore previews as whatever was written; the sha256 re-check refuses it at promotion. Reaching this needs write access to the server's filesystem, which already means more than artwork |
| Browser-supplied MIME | Never trusted. `_aggr_mime` is server-detected |

**On SVG specifically:** site-wide plugins can enable SVG uploads. SVG can contain executable content, so creative uploads use their own allowlist, independent of `upload_mimes`. Supporting SVG creative requires a sanitizer and an explicit change to the upload and rendering contracts; it is not enabled by P18's HTML5 work.

**On encryption at rest:** the layer that does not depend on server configuration. The deny files this plugin writes are ignored by nginx; the UUID filename is unguessable but a backup does not have to guess; the streaming endpoint authorizes every read but a filesystem copy goes around it. Encryption is the one control that survives all four. The key lives in `AGGR_CREATIVE_KEY` or in an option — see [data-schema.md](data-schema.md) — and never in the directory it protects.

It is not a substitute for the deny rule, and the Site Health check still asks for one. It is what makes a served probe a missing layer rather than an exposure, and it is why that check reports a recommendation instead of putting a red banner on every admin page of every nginx site.

Approved creative is **not** encrypted: promotion copies it into the Media Library, which is public by definition — that is what publishing an ad means — and deletes the private original. What encryption protects is the window between upload and a reviewer's decision.

**On the pixel cap ordering:** a decompression bomb is a small file that expands to gigabytes in memory. GD allocates during `wp_generate_attachment_metadata()`, so a validator that runs afterwards never runs at all — the request is already dead. Dimensions come from `getimagesize()`, which reads the header only, and the cap is applied before anything touches the pixels.

### Static HTML5 packages

`Creative_Ingestion` dispatches raster, staff static HTML5 and staff native-video profiles.
The latter checks existing review authority before ZIP work, shares the upload
limiter and object guards, and requires a separately inspected raster fallback.
`Html5_Archive` reads bounded indexed streams, never extracts member-selected
paths, and refuses ambiguous paths, special/encrypted/nested/unsupported files,
forged sizes, CRC disagreement and actual expansion overruns. `Html5_Compiler`
rebuilds a restricted HTML/CSS tree with no script, URL, browsing-context or
interactive authority. Unknown required syntax is refused. PHP 8.4's HTML5
parser is required; the HTML4 DOM parser is not a security-compatible fallback.

The existing source claim and expected hash serialize replacement/publication.
A source-bound human receipt freezes both fallback and compiled package; stored
manifest changes cannot reuse its approval or text-only lane. Partial publication
compensates only its new resources. The full public source is an inert JSON
base64 envelope with hex-escaped metadata, rather than navigable raw HTML.
Private review embeds authorized bytes under HTTP and frame sandboxes and
no-store headers. It never discloses an unapproved source URL.

The browser verifies the compiled checksum, uses an empty opaque sandbox,
keeps click authority outside it, and trusts no child messages. It refuses
foreign/redirected source URLs and uses raster fallback on timeout, tampering,
unknown profiles or reduced motion. Teardown cancels preparation and cannot
count a detached rendering. These controls are exercised by `StaticHtml5Test`,
`Html5ArchiveTest`, `Html5CompilerTest`, static renderer tests, the multisite
publication test and Chromium/WebKit `static-html5-cases.ts`. They do not qualify
script-enabled modes: the separate P18 probe still demonstrates a STUN escape.

## Destination URLs

`wp_http_validate_url()` plus an explicit `http` / `https` scheme allowlist run
at write and approval. That combination blocks `javascript:` and `data:`, which
`esc_url_raw()` alone does not reliably stop for every downstream consumer.
Credential-bearing URLs (`https://user:pass@…`) are rejected. The public hop
re-applies the pure scheme/host/credential check to the exact reviewed live
creative but does not repeat DNS/private-address resolution: redirects never
fetch the destination server-side, and DNS on every impression/click made
advertiser DNS part of tracking availability.

**Open redirect is an accepted risk with a named control.** The click URL is by design a third-party destination rendered as an `href` on the public site. It cannot be restricted to an allowlist without breaking the product. The control is human review plus the audit trail, not filtering. Recorded here so it is a decision rather than an oversight.

**SSRF: one server-side fetch exists, and this is it.** `POST /campaigns/{id}/link-check` asks whether a campaign's destination answers. Nothing else server-side ever fetches a destination URL, and anything new that would must appear here first.

The route **takes no URL**. It names a campaign and reads that campaign's stored `default_click_url` — or, with `proposed=1`, the link staged in a change to that running campaign, which `Live_Edit_Rules` validated on the way into storage. `proposed` chooses *which stored link*, never a link: pointing this at an address still means first saving it to a campaign you own, through validation that already refuses credentials and non-`http(s)` schemes. The edit flow stages the link through the same form handler, nonce and rules as a form post before it checks. Three layers then apply, in `Domain\Link_Check_Rules` and `Workflow\Link_Checker`:

1. **The URL's text.** `http`/`https` only; ports 80 and 443 only; no credentials; no control characters. The host must be a name with a dot in it — a bare IPv4 or IPv6 address is refused outright rather than range-checked, as are `localhost`, `.local`, `.internal`, `.home.arpa` and the other names that only resolve inside a network.
2. **Every address the name resolves to**, A and AAAA both, must be globally reachable (`FILTER_FLAG_GLOBAL_RANGE` with `NO_PRIV_RANGE | NO_RES_RANGE`, and NAT64 judged by the IPv4 address it carries). This is what stops an ordinary-looking name answering with `169.254.169.254`. `NO_PRIV | NO_RES` alone passed shared address space — `100.100.100.200` is Alibaba Cloud's metadata service — along with benchmarking, 6to4 and NAT64 forms of internal addresses; the pre-P18 audit closed that (`LinkCheckRulesTest`). A name that resolves to nothing is refused without a connection.
3. **`wp_safe_remote_head()`/`wp_safe_remote_get()` with `reject_unsafe_urls`**, so WordPress also validates each URL requested. The timeout is 5 seconds, a GET body 2 KB, and no cookie of this site travels with the request.

**Redirects are followed by the plugin, one hop at a time, and every hop meets (1) and (2) again** — at most three, after which the link is `unreachable`. They used to be left to WordPress, which judges a hop by `wp_http_validate_url()` alone. Before WordPress 7.0 that list stopped at loopback and RFC 1918, so on every supported version below it a public page answering `302 Location: http://169.254.169.254/…` was followed, and its status code returned to the advertiser who chose it: a blind SSRF into link-local and shared address space. `LinkCheckTest` plants a redirect to every refused target and asserts none is requested.

**Accepted residual risk: DNS rebinding.** WordPress validates each URL, but these checks do not pin the address used by the HTTP transport. A DNS answer can change between validation and connection. Production egress controls must deny private and special-use destinations independently of application DNS checks. The checker sends no credentials and returns no response body; those limits reduce disclosure but do not prevent a blind internal request.

**What the caller learns** is one of `works`, `missing`, `private`, `broken` or `unreachable` and the status code — for their own link, on their own campaign. No body, no headers, no redirect chain. Checks are rate-limited (`Rate_Limiter::ACTION_LINK_CHECK`, 30 an hour per user), which is what bounds this site as a source of traffic to somebody else's server. The tracking-tag helper beside it is entirely client-side and never fetches anything.

**Click macros are substitution, never parsing.** A destination may carry `{creative_id}` and friends, filled in on the click hop by `Domain\Click_Macros`. Values come from this plugin — ids from the signed click token, the time, the hashed token — and each is `rawurlencode`d before it is placed, so what an advertiser writes between braces cannot introduce a host, a scheme or a second query string. Unknown macros are removed rather than passed through. The stored link is still validated by `Campaign_Rules::is_valid_click_url()` as text, and the open-redirect position above is unchanged: the destination was always the advertiser's to choose.

**A click tracker is a second third party, held to a stricter rule than the destination.** A campaign may carry an agency's tracker (`_aggr_click_tracker`) that the visitor is sent to first and that redirects on to the landing page. `Domain\Click_Tracker_Rules` accepts it only if it is an `http(s)` address with no credentials and a plain hostname, and writes `{lpurl}` exactly once. `{lpurl}` is expanded only by `Click_Macros`, always `rawurlencode`d, so a landing page's own `?`, `&` and `#` cannot end the tracker's parameter or start new ones. Ad servers' *unencoded* variants (`{lpurl_unenc}`, `{unescapedlpurl}`, `{dest_url}`) are refused at save, not silently dropped, because dropping one sends the tracker no destination. The click token is put on the landing page *and* on the final tracker address, so a tracker written with an `aggr_ct` of its own cannot hand on a token that is not this click's. The hop re-checks the stored tracker on every click and falls back to the landing page when it fails — meta can be imported or edited by hand — and a house click (no campaign) never uses one. **The tracker is redirected to, never fetched**, so there is no server-side request to attack and `wp_http_validate_url()` is deliberately not used: it resolves DNS to refuse private addresses, which guards a fetch that does not happen, and made saves depend on the editor's own resolver. Open redirect stays an accepted risk with the same control as the destination: human review and the audit trail. Tests: `ClickTrackerRulesTest`, `ClickTrackerDeliveryTest`, `ClickTrackerRouteTest`.

House click URLs use both checks at save. The hop repeats the pure URL check
against current placement meta. House attachments use `Upload_Rules` — JPEG,
PNG, GIF, WebP, AVIF only; SVG is refused.

The allowlist is the plugin's own and is not widened by `upload_mimes`.
WordPress's `wp_check_filetype_and_ext()` still runs on every upload, so a type
must pass both; a plugin that teaches WordPress a new type (SVG support is the
common one) cannot make it a creative. A new type is added to `Upload_Rules`
deliberately, with a real encoded fixture through upload and promotion
(`AvifCreativeTest` is the pattern).

## Native fill

Public fill, beacon, and click hop are always registered. Native delivery is not a staff kill-switch.

| Threat | Mitigation | Test |
|---|---|---|
| Cached HTML over-counts | Tokens minted per fill request, never stored in the identity cache or SSR markup | `FillRoutesTest` |
| Impression XOR click | Unique `(token_hash, event)` | `FillRoutesTest::test_one_token_can_impression_and_click_once_each` |
| Destination replays `/ads/c/{token}` from Referer | `Referrer-Policy: no-referrer` on the hop | `FillRoutesTest::test_click_hop_redirects_to_the_house_url` |
| Leftover token after pause | Beacon and hop call `Fill_Service::accepts()` | `FillRoutesTest::test_beacon_rejects_a_token_that_is_no_longer_live` |
| Cross-origin fill/beacon/decisions | Origin scheme, host and effective port must match `home_url()`; malformed and opaque origins are refused; beacon also refuses `Sec-Fetch-Site: cross-site` | `FillRoutesTest::test_delivery_checks_the_complete_origin` |
| Beacon/click flood | Per-client rate limits (`ACTION_BEACON` 600/hour, `ACTION_CLICK` 120/hour). A client is its connecting address — never a forwarded header — and **an IPv6 client is its /64**, since a host may use any address in a prefix it is given; an IPv4 address written as IPv6 counts as itself, so dual-stack servers do not pool every IPv4 visitor into one bucket. Persistent caches use atomic increment; the database-lock fallback is a degraded mode surfaced in Site Health. Over-limit clicks still redirect and do not count | `RateLimitRepositoryTest`, `PortalLoginTest::test_an_ipv6_client_is_counted_by_its_network` |
| Prefetch counted as a view | `Sec-Purpose` and `Purpose` | `FillRoutesTest` prefetch tests |
| Cooperative crawler counted as a person | Conservative known-bot User-Agent tokens refuse beacons and suppress click counts; edge bot management remains required for hostile clients | `FillRoutesTest::test_beacon_rejects_an_obvious_bot` |
| Fill JSON as an ID oracle | Public payload unsets `placement`, `campaign`, `creative` after minting; candidate set never leaves the cache | `FillRoutesTest::test_fill_json_omits_internal_ids`, `FillSelectionTest::test_fill_selects_and_omits_the_candidate_set` |
| Fill credits the wrong advertiser | Token binds campaign+creative at fill; beacon/hop increment that row, not another live assignment | `FillSelectionTest::test_beacon_credits_the_filled_campaign_not_the_oldest` |
| Cross-site fill token (multisite) | Token HMAC includes `blog_id`; parse rejects a valid token bound to another site. Post ids restart per blog and `wp_salt( 'aggr_fill' )` is network-wide | `FillTokenTest`, `SiteScopedTenancyTest` |
| House SVG / `javascript:` URL | Same MIME and URL rules as creatives | `PlacementAdminTest` house tests |

## Injection and CSRF

Shared rate-limit claims fail closed when a counter read or changed-value write
fails, as well as when a lock or atomic cache increment is unavailable. The
database fallback always releases its advisory lock. `RateLimitRepositoryTest`
injects actual read/insert/update failures, verifies the durable allowance is
preserved and proves recovery. `InventoryStorefrontTest` exercises the signed
form through that failure and asserts no draft is created. A storage failure
returns the generic retryable error with status 503, without SQL details.

**`_code` and `html5` creatives are arbitrary attacker-controlled HTML on a public page.** No code path renders either today: `_aggr_kind` is stored and never interpreted, and every creative is served as an image through `fill.js`'s DOM properties. P18 introduces the renderer and owns this boundary; until then the rule stands that advertisers can never set them — both kinds require `aggr_review_campaigns`. The advertiser role also lacks `unfiltered_html`. Every REST route has a real `permission_callback`. `bin/ci/check-permission-callbacks.sh` fails the build on any `'permission_callback' => '__return_true'`, because that is a thing people write while debugging and then commit.

Protected `admin-post` writes verify an action-specific nonce independently of
the required capabilities. Handlers may check it directly or use a shared
processing method, as the inventory form does. Security tests exercise missing
and forged nonces and insufficient capabilities through the actual entry points;
the refusal is a `WP_Error` or `WPDieException` according to the adapter contract.

**A form posts the act it offers, not the field it writes.** The variant pause control is the clearest case: `live → cancelled` is a legal assignment transition, and `Workflow\Assignment_Editor` allows it because the routes meant to offer withdrawal need it. Had the pause button posted a `status`, a hand-made post to that action would have cancelled an assignment — terminally, since the same button could not resume what it had cancelled. It posts `intent=pause|resume`, and `Portal\Creative_Actions::process_status()` maps that to the one status the button may write; anything else is refused with `aggr_creative_status_intent_invalid` before the editor is reached. `CreativeVariantControlsTest` posts `cancelled`, `completed` and a raw status string at it and asserts the row does not move, and the guard was verified by mutating the map to forward its input and watching that test fail.

Autosave accepts a field allowlist derived from the same schema the validator uses, so mass assignment is structurally impossible rather than defended against — a field that is not in the schema has nowhere to land.

**A campaign's CSV is authorized by `read_post`, and refuses without saying why.** `Report_Actions` takes a `campaign_id`; a campaign that does not exist and one the caller may not read both end in the same 404 message, so the endpoint cannot be used to probe which ids are real. The rows are read under that campaign's own organization, with the campaign as an extra predicate on the tenant-scoped query rather than a replacement for it.

**CSV export is an injection surface.** Spreadsheet importers can interpret formula leaders as executable content. The guarded prefixes are `=`, `+`, `-`, `@`, tab, carriage return, line feed, and the full-width variants `＝`, `＋`, `－`, `＠`. HTML escaping and RFC 4180 quoting alone do not neutralize formulas.

`Domain\Csv_Writer` prefixes guarded strings with an apostrophe and always quotes them, preserving the original value on initial import. `CsvWriterTest` asserts each prefix and field quoting; `ReportExportTest` exercises a real campaign title. The response carries `X-Content-Type-Options: nosniff`. As [OWASP documents](https://owasp.org/www-community/attacks/CSV_Injection), spreadsheet save/re-import behavior varies, and CSV cannot preserve a text type across every application and editing round trip. These tests verify exported bytes, not every spreadsheet's behavior.

The export is gated on the Reporting module and scoped to the caller's own organization, resolved from the session — never from a request parameter. It is the one bulk read of exactly the data the tenancy boundary exists to separate, so it is tested against a second organization and against house rows rather than only against itself.

Advertiser export resource budgets apply after the frozen tenant/campaign/date
predicates: 5,000 rows, 1,024 bytes per name, and 8 MiB of serialized CSV. The
query returns at most one extra row to detect overflow and masks oversized
names in SQL. A refusal never returns a partial CSV; failed queries cannot
become successful empty downloads. `ReportExportScaleTest`, `CsvWriterTest`,
`ReportReadScaleTest`, and the reporting browser spec cover these boundaries.
The [capacity record](delivery-performance.md#advertiser-export-resource-budgets)
states the remaining database and deployment limits.

Rate limits apply to upload, autosave, submission, campaign copy, discount codes, login,
signup and password recovery. Authenticated
operations are counted per user; anonymous account operations use a hashed
connecting-address subject. Limits are generous enough that a legitimate
advertiser cannot hit them; the goal is to bound the cost of abuse, not to
police normal use.

## Public signup

Signup is closed unless site policy explicitly enables registration. The
Public signup module is a second kill-switch: off makes `/advertiser/signup/`
a 404 unless the URL carries an invitation token. When enabled, attempts are bounded per hashed connecting address, protected by an
action nonce and a honeypot, and accept a strict field allowlist. No password is
accepted: a cryptographically random unknown password is replaced only through
WordPress core's expiring, single-use reset-key flow sent to the supplied
address. The emailed URL points to the portal's set-password screen rather than
WordPress UI. That screen validates the core key on display and again on submit,
requires matching passwords of at least 12 characters, honors the core password
policy hook, consumes the key through core, disables caching, and sets a
no-referrer policy.

The response for an existing address is byte-for-byte the ordinary success
response and sends no repeat mail. This prevents account enumeration and keeps
the endpoint from becoming a password-reset mail flood. A new user remains a
subscriber until its organization ownership row has been written and verified;
only then is the advertiser role granted. Organization, role, key-generation or
mail failure triggers compensating deletion, with recovery results audited but
names, addresses, passwords and tokens excluded from audit context.

Organization-name assistance is private and server-side. Display names are
uppercased; a canonical accent/punctuation-normalized key has a unique database
reservation, so case variants and concurrent requests cannot create a second
tenant. A conservative fuzzy match is only a candidate: it grants nothing and
creates a subscriber-only request for an owner decision. No public route lists
or suggests organizations. Pending emails are assembled into view data only for
the tenant owner or `aggr_manage_orgs` staff. Approval actions derive the
tenant from the authenticated user, then constrain the row again by primary
key, organization, kind, status and expiry.

Each pending row tells the owner why it is there, and only in names the owner
may already know. An invitation says "you", a member's name, or "the site team"
— never a staff member's name — and a request may say it resembles a member of
*this* organization (`Domain\Member_Name_Match`, via
`Portal\Pending_Access_View_Data`). The match is conservative (two or more name
parts, all of them, nothing when two members fit) and is a suggestion only:
nothing in the workflow reads it, and a matching name never approves a request.
Tests: `MemberNameMatchTest`, `OrganizationPendingContextTest`, which pairs
every case that names a person with one proving who is not named.

Owner invitations use 256-bit random URL-safe bearer tokens. Only a salted HMAC
is stored; each row is email-bound, three-day expiring and atomically claimed
before side effects. Tokens are single-use. Failed membership, role, required
setup mail, or terminal transition compensates newly introduced state and
returns the claim to pending. Existing WordPress roles are never replaced.
Signup and invitation responses do not expose the matched organization or raw
tokens in audit context. Invitation pages are non-cacheable and set a
no-referrer policy so the query-string bearer credential cannot leave through a
resource or navigation referrer. Member removal derives the tenant from the
authenticated user, refuses the owner row (ownership transfer is separate),
strips membership meta before the advertiser role, and never puts the former
member's email into audit context. Notification failure after a successful
removal is audited and does not reverse the membership change. Ownership
transfer likewise derives the tenant from the authenticated user, accepts only
an existing non-owner member as the new owner, verifies the owner/member meta
swap on read-back with compensating rollback, audits the previous owner id
without email addresses, and treats notification failure as non-reversing.
Organization rename reserves the destination canonical identity before
releasing the previous row, refuses exact collisions with another tenant, never
writes names into audit context, and rolls the registry and post title back
together when verification fails. Staff organization suspension is gated by
`aggr_manage_orgs`, uses a per-organization nonce, verifies the post type
before writing `_aggr_org_state`, read-backs the result, and audits the
previous state without organization names. Advertisers cannot suspend their own
tenant through that workflow.

Self-service email change is portal-owned: a rate-limited request stores only a
salted HMAC plus destination and expiry in user meta, mails the new address a
`/advertiser/confirm-email/` link, and completes only when that token matches
the signed-in account. Available addresses, occupied addresses and failed mail
produce the same request receipt and pending account view. Occupied addresses
receive no mail; failed mail is audited without claiming delivery. The pending
challenge alone grants nothing, and confirmation rechecks address availability.
Audit events never include the raw token or either address. The
account details save path still cannot set `user_email` or `role`.

Password recovery is a separate nonce-protected, rate-limited public action.
Unknown addresses, non-portal users, successful sends and mail failures receive
the same response. Reset keys and passwords never enter audit context, and the
opaque internal username is not shown on any advertiser screen.

Published creative cannot be overwritten directly. Advertisers may only stage
a private revision against a current creative owned by their organization and
only while its campaign is scheduled or live. The workflow derives campaign,
organization, placement, and provider relationships server-side, applies the
normal hostile-file and destination checks, permits one pending revision per
creative under an atomic lock, and leaves the public ad untouched until a user
holding both review and provider-publication authority approves it. Provider
read-back failure restores the previous reviewed artifact; rejection requires
feedback and changes no public state.

## Plugin updates

An update runs as code on every installed site, so whoever can publish a
release controls them all. The SHA-256 sidecar travels in the same GitHub
release as the ZIP, which makes it an integrity check only: anyone able to
upload one asset can upload both.

**Releases are signed.** The release job signs a statement binding the package
name, the version and the ZIP's SHA-256 with an Ed25519 key that exists only as
the `production` environment secret `AGGR_UPDATE_SIGNING_KEY`
(`bin/release/sign-package.mjs`). `Update\Package_Verifier` trusts a checksum,
and so advertises or installs a release, only after `Update\Update_Signature`
verifies the `.zip.sig` against the public key pinned in the plugin. A missing,
malformed or foreign signature hides the release. Binding the version stops a
signed older package being re-published under a newer tag to roll sites back.
The signer checks its output against the pinned key before writing it, so a
mismatched secret fails the release instead of every site's updater.

**Residual risk.** Code running inside the release job holds the secret and can
sign. The controls on that job are the protected `master` branch, the
`production` environment's branch policy and pinned actions. Moving signing off
GitHub (an offline key and a manual signing step) would close it at the cost of
an unattended release. Tests: `UpdateSignatureTest`, `PluginUpdatesTest`,
`bin/release/update-signature.test.mjs`, which share one signing vector.

## Structural mitigations

Some risks are removed by design rather than defended:

- **REST meta leakage.** All five post types are `show_in_rest => false` and every meta key is `_`-prefixed and registered with `show_in_rest => false`. There is no `wp/v2` route to leak from. A test asserts no `wp/v2` route exists for any of the five.
- **admin-ajax.** We register no `wp_ajax_*` handlers of our own. Core registers one, `wp_ajax_add-aggr_placement_group`, for the placement-group taxonomy, and answers it with `_wp_ajax_add_hierarchical_term()` under the taxonomy's `edit_terms` — `aggr_manage_placements`. `AttackSurfaceTest` allows exactly that hook, pinned to that callback and that capability, and proves it can see a planted `wp_ajax_aggr_*` handler: it matched a pre-rename prefix for as long as it existed and could not fail.
- **Admin exposure.** The advertiser role holds neither `edit_posts` nor `upload_files`, so the admin has nothing to show them even without the redirect guard.

## What is out of scope for Phase 1

Named so their absence is deliberate:

- Two-factor authentication — WordPress core plus a plugin, not our layer
- Brute-force protection for staff on `wp-login.php` — site infrastructure;
  advertisers use the portal's independently rate-limited sign-in form
- Payment data — nothing is stored; there is no payment feature
- Cross-network tenancy. Standard site-scoped multisite is supported and tested;
  colliding object ids, cache isolation, network activation, and site deletion
  lifecycle are covered by the dedicated multisite suite

## Retention and privacy

The audit log stores hashed IPs, never raw. `context` never carries paths, nonces, tokens, or personal data. Private creative files for campaigns terminal more than 90 days are purged by `Workflow\Creative_Retention`: the private bytes and path/token meta go, while campaign records, checksums and Media Library attachments remain.

Personal-data export reads across organizations by person, the one read here with no tenant predicate. It is reachable only through core's privacy tools, which require `export_others_personal_data` or `erase_others_personal_data` and a request the person confirmed by email. Staff-only notes and the activity log's message and context stay out of it, because they can describe somebody else. See [personal-data.md](personal-data.md); `PersonalDataTest` covers it.

## Viewability is attested, not verified

The browser is the only thing that knows what was on screen, so a viewability
number is not trustworthy against an adversary and this document does not
pretend otherwise.

What the server controls is narrower and worth stating exactly: a `viewable`
must carry a signed fill token, that token must belong to a fill this site
really made, and each event may be spent once against `(token_hash, event)`. A
dishonest client can therefore inflate viewability only as far as it could
already inflate impressions — by requesting fills — so the event adds no new
leverage. Proven by `FillRoutesTest`, which asserts the allowlist, the implied
delivery, the replay refusal and the expiry asymmetry.

No new identifier is stored: one boolean per fill, no cookie, no fingerprint, no
dwell histogram.

## Conversions are attested, not verified

Same shape as viewability, one step further from the server: nothing here
observes an outcome. A conversion is what the advertiser's page or the
advertiser's server *says* happened, and the value is attested more strongly
than the fact — the plugin never sees a cart, an order or a payment. A publisher
billing on these numbers is billing on a counterparty's word, and that is a
commercial arrangement rather than a measurement guarantee.

What the server does control is worth stating exactly, because it is not
nothing:

- the interaction must be **real** — the token resolves to a fill this site made
  and to a recorded `click` or `viewable`, never to a `served` alone;
- it must be **in window**, against the definition's own attribution window,
  measured from the server-recorded interaction rather than from anything the
  reporter states;
- it must be **attributed from server state**. Placement, campaign, creative,
  line item and organization come from the signed token. No route accepts a
  campaign id, and the browser route has no value parameter at all, so "an
  anonymous browser may never state what its outcome was worth" is a fact about
  the URL space rather than a conditional; and
- it may be **spent once**, per `(definition_id, idempotency_key)`, refused by a
  unique index rather than by a read — the property `ConversionLedgerTest` pins
  both sequentially and against a row written by another process.

**The ceiling on a dishonest client** is therefore the inventory it could
already consume: it can report only against fills it was served and clicked. It
gains no leverage it did not have by clicking. **A dishonest advertiser** with a
credential can inflate its own conversions, which corrupts only its own
reporting — which is why a credential is scoped to a single organization,
revocable, and why organization 0 is not a wildcard for one.

**The token in the destination URL is an exposure surface**, reaching the
advertiser's server logs, their analytics and any third party on their landing
page. It is built to be worth nothing but attribution: it names a placement, a
campaign and a creative, carries no visitor identity, and can be spent only
against a definition that organization owns.

No cross-visit identifier exists. That is why view-through attribution is
defined and deliberately unshipped — it needs the identifier P11 declined to
invent, and P27 is its gate.

## Public delivery policy reads

`Line_Item_Rules::validate_policy()` bounds each policy to 16 KiB and 32 JSON
levels on writes and stored reads, and applies the existing targeting,
frequency and schedule validators. SQL refuses oversized policy text before
transferring it into PHP. Missing, malformed or unreadable policies exclude
the affected candidate with `eligibility_policy_unavailable`; they never
become unrestricted delivery or enter the candidate cache. A new cache
namespace discards entries created before this rule.

The line-item schema probe and policy SELECT suppress database diagnostic
output only for the duration of the read, restoring the caller's setting in
`finally`. A failed read therefore cannot print query text into public output.
`DecisionPolicyInputsTest` injects both query failures with diagnostics enabled,
checks refusal and error-policy restoration, and verifies recovery.

Page context uses WordPress's public-viewability checks for posts and
taxonomies. Password-protected posts supply no facts, including for a logged-in
caller or a caller with a password cookie: public fill must not become an
oracle for restricted content through ad selection. `DecisionServingTest`
exercises both single and batch delivery; `PageContextFactsTest` covers
non-queryable taxonomy definitions.

## Campaign goal summaries

Portal scope comes from membership/authorized acting context, and email scope
from the existing recipient-authorized worker. `Campaign_Report_Repository`
requires both line-item organization and authoritative parent ownership; raw
projection reads also constrain organization, campaign and plan ids. A forged
cursor cannot change tenant scope. Names are bounded in SQL and rendered with
context escaping. Failed reads cannot become measured-zero emails.

`CampaignReportTest` exercises parent-scope forgery, foreign projection rows,
actual dashboard scope/escaping attachment, and failure/recovery.
`CampaignReportScaleTest` measures the production queries' actual input rows.
The durable read limits and current-versus-period semantics live in the
[campaign summary contract](campaign-report-summaries.md).

## Advertiser inventory requests

Inventory is authenticated shared catalogue data, not a public forecast API.
The view returns only a derived availability label. Capacity, forecast versions,
confidence, error and other organizations' reservation records never enter HTML
or URLs. Read limits apply before aggregation, and failed SQL cannot become an
available or sold-out answer. Public examples exclude creative-marked and private
attachments, even if a placement references one.

The signed request checks capabilities and a nonce independently. The existing
campaign writer resolves current membership, snapshots the selected package and
uses its shared per-user creation limit across delivery entry points. Posted
tenant, price and availability fields cannot choose ownership or authorize a
hold. No advertiser reservation write or oversell override is added.

`InventoryStorefrontTest`, `InventoryReadScaleTest` and the multisite reader test
cover these boundaries. See [storefront limits and recovery](advertiser-inventory-storefront.md).

## Proposals

A proposal carries a negotiated price, so the risks are reading another
organization's terms, accepting terms other than the ones shown, and moving a
discount without a billing manager.

- **Reads.** Every portal read is scoped to the organization in the query, and
  another organization's proposal, or a staff draft never sent, answers *not
  found* — the same as an id that does not exist. What leaves
  `Proposal_Responses` is an allowlist: list prices, discount approvals and
  reasons, the owner and the sender never reach portal HTML.
- **Answers.** Accept, decline and ask for changes need the submit and create
  capabilities, current membership and a per-proposal nonce. The posted
  version and terms hash must match the open offer, and the repository records
  the answer behind one conditional state change, so a replay, a second click or a
  race with a withdrawal, revision or expiry records nothing. Staff acting for
  an organization never answer for it.
- **Quote requests.** The organization is the caller's own membership, the
  price is the list price and there is no owner; none of them is read from the
  request. Requests share the 20-per-hour campaign request budget.
- **Email.** Messages carry a link, never terms, to individually authorized
  recipients. A failed send is audited and changes nothing.
- **Locked terms.** Once accepted, a line's campaign keeps the agreed package,
  price, dates and goal: the campaign editor, the line-item editor and a live
  change request refuse to move them, and approval re-checks them, so a
  change that reached the campaign some other way cannot be approved.
- **Insertion order.** Built from the sent version and only once its decision
  is recorded, so an answer interrupted between its two writes prints nothing.
  It uses the same visibility rule as the offer (staff, or members of that
  organization; *not found* otherwise) and carries no list price, discount
  reason or note.
- **Staff screen.** Every action re-checks in the workflow; the page payload,
  which carries every organization's name and every package's list price, is
  built only after the screen's capability check.

`ProposalsTest`, `ProposalResponsesTest` and `ProposalConversionTest` cover
these boundaries. See [proposals](platform-proposals.md).

### Native VAST video

The closed [native profile](platform-p18-rich-creative-types.md) rejects XML
entities/DTDs, wrappers, vendor trackers, interactive resources and unknown
required syntax. Import does not fetch URLs. Exact local Media Library
resolution checks capability and realpath/current-site containment. Progressive
container structure and table counts are bounded before core metadata parsing;
this is not a media decoder/sanitizer. Approved public bytes must not contain
private data. Frozen hashes bind media, caption, XML and fallback to existing
review/receipt authority, and publication reinspects them under the shared lock.
Browser fetches omit credentials/referrers, refuse redirects, enforce byte limits
and verify SHA-256 before native playback. A hostile or unsupported decoder
input can still fail; deadlines/error handling restore the reviewed poster.
Native controls use no player SDK, script document or vendor call. Signed,
source-checked playback facts are client-attested and cannot authorize billing.
Private preview remains inline under the empty sandbox with no measurement.
