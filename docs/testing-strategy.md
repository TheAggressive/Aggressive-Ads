# Testing strategy

## Business-operation integrity regressions

For critical multi-write workflows, put the operation contract in the relevant
domain/workflow document and test its complete outcome through its real writer
and reader. Inject selected database failures using the WordPress query filter
in the disposable database and restore the original filter and error setting
in a finally block. Assert the refusal or pending state, every required durable
effect, and recovery on retry, including absence of duplicate effects. For
financial records, assert the existence and amounts of the required postings
as well as their balance.

Use independent database connections to exercise contended advisory locks.
Sequential replays establish idempotency only. Exercise authorization changes,
failed dependent writes, terminal-state recovery and out-of-order provider
facts wherever they affect the operation. Mutate the relevant guard in an
isolated worktree and record the failing test and passing correction.

The PHPStan financial-result rule uses resolved receiver and return types
to catch standalone calls that discard a financial WP_Error result. Its
fixture tests both a discarded ledger result and propagation of the result.
Assignments, branching, and indirect effects still require code review and
failure-injection coverage.

## Prove the test works

Before a meaningful test counts as done:

1. Write it and watch it pass.
2. **Break the implementation deliberately.**
3. Watch it fail — and read the failure message, which is what someone will see at 2am.
4. Restore.
5. Watch it pass.

A test that passes for a reason unrelated to the behaviour it names is worse than no test, because it produces confidence. The most common variety is a test that asserts on a mock it configured itself.

Two have already been caught here this way, and both are worth knowing:

**The autoloader's path-traversal test** asserted null against a path where nothing existed, so `is_file()` rejected it for an unrelated reason and the test passed with the guard removed. It now aims a `..` segment at a file that genuinely exists one level up.

**The "no `wp/v2` route" test** built its own `WP_REST_Server` and scanned it. But `register_rest_route()` resolves its target through `rest_get_server()`, which returns the **global** — so routes registered during `rest_api_init` never reached the local instance, and the test scanned an empty list. It passed just as happily with `show_in_rest => true` on all five post types. Assigning `global $wp_rest_server` first took the suite from 283 assertions to 920.

The lesson both share: **assert your fixture is real before asserting on it.** That test now checks `/wp/v2/posts` is present before concluding anything from the absence of ours.

Two more came from the creative-review notification, and both are about a
*second* mechanism quietly satisfying the assertion:

**A retry test was satisfied by the receipt, not by the guard it named.** It
uploaded, decided the creative, retried, and asserted silence — but every
recipient of that retry had already been sent to, so the per-recipient receipt
suppressed it and deleting the "is this still waiting?" check changed nothing.
The fix is a recipient created *after* the announcement, who holds no receipt,
plus a control retry that must deliver. Without the control, the silence still
proves nothing.

**A `pre_wp_mail` capture returned `true` over an earlier filter's refusal.**
`pre_wp_mail` runs the whole filter chain rather than stopping at the first
non-null value, so a capture at priority 10 that ignores its `$short_circuit`
argument overrides a refusal registered at priority 5. The failure-path test
built that way was asserting that a *successfully delivered* message did not
break the upload. Model transport failure as a value the capture returns, as
`RequestNotificationTest` does, rather than as a second filter.

Two more, from the WordPress suites' own machinery rather than from a mock:

**An index named in a query plan is not an index doing work.** `EXPLAIN`'s
`key` column says which index MySQL touched, not whether it served the filter —
it will happily use one for a `GROUP BY` while scanning every row for the
`WHERE`. Rebuilding P13's `day_outcome` as `(outcome)` alone, useless for a day
range, left the plan still naming `day_outcome` and the assertion still green.
**Assert rows examined**, which caught the same sabotage at 79,996 of 79,980.

**A query-plan guard must EXPLAIN what production issued, not a copy of it.**
The natural way to assert a read is bounded is to write the SQL into the test
and `EXPLAIN` it. That test then measures the string it holds, and keeps passing
after the repository it is supposed to be watching has diverged from it —
exactly the shape of a guard that stops matching and reports success anyway.
`ReportReadScaleTest` calls the repository and explains `$wpdb->last_query`, so
there is no second copy to drift. Proven by making the date predicate
non-sargable: the values stayed correct, the plan still named `org_day`, and
rows examined went from 1,500 to 12,775.

**A fixture wound back relative to the constant it is testing always has work
to do.** A roles-upgrade test set the stored version to `Roles::VERSION - 1` and
asserted the new capability arrived. It passed with the version bump reverted,
because whatever the constant currently is, one less than it is still behind —
so the test proved the upgrader runs and never that this release asks it to. Pin
the literal previous version; then forgetting the bump fails.

**Role state survives a rolled-back transaction.** Role definitions live in an
option and a cached `WP_Roles`, so `user_can()` in a test reports whatever the
suite installed earlier rather than what the code under test grants. An
administrator-capability assertion passed with the capability removed from
`Capabilities::primitives()` entirely. Strip the capability, reinstall the roles
and assert it came back — and note that it was covering a real defect while it
was wrong.

**A gate that ships off makes a browser test green over a screen it never saw.**
Reporting defaults to off, so a spec that navigated to a reporting screen would
have found the "switched off" notice and passed every assertion it could still
make. Browser fixtures have to turn on what they intend to look at, and seed
enough for the interesting branch to render — a placement that filled every
time exercises the "every request was filled" path and proves nothing about the
table beside it.

