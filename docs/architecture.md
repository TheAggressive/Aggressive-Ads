# Architecture

## The shape

```
aggressive-ads.php        constants, guards, autoloader require
        ↓
inc/class-autoloader.php          Aggressive\Ads\X\Y_Z → inc/X/class-y-z.php
        ↓
inc/class-plugin.php              composition root (boot + init order)
        ↓
inc/class-service-registrar.php   factory closures — instantiates nothing
        ↓
inc/class-service-container.php   lazy singletons, no reflection
        ↓
init_services()                   explicit, ordered ->init() calls
```

The root plugin file does four things: declare the header, define constants, guard the PHP/WP floor, and hand off. If it ever grows a fifth responsibility, that responsibility belongs in a service.

`register_services()` and `init_services()` are deliberately separate. Registering a service must never cause application behaviour — a factory closure is stored, nothing runs. Behaviour begins only when `init_services()` calls `->init()`, in an order `Plugin` makes visible. Adding a service costs two greppable edits: one `register()` in `Service_Registrar` and, when the class implements `Service`, one entry in `Plugin::service_init_order()`. `ServiceInitOrderTest` fails when either edit is made without the other: a registered `Service` nobody starts builds, injects and answers calls normally while its hooks never attach. There is no autowiring magic to reverse-engineer at 2am.

## Layers

| Layer | Directory | May call |
|---|---|---|
| Domain | `inc/Domain/` | Nothing. Pure PHP value objects and rules. **No WordPress functions at all.** |
| Repository | `inc/Repository/` | `WP_Query`, `get_post_meta`, `$wpdb`, and the rest of the WP data API |
| Workflow | `inc/Workflow/` | Domain + Repository |
| Security | `inc/Security/` | Repository, plus the capability API |
| Integration | `inc/Integration/Native/` | Domain + Workflow (fill cache). No third-party plugin. |
| Delivery | `inc/REST/`, `inc/Portal/`, `inc/Admin/` | Workflow + Security + Repository query interfaces. |
| Core / Install / Support | `inc/Core/`, `inc/Install/`, `inc/Support/` | Infrastructure; wired at bootstrap |

Two rules carry most of the weight:

**A meta key belongs with the record, not with one of its readers.**
`Creative_Repository` has been split twice — the replacement lifecycle into
`Creative_Revision_Repository`, the Media Library cluster into
`Creative_Attachment_Repository` — and both times the meta-key constants stayed
behind. A key is read by more than its writer: `META_ATTACHMENT_ID` is queried by
the assignment repository and `META_IS_CREATIVE` by the Media Library screen. The
dependency then runs one way and is stated in the class that holds it, so a split
never produces a cycle.

**`inc/Repository/` is the only place data access appears.** `WP_Query`, `get_posts()`, `get_post_meta()`, `update_post_meta()`, and `$wpdb` do not appear anywhere else in `inc/`. Enforced by `bin/ci/check-repository-boundary.sh`, which fails the build on a violation.

Delivery presenters and controllers may depend on repositories to assemble
authorized read models; they still never call WordPress persistence functions
directly. Business operations with lifecycle effects go through Workflow, so a
screen cannot replace the campaign state machine with a convenient repository
status write.

**AdSanity identifiers appear nowhere in `inc/` or `templates/`.** The strings `'ad-group'`, `ADSANITY_EOL`, and every former AdSanity meta key (`_url`, `_size`, `_start_date`, …) fail the build. Enforced by the same script.

Campaign composition resolves `Ad_Provider_Interface`, never a concrete class. The interface exposes publication/reconciliation and the delivery lifecycle effects the transition table needs. The native publisher busts fill cache and returns success; there is no downstream ad CPT.

**There is no AdSanity adapter, so there is no repository-rule exemption for one.** Data access stays in `inc/Repository/`.

**`inc/Domain/` calls no WordPress function.** Enforced by the same script.

The domain layer's "no WordPress at all" rule buys something narrower but real: the campaign rules — is this transition legal, is this creative valid for this placement, is this date range sane — are testable in milliseconds with no database and no bootstrap. That is what makes it affordable to test them exhaustively.

That is not a figure of speech. `TransitionTableTest` checks **all 121 status pairs**, not the handful anyone remembers, without loading WordPress or opening a database connection. One `get_option()` in `inc/Domain/` and that property is gone: the exhaustive test becomes an integration test, and an integration test is not something anyone runs on every save.

## Dependency direction

```
WordPress
    ↓
Aggressive Ads
```

Separately, and only in this direction:

```
LAAO theme  →  may restyle the portal via CSS custom properties
```

The portal never calls a theme class, never requires a theme file, and never assumes a theme's markup or CSS variables exist. It must run under Twenty Twenty-Five with no visual or functional degradation beyond the absence of site chrome.

This is not an aspiration maintained by discipline. `tests/e2e/campaign-wizard.spec.ts` switches the active theme to Twenty Twenty-Five, logs in, loads the portal, and runs axe. A theme dependency introduced by accident fails that test.

## Serialising a critical section

Repositories take MySQL advisory locks — `Campaign_Repository` around a
lifecycle transition, `Creative_Revision_Repository` around a revision write,
`Rate_Limit_Repository` when no persistent object cache offers an atomic
increment, `Reservation_Repository` around capacity, `Invoice_Repository` around
provider reads and financial projections, and `Proposal_Repository` around
conversion. The campaign lock also serializes reservations and edits. This is
the plugin's cross-request serialisation primitive.

