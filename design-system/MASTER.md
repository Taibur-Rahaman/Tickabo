# Tickabo public marketplace — design system (MASTER, v3)

Status: **sample, pending owner approval** (Task 22 redo v3). Owner direction, voice call 2026-11-26 ~20:13: cancel
any dark or Discord-like look; the home page must look like **21st.dev**: white, minimal, near-black type, hairline
borders, rounded cards, restrained hover, black primary button, clean nav with search.
v1 (light "printed ticket" agenda) and v2 (dark stage-lit hero with a 3D gallery) are superseded.

Global source of truth for every public marketplace page. Page overrides, if ever needed, go in
`design-system/pages/<page>.md`. Stack: Blade + plain CSS + plain JS in `public/marketplace-assets/`; no build step,
no framework, no Tailwind, no third-party requests (fonts self-hosted). No React or Tailwind code was copied from
any resource; every element below is re-implemented in vanilla CSS/JS.

## 1. What the page answers

Buyers: what's on, when and where, from what price, can I still get in, and can I keep it in my calendar with the
buy link. Organizers: why Tickabo, what you get, where to sign up (sign-up itself is Phase B).
Bangla first (copy, numerals, month and weekday names; the calendar week starts on Saturday).

## 2. Page structure

1. **Nav** (sticky, white, hairline bottom): wordmark; ইভেন্ট, ক্যালেন্ডার, আয়োজক হোন, প্রশ্ন; a search box with a
   `/` key hint; black "টিকিট দেখুন" button. On phones: wordmark + button (search lives in the hero).
2. **Hero** (centred): one truthful pill ("এখন টিকিট বিক্রি চলছে" only when an event is on sale right now), the
   headline "ইভেন্ট খুঁজুন। টিকিট কাটুন।", one subline, a search box with a black "টিকিট খুঁজুন" button.
   Search is a normal GET form on `/` using the public listing's own `q` filter (title or venue).
3. **Proof strip**: one centred line with a real number, the count of published upcoming events from the same
   listing query. Omitted when the count is zero and while a search is active. No other numbers, no logos.
4. **সব ইভেন্ট**: card grid, soonest first. The first card is a feature card (two columns on wide screens).
5. **ক্যালেন্ডার**: month grid with per-day count pills; selecting a day shows that day's events and the next dates.
6. **ইভেন্ট আয়োজক হোন**: short heading, why Tickabo, facilities (built features only), a sign-up entry card
   (disabled until Phase B). Organizer pricing terms never appear on a public page.
7. **প্রশ্ন আর উত্তর**: five questions, hairline dividers, answers true of Tickabo today.
8. **Footer**: wordmark, links, small print.

## 3. Colour (primitive → semantic), exact hex

| Primitive | Hex | Use |
|---|---|---|
| `--c-white` | `#FFFFFF` | Page and every surface |
| `--c-black` | `#000000` | Headlines, primary buttons, selected calendar day |
| `--c-text` | `#171717` | Body text (the brief asks for near-black body text) |
| `--c-muted` | `#666666` | Secondary text |
| `--c-faint` | `#A3A3A3` | Past days and sold-out date numerals only (never information on its own) |
| `--c-hair` | `#E5E5E5` | Hairline borders, dividers |
| `--c-hair-strong` | `#BDBDBD` | Border on hover |
| `--c-wash` | `#F5F5F5` | Date block, sample banner, quiet fills |
| `--c-live` / `--c-live-bg` | `#0B5D56` / `#E7F3F0` | "টিকিট পাওয়া যাচ্ছে" pill (Tickabo teal, kept from v1/v2) |
| `--c-sold` / `--c-sold-bg` | `#B42335` / `#FCECEE` | "সব টিকিট শেষ" pill |

Semantic: `--bg`/`--surface` white, `--text` #171717, `--text-strong` black, `--text-muted` #666666, `--line`
#E5E5E5, `--line-hover` #BDBDBD, `--wash` #F5F5F5, `--cta`/`--on-cta` black/white, `--focus` black.

Contrast (WCAG 2.x): text on white 17.9:1; muted on white 5.7:1, on wash 5.3:1; white on black 21:1; live pill
6.8:1; sold pill 5.7:1. Colour is never the only signal: every state is written in words.

Note: on the live 21st.dev page the primary button is blue; the owner/PM brief asks for black, and the brief wins.

## 4. Typography (pairing unchanged)

| Role | Family |
|---|---|
| Bangla everywhere + Latin body | Hind Siliguri 400/600/700 (self-hosted woff2) |
| Latin display: wordmark, event titles | Big Shoulders (variable opsz/wght, self-hosted woff2) |

Scale: hero `clamp(2.75rem, 9vw, 5.5rem)` weight 700, line-height 1.08, letter-spacing −0.02em, black, centred;
section headings `clamp(1.75rem, 4vw, 2.5rem)` weight 700; body 17px/1.6; small 15px; pills 13px weight 600.
Sentence case. No all-caps labels, no tracked eyebrows, no single coloured word in a headline.

## 5. Spacing, borders, shapes, buttons

- Spacing scale (px): 4, 8, 12, 16, 24, 32, 48, 72, 112. Sections are 72px apart, separated by one hairline.
- Borders: 1px `--line` everywhere; hover darkens to `--line-hover`. No shadows.
- Radius by role: panels (calendar, sign-up card) 24; cards 16; date block 11; inputs 12; buttons 10; pills 999.
- Buttons: black (primary, `টিকিট খুঁজুন`, `টিকিট দেখুন`, `টিকিট কিনুন`, `সাইন আপ করুন`), line (white with
  hairline, `ক্যালেন্ডারে রাখুন`). Height 44px (36px in the nav). Hover: black → #262626, line → darker border.