**A mutation run that reported a survivor was running the wrong suite.** P16's
reservation rules live in `inc/Domain/` and are unit-tested; the ledger that
uses them is an integration test. The harness filtered both names through the
*integration* config, which silently printed "No tests executed!" for the unit
one — so every domain mutant was being judged only by whatever the integration
tests happened to exercise, and the one mutation no integration test could
reach was reported as surviving.

The two-PHPUnit split is the trap here: a filter that matches nothing is not an
error in either runner, and a harness that concatenates a pass from one suite
with an empty run from the other looks identical to a real pass. Run every
suite a mutated file has tests in, and treat "no tests executed" as a failure
rather than a silence.

**A guard written to catch unread keys shipped unable to see the newest one.**
`check-client-contract.mjs` grew a lane asserting that every value the server
puts on a creative is read by the browser — written because two keys had
already shipped with no reader, one of which meant no advertisement could open
in a new tab. The first version read the `return array( … )` of each payload
builder, reported "7 creative payload keys" and passed. Eight are sent:
`servable` is assigned *after* the return array, so the lane skipped precisely
the key whose class of defect it was built for, and said a confident number
while doing it.

The count is what exposed it, which is the argument for printing one. Assert
what a guard reads, not only what it concludes — and sabotage it in both
directions before trusting it: a server key with no reader must fail, and a
client reading a key the server strips must fail too.

**Then the same key shipped missing again, from the other writer.** With the
lane fixed, `servable` was written by `paid_creative()`, read by `fill.js`, and
absent from `for_slots()` — the page batch, which is the route a real page
takes: `firstFill()` asks it first and falls back per slot only when it cannot
answer. So `view.js` read `undefined`, took it for zero and returned before
starting a timer, and every placement with two live creatives and rotation
switched on showed one unchanging advertisement. Every test passed. The browser
suite passed too, because its rotation fixture puts the same slug on the page
twice and `batchableSlugs()` drops a duplicate — so all of it was testing the
fallback.

The lesson is narrower than "test both routes". A contract lane that asks
*whether a key is written* answers yes as long as one writer writes it. It has
to ask *whether every writer writes it*, and the lane now does: the keys
`paid_creative()` adds late must also be assigned in `for_slots()`. A fixture
that cannot reach a code path is not coverage of it, and "the E2E suite covers
rotation" was true and useless.

**A browser test that does not read the console is not watching the browser.**
The WebKit dialog spec passed for weeks while every single run threw
`Fetch API cannot load … due to access control checks`. It reads as a CORS
fault and was not one: the origins matched, and the same request issued by
hand from the same page came back with a real status. What actually happened
is that choosing a package advances the step by calling `requestSubmit()` from
a listener on the radio, so `submit` — and the autosave's `cancel()` with it —
fires during the *target* phase of that `change` event, and the event then
bubbles on to the form and re-arms the debounce that was just cancelled. Six
hundred milliseconds later the page is navigating and the save goes into a
document being torn down.

Two things kept it invisible. Chromium discards such a request silently, so the
only browser that says anything is the one project with no console assertion.
And the request never reaches the wire, so nothing on the network side shows
it either. The spec now collects `pageerror` and console errors and polls for
an empty list — polls, because the throw is on a timer and a single assertion
at the end of a fast run steps over it. Removing the fix reproduces three of
them.

**Two guards now exist for defects this project kept re-shipping**, both
written after an audit found five more instances in one afternoon.

`bin/ci/check-dead-code.mjs` tokenizes PHP in the shipped entry points,
`inc/` and `templates/`. It rejects public methods with no candidate member
call or named callback and reports test-only APIs for human review without
calling them production-reachable. Comments, declarations, incidental strings,
staged release trees and unrelated site files cannot supply callers. Tests
plant missing callers, test-only APIs and legitimate hook/REST callbacks.
It is a hygiene heuristic: dynamic dispatch and same-named instance methods
need type-aware review; passing it is not proof of whole-program reachability.
Schema introspection used by installer tests and the supported provider result
contract are examples where test-only use alone does not justify removal.

`ClosedVocabularyTest` refuses a declared code missing from its own `all()`.
That shipped twice: `No_Fill_Reason::SIZE_UNAVAILABLE`, where
`Decision_Metrics::buffer()` silently dropped every counter carrying it, and
`Exclusion_Reason::ELIGIBILITY_SIZE_MISMATCH`, latent only because nothing read
that list yet. **The scope selects itself** — any `inc/Domain/` class whose
`all()` returns strings is checked, so a vocabulary added tomorrow is covered
without anybody registering it, and `Transition_Table` is skipped because its
`all()` returns objects rather than because a list excuses it. A deliberate
non-member is named `LEGACY_*` at the declaration, and a second assertion
requires it to normalise into a canonical member so the prefix cannot hide a
real omission.

Both were validated by reproducing the actual defects rather than by reasoning:
the vocabulary guard was run against `all()` with `SIZE_UNAVAILABLE` and
`ELIGIBILITY_SIZE_MISMATCH` removed, and failed on each.

