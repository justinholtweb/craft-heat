# Accessibility

Heat's control panel screens — the overview, the runs list, a run's detail and the settings — aim
to meet **WCAG 2.2 level AA**. This file says what that means in practice, what has been checked and
how, what has not been checked yet, and what is known to fall short.

## Status

**Target: WCAG 2.2 AA. Status: partially verified.** The markup, colours and copy have been
reviewed and changed against the criteria below, and every colour pairing Heat chooses has had its
contrast ratio calculated. The screens have **not** yet been tested in a browser with a keyboard, a
screen reader or an automated checker — the environment this pass was done in has no Craft
installation to render them in. Until that is done, treat this as "designed to conform", not
"confirmed to conform". The gaps are listed under [Not yet verified](#not-yet-verified).

## What was checked, and how

| Check | How | Result |
| --- | --- | --- |
| Text and non-text contrast for Heat's own colours | Calculated with the WCAG 2.x relative-luminance formula, from the colour values in Craft 5.10's control panel stylesheet (`vendor/craftcms/cms/src/web/assets/cp/dist/css/cp.css`) | Table below. Two pairings that failed were replaced. |
| Heading order and landmarks | Read through every template | One `h1` per page, drawn by Craft; Heat's headings start at `h2` and don't skip levels. Heat adds no landmarks of its own, so none are duplicated. |
| Data tables | Read through every template | Every table has a `<caption>`, `scope` on every header cell, and a row header in the first column. |
| Form labels, instructions and errors | Read through the settings template, and Craft's `_includes/forms/field.twig` | Every control is drawn through Craft's field macros, which label it and point `aria-describedby` at its instructions and errors. Every settings field is now given its errors. No setting is required, so none is marked as such. |
| Templates compile | Each template tokenised and parsed with Twig | All six parse. |
| Colour is never the only signal | Read through templates, CSS and console output | See [Changes](#changes). |
| Console output | Read through the console controllers | Verdicts are words; `NO_COLOR` turns colour off. |
| MCP and GraphQL descriptions | Read through `src/mcp` and `src/gql` | Plain sentences, with units and the meaning of each enum value spelled out. |

### Contrast

Ratios are against the background each colour actually appears on. AA needs 4.5:1 for normal text,
3:1 for large text (Heat's 28px semibold hero figures) and 3:1 for graphics that carry meaning.

| Foreground | Background | Ratio | Used for |
| --- | --- | --- | --- |
| `--fg-subtle` (gray-550) | white | 5.88:1 | labels, notes, secondary text |
| `--fg-subtle` (gray-550) | gray-100 | 4.96:1 | the "inferred" / "estimated" badges |
| `--fg-subtle` (gray-550) | gray-050 | 5.46:1 | secondary text in a hovered table row |
| `--fg-success` (teal-700) | white | 5.47:1 | "Comfortable up to" figure |
| `--fg-warning` (amber-700) | white | 5.02:1 | "Estimates" figure, warning labels |
| `--fg-error` | white | 5.07:1 | "Falls over at" figure, the binding resource, critical labels |
| teal-800 | teal-550 at 16% over white / gray-050 | 6.41:1 / 6.01:1 | "Comfortable" verdict |
| amber-800 | orange-400 at 20% over white / gray-050 | 6.04:1 / 5.67:1 | "Queueing" verdict |
| red-700 | `--fg-error` at 16% over white / gray-050 | 4.99:1 / 4.66:1 | "Falling over" verdict |
| teal-700 bar | gray-200 track | 3.79:1 | load bar, comfortable |
| amber-700 bar | gray-200 track | 3.48:1 | load bar, queueing |
| `--fg-error` bar | gray-200 track | 3.51:1 | load bar, falling over |

Replaced because they failed:

| Was | Ratio | Where |
| --- | --- | --- |
| `--enabled-color` (teal-550) text on white | 3.03:1 | "Comfortable up to" figure, "Comfortable" verdict (2.56:1 on its own tint) |
| `--pending-color` (orange-400) text on white | 2.26:1 | "Estimates" figure, "Queueing" verdict (1.93:1 on its own tint) |
| orange-400 bar on gray-200 | 1.57:1 | load bar, queueing |

The control panel in Craft 5.10 has no dark theme — its stylesheet has no `prefers-color-scheme`
rules — so there was no dark palette to check. Heat uses Craft's custom properties throughout, with
literal fallbacks only where a token might be missing, so it follows whatever Craft does.

## Changes

- **Verdicts and states are words, never only colour.** The load ladder's verdict was already text;
  now every load bar has its percentage written beside it (the bar is hidden from screen readers as
  a picture of that number), and every coloured note says "Critical", "Warning" or "Note" above its
  text. The binding resource carries the words "runs out first" for screen readers as well as its
  red text.
- **Nothing is only in a tooltip.** The utilisation figure used to be in a `title` attribute on the
  bar; it is now visible text.
- **Contrast**: the text and bar colours above.
- **Tables** gained captions (visually hidden, since the heading above already says it), `scope` on
  every header, row headers, and a real heading for the verdict column, which was blank. The runs
  list's empty "actions" header now has a hidden label, and each Delete button says which run it
  deletes.
- **Abbreviations**: `rps` and "Requests/s" are `<abbr>` elements with "requests per second".
- **The headline figures** are a description list (`dl`), so each number is read with its label.
- **The traffic-mix picker** no longer reloads the page the moment its value changes. Arrowing
  through a select fires a change for every option in some browsers, so a keyboard user was being
  navigated away mid-choice (WCAG 3.2.2). It now has a "Show this mix" button.
- **A queued pass is announced.** The overview has a polite live region that says when a pass is
  queued, running, failed or finished, and offers a link to reload once it has finished, so nobody
  has to reload the page to find out. The region stays in the page while empty, collapsed rather
  than hidden, because some screen readers miss changes to a region that wasn't there before. The
  Measure button points at it with `aria-describedby`.
- **Settings errors** are passed to every field, so Craft ties each message to its control.
- **Inline styles** moved into the stylesheet, so a user stylesheet can override them.
- **Focus**: `:focus-visible` outlines for the links Heat draws itself; Craft styles its own
  controls.
- **Motion**: Heat animates nothing; a `prefers-reduced-motion` block makes sure nothing added later
  does without asking.
- **Forced colours** (Windows high contrast): load bars keep an outline and a visible fill, and
  verdicts a border.
- **Console**: colour follows `NO_COLOR`, and every row still says its verdict in words.

## Not yet verified

These need doing on a real Craft install before claiming conformance:

- A **keyboard-only pass** through every screen, including Craft's icon picker on the settings page
  and the live status line's reload link.
- A **screen reader pass** — VoiceOver with Safari and NVDA with Firefox at least — over the
  headline figures, both tables and the live region. No screen reader has been run.
- An **automated check** (axe or similar) on the rendered pages. None has been run.
- **Zoom and reflow** at 400% and 320 CSS pixels wide. The tables do not wrap (`white-space:
  nowrap`) and rely on Craft's content pane to scroll horizontally, which tables are allowed to do
  under 1.4.10, but it has not been looked at.
- **Text spacing** (1.4.12) overrides.
- The **live region's timing**: it polls every five seconds while a pass is queued or running, and
  stops after half an hour.

## Known limitations

- `<abbr title>` is announced inconsistently by screen readers. "Requests per second" is written out
  in full in the headline, which is where it matters most; inside the tables the abbreviation may be
  read as "r p s".
- The load bar's width is an inline `style`, because it is data rather than presentation.
- Deleting a run asks for no confirmation. That is a usability gap rather than an accessibility
  one, but it bites harder for anyone who has to work to find their place again.
- The bullet markers in advice lists are decorative and are not announced.
- The hero figures for "Comfortable up to" and "Falls over at" are coloured green and red; the label
  above each says what it is, so the colour adds nothing a reader needs.

## What Craft is responsible for

Heat renders inside Craft's control panel and leans on it for: the page `h1` and landmarks, the
sidebar and the navigation (including the custom label and icon, which Craft draws), flash
messages and their announcement, form field markup and error association, the icon picker, focus
styles on Craft's own controls, and the control panel's colour tokens. Problems with any of those
belong with Craft — [craftcms/cms issues](https://github.com/craftcms/cms/issues).

## Reporting a problem

Open an issue at [justinholtweb/craft-heat](https://github.com/justinholtweb/craft-heat/issues)
with the screen, what you were trying to do, and the browser and assistive technology you were
using. Accessibility problems are treated as bugs, not feature requests.
