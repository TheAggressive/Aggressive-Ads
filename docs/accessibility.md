# Accessibility

Target: **WCAG 2.2 AA**. Accessibility is a release blocker, not a polish pass.

Automated scanning runs against the `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, and `wcag22aa` axe tags. Best-practice rules are excluded deliberately — they are advice rather than conformance, and mixing the two means the conformance signal gets muted the first time someone needs to ship.

Axe catches roughly a third of real problems. The rest is keyboard traversal, focus order, announcement quality, and whether the error message actually tells someone what to do. Those are asserted per-flow and checked manually.

## Two traps this codebase has already fallen into

Both passed axe. Both were found by deliberately breaking the guard and watching
nothing fail.

**A live region that renders and never speaks.** The Interactivity API merges the
client `store()` state *over* the server's `wp_interactivity_state()`, so
declaring placeholder `i18n` defaults in a module — `saved: ''`, `error: ''` —
silently overwrites every translated string with an empty one. `aggr/autosave`,
`aggr/wizard` and `aggr/upload` all did this, so every portal live region was
mute: no "Draft saved.", no upload validation message, and no "Could not save
the draft. Your last change may not be stored." Never declare an `i18n` key the
server hydrates, and assert the announcement **text** in e2e rather than that
the element exists.

**A focus-trap test that only presses Tab once.** One press lands on the first
control inside the panel whether or not anything is trapping focus, so it passes
with `setupFocusTrap()` deleted outright — which it did, in both browser
projects. Only a press from the *last* stop tells a trap from an ordinary tab
order. `expectDialogKeyboard()` now counts the stops and walks a full cycle plus
one in both directions.

## Requirements

- Complete keyboard operation. Every action reachable and performable without a mouse.
- Visible focus everywhere, using the focus-ring tokens. Never `outline: none` without a replacement that is at least as visible.
- Logical heading order, no skipped levels, one `<h1>` per screen.
- Semantic HTML first. **Prefer native elements over ARIA** — a `<button>` is better than a `div` with `role="button"` and three event handlers, every time.
- Labels programmatically associated, not merely adjacent.
- Errors associated with their field via `aria-describedby`, announced, and never communicated by colour alone.
- Instructions and constraints available *before* the field, not only after a failed submit.
- Live regions for asynchronous status: upload progress, autosave confirmation, validation results.
- Reduced-motion support — `prefers-reduced-motion: reduce` zeroes both duration tokens.
- Touch targets at least 44×44px, via `--aggr-control-min`.
- Never colour alone. Status chips carry text; validation carries an icon and a message.

## The dialog primitive

One implementation: `src/interactivity/dialog.ts` → `dist/interactivity/dialog.js`
(store namespace `aggr/dialog`), with overlay styles in
`src/styles/components/_overlay.css` (bundled into `dist/styles/portal.css`).
Shared helpers live in `scroll-lock.ts` and `helpers.ts`. Every portal dialog
must use this stack — building a second one is how half of them end up without
a focus trap.

**Shipped today:** creative replace, live-ad preview, draft creative
preview, remove confirmation, the creative card's own four — custom run
dates, edit destination, replace artwork and add a rotating creative — and
the campaign pause/restart/cancel request, all on
the shared overlay (`templates/portal/partials/campaign-overlays.php`).

**Reopening a dialog after a refused save is done with a URL fragment**, never
by seeding the store's `isOpen`. `bootDialog()` only calls `openDialog()` while
the state is still closed, so a dialog pre-marked open receives no focus trap,
no `inert` on the shell and not even the class that makes it visible. The
fragment drives both halves: `:target` shows it without JavaScript, and the
module's boot sees the matching hash and opens it properly.
`Portal\Creative_Actions::error_fragment()` decides which one. Triggers are hash links with
`aria-haspopup="dialog"` and `aria-controls`. Do not add a second dialog
stack.

**Open/close is imperative**, same pattern as Aggressive Apparel's modal:
`classList` on the overlay shell, trigger listeners bound by `aria-controls`,
close via `data-aggr-dialog-close`. Nested Interactivity path bindings such
as `data-wp-class--is-open="state.dialogs[context.dialogId].isOpen"` are not
reliable enough here; a `preventDefault` without a visible open leaves the
page looking dead. Store state still tracks `isOpen` per instance for stacking
and hydration — the visible class is not driven by a declarative class binding.
See [interactivity-stores.md](interactivity-stores.md).

No-JS keeps working through `:target` on the overlay `id` (Update links are
`href="#aggr-replace-{id}"`; draft preview/remove use `#aggr-preview-{id}`
and `#aggr-remove-{id}`). Do not remove that path when enhancing.

The contract, ported from the Aggressive Apparel implementation:

| Behaviour | Implementation |
|---|---|
| Semantics | `div[role="dialog"][aria-modal="true"]` with `aria-labelledby`. **Not native `<dialog>`** |
| Focus trap | Applied to the **shell**, not the panel, so close controls positioned outside the panel stay in the Tab cycle. Focusable list excludes anything under `[hidden]` or `[inert]` |
| Focus restoration | The element focused at open time is captured and restored **after** `inert` is cleared on `.aggr-shell`. Restoring first is ignored by the browser because the trigger lives in that subtree. Guarded against restoring to `document.body` or a detached node |
| Background | `inert` on `.aggr-shell`, feature-detected; overlays render in `wp_footer` outside the shell so they are not inerted with the page |
| Scroll lock | **Reference-counted**, so a stacked dialog closing does not unlock the page underneath. Scrollbar width compensated to avoid layout shift |
| Escape | One document-level capturing `keydown` listener, closing **only the top of the stack** |
| Reduced motion | Exit duration collapses to zero |
| Announcement | An `aria-live="polite"` region updates on open and close, for readers that do not react to programmatic focus alone |
| Close control | Icon-only gets `aria-label`; a visible text label supplies the accessible name and **no `aria-label` is added** — a redundant one overrides the visible text and breaks voice control |

Native `<dialog>` was not used because its top-layer and backdrop semantics conflict with the drawer positioning and animation variety the portal needs, and because the reference implementation being ported is already custom and already correct.

## Upload accessibility

Drag and drop is an enhancement, never the only path. Every upload zone has a real `<input type="file">` reachable by keyboard, with a visible label.

Progress is announced through a live region, not only shown as a bar. Completion and failure are both announced.

The progressively enhanced baseline ships native file inputs, visible labels,
pre-field type/size/dimension instructions, required destination and
alternative-text fields, linked error summaries, and server-rendered completion
notices. Drag/drop and live progress remain enhancements; upload, review, and
removal do not depend on them.

**Validation errors state the actual problem and the actual fix:**

```
Uploaded: 1200 × 400
Required: 1200 × 300
```

Not "invalid image". The advertiser has to fix this themselves without calling anyone, and "invalid" tells them nothing about which of six possible things went wrong.

## The wizard

Progress is conveyed by text and structure, not only by a coloured bar. Each step is a landmark with a heading. Moving between steps moves focus to the new step's heading, so a screen-reader user knows the context changed. Validation errors summarize at the top with in-page links to the offending fields — the standard pattern, because it works.

The first step's schedule is a fieldset of native date inputs with visible
labels and pre-field instructions; start is programmatically required and
carries the earliest allowed local date. For a fixed package the end field is
disabled and hidden, and the derived last day is stated in a polite live
region the start field references, so it is announced as the start changes.
Server errors link back to the affected field and are included in that field's
`aria-describedby` only while the error is present.

The page heading renames the campaign. Its text becomes a button styled to
match the heading and *described*, not labelled, as "Rename campaign", so the
heading's accessible name stays the campaign's. The edit field is labelled
"Campaign name"; Enter saves, Escape keeps the old name, and either returns
focus to the heading's button. The outcome is announced through the autosave
live region. Without script, review carries an ordinary labelled rename form.

On the ads step a destination already given folds into a native `<details>`
whose summary states the address, and the automatic-upload sentence WCAG 3.2.2
requires before both controls says the upload will use it. Creative
destinations render as text, never active links, during creation.

Review exposes all current submission problems in one ordered summary, not
only the first failure. The problem state is an alert, the ready state is a
status, and every issue has a keyboard-operable 44px edit target that returns
to the exact step and field. Review sections use labelled landmarks and native
description lists. Creative previews use their generated alternative text.

Submission ends review: a visible heading, plain-language consequences before
the action, a native POST form, and separate Back and Submit controls with
shared touch-target and focus tokens. It does not use a surprise dialog or
depend on JavaScript. The submit form renders only while the campaign is ready;
otherwise the ordered, linked problem summary is all there is. Successful
submission is announced with `role="status"`; server refusal returns an alert
without placing the campaign into a false submitted state.

## Creative alt text

Every creative carries `_aggr_alt_text` and writes it to `_wp_attachment_image_alt` when promoted. The portal generates concise text from the validated destination host, so advertisers are not asked for a separate description; API clients may still supply more specific text.

This closes a real gap. The LAAO theme currently patches missing ad alt text at render time, in that theme's own `inc/Accessibility/class-ad-link-labels.php` — no such file exists here, and looking for one is the wrong search — injecting `alt="Advertisement: {title}"` — written because three ads on the front page had no alt text and were failing an axe link-name check. That shim is a workaround for ads created by hand in AdSanity's admin, where alt text is not a field.

Ads this portal publishes will not need it: accessible text is generated during upload and travels with the file. The theme's shim can stay as a safety net for legacy ads, but it will have nothing to do for ours.

## Ad slots on the public site

An ad slot is content on somebody else's page, so it is held to the same
target as the portal:

- **Rotation can be stopped (WCAG 2.2.2).** A rotating slot renders a 24px
  pause icon button, named "Pause ad rotation" and then "Resume ad rotation",
  over the ad's bottom-right corner (top right over a video, whose own
  controls own the bottom edge). Over the ad it takes no space, so it costs no
  layout shift; it used to reserve a row under the slot, which stayed empty
  wherever only one advertiser was eligible. It is `visibility: hidden` until
  rotation starts, so it is never reachable while it does nothing.
  `rotationGate()` (`ad-slot/rotation.js`) also holds rotation while a pointer
  is over the slot, while focus is inside it, and while a video the visitor
  started has not ended. `prefers-reduced-motion: reduce` turns rotation off:
  the first ad stays and no control appears.
- **Focus survives a swap (WCAG 2.4.3).** Rotation never replaces a focused ad.
  If focus arrives while a request is in flight, `renderPayload()` moves it to
  the replacement rather than letting it fall to `<body>`.
- **Every link has a name.** A house advertisement saved without alt text falls
  back to "Advertisement linking to {host}" at render (`Fill_Service::house_alt()`);
  the Placements screen still asks for a real description.
- **Identified as an advertisement.** A visually hidden "Advertisement" label
  precedes each slot's canvas and is removed with the slot when it is empty.
- **Captions are named** in the viewer's language ("English", not "en"), in
  the public player and in the reviewer's preview.

## The portal's lists and charts

**Loading more campaigns is bounded, announced and optional.** The campaigns
list renders Previous and Next links, which work without script and are what a
failed load falls back to. `@aggr/list-more` replaces them with a "Show more
campaigns" button. Reaching the button loads the next page for up to three pages
in a row and then waits for a press, so a keyboard user can always reach the
footer — the failure unbounded infinite scroll is known for. Every load updates
the visible count and announces "20 more campaigns loaded. Showing 40 of 46."
through a polite status region. Focus never moves by itself; pressing the button
moves it to the first new campaign, which is where the reader asked to go. The
button keeps one width for both of its labels and the table's columns are fixed,
so rows arriving do not shift what the reader is looking at.

**The schedule calendar enhances the date fields, never replaces them.** The
labelled date inputs are what is posted and remain the whole path without
script, where the calendar is an `aria-hidden` picture. With script each month
is a `role="grid"` table whose days are buttons with one roving tab stop: arrows
move by day and week, Home/End to the week's ends, Page Up/Page Down by month
(Shift for a year), and moving past the months on show turns the view with the
focus. Each day is named in full ("Friday, September 18, 2026, first day"), the
chosen range is `aria-selected`, today is `aria-current="date"`, and a day that
cannot be chosen stays focusable and says "not available" instead of being
skipped. Choosing announces the result ("Starts … and runs through …") through
a polite status region; focus stays on the day. Day names avoid "start date" and
"end date" so they never compete with the fields' labels. The month buttons and
quick picks render in place before the module attaches, disabled, and the grid
replaces a picture of the same size, so nothing shifts when it does.

**Status colour is never the only cue.** Each pill carries its word and a dot,
and every ink-on-tint pair — grey, amber, orange, blue, green, purple, slate,
red — is asserted at AA in `PortalContrastTest`. Counts beside the list's tabs
use a muted colour rather than reduced opacity, which measured below AA.

**The daily chart is decoration over a list.** The SVG and the hover card are
`aria-hidden`; each day's date and figures, and the previous period's, are in an
ordered list a screen reader reads in full. The "still coming in" sentence and
the day boundary are true in UTC as written, and `@aggr/local-time` restates them
in the viewer's time with the UTC wording kept on hover.

**The rail is a labelled landmark** (`<aside aria-label="Advertising portal">`),
so the brand and the site name are reachable by landmark, and no two regions on a
screen share a name.

**Buttons.** Primary buttons are graphite with white labels (18.7:1); anything
set on the orange accent is labelled graphite (5.53:1), because white on it is
3.39:1 and fails at button size.

## Verification

- `pnpm test:e2e` runs axe on the dashboard, each of the three wizard steps —
  package and dates, ads, review and submit — and open dialog overlays (which
  sit outside `.aggr-shell`), failing on every violation carrying one of the
  configured WCAG conformance tags.
- An axe scan with WCAG 2.2 AA and best-practice rules is clean on the
  dashboard, the campaigns list with and without a search, all three wizard
  steps, a campaign's delivery card, organization, account and help, at 1440
  and 390 CSS pixels.
- The browser suite asserts the keyboard skip path, complete native-form campaign flow, private preview, review, final submission, labeled mapping controls, and the real mapping write; these are not inferred from axe.
- Focus order, trap, and restoration are asserted per dialog: open from the
  trigger, Tab stays inside the overlay, Escape closes, focus returns to the
  trigger.
- `rotation.spec.ts` asserts that a focused ad is not rotated away, that the
  pause control stops and resumes rotation, and that reduced motion stops it.
- ESLint runs `jsx-a11y`'s recommended rules over every component, including
  states a browser test never renders. Named, focusable scroll regions are the
  one configured allowance.
- Manual screen-reader passes supplement all of the above before any release that changes a flow.
- The release owner records those manual results in
  [accessibility-release-checklist.md](accessibility-release-checklist.md);
  an incomplete record blocks production release rather than being interpreted
  as a pass.