**The instrument that measures the tests needs a control of its own.** P16's
supply forecast was mutation-tested with a shell loop that broke a line, ran
PHPUnit, and read the result with `grep -E "^OK"`. PHPUnit colours that summary
line, so `OK` is never at its start: nothing ever matched, every mutant was
reported killed, and the two that genuinely survived were invisible. The run
looked like the strongest evidence in the change and was the weakest thing in
it.

Re-run against PHPUnit's exit code, with a **no-op control mutant that must be
reported as surviving**, it found both — one of which was a timezone test that
passed over the very behaviour it was written to pin. A mutation harness earns
the same suspicion as anything in `bin/ci/`: it is a guard, and a guard that
reports success over output it is no longer reading is worse than none, because
it is trusted. Print a count, or prove a control fails.

**"Something is focused" is not a keyboard assertion.** A spec pressed `Tab`
once from a fresh wp-admin document and checked that focus had landed inside the
screen under test. It never does: core puts a skip link, the admin bar and the
whole admin menu ahead of the content. The assertion was also weak where it
would have passed, since almost any page has something focused. Assert the
*order* — focus the first control, walk forward, name each stop — which fails on
a reordered DOM or an introduced `tabindex`.

**Breaking the code one line at a time finds what reading it cannot.** P14 was
closed out by mutating every unit it added — forty-four deliberate defects, one
at a time, each run against the suite. Ten survived, and they clustered in one
place: the `document()` seams of both CSV exports were thoroughly tested and the
`handle_export()` handlers around them were not tested at all, so the capability
check, the referer check, the module gate, the window cap and the filename
sanitisation could each be deleted with the suite still green.

Two lessons came out of it that generalise past this phase:

- **"Something called `wp_die()`" is not an authorization assertion.** A test
  that only checks the request died is satisfied by whichever guard fires first,
  so deleting the capability check changed nothing — `check_admin_referer()`
  died a line later. Capture the message and assert *which* refusal it was, and
  arrange the other guards to pass so only the one under test can speak.
- **A guard behind `exit` cannot be asserted, so it will rot.** Everything
  `Csv_Download::send()` did was unreachable, including
  `X-Content-Type-Options: nosniff` on a document whose first cell somebody else
  writes. The header map is now a separate pure method precisely so a test can
  read it.

**And the harness lied before the code did.** The first sweep reported almost
everything killed. `phpunit --filter` exits non-zero when nothing matches, so
every mutation filtered to integration-only classes looked caught while the unit
suite had simply found no tests to run. A run that executes zero tests is
inconclusive and must never count as a kill — which is the same mistake as a
guard that stops matching and reports success, one level up.

**DDL inside a test commits the transaction the test is wrapped in.**
`WP_UnitTestCase` opens a transaction in `set_up()` and rolls it back, and that
covers this plugin's tables exactly as it covers core's — until something issues
`CREATE TABLE`. MySQL commits implicitly on DDL, so a `set_up()` that calls
`parent::set_up()` and then `install_table()` opens a transaction and ends it one
line later; everything the test writes afterwards is permanent, and on a
developer machine it is permanent across *runs*.

It was diagnosed twice at cost. `RollupLineItemAttributionTest` began failing on
a local full-suite run and passing in isolation, because rows left by earlier
runs of `RollupTenancySchemaTest` (since retired) were being summed into its total — and it later
corrupted a mutation-testing run, where a red baseline makes every mutant look
caught. CI never saw either: every lane starts from a fresh database, which is
exactly what let it survive.

`tests/php/Plugin_Table_Reset.php` empties the plugin's tables before every
test, registered as a PHPUnit extension in both WordPress configs. A hook rather
than a rule, because "do not perform DDL in a test" is unenforceable — schema
and migration tests exist to do precisely that. It uses `DELETE` and never
`TRUNCATE`, since truncation is itself DDL and would commit the transaction it
is meant to protect. Measured: one row leaked per full run before it, none
after.

**A schema assertion is worthless until the table is dropped.** `dbDelta` adds
an index and never drops one, so a DDL edit that changes or removes a key leaves
the old one in place, still enforcing the old rule, and the suite passes over
the change. This was watched happening during the P12 closeout: dropping the
word UNIQUE from the conversion ledger's deduplication key produced a fully
green run, and only the *second* run — against a table built from the edited
DDL — failed the eight tests it should have. A test asserting something about an
index must first establish that the table it is reading was built from the
schema under test.

**This suite cannot prove a table was created by dropping it first.**
`WP_UnitTestCase` rewrites `CREATE TABLE` and `DROP TABLE` into their
`TEMPORARY` forms, so a repository's `drop_table()` drops nothing and
`SHOW TABLES` cannot see what the suite created. `ConversionSchemaTest` records
what does work. Call a step or an installer directly rather than through
`maybe_upgrade()`, whose option-based lock survives the transaction rollback in
the object cache and silently disables a later test's upgrade.

**A default and a decision must not look alike to the code reading them.**
`shortcode_atts()` fills every attribute nobody typed with `''`, so a boolean
rule written as "every string except *false* is true" turned every setting on
for every shortcode that configured none of them. The unit test that caught it
was the one asserting the declared shortcode defaults read back as the shipped
behaviour — the case that looks too obvious to write, because it asserts that
nothing happens.

