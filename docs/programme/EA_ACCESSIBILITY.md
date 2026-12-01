# Accessibility notes (EA-7)

What the keyboard walk and the screen-reader pass found on the builder canvas and the complex fields, what was fixed, and
what is still open. Checked in Chrome on a local copy seeded by `database/seeders/A11ySeeder.php`; the same checks run in CI
as `scripts/a11y/sweep.mjs` (`scripts/a11y/ci.sh`, the `a11y` job, part of the quality gate).

## The gate

- axe-core, WCAG 2.0 to 2.2 A and AA, **moderate and above fail**, on every page a signed-in owner reaches plus the public form, the embedded form, the legal pages and the landing page.
- Three widths (1440, 768, 375) in light and dark: six states per page. Sideways scrolling below 768 px and any page error also fail.
- `ALLOW` in the sweep is empty. An accepted finding must be added there with its reason.
- A keyboard smoke test follows (below). Every UI state is polled with `waitForFunction`, never read straight after a key press, and nothing assumes a feature newer than the runner's Chrome.

## Keyboard walk

| Surface | Found | Fixed |
| --- | --- | --- |
| Builder, tab order | 33 type-tray buttons sit before the sheet, so reaching the first element took about 60 Tab presses | A "Skip the type tray and go to the sheet" link, visible on focus, moves focus to the form title |
| Builder, selecting an element | Enter selected it; Space did nothing (a `role="button"` must take both) and nothing said which element was selected | Space selects too; `aria-pressed` carries the state; a polite status line says "Editing X. Its settings are in the panel after the sheet." |
| Builder, the settings panel | The panel is a column after the sheet, with no way to reach it except tabbing through every element | The selected element's toolbar ends with a "Go to the settings for this element" link (visible on focus) that focuses the panel |
| Builder, adding from the tray | Enter added the element and said nothing; focus stays on the tray button | The status line says "Short text added at the end of the sheet" |
| Builder, the 13 "Insert an element here" buttons | Identical names | "Insert an element before element N" |
| Builder, Preview | Opens a new tab without saying so | "Preview, opens in a new tab", with `rel="noopener"` |
| Public form, ranking | The up and down buttons were all named "Move up" and "Move down"; a move was silent; Alpine re-inserts the moved row, which dropped focus to the page | Each button names its item ("Move Cost down"); the group is named with its rule; a status line says "Cost is now number 2 of 3"; focus follows the item |
| Public form, matrix | Header cells had no scope; an empty corner header | `scope="col"` and `scope="row"`, the corner cell reads "Question" to a screen reader. Arrow keys move through each row's radios (checked by the sweep) |
| Public form, signature | A drawn signature cannot be made from a keyboard (WCAG 2.1.1), and the canvas had no name | A "Or type your full name to sign" field draws the name onto the same canvas in a script face and stores it the same way; the canvas is named and described |
| Public form, "Forget my unsent answers" | A bare `try {}` in an Alpine attribute is a syntax error: every public form logged a page error at load and the control did nothing | Wrapped as an expression; guarded by a test |
| Company page | Remove, Cancel and Leave repeated with no person in the name; dialogs were unnamed `div`s | Names carry the person ("Remove Thandi Mokoena from the company"); dialogs are `role="dialog"`, `aria-modal`, named by their title, focus-trapped, Escape closes and returns focus |

Tab walks (no trap, a focus ring on every stop, at least N distinct stops) run on the builder, company settings, account and the public form.

## Screen-reader notes

- **Builder canvas.** Each element is a `role="button"` named "Edit: <label>" with `aria-pressed`. The element's own preview inputs are inert previews of what a respondent sees; edit through the settings panel. Drag to reorder is mouse only; the toolbar's "Move up" and "Move down" (shown on the selected element) are the keyboard route.
- **Ranking.** Announced as a group "<question>: ranking, 1 is the most important". After a move the new position is spoken.
- **Signature.** Announced as "<question>: signature box", with the instructions as its description. The typed alternative is a normal text field.
- **Progress bar.** `role="progressbar"` with a value; the fill now moves by `transform`, so nothing reflows.
- Not tested with a real screen reader (VoiceOver or NVDA): these notes come from the accessibility tree and axe. Worth one hands-on pass before the independent re-score.

## Embedded forms (F-05)

A published form with "Allow embedding" ticked was loaded in a cross-site frame (host page on `localhost`, app on `127.0.0.1`, Chrome 158). The session cookie is `SameSite=Lax`, so none is stored or sent in that frame (confirmed from the request headers), yet the form lodges a copy: Laravel 13's request-forgery check accepts the same-origin request the frame makes to its own origin, and a Livewire component's state travels in its signed snapshot, so no session is needed. **F-05 does not reproduce.** The sweep now repeats this on every run and fails if an embedded form cannot lodge a copy. Left alone on purpose: setting the session cookie to `SameSite=None` would send the signed-in desk's cookie in every cross-site request and the embed does not need it.

What this does not cover: Safari and Firefox were not run (both block third-party cookies by default, which the result above does not depend on), and a form that uses a file upload inside an embed was not tested.

## Contrast

Fixed at the source, so no page carries a local override:

| Where | Was | Now |
| --- | --- | --- |
| `--red` in `welcome.blade.php` and `layouts/guest.blade.php` (the `mailto:` link on privacy, terms and cookies; the landing page's eyebrow) | `#d2232a` 4.2:1 on the paper-deep sheet | `#b81d24` 5.3:1 |
| Ranking row number on the public form and the builder, dark mode | the app's dark-mode blue on the document's light paper, 2.5:1 | the document's own accent |
| Builder page-break marker, dark mode | the app's dark-mode grey on light paper, 2.7:1 | the document's own muted token |
| Required mark and the signature hint on the Midnight preset | fixed light-paper colours on a dark sheet | tokens that follow the preset |
| Team and profile pages, dark mode | `#1a1a1a` headings on the dark desk | rebuilt on `--cb-*` tokens |

A test (`Ea7UxAccessibilityTest`) recomputes the contrast of every text token on every surface in both themes from `carbon.css`.

## Still open

- Owner-chosen accent colours and custom CSS on a form's theme are not checked: a pale accent on the light paper can fail. The sweep sees only the seeded form.
- The auth pages (login, register, two-factor challenge) still carry inline styles and the old paper; they are unreachable while the central sign-in is on, and EA-5's nonce CSP will decide their fate.
- No hands-on screen-reader pass (above).
