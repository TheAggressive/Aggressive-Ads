# Release candidate qualification

The proposed stable version is **2.0.0**. The candidate commit, its schema
version and the evidence for it are recorded in issue #388, which moves with
master; this document does not repeat them, so it cannot fall behind. The
accepted schema baseline is 44. Source version declarations and the latest
published release remain v1.5.0. The accepted baseline deliberately retired
historical migrations. Qualify fresh installation, forward migration from
schema 44, and current-candidate reinstall using the existing artifact lane.

[Issue #388](https://github.com/TheAggressive/Aggressive-Ads/issues/388)
tracks the current release evidence. Full CI and installed-artifact acceptance
must pass at the reviewed candidate commit. Manual assistive-technology,
target-host runtime, private storage and egress denial, cron, persistent cache,
authorized real mail, Stripe sandbox financial workflows, controlled publisher
workflow, and backup/restore qualification remain required. Actual production
hosting or live Stripe evidence is unavailable for this review. Preserve the
executable HTML5, live external tag, and STUN isolation gates.

## Historical 1.6.0 development evidence (2026-12-04)

The previous proposed stable version was **1.6.0**. The installed Conventional Commits
analyzer classified the 192 commits after v1.5.0 at `ccd88ff` as a minor
release. Packaging stamps the candidate; source version declarations remain
under the existing release/version-sync contract. No tag, release, merge or
deployment is authorized by this record.

## Findings and disposition

| Classification | Evidence and correction | Compatibility |
|---|---|---|
| Confirmed obsolete code | Campaign provider-ID APIs had only test callers; creative replacement transferred the removed adapter's ID and draft removal treated it as publication evidence. Removed those constants, getters, writer and transfer branches, plus unused `Placement_Repository::META_ADGROUP_TERM` and `META_POSITION_LABEL`; removal uses `Revision_Policy::is_frozen()`. | Historical metadata stays untouched and ignored. Attachments, source-bound receipts, revision rollback and assignments remain authoritative. No data migration is needed. |
| Maintainability improvement | Renamed `Capabilities::PUBLISH_TO_ADSANITY` to `PUBLISH`. | Stored `aggr_publish` and separate `aggr_review_campaigns` checks are unchanged. Existing grants need no migration. |
| Confirmed dead code | Removed `Decision_Candidate::revision_id()`, `Creative_Controller::post_type()` and `Organization_State_Manager::suspend()/reactivate()` after checking calls, hooks, route registrations, factories and templates. | The real organization route still calls the authorized `set_state()` workflow. |
| Confirmed check defects | The old dead-code scan accepted test calls, prose, declarations and staged/site files as production references. The boundary check missed embedded legacy symbols and qualified or spaced persistence calls. CodeQL/workflow-security filters also now cover stacked PR targets. | PHP tokenization and planted fixtures cover these cases. Test-only APIs are reported for review; ambiguous instance receiver types remain a stated limitation. |
| Confirmed storage defect and tooling compatibility | New PHPStan exposed unchecked option casting. A real-writer regression also showed that unreadable lookup storage could produce a successful write under an unpersisted random key. Identity/invitation writes now refuse; reindexing stops for retry. | Valid persisted keys and atomic Options API initialization remain. No salt rotation, registry deletion or permission expansion. Exact #384 tooling updates are retained. |
| Documentation correction | P18's index lagged merged responsive/static implementations; release instructions contradicted the actual version-sync workflow; an older upgrade test called schema 13 the latest release. | P18 remains open. v1.5.0 actually shipped schema 17; the older compatibility path remains tested separately. |
| Required compatibility behavior | Preserve WordPress capability grants, legacy raster serving, encrypted pending artwork, immutable review history, retryable migrations and multisite scope. | The stable-artifact upgrade fixture exercises preserved data; the existing security and multisite suites remain blocking. |
| Intentional architectural decision | Keep the provider interface, domain/repository layers, purpose-built measurement tables, native delivery, core capabilities/Options APIs, shared UI tokens and WordPress admin components. | No visual redesign, framework, provider registry or runtime dependency was added. Schema introspection and supported provider-contract tests are not classified as dead solely because they are test-only. |
| Deferred roadmap work | Executable HTML5, external tags, VAST video, billing and later sales/platform expansion retain their issue dependencies. | None is enabled by stabilization. The P18 STUN isolation finding and P27 gate remain intact. |

The lookup correction follows the actual
[mixed return contract of `get_option()`](https://developer.wordpress.org/reference/functions/get_option/)
and preserves [`add_option()`'s existing-value behavior](https://developer.wordpress.org/reference/functions/add_option/).
It adds no replacement storage abstraction.

## Executed verification

| Check | Recorded result |
|---|---|
| Required `pnpm qa:fast` | Passed for native cleanup and updated tooling: PHPCS, PHPStan level 8, build, frontend/repository checks, 1,420 unit tests, 236 JavaScript tests, tooling tests and complete locale catalogs. |
| `pnpm test:php:native` | Updated tree: 2,092 integration/security/REST/upgrade tests and 12 multisite tests passed. Native host: PHP 8.5.6, MySQL 8.0.46; this is not the pinned CI runtime. |
| `pnpm test:e2e:studio` | Initial cleanup: all 75 Chromium/WebKit cases passed; database/uploads restoration verified. The updated-tooling/lookup-storage rerun also passed all 75 cases and restored its database/uploads. |
| `pnpm ci:security` | Both locked Composer trees passed. The pnpm step reported success without auditing anything; see the development dependency audit in [SECURITY.md](../SECURITY.md). It was corrected before 2.0.0. |
| Guard and runtime regression mutations | Original dead-code/boundary guards failed the new fixtures. Restoring obsolete provider-ID behavior failed both native regressions. Original lookup code failed all four storage tests; restored code passed all 13 organization reindex tests. Original CI Summary failed the new artifact requirement test. |
| `pnpm lint:workflows` | Actionlint and Zizmor passed. No new suppression was introduced. |
| Stable artifact and candidate | Published v1.5.0 ZIP checksum verified; real stable upload, publication, replacement and measurement writers created the isolated upgrade fixture. The 1.6.0 ZIP built reproducibly and passed package verification. An isolated stable-to-candidate upgrade and candidate reinstall passed; the final PR adds the pinned-runtime acceptance gate. Its live checks remain authoritative for the reviewed commit. |

The published baseline ZIP has SHA-256
`c20b683ec6161bf56dfb18ff40a83f3ecb7fb6fc07244a62ae02a57f9addcbc5`.
The artifact acceptance workflow pins these bytes. Its separate current-version
reinstall check preserves opt-in report preferences and inventory reservations;
those features did not exist in v1.5.0 and are not presented as historical data.

The code review and automated suites cover responsive manifests/publication
receipts, private storage, bounded static HTML5 ingestion, preview isolation,
revision integrity, denied authorization, cache/token validity, measurement and
failure compensation. They do not certify unrestricted executable creatives or
prove every possible whole-program reachability property.

## Production release blockers (applicable to 2.0.0)

This is a candidate qualification record, not authorization to deploy LAArtsOnline.
The actionable release-evidence checklist is [issue #388](https://github.com/TheAggressive/Aggressive-Ads/issues/388).

- Complete the manual accessibility record required by
  [the release checklist](accessibility-release-checklist.md), including real
  NVDA/Firefox and VoiceOver/Safari announcement testing. Automated axe,
  keyboard and reflow checks do not fill those rows.
- Record deployment-specific maintained runtime versions, system-cron execution,
  persistent cache/atomic counter behavior, real authorized mail receipt,
  private-storage HTTP denial, backups and a successful recovery rehearsal.
- Confirm candidate packaging, actual upgrade/artifact acceptance and all
  required CI checks at the final reviewed commit before release approval.
- Use the [runbook](runbook.md) for rollout and rollback. Uninstall is destructive
  to operational tables/history and is not a rollback operation.

No representative production soak or hosting-security assessment was performed.
Existing query/payload/load fixtures remain evidence for their documented bounds,
not a capacity guarantee for the publisher's host.

Native VAST and billing have since been implemented. Their prior feature
evidence does not satisfy current deployment qualification. External execution
continues to depend on P27, browser isolation and privacy qualification.
Follow the current [dependency order](work-tracking.md) after the security
and integrity review.
