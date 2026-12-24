# Security

This plugin handles commercially sensitive data: unreleased advertising
creative, campaign budgets and schedules, and the approval action that
publishes to a public website and can bill a customer.

## Reporting a vulnerability

Email **security@theaggressive.com** with enough detail to reproduce. Please do
not open a public issue for anything exploitable.

You should get an acknowledgement within two working days. If you do not,
assume the mail did not arrive and try again rather than assuming it was
ignored.

## Supported versions

Security fixes are issued for the latest published stable release. Older
releases and development snapshots are not maintained; upgrade to the latest
release before requesting a backport. Before the first stable release, security
fixes land on `master` and are included in the next tagged release.

## What we consider in scope

Anything that lets one advertiser reach another's data, lets an advertiser
reach a staff action, or puts attacker-controlled markup on the public site.
Concretely, the surfaces we care most about are listed in
[docs/threat-model.md](docs/threat-model.md), and each one names the test that
proves its mitigation.

The highest-value targets, in order:

1. **Unapproved creative files.** Held outside the Media Library under a
   generated name, readable only through an authorized endpoint that streams
   bytes and never redirects.
2. **Campaign data across organizations.** Every object check resolves through
   one org-scoped `map_meta_cap` filter; controllers never compare ids.
3. **The approval action.** Publishing writes to a public website and can bill
   a customer, and is a separate capability from reviewing.
4. **The decision trace.** It names every candidate that competed for a slot,
   their weights and why each lost — commercially sensitive across tenants by
   construction. `GET /aggr/v1/placements/{id}/decision` requires
   `aggr_review_campaigns`, answers a refusal with `404` rather than `403` so it
   cannot enumerate, and is sent `no-store`. It is the one surface here where a
   capability check is the whole boundary.

## What is out of scope

Named so their absence is deliberate rather than overlooked:

- Two-factor authentication and brute-force protection on `wp-login.php` —
  WordPress core plus site infrastructure, not this plugin's layer.
- Cross-network tenancy. Standard site-scoped multisite is supported and tested;
  organizations, campaigns, caches, and lifecycle tables remain isolated per site.
- Cardholder and bank-account data are handled by Stripe. Provider identifiers, financial records, credentials and commercial eligibility are within the plugin security scope.
- Open redirect via a creative's destination URL. That URL is by design a
  third-party destination rendered as an `href` on a public page and cannot be
  restricted to an allowlist without breaking the product. The control is human
  review plus the audit trail, and it is recorded in the threat model as an
  accepted risk with a named control rather than as an oversight.

## Our side of it

Contributor and AI-assisted work follows [AGENTS.md](AGENTS.md), including
failure-path regression tests and primary-source verification for changing
security guidance. Those rules supplement the controls below; they do not
constitute a security certification.

- Security is a release blocker, not a hardening pass.
- Every mitigation names the test that proves it. A mitigation without a test
  is an intention.
- Security tests assert both that a guard behaves correctly **and** that it is
  actually attached. A refactor that drops an `add_filter` leaves behavioural
  tests green and the guard entirely absent.
- Tests are verified by breaking the implementation and confirming they fail.
  Several controls in this codebase were found to be untested that way, having
  looked fully covered.

## Unauthenticated delivery endpoints

Fill, the beacon, the click hop and page-level decisions are public by design —
they serve visitors who have no account. Each is bounded per client, because the
cost of a request is not the same as the cost of serving it:
`POST /aggr/v1/decisions` resolves up to twenty slots per call, so it is rate
limited at the same ceiling as the beacon rather than left as a cheaper route to
twenty times the work. Cross-origin requests are refused, and every one of these
routes 404s rather than prompting when native delivery is off.

## Production delivery controls

High-volume native delivery requires persistent Redis or Memcached, a real
system cron invoking WordPress cron, and CDN/WAF abuse controls. Site Health
checks the plugin-owned parts, including a representative 1,000-creative cache
item, atomic counter support, and tracking-maintenance schedules. Reverse
proxies must restore a validated client address into `REMOTE_ADDR`; forwarded
headers are not trusted by the plugin. See
[delivery performance and operations](docs/delivery-performance.md).

## Software supply-chain controls

- Third-party GitHub Actions are pinned to immutable commit SHAs and checked in
  CI. Actionlint and Zizmor independently validate workflow correctness and
  security; CodeQL analyzes JavaScript and TypeScript.
