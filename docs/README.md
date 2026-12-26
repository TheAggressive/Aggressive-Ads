# Aggressive Ads — documentation

The plugin owns the advertising campaign workflow and is the source of truth
for which creative fills each slot. The host theme owns site presentation and
must embed `aggr/ad-slot` (or the PHP helper / shortcode). Those boundaries
hold throughout this codebase, and most of what follows exists to keep them
from eroding.

## Reading order

New contributors should read these in order. Each assumes the previous.

1. [architecture.md](architecture.md) — the layers, and the rules that keep them apart
2. [domain-model.md](domain-model.md) — the five entities, their storage, their invariants
3. [campaign-workflow.md](campaign-workflow.md) — the state machine every status write goes through
4. [roles-and-capabilities.md](roles-and-capabilities.md) — who may do what, and why ownership is org-scoped

Then, as needed:

| Doc | Covers |
|---|---|
| [data-schema.md](data-schema.md) | Audit table DDL, option inventory, migration contract |
| [portal-routing-and-ui.md](portal-routing-and-ui.md) | URL grammar, auth gate, template hierarchy, theme independence |
| [interactivity-stores.md](interactivity-stores.md) | Interactivity API conventions and the script-module i18n gap |
| [rest-api.md](rest-api.md) | Route table, auth model, the 404-not-403 rule |
| [notifications.md](notifications.md) | Capability-driven recipients, private fan-out, deduplication and failure policy |
| [personal-data.md](personal-data.md) | What is stored about people, and what export and erasure do with each record |
| [threat-model.md](threat-model.md) | Attack surfaces, mitigations, and the test proving each |
| [authorization-failure-review.md](authorization-failure-review.md) | Phase 11 authorization and failure-state audit, findings and executable evidence |
| [load-and-soak-testing.md](load-and-soak-testing.md) | Phase 11 HTTP capacity criteria, environment contract and durability evidence |
| [delivery-performance.md](delivery-performance.md) | The 1,000-campaign serving target, query budgets and the operations that keep fills fast |
| [testing-strategy.md](testing-strategy.md) | Five suites, two PHPUnit configs, and why |
| [build-and-release.md](build-and-release.md) | CI lanes, packaging policy, semantic-release |
| [pull-request-automation.md](pull-request-automation.md) | Which pull requests handle themselves and which say they need a person |
| [release-readiness.md](release-readiness.md) | Stabilization findings, candidate evidence and outstanding deployment qualification |
| [accessibility-release-checklist.md](accessibility-release-checklist.md) | The per-release manual screen-reader record that automated axe runs do not replace |
| [accessibility.md](accessibility.md) | WCAG target, dialog contract, creative alt text |
| [i18n.md](i18n.md) | Text domain, POT drift gate, the plugin-vs-theme `.mo` naming trap |
| [known-issues.md](known-issues.md) | Live list of things that are true and annoying |
| [open-work.md](open-work.md) | Work that is started, understood, and not done |
| [administration.md](administration.md) | Running the plugin: screens, capabilities, scheduled work, Site Health, uninstall |
| [admin-ui.md](admin-ui.md) | Staff screens: inventory, the design contract every screen follows, and the modernization slices |
| [runbook.md](runbook.md) | Deploying to production, verifying each step, and rolling back |
| [roadmap.md](roadmap.md) | Phases 1–11 (what already shipped vs remaining product) |
| [work-tracking.md](work-tracking.md) | Issue hierarchy, dependencies and execution order |
| [platform-implementation-progress.md](platform-implementation-progress.md) | The platform sequence beyond the roadmap, and what exists today |
| [platform-phase-definition-template.md](platform-phase-definition-template.md) | Required structure for implementation-ready phase definitions and exit evidence |
| [platform-p0-baseline.md](platform-p0-baseline.md) | Platform regression matrix, executed quality baseline and P0 exit evidence |
| [platform-p1-line-item-closeout.md](platform-p1-line-item-closeout.md) | Remaining P1 correctness, migration and evidence required for completion |
| [platform-p2-creative-model.md](platform-p2-creative-model.md) | P2 creative asset, revision, assignment, migration and enterprise exit contract |
| [platform-p3-decision-engine.md](platform-p3-decision-engine.md) | Decision pipeline, eligibility, creative selection, competition and serving |
| [platform-p4-exact-scheduling.md](platform-p4-exact-scheduling.md) | Serve-time scheduling, dayparting evaluation and timezone-aware precision |
| [platform-p5-priority-weight-sov.md](platform-p5-priority-weight-sov.md) | Configurable priority tiers, weight-driven rotation and share of voice |
| [platform-p6-delivery-goals-pacing.md](platform-p6-delivery-goals-pacing.md) | Goal-driven delivery, daily and lifetime caps and pacing distribution |
| [platform-p7-page-level-batch-decisions.md](platform-p7-page-level-batch-decisions.md) | Batch decisions endpoint, competitive separation and deduplication; roadblocks are not built |
| [platform-p8-targeting-rule-engine.md](platform-p8-targeting-rule-engine.md) | Declarative targeting rules, dimension support and pure evaluation |
| [platform-p9-frequency-capping.md](platform-p9-frequency-capping.md) | Privacy-respecting frequency capping across session, hourly and daily windows |
| [platform-p10-measurement-model.md](platform-p10-measurement-model.md) | Canonical lifecycle, fill and no_fill reasons, legacy impression normalization |
| [platform-p11-viewability.md](platform-p11-viewability.md) | Viewability measurement, IntersectionObserver, fifty-percent one-second threshold |
| [platform-p12-conversion-tracking.md](platform-p12-conversion-tracking.md) | Conversion definitions, browser and server ingestion, click-through attribution |
| [platform-p13-event-analytics-schema.md](platform-p13-event-analytics-schema.md) | Event storage versioning, request and fill recording, bounded projections |
| [platform-p14-reporting.md](platform-p14-reporting.md) | Report periods, ranged queries, fill reasons and freshness awareness |
| [platform-p15-inventory-management.md](platform-p15-inventory-management.md) | Inventory grain, page and refresh tracking, placement groups and categories |
| [platform-p16-forecasting-reservations.md](platform-p16-forecasting-reservations.md) | Forecasts, oversold placements and staff-managed reservations |
| [platform-p17-creative-experience.md](platform-p17-creative-experience.md) | Variant management, review history, per-creative measurement and preview |
| [platform-p18-rich-creative-types.md](platform-p18-rich-creative-types.md) | Creative formats beyond images: HTML5, video, publication evidence and preview isolation |
| [platform-p19-billing-domain.md](platform-p19-billing-domain.md) | Billing terms, orders, the append-only ledger, Stripe invoices, payments, credits and refunds |
| [platform-p20-publisher-workflow.md](platform-p20-publisher-workflow.md) | Campaign messages, account owners, bulk actions, renewals, under-delivery and make-goods |
| [platform-proposals.md](platform-proposals.md) | Proposals, quotes and insertion orders (#282): versions, discount approval, locked conversion |
| [platform-opportunities.md](platform-opportunities.md) | Renewal and sales suggestions for staff (#284): the rules, their facts and dismissal |
| [platform-sales-dashboard.md](platform-sales-dashboard.md) | The staff sales dashboard (#283): what each figure reads, the site's months, and who sees which part |
| [platform-codes.md](platform-codes.md) | Discount and prepaid codes: their limits, how a price is decided, when a use counts, and why a prepaid campaign is not billed |
| [advertiser-inventory-storefront.md](advertiser-inventory-storefront.md) | The portal's Inventory screen: availability, campaign requests and *Ask for a quote* |
| [scheduled-advertiser-reports.md](scheduled-advertiser-reports.md) | Weekly and monthly report emails members opt into |
| [campaign-report-summaries.md](campaign-report-summaries.md) | Campaign goals in the dashboard and report emails |
| [platform-serving-contract.md](platform-serving-contract.md) | Shared decisioning, privacy, performance and exit contract for P3–P9 |
| [platform-measurement-contract.md](platform-measurement-contract.md) | Shared event, attribution, analytics and reporting contract for P10–P14 |
| [platform-inventory-commerce-contract.md](platform-inventory-commerce-contract.md) | Shared inventory, forecasting, creative-format, billing and workflow contract for P15–P20 |
| [platform-api-privacy-contract.md](platform-api-privacy-contract.md) | Shared RBAC, API, webhook, provider, consent and traffic-quality contract for P21–P28 |
| [platform-scale-assurance-contract.md](platform-scale-assurance-contract.md) | Shared scale, ingestion, observability, performance, accessibility and intelligence contract for P29–P34 |
| [suite-roadmap.md](suite-roadmap.md) | Aggressive Ads suite: identity, admin shell, native delivery, cache, tracking |

## Conventions

Comments explain *why*, not *what*. A comment restating the line below it is noise; a comment recording the incident that made the line necessary is the most valuable thing in the file.

The same applies here. If a doc tells you a rule, it should tell you what goes wrong when the rule is broken.
