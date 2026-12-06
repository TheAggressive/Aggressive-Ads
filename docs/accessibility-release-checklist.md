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
| Rotating ad slot: "Pause ad rotation" reachable by keyboard, announced as a button, relabelled "Resume ad rotation", and rotation stops and resumes | NVDA + current Firefox; VoiceOver + current Safari | Pending | |
| Ad slot: "Advertisement" announced before the ad's link name; a focused ad is not replaced while focus stays on it | NVDA + current Firefox | Pending | |
| Native video ad: user-started playback, the visit link, and the captions menu naming the language rather than a code | VoiceOver + current Safari | Pending | |
| Pause control visible and focus ring drawn in forced colours | Windows High Contrast | Pending | |

Record tester, date, commit, operating-system version, browser version, and
assistive-technology version with the completed table. Automated CI covers
WCAG-tagged axe scans, contrast tokens, reflow, and dialog keyboard mechanics;
the release record covers announcement quality and real assistive technology.

The ad-slot rows exercise a theme page with a rotating slot (the disposable
site's `/e2e-rotation/` page has one). `rotation.spec.ts` asserts the timing
and focus mechanics; these rows cover what a person using assistive
technology actually hears and can operate.