- Composer and pnpm lockfiles are installed frozen and audited. Audit exceptions
  require a local source-level regression check and a documented removal
  condition. **An advisory database we cannot reach is a failure, never a
  pass.** The audits are retried through `bin/ci/retry.sh` so a transient
  outage does not turn a sound change red, and they still fail once the retries
  are exhausted; `composer audit --ignore-unreachable` is deliberately not used,
  because it would convert the one condition the lane exists to detect into a
  green tick.
- One WordPress package ships **inside** the plugin rather than being loaded from
  core. WordPress 7.1 uses DataViews internally but registers no `wp-dataviews`
  script or style handle, so `@wordpress/dataviews` is compiled once into
  `dist/admin/dataviews.*` and registered as the plugin-owned `aggr-dataviews`.
  It is a lockfile-pinned development dependency and is therefore covered by
  `pnpm ci:security` like any other. `bin/ci/check-admin-bundle.mjs` fails the
  build if an admin screen compiles its own private copy, reads the shared
  global without declaring the handle, or is pointed at a `wp-dataviews` handle
  that does not exist — the last of which builds cleanly and throws in the
  browser.
- The release workflow never rebuilds the plugin. It downloads the exact ZIP
  accepted by the successful `master` CI run, verifies its SHA-256 sidecar,
  signs it, creates a provenance attestation, compares the uploaded assets
  byte-for-byte, and only then publishes the release.
- Installed sites install an update only when its Ed25519 signature verifies
  against the public key pinned in `Update\Update_Signature`. The SHA-256 sidecar
  ships in the same release as the ZIP, so on its own it proves the download
  intact, not who published it. The private key is the `AGGR_UPDATE_SIGNING_KEY`
  secret on the `production` environment; a leaked token or a hand-edited
  release cannot sign. A compromise of the release job itself can, which is the
  residual risk; see [threat-model.md](docs/threat-model.md#plugin-updates).
- The protected release branch requires signed linear history, squash-only pull
  requests, resolved review threads, and successful CI and workflow-security
  checks.

The implementation and operator procedure are documented in
[build-and-release.md](docs/build-and-release.md).

## Two hashes, two different lifetimes

`Org_Access_Repository` stores two digests, and they are deliberately salted
differently. Getting this backwards has already cost real damage, so it is
written down rather than left to be inferred.

- **`token_hash` verifies a bearer token** — an invitation or a request link. It
  is an HMAC over `wp_salt( 'auth' )`, and rotating auth salts invalidating every
  outstanding link is *correct behaviour*, the same property that logs everyone
  out.
- **`active_key` is a lookup index**, derived from values the same row already
  stores in the clear: an organization's canonical name, or an invitation's email
  address. It is salted with a plugin-owned option instead, because it has to
  survive what `token_hash` is supposed to die from.

While `active_key` used `wp_salt( 'auth' )`, any auth-salt rotation — routine
hygiene, or a database restored into a site with different `AUTH_KEY`/`AUTH_SALT`
values — made every stored key unreproducible. Lookups then missed rows that were
sitting right there: organizations could never be renamed again, and
**duplicate-name detection silently stopped detecting anything**, so two
organizations could take one name with nothing objecting. Schema version 10
recomputes the keys from the plaintext beside them, and deliberately leaves the
sentinel keys on resolved and expired rows alone — those are random by design, so
that an address which once declined an invitation can be invited again.

## Development dependency audit

`pnpm ci:security` audits both locked Composer trees and the complete pnpm
development tree. None of these packages ship in the plugin ZIP.

`bin/ci/check-npm-audit.mjs` judges the pnpm audit from its JSON report, not
its exit code: the report must show that dependencies were examined, and list
no advisory at moderate or above. From August to December 2026 the gate ran
`pnpm audit --ignore <id>`, which pnpm 11 treats as "record this exception"
and exits 0 without auditing, so 120 advisories went unreported. Never pass
`--ignore` or `--fix` in a gate; both rewrite `pnpm-workspace.yaml`.

When WordPress tooling pins a vulnerable release that has a compatible fix,
override it narrowly under the parent in `pnpm-workspace.yaml`. When the only
fix is a major version the parent cannot take, the advisory may be listed in
`auditConfig.ignoreGhsas` only if the affected parser reads nothing but this
repository's own files, with a comment saying which package and why. Every
other advisory fails CI. Remove an override or exception when its parent
moves.

Organization lookup keys are created only from a non-empty string read back
from the durable plugin-owned option. Unavailable or malformed storage refuses
identity and invitation writes; reindexing stops so the upgrader can retry.
No request-local random fallback may be committed as an identity key. This
preserves the existing atomic Options API initialization and auth-salt separation.