**An equivalent mutant is a line no test can defend.** `Slot_Options` mirrored
`rest_sanitize_boolean()`'s list of false-y strings, `'false'` and `'0'`.
Deleting `'0'` killed no test, and correctly: `(bool) '0'` is already false in
PHP, so the entry could never change an answer — in this plugin's copy or in
core's. A surviving mutant is usually a missing test; sometimes, as here, it is
a line to delete, and the two are only distinguishable by asking what input
would tell them apart. Both readings were then held together by a parity test
over the whole vocabulary, so the copy cannot drift from core in silence.

**Ask the non-obvious surface the same question as the obvious one.** The block,
the shortcode and the `aggr_placement()` helper render through one method, and
only the block was ever asserted against. The shortcode and helper share a
wrapper that named its attributes by hand, so the Interactivity directives —
added to the array it is handed, much later — were dropped for those two, and
neither surface had ever filled an ad. It renders identically to a slot with no
inventory, a state the plugin has on purpose, so nothing about it read as
broken. A defect that survives in the surface nobody tests is not found by
testing the surface everybody tests more thoroughly.

**Correct markup is not working behaviour, and only the browser knows which
you have.** The no-JS slot collapse emitted the right class and the right
`<noscript><style>` rule, the browser parsed both into a genuine stylesheet, and
the empty box stayed exactly where it was: a sized slot carries `display:grid`
as an *inline* style, and an inline declaration beats every ordinary rule however
specific. Four server-side tests asserted the markup and all four passed, because
the markup was never wrong.

It took three wrong explanations to get there, and each was killed by a
measurement rather than by more thinking — a standalone probe disproved
"Playwright cannot render `<noscript>`", an image count disproved "JavaScript was
still on", and an element count disproved "the noscript content parsed as text".
**When a browser test disagrees with a server test, instrument the page before
theorising about it**; the assertion that finally located the bug was
`noscriptStyleEls=2` beside a visible element, which left inline style as the
only candidate.

**Moving code is a cheap way to find out whether it was ever tested.** Splitting
the attachment cluster out of `Creative_Repository` was a refactor with no
behaviour change, so mutating the nine methods afterwards was meant to be a
formality. Five survived. Each was reachable only through a caller whose test
asserted the *caller's* outcome, so the method's body could be deleted and
nothing anywhere failed — including a migration that could mark nothing and
report success, and the query feeding a deletion sweep, which could drop the
condition that makes it a contradiction at all.

The Media Library case is the sharpest: its screen test wrote the marker meta by
hand rather than calling the writer, so the production path that puts it there
had no coverage whatsoever. **A test that arranges the state it is checking is
testing the arrangement** — the same shape as the frequency counter that capped
nobody, one file over.

And one about where an assertion belongs: **a REST `permission_callback` answers
before the workflow does**, so a denied request never reaches the manager and
never writes the audit row the manager would write. That is intended — an
unauthenticated probe that audited every attempt would be an unbounded write
anybody could drive — but it means a denial-audit assertion belongs in a manager
test, not a route test.

**A write half and a read half that never meet will keep happening until
something reads both sources.** P15 resolved the publisher's refresh policy
into slot context — `rotate`, `rotateSeconds`, `maxRefreshes` — and unit-tested
the JSON. The store still stopped on its own `MAX_ROTATIONS`. The fill route
grew an `n` parameter that partitions page from refresh; every serving test
passed a sequence in by hand; `fillSlot` fetched the bare URL. Rotations
filed as page opportunities and the publisher's cap never reached the timer.

That is the frequency counter again, one layer out: the PHP was correct, the
JS was complete, and nothing joined them. The fixture that would have caught
the timer half — an unconfigured placement asked to rotate — was updated to
*grant* the policy so the existing assertions stayed green, which is how a
test of the default became a test of the grant.

`bin/ci/check-client-contract.mjs` (in `lint:files`) and
`ClientContractParityTest` close the naming half. They take the keys
`resolved_context()` actually emits, require a `context.KEY` reader in the
runtime client, require `fill.js` to send `n` from the sequence argument and
`view.js` to pass the incrementing counter, and refuse an E2E file that asks
`rotate:true` without calling `set_refresh_policy()` in that same file.

The behaviour half is the fill route and the browser. `DecisionServingTest`
dispatches `GET /aggr/v1/fill/{slot}?n=` and reads the rollup — a sequence
passed into `for_slug()` by hand is how the grain tests stayed green while
the client sent nothing. `rotation.spec.ts` asserts the first fills carry
`n=0` and the refetch carries `n=1`, which is the only way to see that the
store actually wrote what the route reads.

The same join applies one layer up. The column was stored correctly and
every production reader — `totals()`, `daily_outcomes()`, the fill report,
the CSV — grouped only by outcome, so a refresh became page supply on the
only surface a publisher can see. `PublisherReportTest` and
`DecisionServingTest` now read `Report_Data::fill()` after a production
write, and `rotation.js` is in the contract scan so a dead
`context.maxRefreshes` next to `MAX_ROTATIONS` fails the lane. The
publisher screen now prints page and refresh as separate figures *and*
separate reason tables: a page that filled every request used to print
"every request was filled" while the refresh no-fills sat only in the
CSV. The per-view cap is clamped at the client's hard stop on the way
in, so a REST write of 400 cannot become supply a modified browser
would request and an honest one cannot.

