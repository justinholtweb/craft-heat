# Accessibility

Heat's control panel screens — the overview, the runs list and a run's detail — and its settings
aim to meet **WCAG 2.2 level AA**. This file says what that means in practice, what has been checked
and how, what has not been checked yet, and what is known to fall short.

## Status

**Target: WCAG 2.2 AA. Status: partially verified.** The markup, colours, script and copy were
reviewed and changed against the criteria below; every colour pairing Heat chooses has had its
contrast calculated in both of Craft 6's control panel themes; and the test suite renders every
screen through a real Craft 6 install and checks it. The screens have **not** been used in a browser
with a keyboard, a screen reader or an automated checker — the environment this pass was done in
runs Craft headless. Until that is done, treat this as "designed to conform", not "confirmed to
conform". The gaps are listed under [Not yet verified](#not-yet-verified).

## What was checked, and how

| Check | How | Result |
| --- | --- | --- |
| Text and non-text contrast for Heat's own colours | Calculated with the WCAG 2.x relative-luminance formula from the light and dark palettes in Craft 6.0.0-beta.2's control panel stylesheet (`craftcms/cms-assets`, `cp-*.css`) | Table below. Every pairing passes in both themes. |
| Heading order and landmarks | Read through every template | One `h1` per screen, drawn by Craft from the `CpScreenResponse` title; Heat's headings start at `h2` (a visually hidden "Summary" heading introduces the headline figures) and don't skip levels. Heat adds no landmarks, so none are duplicated; each scrollable table is a labelled `region`. |
| Data tables | Read through every template | Every table has a `<caption>` (visually hidden, since the heading above says the same), `scope` on every header, and a row header in the first column. Numbers are right-aligned with CSS only, so reading order is unchanged. |
| Forms | Read through the templates and `settingsUi()` | The traffic-mix select has a `<label>` and `aria-describedby` for its hint. Settings are drawn by Craft's Ui toolkit (`Field::make()` with `instructions()`), which labels each control and ties its instructions and errors to it. No setting is required, so none is marked. |
| Screens render | Pest feature tests over the overview, runs, a run, the settings screen and the status endpoint | All render; the tests also check the live region is present. |
| Colour is never the only signal | Read through templates, CSS, script and console output | See [Changes](#changes). |
| Console output | Read through the commands | Verdicts and finding levels are words; Symfony Console drops colour when `NO_COLOR` is set or output isn't a terminal. |
| MCP and GraphQL descriptions | Read through `src/Mcp` and `src/Gql` | Plain sentences, units spelled out, the meaning of each enum value given. |

### Contrast

Ratios are against the surface each colour appears on — `#fff` (`--color-base-50`) in the light
theme and `#26313c` in the dark. AA needs 4.5:1 for normal text, 3:1 for large text and 3:1 for
graphics that carry meaning.

| Foreground on background | Light | Dark | Used for |
| --- | --- | --- | --- |
| `--c-text-default` on surface | 12.29:1 | 10.60:1 | body text |
| `--c-text-quiet` on surface | 5.45:1 | 6.13:1 | labels, notes, secondary text |
| `--c-text-quiet` on `--color-base-100` | 5.03:1 | 5.08:1 | secondary text on a raised panel |
| `--c-color-success-on-quiet` on `--c-color-success-fill-quiet` | 8.21:1 | 6.81:1 | "Comfortable" verdict |
| `--c-color-warning-on-quiet` on `--c-color-warning-fill-quiet` | 8.11:1 | 6.80:1 | "Queueing" verdict, warning notes |
| `--c-color-danger-on-quiet` on `--c-color-danger-fill-quiet` | 8.17:1 | 6.70:1 | "Falling over" verdict, critical notes |
| success / warning / danger `on-quiet` text on surface | 9.62 / 9.52 / 9.50:1 | 8.86 / 8.87 / 8.82:1 | the headline figures |
| emerald-600 / yellow-600 / red-600 bar on surface | 5.50 / 5.49 / 5.47:1 | 6.12 / 6.11 / 6.14:1 | load bars |
| `--c-text-link` focus outline on surface | 5.48:1 | 6.13:1 | `:focus-visible` outline |

Table rules use `--c-color-neutral-border-quiet` (2.57:1 in the light theme); they are decoration,
not the only way to tell rows apart, so 1.4.11 does not apply to them.

## Changes

- **Verdicts and states are words, never only colour.** The ladder's verdict is a word with a symbol
  (✓ ◐ ✕) beside it, then colour. Every load bar has its percentage written beside it, and the bar
  itself is `aria-hidden` as a picture of that number. Every coloured note starts with "Critical:",
  "Warning:" or "Note:". The binding resource carries a "first to run out" badge, and an inferred
  value an "inferred, not read" one.
- **Nothing is only in a tooltip.** Heat 5 put the utilisation figure in a `title` on the bar; it is
  visible text now.
- **Contrast** uses Craft 6's semantic tokens, with light-theme fallbacks, so it follows the control
  panel into dark mode — the numbers above.
- **Tables**: captions, `scope`, row headers, a real heading for the verdict column (Heat 5's was
  blank), a hidden label on the runs list's actions column, and each Delete button says which run it
  deletes. Wide tables scroll inside a focusable, labelled region rather than the whole page.
- **Abbreviations**: `rps`, "Requests/s", `ms` and `s` are `<abbr>` elements with their expansion;
  "Typical" and "Slowest 5%" are explained in a sentence above the ladder; an em-dash standing for
  "no value" is hidden and replaced by words for screen readers.
- **The headline figures** are a description list, so each number is read with its label.
- **The traffic-mix picker** no longer navigates the moment its value changes (Heat 5's did), which
  moved keyboard users away mid-choice (3.2.2). It is a GET form with a "Show this mix" button.
- **A queued pass is announced.** The overview has a polite, atomic live region that says when a pass
  is queued, running, failed or finished, and offers a link to show the new projection once it has
  finished. The region is in the page from the start, so a screen reader is already watching it when
  it changes, and only writes when its text actually changes.
- **Destructive actions ask first**: deleting a run confirms with the run's name.
- **Focus**: `:focus-visible` outlines for everything Heat draws itself; Craft styles its own
  controls.
- **Motion**: Heat animates nothing; a `prefers-reduced-motion` block makes sure nothing added later
  does without asking.
- **Forced colours** (Windows high contrast): load bars keep an outline and a visible fill, badges and
  verdicts a border.
- **Console**: every row still says its verdict in words; colour follows `NO_COLOR`.

## Not yet verified

These need doing on a real Craft 6 install, in a browser, before claiming conformance:

- A **keyboard-only pass** through every screen, including Craft's icon picker on the settings
  screen, the scrollable table regions and the status line's link.
- A **screen reader pass** — VoiceOver with Safari and NVDA with Firefox at least — over the headline
  figures, both tables and the live region. None has been run.
- An **automated check** (axe or similar) on the rendered screens. None has been run.
- **Zoom and reflow** at 400% and 320 CSS pixels wide.
- **Text spacing** (1.4.12) overrides.
- The live region's behaviour inside Craft 6's Inertia navigation: the script re-attaches after
  `inertia:navigate`, which has been reasoned about but not watched.

## Known limitations

- `<abbr title>` is announced inconsistently by screen readers; "requests per second" is written out
  in full in the headline, where it matters most.
- The load bar's width is an inline `style`, because it is data rather than presentation.
- The bullet markers in advice lists are decorative and not announced.
- The status line polls every five seconds while a pass is queued or running, and stops when it
  finishes or fails; a pass left queued with no worker keeps it polling until the page is left.

## What Craft is responsible for

Heat renders inside Craft's control panel and leans on it for: the screen `h1` and landmarks, the
sidebar and navigation (including the custom label and icon, which Craft draws), flash messages and
their announcement, the settings screen's form markup and error association, the icon picker, focus
styles on Craft's own controls, the colour tokens and the dark theme. Problems with any of those
belong with Craft — [craftcms/cms issues](https://github.com/craftcms/cms/issues).

## Reporting a problem

Open an issue at [justinholtweb/craft-heat](https://github.com/justinholtweb/craft-heat/issues) with
the screen, what you were trying to do, and the browser and assistive technology you were using.
Accessibility problems are treated as bugs, not feature requests.
