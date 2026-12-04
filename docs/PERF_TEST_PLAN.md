# Tickabo — Slow Phone & Slow Network Test Plan

Audit item #30 (performance audit, 2026-12-03): **Test on slow phones and
networks — APPLICABLE (Low, process).**

Evidence for the audit finding: no device/network testing exists in the repo
or docs — no throttling profile, no test-device list, no recorded result.
This document is the process that closes that gap. **No code change is
involved.**

## 1. Scope

Four flows, tested under slow conditions:

| # | Flow | URL / entry point |
|---|------|-------------------|
| 1 | Homepage | `/` |
| 2 | Event page | a published event detail page |
| 3 | Checkout | ticket purchase through to confirmation (test/sandbox payment only — never a live charge) |
| 4 | Scanner | scanner login → scan → offline sync (see §4) |

## 2. Method A — Chrome DevTools network throttling

Run by the PM in the owner's Google Chrome (the browser that holds the
signed-in sessions). No other browser is used for this test.

### 2.1 Setup

1. Open DevTools → **Network** tab → enable throttling.
2. Use the built-in presets **Slow 4G** and **Fast 3G**. Record the exact
   throughput / latency values DevTools shows for each preset at run time
   (do not copy numbers from memory — the preset definitions change).
3. Tick **Disable cache** for the cold-cache run; untick it for the
   warm-cache (repeat visit) run.
4. Run each flow **3 times** per profile and record the median.

### 2.2 What to record per run

- **Load** (DevTools Network tab `Load` event time)
- **DOMContentLoaded** time
- **Time to Interactive (TTI)** — from the Performance tab (or Lighthouse
  "Time to Interactive" if a Lighthouse run is used instead)
- **Largest Contentful Paint (LCP)** — from the Performance tab / Lighthouse
- **Transferred size** (Network tab footer, KB)
- **Requests** (count, Network tab footer)
- Notes: anything visibly broken, blank, or unusable while loading
  (e.g. layout shift, unresponsive buttons, images never arriving)

### 2.3 Run matrix

| Flow | Profile | Cache | Runs |
|------|---------|-------|------|
| Homepage | Slow 4G | cold | 3 |
| Homepage | Slow 4G | warm | 3 |
| Homepage | Fast 3G | cold | 3 |
| Event page | Slow 4G | cold | 3 |
| Event page | Fast 3G | cold | 3 |
| Checkout | Slow 4G | cold | 3 |
| Checkout | Fast 3G | cold | 3 |
| Scanner | Slow 4G | cold | 3 |
| Scanner | Fast 3G | cold | 3 |

## 3. Method B — Real low-end Android phone (Samsung A14)

The team already uses a **Samsung A14** as a test device — use that phone,
not a different one, so results stay comparable run to run.

### 3.1 Setup

1. Phone: Samsung A14 (record the exact model, Android version and
   Chrome version at run time in the results table).
2. Connection: **mobile data** (not Wi-Fi). Record the carrier and the
   signal type shown at run time (4G / 3G / H+).
3. Close other apps; clear Chrome cache before the cold-cache runs.
4. Run the same four flows as Method A, in the same order.

### 3.2 What to record per run

Same metrics as §2.2 where the phone can show them (use Chrome on the
phone with remote debugging from desktop Chrome if timings are needed
precisely; otherwise record wall-clock load time with a stopwatch and
note the method used). Plus, for every flow:

- Was the page usable before it fully loaded? (yes/no + note)
- Any tap that did nothing, or any button that stayed dead for > 2 s? (note)

## 4. Scanner offline-sync test (A14, mobile data)

This is the flow most likely to be used on a slow connection at a real
event gate, so it gets its own test.

1. On the A14, sign in to the scanner on mobile data and load the event's
   ticket list (online).
2. Turn on **Airplane mode** (or disable mobile data) — the scanner must
   keep working offline.
3. Scan at least **3 test tickets** while offline. Record: does each scan
   show an immediate accepted/rejected result?
4. Turn mobile data back on. Record:
   - Do the offline scans sync to the server? (check the dashboard /
     ticket list on desktop afterwards)
   - How long until all 3 show as synced?
   - Any duplicate or lost scans?
