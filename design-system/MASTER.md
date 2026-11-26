# Tickabo public marketplace — design system (MASTER, v2)

Status: **sample, pending owner approval** (Task 22 redo). v1 (light "printed ticket" agenda) was rejected by the
owner as generic. v2 keeps the Bangladeshi colour roots and Bangla-first type, and moves the boldness into one
place: a stage-lit hero with a 3D featured-events gallery.

Global source of truth for every public marketplace page. Page overrides, if ever needed, go in
`design-system/pages/<page>.md`. Stack: Blade + plain CSS + plain JS in `public/marketplace-assets/`. No build step,
no framework, no Tailwind, no third-party requests (fonts self-hosted).

## How this was produced

UI/UX Pro Max workflow, by hand: Step 1 product analysis, Step 2 design system (pattern, style, colour, type,
effects, anti-patterns), Step 2b persisted here, Step 3 targeted UX checks, Step 4 stack notes. The skill's
`search.py` and CSV data were not available, so no database match is claimed. Then reviewed against the Anthropic
frontend-design tell list (see §11). Structure benchmark: Tickify home and /events (studied, not copied).

## 1. Product analysis

| Question | Answer |
|---|---|
| Product | Two-sided ticket marketplace: buyers find events and buy; organizers sign up and sell |
| Market | Bangladesh first, Bangla first (copy, numerals, months, weekdays; week starts Saturday) |
| Audience | Mostly phones on mobile data, bright light, carrier NAT |
| Home page jobs | 1. what's on and can I still get in; 2. pick a date; 3. keep it in my calendar with the buy link; 4. organizers: why Tickabo, sign up |
| Beat Tickify on | A real event calendar and Add to Calendar (Tickify's home and /events have no calendar or date filter); honest availability; no unverifiable claims |
| Missing today | Event photos/posters (no field). Covers are typographic, built from the event's own data |

## 2. Page structure (top to bottom)

1. **Bar** on the stage colour: wordmark, ইভেন্ট, ক্যালেন্ডার, ইভেন্ট আয়োজক হোন (marigold).
2. **Hero = the one bold moment.** WebGL "stage light" haze behind a two-line Bangla headline, primary and
   secondary actions (like Tickify's "Browse events" / "Start selling"), a real count ("সামনের ১৪ দিনে Nটি ইভেন্ট"),
   then the **featured gallery**: the next six events as covers; one is open (full colour, forward in Z, details
   panel), the rest are narrow, greyed strips. Hover/focus/tap/arrow keys choose.
3. **Calendar** (quiet): month grid (Saturday first) with per-day counts; selecting a day shows that day's events,
   venue, time, availability, and the next dates with their counts.
4. **All events** (quiet): card grid, soonest first; the first card is a wide lead card. Each card: cover, date and
   time, title, venue, "শুরু ৳X থেকে" / "ফ্রি টিকিট", availability badge, "টিকিট কিনুন", "ক্যালেন্ডারে রাখুন"
   (Google Calendar link / Apple .ics, both carrying the purchase link).
5. **Become an Event Organizer** (quiet): why Tickabo, what you get (only features that exist), sign-up form.
   Organizer pricing terms are never shown here or anywhere public (owner rule); they appear after sign-up.
6. Footer.

## 3. Colour (primitive → semantic)

| Primitive | Hex | Source |
|---|---|---|
| `--c-night-teal` | `#0B4A44` | Stage colour: deep rickshaw-enamel teal (clearly teal, not a near-black) |
| `--c-rickshaw-teal` | `#0B5D56` | Brand, links, event-day cells, buy button |
| `--c-gada` | `#F4A51C` | Marigold (gãda): primary action, selected day, stage light, focus ring |
| `--c-sindoor` | `#C42A3C` | Second stage light, sold out |
| `--c-ink` | `#17201D` | Text |
| `--c-paper` | `#F1F4EF` | Page (cool, not cream) |
| `--c-stock` | `#FFFFFF` | Cards, panels |
| `--c-slate` | `#56635E` | Secondary text |
| `--c-mist` | `#B9D3CC` | Secondary text on stage |
| `--c-line` | `#D5DDD7` | Hairlines |
| `--c-teal-tint` | `#E2EEEA` | Organizer band, sample tags |

Semantic: `--bg` paper, `--surface` stock, `--text` ink, `--text-muted` slate, `--brand` rickshaw-teal,
`--stage`/`--on-stage`/`--on-stage-muted` night-teal/paper/mist, `--accent`/`--on-accent` gãda/ink,
`--danger`/`--on-danger` sindoor/stock, `--rule` line, `--focus` gãda.

Contrast: ink on paper 15.0; slate on paper 5.7; paper on night-teal 9.1; mist on night-teal 6.4; gãda on night-teal 4.9 (nav link, bold); ink on gãda 8.1;
stock on teal 7.7; stock on sindoor 5.6. Gãda is never text on white. Colour never carries meaning alone.

Cover treatments (six, chosen by a hash of the title so they stay stable): marigold + halftone dots; sindoor +
diagonal stripes; teal + marigold rings; teal-tint + nakshi-kantha running stitch; ink + ruled lines; paper +
marigold quarter-discs. Sold out turns the cover grey.

## 4. Typography

| Role | Family | Why |
|---|---|---|
| Bangla (all) + Latin body | Hind Siliguri 400/600/700 | Brief requirement; its Latin is Hind, so mixed lines share a baseline |
| Latin display: event titles, wordmark | Big Shoulders (variable opsz/wght) | Condensed gothic from civic/rail signage: gig-poster and ticket type; long English titles fit a phone. Not Inter |

Hero headline `clamp(2.5rem, 7.4vw, 5.25rem)`, line-height 1.12 (Bangla needs the room). Body 17px/1.6.
Sentence case, no all-caps labels, no tracked eyebrows, no one-word accent colour in headlines.

## 5. Layout and shape

Mobile first; no horizontal scroll at 320px (the gallery stacks vertically on phones). Max width 1200px.
Radius by role: cards 18, covers 12, buttons 12, day cells 10, badges pill. Shadows teal-tinted, two-layer.
Touch targets ≥ 44px (inputs/buttons 48px).

## 6. Motion

| Moment | Spec | Trigger |
|---|---|---|
| Hero entrance (the only unprompted motion) | lines, actions, gallery rise 22px, 1s, `cubic-bezier(.16,1,.3,1)`, 110ms stagger | page load, once |
| Stage shader | ridged-noise haze, ~30fps, half resolution, pointer nudges the marigold light | ambient; paused off-screen/hidden tab; one static frame with reduced motion or Save-Data |
| Gallery | width 1.25s + translateZ, filter 3s, `cubic-bezier(.1,.7,0,1)` | hover, focus, tap, arrow keys |
| Card tilt + foil sheen | ≤5° tilt, sheen follows pointer, spring release | fine pointer only |
| Presses | scale .95 in 80ms, spring back | any button |
| Magnetic primary button | follows pointer ≤ ~8px | fine pointer only |

`prefers-reduced-motion: reduce` turns off every animation and transition.

## 7. Components

Bar, hero, gallery item (cover + toggle + details panel), cover (six treatments + used), calendar month, day cell
(empty / has events / selected / today / past), day panel (events + next dates), event card (+ lead), badge
(on sale / sold out / opens later / closed), Add-to-calendar menu (native `<details>`), buttons (primary, ghost,
buy, quiet), organizer facility list, sign-up form, sample tag, sample banner, empty state.

## 8. Content rules

Every number on a public page comes from the database (counts, prices, availability). No testimonials, partner
logos, "trusted by" figures or invented events on the production path. Organizer facilities list only what is
built. Organizer pricing terms never appear publicly (enforced by a test).

## 9. Anti-patterns

Purple/blue gradients; glassmorphism (including "liquid glass"); uniform card grids with one radius and one grey
shadow; warm cream + terracotta; near-black + single acid accent; broadsheet hairline layouts; tracked all-caps
eyebrows; middle-dot meta strings; "WORD — fragment" labels; `→` on links; monospace data labels; fade-up on every
section; emoji icons; AI or stock images; placeholder grey boxes as design; third-party fonts/CDNs.

## 10. Phase B fit

Event page `/events/{EV code}`: lead-card layout at full width + ticket-type rows + the same Add-to-calendar menu.
Calendar page: the home calendar, full width, with filters. Organizer sign-up: wire the existing form after
approval (account + admin approval), dashboard after sign-up. Checkout: card + summary panel, after Task 20.
Real posters: replace the cover's background, keep the date block and title treatment.

## 11. Anti-slop review

- v1 rejected: a quiet light agenda read as a template. v2 spends boldness in the hero only.
- Glass: MotionSites' "liquid glass" was not used. The Task 22 brief bans glassmorphism.
- Hero: not "big number + stat + gradient". It's a real two-week count, and the haze is functional stage light behind the actual events.
- Cards: varied cover treatments and a lead card. It's not one card repeated.
- Labels: no eyebrows, middle dots or arrows. Calendar and badges use plain Bangla words.
- Motion: one entrance sequence. Everything else answers a pointer, tap or key.
