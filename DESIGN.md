---
name: Miles Global Softwares
description: Two related looks, the dense signed-in applications and the public site, recorded from the code on 2026-12-09.
colors:
  app-primary: "#0058f5"
  app-sidebar: "#0a2260"
  app-ring: "#00a2f5"
  app-teal: "#03d5cd"
  app-canvas: "oklch(0.968 0.004 264)"
  app-panel: "oklch(1 0 0)"
  app-text: "oklch(0.21 0.03 264)"
  app-border: "oklch(0.912 0.006 264)"
  site-forest: "#02570C"
  site-forest-hover: "#013F08"
  site-green: "#237F02"
  site-green-hover: "#1B6A01"
  site-lime: "#74E105"
  site-pale-green: "#EAF8E0"
  site-silver: "#C9D3CB"
  site-muted: "#4A5A4D"
  site-line: "#E2E7E3"
  site-wash: "#F2F4F2"
  white: "#ffffff"
typography:
  app-title:
    fontFamily: "Segoe UI, -apple-system, BlinkMacSystemFont, Roboto, sans-serif"
    fontSize: "1.125rem"
    fontWeight: 600
  app-body:
    fontFamily: "Segoe UI, -apple-system, BlinkMacSystemFont, Roboto, sans-serif"
    fontSize: "0.9375rem"
    fontWeight: 400
    lineHeight: "1.375rem"
  app-small:
    fontFamily: "Segoe UI, -apple-system, BlinkMacSystemFont, Roboto, sans-serif"
    fontSize: "0.8125rem"
    fontWeight: 400
    lineHeight: "1.125rem"
  site-hero:
    fontFamily: "Inter Variable, Inter, sans-serif"
    fontSize: "3.25rem"
    fontWeight: 600
    lineHeight: 1.1
  site-section:
    fontFamily: "Inter Variable, Inter, sans-serif"
    fontSize: "2.25rem"
    fontWeight: 600
  site-body:
    fontFamily: "Inter Variable, Inter, sans-serif"
    fontSize: "1rem"
    fontWeight: 400
rounded:
  app: "0px"
  site-button: "0.5rem"
  site-card: "0.75rem"
components:
  app-button:
    backgroundColor: "{colors.app-primary}"
    textColor: "{colors.white}"
    rounded: "{rounded.app}"
    height: "2rem"
    padding: "0 0.75rem"
  site-button:
    backgroundColor: "{colors.site-forest}"
    textColor: "{colors.white}"
    rounded: "{rounded.site-button}"
    height: "2.75rem"
    padding: "0 1.25rem"
  site-button-hero:
    backgroundColor: "{colors.site-lime}"
    textColor: "{colors.site-forest}"
    rounded: "{rounded.site-button}"
    height: "2.75rem"
---

# Design

## Overview

There are two looks. Find out which one a screen belongs to before changing it.

| Look | Where | Source of truth |
| --- | --- | --- |
| **Applications** | the workspace, account and admin pages, and every product | `packages/ui/theme.css` and `packages/ui` components |
| **Public site** | the marketing pages in `central-app/resources/js/sites/public` | `central-app/resources/css/app.css` (`site-*` tokens) and `components/styles.ts` |

Applications are work tools: dense, square-cornered and quiet, with a navy sidebar, a light grey
canvas and white panels. The public site is roomier, with forest-green bands and the logo's greens.

Some products adjust the shared look in their own CSS. These are deliberate; keep to them in that app:

- **Petrol** (`petrol-app/resources/css/app.css`): navy primary actions, one slate scale, named status
  colours.
- **Logbook / Assets** (`logbook-app/resources/css/theme.css`): teal actions, a sidebar that stays open,
  10px card corners, taller form controls.
- **Booking** (`booking-app/resources/css/app.css`): booking status colours and the calendar.
- **Projects** (`project-management/resources/js/ui`): its own copy of the kit, and its own marketing look.

PRODUCT.md holds the owner's binding brand rules. Where this file and the CSS disagree, the CSS wins;
correct this file.

## Colors

**Applications.** Use the semantic tokens (`primary`, `muted-foreground`, `border`, `destructive`…), not
raw colours, so an app's own theme still applies. Status always has words beside the colour; use
`StatusBadge` tones: neutral, info, success, warning, danger.