The policy itself had the same shape: `set_refresh_policy()` was tested and
the Placements screen never called it. A new placement resolved `rotate:true`
to off, and nothing on the form could change that. The write path is
`Placement_Manager` through the catalogue route; a test that only calls the
repository is not a test of the publisher's switch.

## Suites

| Suite | Config | Bootstrap | Needs |
|---|---|---|---|
| `unit` | `phpunit.xml.dist` | `tests/php/bootstrap-unit.php` | Nothing. No WordPress, no database |
| `integration` | `phpunit-integration.xml.dist` | `tests/php/bootstrap-wp.php` | WP test suite + MySQL |
| `security` | same | same | same |
| `rest` | same | same | same |
| `upgrade` | same | same | same |
| `multisite` | `phpunit-multisite.xml.dist` | `tests/php/bootstrap-wp.php` + `WP_TESTS_MULTISITE` | same, as a network |
| JS | `jest.config.js` | — | Node |
| E2E | `playwright.config.ts` | — | WordPress Studio locally; the WordPress floor in Compose in CI |

`pnpm ci:coverage` runs both the isolated unit suite and the single-site
WordPress suites under PCOV in the official-image container. It unions their executable `inc/`
lines, so a statement hit by either suite counts once, and enforces a 69.75%
statement floor against the measured 69.86% PCOV baseline. The exact same run
reports 70.25% under Xdebug because it marks 53 `global` declarations as hit
while PCOV does not; no tested behavior differs. The separate configs and
bootstraps remain intact: collecting the unit report in the container does not
load WordPress into that suite.

Separate PHPUnit configs because **PHPUnit allows exactly one bootstrap per configuration file**. That is the reason for the split, not preference — the unit suite must not load WordPress, and the WordPress suites must. Multisite is its own file so colliding-id tests cannot `markTestSkipped()` on the single-site lane.

## Two PHPUnits, chosen by config file

| Suite | Config | Runner | Installed by |
|---|---|---|---|
| `tests/php/Unit` | `phpunit.xml.dist` | **PHPUnit 13** — `vendor/bin/phpunit` | `composer install` |
| `Integration`, `Security`, `Rest`, `Upgrade` | `phpunit-integration.xml.dist` | **PHPUnit 9.6** — `tests/wp/vendor/bin/phpunit` | `bin/ci/install-wp-runner.sh` |
| the same, multisite | `phpunit-multisite.xml.dist` | **PHPUnit 9.6** | `bin/ci/install-wp-runner.sh` |

`bin/ci/run-wp-tests.sh` picks the binary from the config file. No caller — not
`verify.sh`, not `run-coverage.sh`, not a person typing a command — has to know
which suite sits on which major, and `pnpm test:php:unit` and
`pnpm test:php:integration` are unchanged.

### Why the WordPress suites cannot move

`WP_UnitTestCase_Base` calls `PHPUnit\Util\Test::parseTestMethodAnnotations()`
from its constructor, and PHPUnit removed `PHPUnit\Util\Test` in 10. Measured,
not assumed: `wp-phpunit/wp-phpunit` 7.1.0 on PHPUnit 12.5.33 errors on **every**
integration test before its first assertion. `yoast/phpunit-polyfills` 4.x
declaring support for PHPUnit 11 and 12 is a red herring — it covers the
assertion API, not the annotation parser core's base class reaches for.

The check for when this can be deleted is a grep, recorded in
`tests/wp/README.md`:

```bash
grep -rn "parseTestMethodAnnotations" tests/wp/vendor/wp-phpunit/
```

### Why not simply follow LAAO

The LAAO theme runs PHPUnit 13 with Brain\Monkey only, avoiding the WordPress
test suite's version ceiling by not having a WordPress test suite. This plugin
cannot, and the reason is specific: **the assertions this plugin needs are not
expressible under Brain\Monkey.**

A `map_meta_cap` test written with Brain\Monkey mocks `current_user_can()` — and then proves that the mock returns what it was told to return. The actual question is whether core's capability pipeline, with our filter attached at priority 10 taking four arguments, denies advertiser B on advertiser A's campaign. Answering it needs a real `WP_User`, a real `$wp_filter`, and real `map_meta_cap()`.