- Pills: state (on sale, sold out, opens later, closed), "নমুনা (Sample)" on every sample card, hero pill, time pill
  in the date block, per-day count pill in the calendar.

## 6. Cards

White, 1px hairline, radius 16, 6px inner padding. Top: the **date block** (wash panel: big Bangla day numeral,
weekday, month, time pill), since events have no poster field. Then state pill (+ Sample pill), title (Big Shoulders
for Latin, Hind Siliguri for Bangla), venue, date and time, "শুরু ৳X থেকে" or "ফ্রি টিকিট", and two buttons: black
"টিকিট কিনুন" and line "ক্যালেন্ডারে রাখুন" (Google Calendar link, Apple .ics; both carry the purchase link).
Variation without a second card system: the feature card (soonest event, two columns wide, large date block), sold
out (greyed numerals and title, red pill), opens later (date in the pill), free (price line changes).
Hover: `translateY(-2px)` + border darkening. Nothing else (no tilt, glow, sheen or overlay).

## 7. Motion tokens

| Token | Value | Source |
|---|---|---|
| `--rise-distance` | 40px | MotionSites (hero headline translateY 40px → 0) |
| `--rise-duration` | 0.8s | MotionSites |
| `--rise-ease` | cubic-bezier(.16, 1, .3, 1) | MotionSites |
| `--rise-stagger` | 90ms | ours (MotionSites says "staggered", no value) |
| `--hover-duration` / `--hover-ease` | 0.18s / cubic-bezier(.2, .7, .2, 1) | ours (FeralUI publishes no values we could read) |

Only the four hero rows (pill, headline, subline, search) rise, once, on load. Nothing else moves by itself.
`prefers-reduced-motion: reduce` switches off every animation and transition.

## 8. Resource provenance (owner's resources only)

| Resource | Taken in v3 | Left out, and why |
|---|---|---|
| 21st.dev (https://21st.dev) | **The look.** Checked live: white page, big bold black centred headline, grey subline, nav with logo, links, search box with a key hint and a primary button, a hairline-bordered rounded showcase panel, a one-line social-proof strip, short bold section headings, an FAQ ("Questions before you join") and a minimal footer. Re-implemented in plain CSS: centred hero, nav search with `/` hint, black primary buttons, hairline cards and panels, pills, proof strip (real count only), FAQ with hairline dividers. | Its React/Tailwind code; its logo wall and user count (we have no such numbers, so none are shown); its blue button colour (brief asks black). |
| MotionSites (https://motionsites.ai, mirror https://github.com/xiiiabu/motionsites.ai) | The hero rise only: 40px, 0.8s, cubic-bezier(.16, 1, .3, 1), staggered. | Everything else, including liquid-glass looks (glassmorphism is banned). |
| Originkit (https://originkit.dev) | Nothing. | Its animated text effects and stacked-card motion conflict with the restrained 21st.dev look. |
| Lightswind UI (https://lightswind.com) | Nothing. | 3D hover gallery, tilt cards, radial glow and direction-aware hover conflict with "hover = subtle lift + border darkening only". The v2 gallery is removed. |
| Three.js (https://threejs.org) | Nothing. | A canvas/WebGL hero breaks the clean white look. Capability noted: it is the one resource whose code could ship here (plain JS, vendored under `public/`, no build) if a later brief wants it. The v2 shader is removed. |
| FeralUI (https://feralui.dev) | Nothing measurable. | Stamp date picker, PullCord, spring overshoot, squash-and-stretch, mascot and claw CAPTCHA are too playful. The brief allowed its "quiet ease values" for the hover; none were readable, so the hover ease is ours. |
| bohurup post (Figma) | Nothing. | **Missing**: no link found. The owner needs to send it. No URL was guessed. |
| Agent Router | Nothing. | Not a UI resource (an AI gateway and an MCP server). |

## 9. Content rules

Every number on a public page comes from the database (event count, prices, availability, per-day counts).
No testimonials, logos, user counts or invented events on the production path. Facilities and FAQ answers describe
only what Tickabo does today. Organizer pricing terms never appear on a public page (test-enforced).

## 10. Anti-patterns

Dark or Discord-like chrome, neon, chunky playful cards; purple/blue gradients; glassmorphism; one uniform card
repeated with no variation; warm cream + terracotta; near-black + acid green; broadsheet zero-radius layouts; tracked
all-caps eyebrows; middle-dot meta strings; "WORD — fragment" labels; monospace data labels; `→` on links; fade-up on
every section; shadows as decoration; canvas/WebGL backgrounds; tilt, glow, sheen; AI, stock or hotlinked images;
third-party fonts.

## 11. Phase B fit

- Event page `/events/{EV code}`: the feature-card layout at full width plus ticket-type rows (pill + price +
  quantity), black "টিকিট কিনুন", the same Add to Calendar menu. Checkout after Task 20.
- Calendar page: this calendar at full width.
- Organizer sign-up: enable the sign-up card (account + admin approval); pricing terms appear only after sign-up.
- Posters: if a poster field is added, it replaces the date block's wash panel; the date stays as a pill on top.