**Public site.** The Dynamic Green MGS logo's colours (since 2026-12-12), each with a job:

- forest: links, bands, the hero, the footer and primary buttons; ink (near-black forest) for text;
- green: accent buttons and badge ribbons, with white text;
- lime: highlighted heading words, icons and outlines on forest; as a fill it carries forest text;
  never on white;
- pale green: soft icon tiles; grey-green: secondary text; greys: lines and pale sections.

Colours are solid everywhere: no gradients and no see-through tints.

Charts use `chart-1` to `chart-5`.

## Typography

- **Applications:** Segoe UI with system fallbacks. Small text is raised to 13px and 15px for legibility.
  Page titles are 18px semibold and panel titles 15px. Use `tabular-nums` for figures.
- **Public site:** Inter, self-hosted. Hero 32px on phones to 52px; section headings 26px to 36px; body
  16px to 18px. Use the `type` scale in `styles.ts`.
- No small label above a heading.

## Layout

**Applications** use `AppShell`: the sidebar (an icon rail that opens on hover or focus, or a pinned
sidebar where an app asks for it), a 52px sticky top bar with breadcrumbs, and the page with 12px of
padding. Below `lg` the sidebar is a drawer. Panels, toolbars and grids keep to 12px. Wide tables scroll
sideways inside their panel. Printing hides the shell.

**Public site:** `max-w-7xl` container, section spacing from `styles.ts`, and card rows that swipe
sideways on small screens and become a grid from `lg`.

Dark mode: the shared theme has dark tokens. Petrol and Booking are designed for light. Check an app's
own CSS before adding dark styles.

## Elevation & Depth

Applications are flat: a 1px border separates surfaces, and only overlays cast a shadow. Public cards
have a faint shadow that grows slightly on hover.

## Shapes

Applications: every `rounded-*` class resolves to 0 in the shared theme; only `rounded-full` (avatars,
dots) is round. Logbook sets its own small radii. Public site: 8px buttons, 12px cards.

## Components

Look for an existing component in this order: the app's own `resources/js/components`, then
`packages/ui`, then shadcn (style "new-york", lucide icons).

| Need | Use |
| --- | --- |
| Page title and main actions | `PageHeader` |
| A surface, its title row, filters, content | `Panel`, `PanelHeader`, `PanelToolbar`, `PanelBody` |
| A key figure | `StatCard`, only for figures people act on |
| Status | `StatusBadge` |
| Nothing to show | `EmptyState`, or `TableEmpty` inside a table |
| Table | `Table` from `packages/ui`, or the app's own table (`DataTable` in Booking and Petrol) |
| Money and currencies | `MoneyInput`, `CurrencyRates` |
| Confirmation and forms in a dialog | the app's `components/dialogs.tsx` |
| Find anything | `quick-search` (Ctrl+K) |

Table headers are small and grey; numbers align right. Buttons are 32px high in applications and 44px on
the public site.

States: say what is loading, offer the next step when empty, confirm success in the shell's status line,
and put an error beside its field with what to do about it.

Charts: use the library the app already has. Recharts is in Booking, Logbook, M&E and Petrol; Chart.js is
in Restaurant. Use Recharts where an app has none.

## Do's and Don'ts

**Do**

- Target WCAG 2.2 AA: visible focus, full keyboard use, labelled controls, enough contrast, and targets
  of at least 24px.
- Keep application screens dense and aligned; let tables carry the data.
- Change shared components in `packages/ui` only when every app should get the change, then check them all.
- Respect the reduced-motion setting.

**Don't**

- Add a second UI kit, or a second chart library to an app.
- Add gradients, see-through layers, decorative dashboard graphics or animation without a purpose.
- Wrap everything in cards, or nest cards.
- Use oversized headings or wide empty margins in applications.
- Use `window.confirm` or `window.alert`.
- Remove the public site's product badges and ribbons; they are kept on purpose.

**Known differences from these rules** (recorded, not yet fixed)

- Several shared components still use see-through tints, such as `hover:bg-primary/90` in `button.tsx`.
- `packages/ui/README.md` says the font is Inter; the theme uses Segoe UI.
- Petrol's CSS still names the red of the earlier logo.