The same holds for `dbDelta` idempotence (which depends on MySQL's own type normalization), REST authorization (needs a real `WP_REST_Server` and real nonce verification), uploads (touch GD and the filesystem), and "roles survived the upgrade" (is by definition about real `wp_options` state).

So the pin was moved rather than removed. It now sits on the runner that is
actually constrained, in `tests/wp/composer.json`, instead of holding back the
suite that has no reason to be held back. The container runs the WordPress
floor and PHP 8.4 from a digest-pinned Docker Official Image, and the
matching `wp-phpunit/wp-phpunit` release supplies the Core test library. The
newest WordPress is tested by its own lane; see
[Supported versions](build-and-release.md#supported-versions). All of
this is **test-only**; no shipped code changes.

### What the unit suite gave up to move

`yoast/phpunit-polyfills` is gone from the unit suite: its `set_up()` /
`tear_down()` naming existed to bridge PHPUnit majors, and on 13 alone there is
nothing to bridge. Unit tests extend `PHPUnit\Framework\TestCase` and use
`setUp()` / `tearDown()`. Doc-comment metadata is gone too — `@dataProvider` is
now `#[DataProvider]`, because PHPUnit 13 reads attributes and no longer reads
the docblock. The WordPress suites still use the polyfills, via
`WP_UnitTestCase`, out of `tests/wp/vendor`.

## Failure policy

`failOnWarning`, `failOnRisky`, `failOnSkipped`, and `failOnIncomplete` are all `true`.

**A skipped security test is a security test that is not running.** Skips accumulate silently — one environment-conditional skip becomes six, and the suite reports green while covering less every month. If a test genuinely cannot run in an environment, that belongs in the configuration as an excluded suite, where it is visible, not as a runtime skip.

The Playwright config uses the same principle via a reporter that fails CI on any skipped spec.

## Security tests assert the wiring

Ported from Aggressive Apparel, and the most valuable convention here.

A security test that only calls the method under test proves the method is correct. It does not prove the method *runs*. A refactor that drops `add_action( 'admin_init', … )` leaves every behavioural test green and the guard entirely absent.

So security tests assert both:

```php
$this->assertNotFalse( has_action( 'admin_init', array( Admin_Guard::class, 'guard' ) ) );
$this->assertSame( 10, has_filter( 'map_meta_cap', array( Ownership::class, 'map' ) ) );
```

…and then the behaviour. Both halves, every time.

## What each suite covers

**unit** — the transition table; illegal transitions; the validator; URL and date validation; placement and package resolution; the `Portal\Request` grammar; audit value objects; the container; the autoloader; CPT argument maps and slug lengths.

**integration** — activation and reactivation idempotence; both custom tables and every declared column/index; a fresh install stamping the current schema; roles carrying exactly the declared capabilities; persistence round trips; the rewrite rule's presence; **that no `wp/v2` route exists for any of the five post types**; native publisher cache-bust; placement catalogue create/edit with common and custom sizes, unique slugs, deactivate, house MIME/URL refusals, audit, and nonce enforcement; ending-soon receipt suppression and open-ended exclusion; private-file retention after ninety days with record retention.

`DeliveryScaleTest` is the database-backed performance regression: 1,000 real
live campaigns/creatives, complete eligibility, and cold/warm/token query
budgets. `TrackingDurabilityTest` proves closed-day rollup repair is exact and
idempotent and retention deletes are bounded. Measured baselines and the
reporting command live in [delivery-performance.md](delivery-performance.md).

The measurement suites (P10–P12) are where most of the integration weight now
sits, and they are grouped by what would break rather than by class.
`ConversionLedgerTest` owns the deduplication guarantee: it asserts the unique
key is actually `UNIQUE` rather than merely present, that a duplicate is refused
when the competing row was written by a process this one knows nothing about,
and that the write path issues one statement — a read before the insert would
pass every sequential test and lose the race. `ConversionAttributionTest` and
`ConversionRulesTest` are pure, and carry the window boundaries and the closed
set of refusal reasons. `ConversionRecorderTest` is the one that goes through
the production path end to end, including the projection and its exact
reconcile, and the assertions that a refusal costs no ledger read.
`ConversionRoutesTest` and `ServerConversionRoutesTest` prove the two ingestion
routes attribute identically while differing in exactly one respect — the
browser route has no value parameter to hand — and that their refusals are
indistinguishable from one another. `ConversionMetricsTest` pins the refusal
counters to a single buffered write on `shutdown`, because the cheapest refusal
is the one an attacker repeats.

`viewability.spec.ts` is the browser half of P11: a real advertisement entering
a real viewport, asserting the beacon's *response* rather than the request,
since a 204 is returned only once the row is written.

**security** — the closed REST inventory and default-deny contract; the explicit public `admin-post` allowlist; every IDOR surface in [threat-model.md](threat-model.md) with a Phase-1 endpoint; advertiser A denied on B's campaign **and a co-member of A's org allowed** (the case that proves ownership is org-scoped rather than accidentally author-scoped); deleted objects mapping to `do_not_allow`; nonce-missing and nonce-forged raising `WPDieException`; revoked portal access closing every owner organization mutation without side effects; signup non-enumeration, anonymous rate limiting, unprivileged-before-ownership ordering and mail-failure rollback; private canonical organization matching, no duplicate tenant, pending users without portal capability, owner-only pending emails, cross-tenant approval denial, email-bound and single-use invitation consumption; owner-scoped member removal with the last-owner guard, cross-tenant removal denial, and advertiser-role cleanup that preserves unrelated WordPress roles; ownership transfer only to an existing member, with cross-tenant denial and former-owner demotion to member; organization rename with destination `active_key` reservation, cross-tenant denial, and exact identity collision refusal; staff organization suspend/reactivate requiring `aggr_manage_orgs`, with advertiser denial and audited read-back; portal-owned email change with HMAC token, single-use confirm, taken-address suppression, and details-save still unable to set email/role; portal-only setup and recovery URLs, core reset-key validation, minimum password policy and single-use consumption; the advertiser holding none of `upload_files` / `edit_posts` / `unfiltered_html`; no `wp_ajax_*aggr*` action of the plugin's own registered, with a planted handler proving the scan can see one. The completed audit is [authorization-failure-review.md](authorization-failure-review.md).

**rest** — every route's permission callback, schema validation, sanitization, and the 404-not-403 rule.

**upgrade** — migration ordering above the baseline, refusing data older than it, idempotence, the concurrency lock, and stale-lock recovery.

**multisite** — two blogs, colliding post ids, a fill token from site A rejected
on site B, fill-cache isolation, org membership invisible across sites,
`wp_initialize_site` installing only when network-active, and plugin tables
dropped on `wp_uninitialize_site`. Loaded only under `phpunit-multisite.xml.dist`.

**JS** — the pure logic layer only. `helpers.ts` / future `logic.ts` import
nothing from `@wordpress/interactivity`, so Jest exercises them without mocking
the runtime. Hand-authored sources live under `src/interactivity/` and
`src/blocks/`; compiled output under `dist/`. Do not add runtime-mocked
Interactivity unit tests.
No snapshot tests: a snapshot asserts that output has not changed, which is not
the same as asserting it is correct, and the usual response to a failing
snapshot is to update it.

**E2E** — real browser flows against real WordPress. The portal smoke test under Twenty Twenty-Five is the single test that proves the zero-theme-dependency claim; everything else in [architecture.md](architecture.md) about theme independence is a convention, and this is the enforcement.

The campaign browser spec signs in through core, creates a fresh draft, selects
a real seeded package, uploads a generated exact-size PNG through the native
multipart form, schedules, reviews, submits, and reloads the locked result. It
also proves the skip link, step-heading focus after each wizard navigation,
authenticated private preview, dialog keyboard (open, Tab trap, Escape,
focus restore) for preview/remove/replace, non-clickable review
destination, axe conformance on each wizard step plus open overlays, and that
the active Twenty Twenty-Five block theme does not wrap the standalone portal.
The placements browser spec signs in as an administrator, opens the capability-
gated wp-admin Placements screen, creates a custom-size placement, and scans
pre- and post-write states with axe.

Global setup seeds and resets deterministic data; teardown deletes the campaign,
its private bytes, and the inventory fixtures. It also hard-flushes
Apache rewrite rules so a rebuilt container cannot turn a stale `.htaccess` file
into a misleading portal failure. Chromium runs with one worker because the
WordPress site is shared mutable state, and retries are zero so a flaky gate
cannot hide.

CI splits the suite by spec file across three runners (`AGGR_E2E_SHARD`,
`current/total`, read by `playwright.config.ts`). Each shard starts its own
WordPress and runs global setup, so the one-worker rule holds per site and no
two tests ever share one. A spec therefore must not depend on data an earlier
spec file left behind: it gets the global-setup state and nothing else. A failing
shard does not cancel the others. Locally the variable is unset and the whole
suite runs.

## Accessibility testing

`@axe-core/playwright`, scoped to the `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, and `wcag22aa` tags. Best-practice rules are excluded deliberately — they are advice, and mixing advice with conformance means the conformance signal gets muted the first time someone needs to ship.

Automated scanning catches roughly a third of real accessibility problems. Keyboard-only traversal, focus order, and screen-reader announcement quality are asserted explicitly per-flow, and manual testing supplements both. See [accessibility.md](accessibility.md).

The main mutable flow remains one-worker Chromium. Separate read-focused
projects exercise 320 CSS-pixel reflow and the custom dialog's focus/inert
contract in WebKit, without replaying account-creation fixtures that are
deliberately single-use.

## Running

```bash
pnpm test:php:unit            # fast, no database
pnpm env:start                # the WordPress floor + MySQL 8.4 at localhost:9960
pnpm test:php:integration     # real WordPress + isolated test database
pnpm test:php:multisite       # real multisite bootstrap
pnpm test:php:integration --testsuite security  # only the security suite
pnpm test:js
pnpm test:e2e:browsers        # install browsers; what pnpm qa runs
pnpm test:e2e:install         # the same, plus system libraries (needs sudo; what CI runs)
pnpm test:e2e                 # needs env:start; setup seeds its own data
pnpm test:php:native          # the WP suites on local MySQL; no Docker, no sudo
pnpm db:local stop            # stop that MySQL (also: start|status|destroy)
pnpm test:e2e:studio          # starts/discovers Studio and runs the same browser specs
pnpm qa:fast                  # Docker-free code quality, build and unit checks
pnpm qa:local                 # qa:fast + the Studio browser workflow
pnpm ci:verify                # everything, serially, as CI would
pnpm qa:fresh                 # recreate containers/database, then run all gates
```

The Studio plugin directory must resolve to this checkout; a symlink is the
normal arrangement. `qa:local` discovers that site automatically, or accepts
`AGGR_STUDIO_PATH=/path/to/site` when more than one site matches. The base URL
is whatever `studio site list` reports for that site; `AGGR_STUDIO_URL` overrides
it, and a site Studio gives no URL for is refused rather than guessed at.

The site must be one made for the suite: `pnpm e2e:site` creates
`~/Studio/aggr-e2e`, links this checkout into it, and marks it disposable with
an option in its own database, and the runner refuses any site without that
mark. It used to be enough to drop `.aggr-e2e-site` in a site's root or export
`AGGR_STUDIO_E2E_ALLOW=1`, and that is how the suite seeded about two hundred
campaigns into a working site — forty of them into a real organization, through
a spec that picked "the first advertiser" — and reset its admin password. When
both a working site and the disposable one serve the checkout, the runner picks
the one carrying `.aggr-e2e-disposable`, which only `e2e:site` writes.

The runner does not trust the suite to clean up after itself; it puts the site
back as a whole. Before Playwright starts, `bin/local/e2e-snapshot.mjs` copies
the site's SQLite database through SQLite's backup API and lists every file
under `wp-content/uploads`; when the run ends, pass or fail, it copies the
database back and deletes every upload the list does not name. The reset
passwords, the switched theme and permalinks, and every fixture row go with it.
The snapshot sits in the site at `.aggr-e2e-snapshot/` and is removed only by a
restore that worked: a run that dies leaves it, the next run restores from it
before taking its own, and `take` refuses to overwrite one, so a dead run's
leftovers never become a baseline. A failed restore turns a passing run red.

A snapshot alone cannot tell a crashed run from one still going, and reading a
live run's snapshot as a crash would restore the site under it mid-test. So a
run also holds a lock, `.aggr-e2e-lock`, naming its runner by pid and by that
process's start time — a pid alone is reused — and a second run is refused while
the holder lives. A dead holder's lock is taken over by exactly one claimant;
`bin/local/e2e-lock.test.mjs` races eight real processes for it to prove that,
and caught the first design letting two win. The site is stopped before every
restore, so nothing the run started can write after the database is put back.

Per-spec cleanup is what this replaced. Seeds that rebuilt a campaign deleted
the post alone and stranded a creative per run — 476 of them on the working
site — and a run that died never reached its cleanup at all. Those seeds still
delete through `tests/e2e/fixture-campaign.php`, which takes the creatives and
their private files with it, so a run's own state stays coherent; but whether
the site comes back clean no longer depends on every spec remembering.
`pnpm e2e:clean <site>` removes what a site collected before snapshots, after
backing it up.

The site is left running after a run only if it was running before, and
`e2e:site` stops the one it creates, so the suite's site is up only while the
suite is.

`home` and `siteurl` are deliberately not restored. They are set from whatever
`studio site list` reports and left there, because the value a restore would put
back is not knowably right: Studio assigns the port and can reassign it. The site
this was built against stored `https://laartsonline.local`, which resolved to
127.0.0.1 with nothing listening on 443 — so the old behaviour made the site
reachable for the length of a test run and unreachable again afterwards, and
reported that as a clean restore.

Following Studio is safe rather than merely convenient: a custom hostname for a
Studio site is configured in Studio, so `studio site list` reports it and the
next run picks it up. There is no arrangement where the correct address is one
Studio does not know about, which is why nothing here is a literal.
`AGGR_STUDIO_URL` remains only as the narrow fallback for a site Studio reports
no URL for at all.

The PHP integration suite does not run against Studio's SQLite database because
its schema and `dbDelta` assertions are specifically MySQL behavior.

### The native runner

`pnpm test:php:native` runs the same integration and multisite suites on this
host — no Docker and no sudo. `bin/local/mysql.sh` initializes a private datadir
under `.cache/ci/mysql` and listens on port 13306, so a masked or running system
`mysql.service` is neither required nor disturbed; `bin/local/wp-core.sh` fetches
the WordPress release `compose.yml` pins and refuses to proceed if the two ever
drift apart.

`tests/wp-tests-config.php` is one file for both runners: every value defaults to
the Compose stack, and the native runner overrides `AGGR_TESTS_*`. Two copies of
a database configuration is how two runners start testing different things.

`bin/ci/run-wp-tests.sh` branches on `AGGR_TESTS_RUNNER` (default `docker`) but
shares the JUnit-report verification, because that is the half that catches a
suite dying mid-run.

**This is a feedback loop, not a CI substitute.** CI pins MySQL 8.4 and PHP 8.4;
the native runner uses whatever the host has, and prints both versions at the end
of every run so a local-vs-CI disagreement costs a glance rather than an
afternoon. The schema and `dbDelta` assertions are the ones that can legitimately
differ. `pnpm qa` against the Compose stack remains the contract for declaring a
change finished.

One requirement is not obvious: the checkout must sit inside a directory that
looks like a plugins directory. The multisite suite calls
`activate_plugin( plugin_basename( AGGR_PLUGIN_FILE ) )`, and `plugin_basename()`
resolves a path only by stripping `WP_PLUGIN_DIR` — the bootstrap loads this
plugin straight from the checkout rather than through
`wp_register_plugin_realpath()`, so a symlink into `wp-content/plugins` does not
help and five tests die with "Plugin file does not exist".

Native VAST profile coverage lives in `VastDocumentTest`, `VideoContainerTest`,
`NativeVideoTest`, `NativeVideoSiteTest` and the shared `native-video-cases.ts`
Chromium/WebKit flow. Original synthetic MP4/WebM fixtures and generation
provenance are checked in; FFmpeg is not a test/runtime dependency. Workflow
cases use real source/publication writers, actual 20 MiB bytes, failure/retry,
competing source writers and an independent database publication claim. Browser
cases import/review/publish instead of seeding readiness. Their no-external-call
assertion covers the tested native flow, not arbitrary script isolation or a
hosting-security assessment. Manual AT/deployment evidence remains separate.

`bulk-notes.test.ts` exercises the actual persisted-note writer and both module
entry points with upload evaluated before save. The notice renderer owns
consumption only after its listener is registered, so asynchronous entry-module
order cannot lose a bulk-upload refusal/unused-file notice. The regression failed
before moving the reader from upload to save; its browser assertion stays intact.
