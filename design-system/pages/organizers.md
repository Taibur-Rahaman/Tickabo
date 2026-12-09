# Organizer landing page: `GET /organizers` (Task 25, OD-039)

Page notes on top of `design-system/MASTER.md`. Same tokens, type, bar, footer and stage as the home page.
Nothing here overrides MASTER; this file records what is specific to this page. Tokens the page needs
that site.css does not define live at the top of `organizers.css`, mapped to the unified theme (--tk-*)
— the page must not invent its own palette.

Assets: `public/marketplace-assets/organizers.css` and `organizers.js`, loaded after `site.css` and `site.js`
through the layout's `head` section. No build step, no third-party request.

## Job

One reader: someone who runs events and is deciding whether to sell tickets here. The page has to answer
"what happens at my gate" and "what do I get", then take a sign-up. It does not sell to ticket buyers.

## Structure (top to bottom)

1. **Bar**: wordmark, ইভেন্ট (back to the home page), কেন Tickabo, যা যা পাবেন, সাইন আপ (marigold).
2. **Hero = the one bold moment.** The home page's stage (same shader, same static fallback) with a two-line
   headline, two actions and one line saying an admin approves the account. Beside it, the **gate demo**:
   a sample ticket and two gate phones. The visitor scans the ticket at either gate, then at the other. The first
   scan admits; the second is refused and names the gate that scanned first. The ticket goes grey and gets a
   ব্যবহৃত stamp. The demo is labelled as a sample, calls nothing, and says it shows the online case.
3. **কেন Tickabo** (quiet): five pairs. On the left, something the gate says on event day, set as a message
   bubble. On the right, what Tickabo does then. Only built features: offline scanning and how duplicates are
   settled on sync, first scan wins, Gate Codes, emailed tickets with the PDF entry pass, ticket themes.
4. **আয়োজক হিসেবে যা যা পাবেন** (quiet, accent-soft band): a rail with three stops in the order an event needs
   them: before the event (create the event; ticket types and counts), event day (Gate Codes; scan history),
   settling up (payout on request, done by hand by an admin). Descriptions only. A closing note says the
   working pages open after sign-up and admin approval.
5. **সাইন আপ** (stage colour again, so the page closes where it opened): three numbered steps for what happens
   after sign-up, and the form card. On success the card is replaced by the "awaiting admin approval" panel.
6. Footer.

## Decisions specific to this page

- **Numbers appear twice, both times for a real sequence**: the three stops on the rail are labelled by time
  (before, the day, settling up) and the sign-up steps are numbered ১ ২ ৩ in Bangla numerals.
- **The bubbles are structural.** A bubble means "someone at the gate said this". Nothing else on the page
  uses that shape.
- **Verdict colours carry words.** Admit is accent on accent-soft with "ঢুকতে দিন"; refuse is white on error red with
  "ঢুকতে দেবেন না". Each also has a mark (tick, cross). Colour is never the only signal.
- **Headline size** steps down from the home page's so each line stays whole beside the demo.
- **Motion**: the hero entrance (once, the MASTER sequence). Everything else answers a tap: the verdict
  springs in, the stamp lands, buttons press. Reduced motion switches all of it off.
- **Without JavaScript** the demo is a finished picture (gate 1 first, gate 2 second) and the form shows a
  line saying sign-up needs JavaScript. The page is served with a strict content security policy, so there
  are no inline styles or scripts in the view.

## Content rules for this page

- Organizer pricing terms never appear here: not in the page, the stylesheet, the script or this file.
  `OrganizerLandingTest` enforces it, as `HomePageTest` does for the home page.
- No amount, share or minimum is stated for payouts. The page says only that payout is on request and manual.
- No testimonial, partner logo, count or comparison with a named competitor.
- The page describes facilities in words. It carries no link, button or address for any organizer working
  page; those belong to the signed-in, approved organizer. The one link it offers after sign-up is the
  applicant's own application page (/organizer-application: status + ID proof) — the organizer flow's next step.
- The sign-up form has name, email and password, and nothing that could read as a choice of role. Signing up
  files a pending organizer application for the admin queue; the account is an organizer applicant, not a plain
  customer account, and the organizer role is granted only by admin approval.

## States

| Component | States |
|---|---|
| Gate phone | waiting (dashed viewfinder), admit, refuse |
| Sample ticket | fresh (theme accent, slightly turned), used (grey, straight, stamped) |
| Field | empty, focused, invalid (sindoor border and a message under the field) |
| Form | ready, sending (button disabled, label changes), error summary, replaced by the approval panel |
