# Event page: `GET /events/{public_code}` (page override)

Page override for `design-system/MASTER.md`, as MASTER's opening section allows. Everything not listed here follows
MASTER: type families, spacing scale, radii, touch targets, content rules, reduced-motion rule, stack (Blade + plain
CSS in `public/marketplace-assets/site.css`, no build step, self-hosted fonts, no third-party requests).

Why an override: the P1 brief asks for a clean white, minimal page (near-black text, generous whitespace, one big bold
headline, pill badges, hairline borders, rounded card, restrained hover, a black call to action with white text, and no
canvas, 3D, tilt or marquee). MASTER v2's stage colours and hero effects stay on the home page.

## What the page shows

Title, date and time, venue, ticket types with prices, one buy button. Brief H, H-F1: also the
event description (only when one is stored — nothing renders when none is stored) and the
organizer's name from the event's organizer record, both below the venue block. Nothing else:
no cover, no calendar menu, no related events, no form.

## Colour

The page sets `<body class="page-event">` and re-points MASTER's semantic tokens there, so the shared bar, footer,
buttons and badges change with no new components.

| Token | Value | Use |
|---|---|---|
| `--ev-ink` | `#0A0A0A` | Text, headline, buy button background |
| `--ev-muted` | `#5C5C5C` | Labels, secondary lines, unavailable ticket types |
| `--ev-line` | `#E6E6E6` | Hairlines, panel border, badge border |
| `--ev-fill` | `#F4F4F4` | Filled pill for sold out and ended |
| page and panel | `#FFFFFF` | `--bg`, `--surface`, `--stage` |

Contrast: ink on white 19.8; muted on white 6.7; muted on fill 6.1; white on ink (buy button) 19.8; white on the
button's hover colour `#2B2B2B` 14.2. Hairlines are decoration only, never the sole carrier of information.

## Layout

One column on phones: badge, headline, facts, then the ticket panel. From 880px two columns: headline and facts on the
left, ticket panel on the right. Content lines up with the wordmark in the bar. No horizontal scroll at 320px; long
titles, venues and ticket-type names wrap.

- Headline: display family, weight 800, `clamp(2.25rem, 6.4vw, 4.25rem)`, line-height 1.16.
- Facts: a small muted label over a 19px semibold value. The date line carries the end time (when stored) and the
  timezone the times are shown in.
- Ticket panel: white, 1px hairline border, card radius. One row per ticket type: name left, price right in tabular
  numerals, hairline between rows.
- Buy button: full panel width, 52px tall, black with white text.

## States

| Page state | Badge | Buy button |
|---|---|---|
| on sale | টিকিট পাওয়া যাচ্ছে | shown |
| sold out (every type) | সব টিকিট শেষ | none; a one-line note instead |
| opens later | বিক্রি শুরু + date | none; note says when sales open |
| closed / no ticket types | বিক্রি বন্ধ / টিকিট শীঘ্রই | none; note |
| ended (start time has passed) | ইভেন্ট শেষ হয়েছে, or ইভেন্ট শুরু হয়ে গেছে while a stored end time is still ahead | none; note |

A ticket type that can't be bought right now gets its own pill (টিকিট শেষ, বিক্রি শুরু + date, বিক্রি বন্ধ) and muted
text. Available states use an outlined pill with a solid dot; unavailable states use a filled or muted pill with a
hollow dot, so the difference never depends on colour. Once the event has started, type rows carry no pills.

The rules for these states are the home card's (`HomeEventCards`); the page adds only "ended".

## Motion

None of its own. The button keeps the shared press feedback, and hover only darkens it. The page has no script of its
own; `site.js` finds nothing to attach to here.
