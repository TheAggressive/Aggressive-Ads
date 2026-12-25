# Staff admin UI

How the screens under **Advertising** in wp-admin are built, what they must look
like, and what is still uneven. The advertiser portal has its own document,
[portal-routing-and-ui.md](portal-routing-and-ui.md). Who can open which screen
is in [administration.md](administration.md) and
[roles-and-capabilities.md](roles-and-capabilities.md).

The portal and the staff screens are two surfaces of one product. The staff
screens carry the portal's identity: its soft white canvas, graphite primary
colour, Archivo headings, monospaced labels, stat tiles and status pills. They
carry it inside wp-admin's own chrome. The admin bar, the sidebar, notices,
routing and every control's behaviour stay WordPress's.

**This reverses an earlier decision, twice over.** The first staff screens used
the portal's old warm palette and read as a plugin bolted into the admin, so the
tokens were switched to core's palette. That made seven screens
indistinguishable from any other wp-admin page, and the publisher's verdict was
"boring". The portal has since moved to graphite and Signal orange, which sit
beside wp-admin's dark sidebar without fighting it, so the staff screens now use
the same palette.

## The screens

Fourteen submenus, in the order they appear in the sidebar. Every one is gated by
its own capability. The order is `Menu::SCREENS`, grouped by the work as each
header's eyebrow names it: the campaigns waiting on a decision, the inventory
that is sold, who buys it, how it performed, then setup. The sidebar is sorted
to it after every screen registers, and the parent's landing redirect reads the
same list; `MenuOrderTest` holds both. The umbrella issue tracks the work (see
[Implementation slices](#implementation-slices)).

| Menu | Slug | Capability | Primary job | Rendered by | Change needed |
|---|---|---|---|---|---|
| Review | `aggr-review` | `aggr_review_campaigns` | Clear the queue: approve, reject, pause, resume and cancel campaigns, decide on advertiser requests, and see or release a campaign awaiting payment | `Review_Screen` → `src/admin/review/` (React, portal design system via `admin.css`) | Structural |
| Under-delivery | `aggr-shortfalls` | `aggr_review_campaigns` | Resolve campaigns behind on, or short of, their delivery goal: make good, credit or waive | `Shortfall_Screen` → `src/admin/shortfalls/` (DataViews + modals) | — |
| Opportunities | `aggr-opportunities` | `aggr_review_campaigns` | See what is worth following up and why, then go to the screen that does it; dismiss a suggestion | `Sales_Opportunity_Screen` → `src/admin/opportunities/` (DataViews + one modal) | — |
| Proposals | `aggr-proposals` | `aggr_review_campaigns` | Draft, price and send offers; see what each accepted one became and print its insertion order. Discount approval for `aggr_manage_billing` | `Proposal_Screen` → `src/admin/proposals/` (DataViews + one-proposal editor); the insertion order is PHP | — |
| Placements | `aggr-placement-mapping` | `aggr_manage_placements` | Keep the catalogue of sellable slots correct | `Placement_Screen` → `src/admin/inventory/` (DataViews + modal) | Minor polish |
| Outlook | `aggr-forecast` | `aggr_manage_placements` | See which placements are oversold and which have room; list, confirm and release the bookings on one (**Bookings** row action) | `Forecast_Screen` → `src/admin/forecast/` (summary figures + DataViews + bookings modal) | Minor polish, then a link with Placements |
| Packages | `aggr-packages` | `aggr_manage_packages` | Decide what advertisers can buy and at what price | `Package_Screen` → `src/admin/packages/` (product cards + one modal editor) | Structural |
| Organizations | `aggr-organizations` | `aggr_manage_orgs` | Add, suspend, reactivate and manage members of advertiser accounts; billing terms for `aggr_manage_billing` | `Organization_Screen` → `src/admin/organizations/` (server-paged DataViews + modals) | Minor polish |
| Sales | `aggr-sales` | `aggr_manage_billing` | See what was sold, invoiced and collected each month, who bought it, what ends soon and what under-delivery could cost; listed when Billing is | `Sales_Screen` → `src/admin/sales/` (stat tiles + three fixed DataViews; read-only, no route) | — |
| Billing | `aggr-billing` | `aggr_manage_billing` | Invoices, payments, credits and refunds; listed while billing is on or invoices remain | `Billing_Screen` → `src/admin/billing/` (server-paged DataViews + modals) | — |
| Codes | `aggr-codes` | `aggr_manage_billing` | Make a discount or prepaid code, see how often it was used, end it | `Campaign_Code_Screen` → `src/admin/codes/` (server-paged DataViews + modals; a prepaid code is shown once) | — |
| Reports | `aggr-reports` | `aggr_view_reports` | Explain fill: how often slots filled, and why they did not | `Reports_Screen` (PHP postboxes and tables) + `src/admin/reports/` (utilisation DataViews) | Structural |
| Conversions | `aggr-conversions` | `aggr_manage_settings` | Define conversions and issue server-to-server credentials | `Conversions_Screen` → `src/admin/conversions/` (two DataViews + modals) | Minor polish |
| Settings | `aggr-settings` | `aggr_manage_settings` | Modules, brand, live edits, delivery, retention, billing (shown only with `aggr_manage_billing`), reviewer access | `Settings_Screen` → `src/admin/settings/` (cards of autosaving controls) | Minor polish |

There is no overview screen. The parent menu item redirects to the first screen
the user can open (`Menu::redirect_to_first_screen()`), and waiting review work
is surfaced by the menu badge (`Pending_Work`) and the admin notice
(`Action_Notice`) on every wp-admin page.

### Findings per screen

**Review** is the most-used screen and still loads the portal stylesheet for
its panels, pills and forms. Its buttons are core's `Button` and its dialogs
core's `Modal` with core controls, like every other screen's;
`AdminDesignSystemTest` refuses the portal's `aggr-button` there and any other
piece of wp-components. The queue has the shared header, the portal's filter
chips and the shared table style. The queue is server-paged, so sorting stays
off until the server can answer it (see `queue-table.tsx`). Keep that. Search
is the server's: it matches a campaign's title or its advertiser's name within
the tab, and the address keeps it, so a reload, the back button and a link all
open the same list. The last tab, **All**, covers every status, last changed
first, for finding a campaign rather than working a queue. **See campaigns** on
an organization opens it there.

The campaign view is two columns: the artwork, decisions, delivery policy and
audit trail in the wide one, and the record (summary with schedule progress,
strategy, notes) beside it. It has the shared header, which keeps Edit; the
status decisions are in the decision bar at the end of the content, stuck to
the bottom of the screen, beside the status and the checklist's verdict.
Cancel is an outline until its dialog confirms it.

A campaign nobody has claimed offers the whole decision: **Start review** still
claims it, and **Approve and publish** and **Reject** claim and decide it in one
press (`Workflow\Direct_Decision`, see
[campaign workflow](campaign-workflow.md#deciding-without-a-separate-claim)).
**Next: …** opens the next unclaimed campaign in the queue's order. It sits
beside the way back while a decision is waiting, and in the bar once there is
none, so it is never mixed with the decision's own buttons. Every refusal asks
for its reason in one dialog (`ReasonButton`), not in a box left open on the
page, and an advertiser's request carries the button that does what was asked.
The delivery policy is fields — caps, "at most N per visit", days and hours,
targeting conditions — and any stored shape the fields cannot show stays as
JSON, so saving cannot flatten a rule the form did not understand
(`src/admin/shared/policy.ts`, shared with the Packages screen). The audit trail (`activity.tsx`, `trail.ts`) heads each day once,
draws status changes as pills, folds runs of identical entries into one with a
count, and labels refusals in words.

While a decision is waiting (submitted or in review), the view opens with
**Before approval**: six checks — details, advertiser, package and price,
schedule, placements, artwork and links — each ticked or carrying the reasons
it blocks. It is `Admin\Approval_Readiness`, which runs
`Campaign_Validator::validate_for_approval()`, the same check the approval
guard runs. The grouping is the domain's (`Campaign_Rules::check_group()`), and
the sentences are the validator's. It must never be computed anywhere else:
`ReviewDetailTest` runs the guard on the same campaign and fails if the guard
gives a reason the list does not show.

The delivery policy is collapsed to a row of facts from the saved line item
("Priority 100", "No impression limits", "Everyone"); **Edit delivery** opens
the form. A stored shape the fields cannot show reads "Custom rule", never
something simpler than it is (`policyFacts()` in `shared/policy.ts`). The summary
panel holds the record once — no organization (the header has it), no pacing
(the policy says it), and the line item's name only when it was renamed — in
translated labels. On a narrow screen the summary moves above the main column.

**Check a class name against the portal before using it on this screen.**
Review loads the portal stylesheet, and four names have collided here already:
`.aggr-timeline`, `.aggr-activity`, `.aggr-readiness` and
`.aggr-panel__headrow` are all portal components. Each one restyled the staff
element that borrowed its name. The staff equivalents are `aggr-trail`,
`aggr-approval` and `aggr-policy-head`. `grep -rn '\.aggr-yourname' src/styles`
before naming anything new.

**Packages** rendered every package as an always-open edit form, each with its
own Save button, so reading one price meant scrolling past every other
package's fields. It is now a grid of product cards: price, run length,
placement chips, and Active and Default badges. One dialog creates or edits.
Cards, not a table, because a catalogue is a handful of offers and the portal
shows advertisers the same packages as cards. If catalogues grow to dozens,
revisit this.

What is one complete decision is on the card: **Activate** or **Deactivate**,
**Make default** and **Duplicate**. The first three write at once and send
only their own setting (`CARD_CHANGES`), so a card drawn before somebody else
changed the price cannot put the old one back. Deactivating the default also
gives up its place, and the notice says so. A refusal shows on the card. A
duplicate opens the dialog filled in, under a new name and inactive, and is
created only when saved. The dialog is a form: Enter saves, and Save stays in
view at its foot with the reason beside it when a save is refused.

**Placements** does the same from the row: **Edit** is the button, and the menu
holds **Activate** or **Deactivate** and **Duplicate**. Only the switch is sent,
and the server keeps what is stored for everything else. Deactivating asks
first, because what it does shows on the site and not on this screen. Its
dialog opens with the name, size and switch; everything else is folded, with
what it is set to beside its name, and opens by itself when a save is refused.
A new placement without a slug is named after itself. Both dialogs share
`src/styles/components/_form-dialog.css`.

The package dialog also sets a package's **delivery defaults** (#281): priority,
pacing, the two impression limits and the **delivery goal** its campaigns
report against, with the review screen's own words and
help, because they become that line item's values and staff change them there
afterwards. Rules the form does not show (targeting, frequency, schedule) are
kept on save, as the review screen's editor keeps them. A new package can
**start from a preset** for the products the issue names. A preset fills the
run length and the delivery defaults only, and a name if none is typed;
placements and price are never guessed. The fixed-impression preset leaves the
lifetime limit blank, so it cannot be saved until the impressions sold are
entered; its goal is impressions, and the goal amount follows the limit as it
is typed, so the number sold is entered once. The card states the goal.
**Who can see it** presets the targeting as conditions (page type, category,
term, ad size; is / includes), read and written by the review screen's own
`shared/policy.ts`, so a tree the rows cannot show stays as JSON and a save
never flattens it. The controls are `@wordpress/components`, like the rest of
the dialog, rather than the review screen's design-system rows; the strings
come from `Targeting_Copy`, shared by both screens. A condition with no value
is refused beside it before anything is sent. A preset leaves the targeting as
it is.
`tests/e2e/packages.spec.ts` drives both and axes the open dialog,
which found the placement checkboxes 4px apart (WCAG 2.5.8); they are 12px
apart now.

**Create a campaign for an advertiser** (Campaign review) also creates the
advertiser when it has not signed up, for staff who manage organizations:
"New advertiser…" asks for the business name and, optionally, a contact to
invite. The advertiser is created first, then the campaign. If the invitation is
not sent, or the name is already an advertiser, the dialog stays open with that
advertiser selected and says why. Organizations shows "No owner yet" until
somebody joins. The fallback text used to send staff to Organizations to add
one, which had no way to.

**Reports** put its only action, the CSV download, at the very bottom, under
every table. It now sits in a toolbar beside the filters it exports. The two
fill-rate tiles share the width with a meter under each rate, and the two
no-fill tables sit side by side. Each no-fill reason says whether it is a rule
**working as intended** or **worth a look**. That split is
`No_Fill_Reason::is_expected()`, the same split administration.md describes
in prose. The window and placement filters have visible
labels above them (**fixed**); they were screen-reader text, so a sighted
reader had to open each select to learn what it chose. A placement's name in the
utilisation table opens the same report for that placement over the same window,
which is where the reasons are, and **See report** on a Placements row does the
same for somebody who may read reports, while Reporting is on.

**Outlook** and **Placements** share a capability and a subject, and now link
to each other. Outlook states its window and that it counts page opportunities
only. Each row's booked figure has a bar against its forecast, red when
oversold. Placements are searched by name, **Bookings** is a button on the row,
and a booking opens its campaign for somebody who may review it.

**Settings** is laid out as explanation beside controls: each section's icon,
title and purpose in a sticky left column, and its controls in a panel on the
right. Brand shows the advertiser portal in miniature, in the colours being
chosen, before they are saved. Links at the top go to each section, and
`Settings_Screen::url( 'modules' )` opens the screen at one, which Reports does
when reporting is switched off. The logo is chosen from the Media Library by
anybody who may upload, shown on the portal's own dark rail, or given as an
address. Enter gives review access; removing it asks first and says that access
from the person's own role is kept.

**Codes** and **Billing** are searched on the server: codes by name, note,
payment or organization, invoices by number, organization or campaign. A title
is matched as typed and as WordPress encodes it (`Post_Title::likes()`),
because which one is stored depends on who saved it. Each row's likely next step
is on the row. A code in use is copied beside its name or from the notice that it
was made, and **Make another like this** opens the form with the same terms,
since a code cannot be edited. A prepaid code has neither: it is shown once. The
form asks for the code, the discount and the last day; everything else is under
**More options**, with a line saying what it means to leave it alone, and opens
by itself when one is set or a save is refused. An invoice's campaign links to
its review page for staff who may open it, an open invoice shows **Write off**
where a paid one shows **Credit or refund**, and **All of it** fills in what is
left to give back. Every confirmation, reason and limit is as it was.
Status is the first column after the name on both, because the sticky actions
column covers the last ones on a narrow window. Row buttons are drawn on every
staff table, not only under the pointer.
A table's toolbar wraps on a phone, where the search field used to shrink to its
icon and push the last button off the edge.

**Organizations** shows **Manage members** on the row, with State beside the
name. **New organization** adds one without a campaign for it, through the same
route as "New advertiser…" in campaign review, and can invite its first contact;
an invitation that does not go out is said, not dropped. Each dialog is a form,
names the organization, keeps its own refusal to itself, and keeps an address
that was refused. Membership changes are confirmed inside the members dialog,
which stays open for the next one. The row menu also starts a proposal for an
active organization and opens Billing searched for its name
(`admin.php?page=aggr-billing&search=…`), each only for staff who can open that
screen. Suspending still asks first; reactivating does not.

**Proposals** is searched on the server by organization or number, shows when a
sent offer closes, and keeps its search, filter and page while a proposal is
open. A new proposal opens with its first line ready; an added line starts on
the dates of the one before, and the total is shown as the offer is built.
**Save and send offer** is two requests, each checked as before: what was saved
is adopted before it is sent, so a refused send leaves a saved draft. A price
below list stops it at Save, because only a saved version can be approved.
**Send again** does the same for an offer that ran out, with no change needed.
Leaving with unsaved changes asks first, in the screen and in the browser.

**Conversions** and **Settings** mostly work.
Conversions' first table had no heading while its second did; it is
"Conversion definitions" now (**fixed**). **Archive** took effect on one press,
said nothing, and could not be undone there; it now asks first, and **Restore**
brings the conversion back with the same reporting key (**fixed**). Settings offered a "Billing UI"
module switch that nothing read, for a domain P19 had not built; it was
removed (**fixed**). Billing now has its own section, which asks before it
switches and is not autosaved. Its Stripe section is one card: a test or live
mode pill, numbered setup steps until everything is connected (with links to
the right Stripe dashboard pages), one row per key showing only its last four
characters with Add, Replace and Remove in the row (the password field opens
in place, Escape closes it and returns focus; Remove asks first), the webhook
address and events with copy buttons, and billing health as one quiet line
unless something needs doing.

### Problems shared across screens

These were true before the modernization started. The ones marked **fixed**
have been closed since.

- **No identity.** Seven screens were stock wp-admin: core's grey, blue, 23px
  titles and flat tables. Nothing said they were one product, or the same
  product as the portal. **Fixed** by the identity slice.
- **Two design systems.** Review uses the portal components; the other seven
  use `@wordpress/components` and DataViews. So there were two dialogs, two
  button vocabularies, two tab styles and two notice styles. Tabs, tables,
  colours, dialogs and buttons now match. (**Fixed**.)
- **A notice about the queue on the queue's own product.** "Advertising is
  waiting on you" printed on every Advertising screen, where the sidebar's
  Review count is already on screen. It pushed each screen's content down.
  **Fixed**: it now shows everywhere in wp-admin except the Advertising screens.
- **No page header.** Seven screens printed a bare core `<h1>`. None said what
  the screen was for, none had room for a primary action beside the title, and
  none printed `wp-header-end`. Core's `common.js` moves every admin notice
  after that marker, or after the first heading when it is missing. **Fixed.**
- **Tokens read and never declared.** `admin-native.css`, `reports.css` and
  `forecast.css` all read `--aggr-*` properties, and nothing on the Reports or
  Outlook screens declared them. Muted captions rendered in body ink, and the
  outlook's summary cards drew no border at all. **Fixed.**
- **One table surface, copied three times.** Organizations, Placements and
  Conversions each carried the same DataViews container block. Outlook and
  Reports had none, so their tables sat flat on the canvas. **Fixed.**
- **Skipped heading levels.** Settings and Packages put `<h3>` card titles
  directly under the page `<h1>`. **Fixed.**
- **An unnamed focus stop.** Outlook's scrollable table region took focus with
  no name and no visible focus state. **Fixed.**
- **Literal colours.** Outlook hard-coded `#b32d2e` and `#fff` instead of the
  danger and surface tokens. **Fixed.**
- **Primary actions in different places.** Some screens put "New …" in the
  table's toolbar, some in the page header, Proposals in a card of its own and
  Packages in a dashed card at the end of its grid. Every screen with one table
  now has it beside the title, in the header's actions slot. Conversions has two
  tables, each with its own button in its own toolbar. Reports put its export
  last. (**Fixed**.)
- **Tables that did not line up.** A heading carried the library's padding on
  top of the cell's, so it sat to the side of its column. Cells could not be
  narrower than fifteen characters and names never wrapped, so on a laptop the
  fixed Actions column covered the day a Billing invoice was due, and on a phone
  it covered the status on every screen. **Fixed**, and measured on every
  screen by `staff-tables.spec.ts`.
- **Reflow, zoom, forced colours and motion: measured, and held by the browser
  suite (#340).** Every screen in the sidebar plus the campaign view, read from
  the sidebar so a new screen is measured without being listed:
  - **320 CSS pixels** (`reflow/admin-reflow.spec.ts`): no screen scrolls
    sideways, and each is axe-clean there. Settings did, by 83px: a brand
    colour's button would not wrap its long role. **Fixed.** DataViews tables
    scroll inside their own surface with the actions column pinned.
  - **200% zoom** (`staff-screen-evidence.spec.ts`, 640×450): no screen scrolls
    sideways; each is axe-clean.
  - **Forced colours**: the mark is drawn in `CanvasText`; every status pill
    keeps a border (they had none, and became bare words — **fixed**); every
    visible control in the content shows an outline when focused. Core's
    fields drew their focus ring as a box-shadow, which forced colours remove,
    so the search box on four screens showed no focus at all (**fixed**, with
    an outline that outweighs core's tripled class).
  - **Reduced motion**: nothing is still animating once a screen has drawn.

  Each failure names the screen and, for reflow, the element pushing the page
  wider. Both new checks were seen to fail with the fix removed.
- **Sidebar order did not follow the work.** The sidebar ran in boot order,
  with Packages apart from the other sell-side screens, and the landing
  redirect kept a second list that had drifted and left out Conversions. Both
  read `Menu::SCREENS` now. (**Fixed**.)
- **Title casing.** "Advertising Settings" was title case among
  sentence-case titles. (**Fixed**.)

### What to reuse

- `Admin\Shared_Assets`: one DataViews bundle, and `enqueue_bundle()` for
  each screen's script.
- `Admin\Screen_Shell`: the header, its group eyebrow (`Screen_Shell::section()`)
  and the mount point.
- `Menu::body_class()`: `aggr-admin-screen` on `<body>`, which is how tokens
  and the graphite theme colour reach modals rendered outside the `.wrap`.
- `src/styles/admin-native.css`: header, surfaces, stat tiles, pills.
- `src/styles/components/_staff-tables.css`: tables and their toolbar.
- `src/admin/shared/header-actions.tsx`: `HeaderActions`, the buttons beside a
  screen's title.
- `src/admin/shared/date.ts`: `day()`, a Unix time as a day with its month
  spelled out.
- `src/styles/base/_admin-tokens.css`: the palette, contrast-measured in
  `AdminContrastTest`.
- `src/admin/shared/state.tsx`: the status pill for a table cell.
- `src/admin/shared/icon.tsx`: `Icon` and `IconChip`, in the portal rail's
  geometry. PHP-rendered screens use `templates/portal/partials/icon.php`,
  which shares the same shapes.
- `src/admin/shared/initials.tsx`: `Named`, a name with its initials avatar —
  round for people, squared for organizations.
- `src/admin/shared/empty.tsx`: `Empty`, the icon and sentence a table shows
  when it has no rows.
- `src/admin/shared/save.tsx`: `useAction`, `SaveError`, the string table.
- `Admin\Review_Format`: how a date, a time, a status and a person print on
  the review screens. `Admin\Audit_Trail` and `Admin\Line_Item_Labels` are
  the timeline's rows and the line item's labels, apart from `Review_Data` so
  each vocabulary is one file.
- DataViews for any list of records. Core's `Modal` for any dialog on a
  DataViews screen.
- The campaign status pill and its fixed colours. It carries the campaign
  status vocabulary from `Post_Statuses`, and a status means the same thing on
  both surfaces.

Do not reuse the portal's layout or rail. wp-admin already has a sidebar, and a
second one inside it would be the "unrelated application" this is meant to
avoid.

### What a redesign can break

- **Authorization.** Every screen's `render()` checks its capability before
  printing anything, and every write goes through a REST route with its own
  `permission_callback`. `Screen_Shell` is presentation only. Moving a
  capability check below a render call changes authorization, not layout.
- **Payload contents.** The JSON bootstrap is what the browser may see.
  `ConversionsScreenTest` asserts an unauthorized render emits no reporting key.
  A redesign that adds fields to a payload widens what staff pages expose.
- **Query cost.** Opening a campaign is fifteen queries under review and
  twelve otherwise, however long its history. `Audit_Trail` primes every
  actor in one read; `ReviewDetailTest` fails if a field reintroduces a read
  per person or per row.
- **Review semantics.** The tabs map to `Review_Data::FILTERS`. The decision
  buttons are workflow transitions whose labels and availability come from
  `Review_Data`: "Start review", for example, is the explicit move to `review`
  that ends the advertiser's "withdraw to edit" window. A restyled button still
  calls the same transition and still appears only when the server offers it.
- **Routes and slugs.** Slugs appear in e-mails, notices and bookmarks.
  `aggr-placement-mapping` is historical and stays.
- **Tests.** `ScreenShellTest` counts one header per screen. Browser specs find
  controls by role and name, so renaming a heading or button is a test change.

## The contract

What every staff screen follows. It is only as big as the current screens need.
Add to it when a new screen needs something the existing ones do not.

**Container.** `<div class="wrap aggr-admin">`, which is core's `.wrap` for
gutters, plus the scope for the tokens. `<body>` carries `aggr-admin-screen`.
Use no max-width on the page. Prose keeps a 75ch measure, form cards 60rem and
text fields 34rem, and a table fills the width it has.

**Canvas and colour.** The portal's soft white canvas (`#f7f7f5`) and graphite
(`#111214`) as the primary colour. Graphite reaches `@wordpress/components`
through `--wp-admin-theme-color`, so primary buttons, toggles, checkboxes and
focus rings follow it without any control being restyled. The Brand settings
still recolour only the portal. A publisher's rebrand is for their advertisers,
not their staff.

**Header.** Printed by `Screen_Shell::open()` or `::mount()`; Review's React
queue prints the same classes. The anatomy is: an eyebrow (the Signal orange
mark and the group name — Campaigns, Inventory, Advertisers, Measurement,
Setup), the `<h1>` title, an optional one-sentence purpose line, an optional
actions slot on the right, then `<hr class="wp-header-end">`. Notices go under
it; core moves them there. The block is a `<div>`, not a `<header>`: core wraps
the page in `#wpbody[role=main]`, and a header inside it is a second banner
nested in main, which axe reports on every screen. `ScreenShellTest` counts
them at zero. The purpose line says what the screen is *for*, in
the words of the person using it. Leave it out when the sections already say
that (Settings does).

**Accent.** Bright Signal orange (`--aggr-color-mark`) is a shape only: the
mark. It fails contrast as text. The staff accent (`--aggr-color-accent`) is the
text-safe `#b5401a`, and it appears where the portal uses it: the hover of a
record's name. It never goes on a primary button, which is graphite.

**Type.** Archivo, self-hosted, for the page title (32px/700, tracking
-0.025em), section headings (19px/650; 17px in a card header) and figures
(30px/700, tabular). Small labels — the eyebrow, table headings, stat labels,
dates in data — use the system monospace at 10.5px/600, uppercase, spaced
0.1–0.12em. Body text and controls stay in core's system font, so a form reads
like every other form in wp-admin. Secondary text uses
`--aggr-color-text-muted`. Figures are never accented, except a count of
problems in the danger ink.

**Headings.** One `<h1>` per screen. Sections are `<h2>` and never skip a level.
A card's title is its section's heading.

**Spacing.** 24px under the header, 20px between cards, 32px between unrelated
sections, 12–16px inside toolbars and cards. Use a stack's `spacing` or `gap`,
never a control's margin.

**Cards.** A card groups controls that save together or figures that are read
together. A list of records is a table, not a stack of cards. Never nest a card
in a card. Every surface — card, table, stat tile — is white with a hairline
border, the portal's 12px radius and no shadow.

**Stat tiles.** An icon and monospaced label, the figure, an optional meter
and caption, and the counts it came from in monospace below. A tile shows a
number the domain computes, never a derived score. Outlook and Reports use
them.

**Icons.** Use an icon where it helps someone scan: a section's chip, a tile's
label, an empty state, a link to another screen. Never on every button or
column heading. Every icon sits beside a word that says the same thing and is
`aria-hidden`. Draw new shapes in the portal's geometry (24-unit box, 1.75
stroke, round caps) and add them to the one set.

**Meters.** A rate can be drawn as a length beside or under its figure: a
graphite bar on the sunken tint, `aria-hidden`, and never without the number.
It goes red only when the row's own verdict already says oversold.

**Identity in tables.** A person or an organization in a table gets its
initials avatar (`Named`). A slug or key goes under the name it spells, in
monospace, not in a column of its own. A placement's size gets its outline
drawn to scale.

**Tables.** Use DataViews for records. The surface and the portal's header row
(tinted, monospaced uppercase labels) are shared in `_staff-tables.css`. Do not
restyle them per screen. The status is the first column after the name, because
the fixed Actions column covers the last ones when the window is narrow. Amounts
and counts are `type: 'integer'`, which sets them against the right edge;
everything else, dates and proposal numbers included, is `type: 'text'`. The primary column is graphite at 600 weight, and the
other cells are body ink with tabular figures. A state column renders its label
through `State` as a pill. When a table can be wider than the viewport, wrap it in
`.aggr-scroll-region` with `role="region"`, a name and `tabindex="0"`. Sorting
and search appear only when they apply to the whole set. A server-paged list
keeps them off until the server can answer them.

**Actions.** A screen's creating action is a primary button in the page header:
pass `actions: true` to `Screen_Shell::mount()` and put the button in
`<HeaderActions rootId="…">`. Use that component rather than `createPortal`
directly: `VStack`, `HStack` and `Flex` drop a bare portal without an error
(Packages lost its button that way). A screen with two tables keeps each table's
button in that table's DataViews `header`. Row actions live in the DataViews actions menu, with the one most
often used marked `isPrimary`. A destructive action is `isDestructive`, asks for
confirmation in a `Modal` that names the consequence, and is never primary
where it is offered. The button inside that confirmation which commits it is
primary and `isDestructive` (Suspend on Organizations, Cancel on Review).
Approval on Review stays the one green "positive" button: core's primary
`Button` with `.aggr-positive`, which keeps the Live green through hover.

**Status.** Use the domain's words and colours only: the campaign pill from
`Post_Statuses`, or a screen's own state from its data (forecast verdict,
organization active or suspended, placement active, credential live or revoked).
`State` maps each to a tone — live, neutral, pending, attention, danger — which
is emphasis over the word, not a status of its own. Every status carries a word
and a dot, never colour alone. Do not invent a derived status in the browser.

**Empty states.** Keep the table and its controls, and put `Empty` inside it:
an icon and a sentence saying what is missing and why it matters. The
creating action stays in the page header rather than being repeated. Do not
show a blank table, and do not replace the table with a sentence, which
removes the search needed to undo the query.

**Layout.** Lay out each screen for what it shows, not as one stretched
column. Two things read against each other go side by side. A settings
section puts its explanation beside its controls. A small catalogue is a card
grid. A list that grows is a table. Nothing stretches a text field across the
monitor.

**Notices.** A server-side outcome uses core's notice, which goes under
`wp-header-end`. An outcome of an in-page action uses the `Notice` component
above the content it concerns, and is dismissible when it is only information.
Errors stay until the next attempt.

**Dialogs.** Use core's `Modal`, sized to its content (`width: fit-content`
between a floor and a measure), with core controls inside. Focus returns to the
control that opened it. Pass `focusOnMount="firstContentElement"` so focus
lands on the first field, or on the safe answer when there is no field. Do not
build a dialog: `AdminDesignSystemTest` fails on a `role="dialog"` in Review's
sources.

**Decision bar.** When a screen's decisions are read about at length before
they are taken, put them in `.aggr-actionbar` (`_action-bar.css`) at the end of
the content. It is `position: sticky` at the bottom, so it rides the screen
while the content is in view and settles in place at the end. Each button
exists once, never mirrored from the header. It carries the status and why a
decision is blocked, because that is where the eye is when the decision lands.
On a phone it is the actions alone. `scroll-padding-bottom` keeps a focused
control above it (WCAG 2.4.11). An error raised from it is scrolled into view,
since the screen's notice prints at the top. It lives in the portal's
component set so the wizard's phone bar (#302) reuses it rather than building
another; that bar is the `--wizard` modifier, shown under 40rem only and keeping
its status there.

**Responsive.** Nothing may widen the page at 320 CSS pixels or at 200% zoom.
Tables scroll inside their surface, and toolbars, header actions and control
labels wrap. In forced colours the mark is `CanvasText`, a status keeps a
border, and focus is an outline, never only a box-shadow. The browser suite
checks all of it on every screen; a new screen inherits the checks by being in
the sidebar.

**Performance.** Every screen renders its first view from the payload the page
already carries. It does not fetch after load to fill the page. A summary figure
is a count query, not a sum over loaded rows.

## Implementation slices

Each slice is one reviewable PR. The umbrella issue links them as they are
scoped.

1. **Foundation** *(shipped first)*. `Screen_Shell` and the header on seven
   screens, tokens declared on every screen, the shared table surface, heading
   levels on Settings and Packages, and Outlook's named focus region. No
   behaviour, route or capability changes.
2. **Identity** *(second)*. The portal's palette, type, eyebrow, tables, pills,
   stat tiles and filter chips on every staff screen, graphite through
   `--wp-admin-theme-color`, the Reports export beside its filters, and the
   waiting-work notice kept off the Advertising screens. Review's queue joined
   the shared header.
3. **Layouts** *(third)*. Settings as explanation beside controls with a
   portal preview, Packages as product cards with one editor dialog, Reports
   side by side with meters and no-fill diagnosis, Outlook and Placements
   cross-linked with booked bars and size outlines, initials avatars, empty
   states, and a shared icon set.
4. **Review campaign view** *(fourth)*. Two columns, shared header, the
   delivery policy as fields with a JSON fallback (collapsed to a summary),
   the audit trail as a timeline, schedule progress, the Before approval
   checklist from the guard's own validation, one translated summary panel,
   quieter empty states, summary-first on a phone, and checkboxes that look
   like checkboxes, core's `Modal` for both dialogs, and the decision bar.
   Its buttons moved to core's `Button` after (#338), so Review shares one
   button vocabulary with the other screens; refusals are outlined in red
   where offered and filled only in the dialog that confirms them. Still
   the portal wizard adopts `.aggr-actionbar` on a phone (#302).
5. **Sidebar and remaining copy** *(fifth)*. One screen order for the sidebar
   and the landing redirect (`Menu::SCREENS`, sorted after registration rather
   than by `add_submenu_page`'s position, which depends on boot order), visible
   Reports filter labels, no Billing switch until billing exists, a heading on
   Conversions' first table, sentence-case Settings, and Packages' "New
   package" in the page header.
6. **Final pass** *(sixth)*. 320px reflow, 200% zoom, forced colours and
   reduced motion, measured on every screen by the browser suite and recorded
   above (#340). It found and fixed Settings' reflow, borderless pills and
   core fields with no forced-colours focus.

An operational overview screen is deliberately **not** on this list. The data
for an honest one exists: `Pending_Work`, the review tab counts, fill rate and
the outlook's oversold count. But it should come after slices 4–5, so that it
links into screens that already follow the contract. It shows only counts the
domain computes. It shows no revenue until P19 exists, and no figure that
duplicates a screen without linking to it.