Use it to keep a business check and the write it authorizes together.
Locks are per site and entity, taken in a consistent order. Financial workers
hold the invoice lock across the provider read and local projection, with no
database transaction enclosing a network request.

**Never on the fill path.** Delivery runs at hundreds of requests per second
against the same handful of placements, and a lock there would convert
concurrency into a queue. The rate limiter is the deliberate exception and
proves the rule: it uses the lock only when the object cache cannot offer an
atomic increment, and `docs/delivery-performance.md` lists a persistent cache
as a production requirement partly for that reason.

**Prefer a database constraint where one can express the rule.** A unique key
needs no lock, cannot be forgotten, and holds against clients that never read
this document — which is why forecast versions are guarded by a unique key
rather than by the lock that guards reservation capacity. A lock is for rules a
constraint cannot state, such as a sum across rows compared against a figure
computed elsewhere.

**What not to reach for instead.** `INSERT … SELECT` with the condition in a
`WHERE` reads as atomic and is not: under `REPEATABLE READ` two concurrent
statements see the same snapshot, both find the condition satisfied, and both
insert. That failure is silent, appears only under load, and is exactly the
shape of bug this section exists to prevent.

Lock names are scoped to `get_current_blog_id()`. A multisite network's tenants
share one MySQL server, so an unscoped name lets one site's booking block
another's.

## Public pages without a theme embed

Native fill only runs where the theme (or an editor) places `aggr/ad-slot`,
the PHP helper, or the shortcode. A publisher must place those embeds in the
active theme or page content before ads can appear. This is a deployment
requirement outside plugin approval, Placements and lifecycle reconciliation.

Staff create placements in Advertising → Placements: a common IAB size or
custom width × height, stored as `{width}x{height}` with ASCII `x`. Size is
not identity — two slots may share 728×90. There is no delete: deactivate,
same as packages. The Block Editor block is authored under `src/blocks/`
(same layout as the LAAO theme) and styled with core block `supports`.

The hot read model remains authoritative posts/meta rather than a second
eventually-consistent delivery table. `Delivery_Repository` resolves a
placement with two bounded, index-led reads and validates a consumed token by
its exact creative/campaign/placement tuple. `Fill_Cache` stores a compact id
vector plus individual creative payloads. Capacity measurements and production
requirements live in [delivery-performance.md](delivery-performance.md).

## Stylesheets

`bin/ci/check-styles.mjs` compares the two sides that a CSS linter cannot see at
once: every `aggr-*` class named in a `class=` or `className=` attribute must
resolve to a selector in `src/styles/`, and every `var(--aggr-*)` read without a
fallback must resolve to a declaration.

It exists because the stylesheets had no equivalent of the boundary guards that
protect `inc/`, and it showed. `aggr-linkbutton` was written into two components
and defined nowhere, so the browser drew its default button — a grey box around
a campaign name — while PHPCS, Stylelint, axe and the whole test suite stayed
green. Stylelint reads the stylesheet in isolation and cannot know what the
markup asks for; nothing else was looking at all.

Names built at runtime are matched as prefixes, so `aggr-pill--${status}` needs
only that something starting `aggr-pill--` exists — which status maps to which
modifier is the server's business. **Behaviour hooks are data attributes, not
classes**: `data-aggr-autosave`, `data-aggr-review-content`. A class with no
rule behind it is indistinguishable from a class whose rule was forgotten, which
is the whole thing this guard is looking for.

What it does not check is whether a token *resolves where it is used*. Every
`--aggr-*` is declared on `.aggr-portal`, the front end puts that class on
`<body>` and wp-admin does not, so a dialog rendered outside that scope resolves
every token to nothing — a transparent panel rather than a degraded one. That
failure is a scope question rather than an existence one, and it is caught by
looking at the screen.

## Admin screens ship their rows with the page

Every React screen under Advertising mounts on a `data-aggr-*` attribute
carrying its own data — `data-aggr-review`, `data-aggr-packages`,
`data-aggr-inventory`, `data-aggr-settings`, `data-aggr-organizations`,
`data-aggr-conversions`. The bundle parses that and renders. It does **not**
fetch its first screenful.

The reason is ordering rather than bytes. A screen that fetches on mount cannot
paint until the bundle has downloaded, parsed, mounted and then completed a
round trip — and the server assembled those rows anyway, while rendering the
markup the bundle is mounting into. The wait buys nothing and is paid on every
navigation between submenus. Conversions was the exception until it was not: it
rendered a `<Spinner />` over rows already in memory on the server, on the
screen that also loads the DataViews bundle first and so had the least budget
to spare.

Two rules make this safe to repeat:

- **Seed through the same code that answers the route.** `Conversions_Screen`
  calls `Conversion_Definitions_Controller::index()` rather than shaping rows
  itself, so the first paint and a post-write refetch cannot disagree. The
  credential list is the one that proves why: its rows carry an organization
  name and three timestamps formatted in the site's timezone, and a second copy
  built for the first paint would be a second place the date format is decided.
- **A write still refetches.** Seeding is the first paint, not a replacement for
  the routes, and nothing here caches across a navigation.

`ConversionsScreenTest` asserts the payload equals the controller's response;
`conversions-first-paint.spec.ts` asserts the browser asks for nothing on the
way in. Both are needed — a reinstated `useEffect` passes every PHP assertion in
the suite.

## File size

`bin/check-file-length.sh` warns above 800 lines and fails above 1000, with no allowlist. The remedy is always to split by responsibility. Raising the threshold is not an option, because the threshold is not the point — a 1200-line class is telling you it has more than one job, and the number is just how you found out.