5. Repeat the offline portion with a **weak signal** (1 bar) instead of
   full airplane mode, if a weak-signal spot is available, and note the
   difference.

## 5. Results — baseline + post-fix repeat

Record results in the tables in §6. Rules:

- **No invented numbers.** Empty cells mean "not run yet", never "0".
- Record the date, tester, device, browser version, connection, and the
  exact throttling preset for every run — a number without its conditions
  is useless.
- **Baseline run:** as soon as this plan is approved, before the
  applicable audit fixes land.
- **Post-fix repeat:** after the applicable performance items land
  (gzip #8, caching headers #26, WebP on upload #2, skeleton screens #1,
  optimistic UI #13, request dedup #3), re-run the full matrix and add a
  second results table. The comparison is the proof the fixes helped.
- **Repeat cadence afterwards:** re-run the full matrix after any change
  that touches page weight, the scanner, or checkout — and at least once
  before each major release.

## 6. Results tables (template — fill in at run time)

### 6.1 Run conditions

| Field | Value |
|-------|-------|
| Date | |
| Tester | |
| Run type (baseline / post-fix repeat) | |
| Site version / commit | |
| Desktop Chrome version (Method A) | |
| Phone model / Android / Chrome version (Method B) | |
| Carrier + signal type (Method B) | |
| Throttling preset values as shown in DevTools | |

### 6.2 Method A — DevTools throttling results

| Flow | Profile | Cache | Run 1 load / TTI | Run 2 load / TTI | Run 3 load / TTI | Median load | Median TTI | LCP | Transferred | Requests | Notes |
|------|---------|-------|------------------|------------------|------------------|-------------|------------|-----|-------------|----------|-------|
| Homepage | Slow 4G | cold | | | | | | | | | |
| Homepage | Slow 4G | warm | | | | | | | | | |
| Homepage | Fast 3G | cold | | | | | | | | | |
| Event page | Slow 4G | cold | | | | | | | | | |
| Event page | Fast 3G | cold | | | | | | | | | |
| Checkout | Slow 4G | cold | | | | | | | | | |
| Checkout | Fast 3G | cold | | | | | | | | | |
| Scanner | Slow 4G | cold | | | | | | | | | |
| Scanner | Fast 3G | cold | | | | | | | | | |

### 6.3 Method B — Samsung A14 on mobile data results

| Flow | Signal | Cache | Load (wall-clock or remote-debug) | TTI (if measured) | Usable before full load? | Dead taps / delays? | Notes |
|------|--------|-------|-----------------------------------|-------------------|--------------------------|---------------------|-------|
| Homepage | | cold | | | | | |
| Event page | | cold | | | | | |
| Checkout | | cold | | | | | |
| Scanner | | cold | | | | | |

### 6.4 Scanner offline-sync results

| Step | Result |
|------|--------|
| Tickets scanned offline (count) | |
| Immediate scan result shown offline? | |
| Scans synced after reconnect? (count synced / count scanned) | |
| Time until all synced | |
| Duplicates / lost scans | |
| Weak-signal repeat done? (result) | |

### 6.5 Baseline vs post-fix comparison

| Flow | Metric | Baseline (median) | Post-fix (median) | Change |
|------|--------|-------------------|-------------------|--------|
| Homepage (Slow 4G, cold) | Load | | | |
| Homepage (Slow 4G, cold) | TTI | | | |
| Event page (Slow 4G, cold) | Load | | | |
| Event page (Slow 4G, cold) | TTI | | | |
| Checkout (Slow 4G, cold) | Load | | | |
| Checkout (Slow 4G, cold) | TTI | | | |
| Scanner (Slow 4G, cold) | Load | | | |
| Scanner (Slow 4G, cold) | TTI | | | |

## 7. What "good" looks like

No pass/fail thresholds are set in this plan — the first baseline run
exists to establish them. After the baseline, the PM records targets
here (one row per flow, e.g. "homepage Slow 4G cold load ≤ X s") and the
next audit judges against those targets instead of against nothing.

| Flow | Condition | Target load | Target TTI | Set on (date) |
|------|-----------|-------------|------------|---------------|
| | | | | |
