# Accessibility release record

Automated tests are necessary but do not constitute the manual screen-reader
pass required by [accessibility.md](accessibility.md). Copy the table below into
the release issue for every release that changes a user flow. A blank or failed
row blocks production release.

| Check | Environment | Result | Evidence / notes |
|---|---|---|---|
| Complete portal traversal without a mouse | Current Chrome | Pending | |
| Sign-in, validation errors, wizard status, upload status, and submission announcements | NVDA + current Firefox | Pending | |
| Same critical announcements and dialog labels | VoiceOver + current Safari | Pending | |
| Dialog open, trap, Escape, close, and focus restoration | NVDA and VoiceOver | Pending | |
| Reflow at 400% / 320 CSS px with no two-dimensional scrolling | Current Chrome and Safari | Pending | |
| Text spacing override and 200% zoom | Current Chrome | Pending | |
| Forced-colours or high-contrast mode | Windows High Contrast | Pending | |
| Reduced motion, including ad slots: no rotation and no pause control | Current Safari or Chrome | Pending | |
| Rotating ad slot: the pause icon button in the ad's corner (top right over a video) reachable by keyboard, announced as "Pause ad rotation", relabelled "Resume ad rotation", and rotation stops and resumes | NVDA + current Firefox; VoiceOver + current Safari | Pending | |
| Ad slot: "Advertisement" announced before the ad's link name; a focused ad is not replaced while focus stays on it | NVDA + current Firefox | Pending | |
| Native video ad: user-started playback, the visit link, and the captions menu naming the language rather than a code | VoiceOver + current Safari | Pending | |
| Pause control visible and focus ring drawn in forced colours | Windows High Contrast | Pending | |
| Upload step: "Upload this size separately" announced as a collapsed disclosure that expands; a drop-zone refusal announces the file's size and the limit; a refused file's reason is read on the page the round moves on to | NVDA + current Firefox | Pending | |
| Portal phone layout: "Menu" opens a panel with every item, closes on Escape, "Close" or a tap outside, no two-dimensional scrolling at 320 CSS px | Current Safari (iOS) or Chrome at 320 px | Pending | |
| Create campaign dialog: "New advertiser…" reveals labelled name and email fields; a refused or partly failed creation is announced and the dialog keeps focus | NVDA + current Firefox | Pending | |
| Review queue: the search box is named, a search with no matches says so and keeps the box | NVDA + current Firefox | Pending | |
| Packages dialog: the delivery goal, and "Who can see it" announced as a group whose condition controls are each named; "Each condition needs a value" read when saving an empty condition | NVDA + current Firefox; VoiceOver + current Safari | Pending | |

Record tester, date, commit, operating-system version, browser version, and
assistive-technology version with the completed table. Automated CI covers
WCAG-tagged axe scans, contrast tokens, reflow, and dialog keyboard mechanics;
the release record covers announcement quality and real assistive technology.

The ad-slot rows exercise a theme page with a rotating slot (the disposable
site's `/e2e-rotation/` page has one). `rotation.spec.ts` asserts the timing
and focus mechanics; these rows cover what a person using assistive
technology actually hears and can operate.
