# Security UI widgets

Three self-contained widgets, vanilla JS, no build step, no dependencies. The owner of the page passes in the strings.

| File | Global | What |
| --- | --- | --- |
| `js/rw-radar.js` | `window.RWRadar` (also CommonJS) | Live canvas radar of file changes |
| `js/rw-gauge.js` | `window.RWGauge` (also CommonJS) | Score gauge, sparkline, check ring |
| `css/rw-security.css` | `.rw-sec-*` | Styles, light and dark |

Load the CSS and both scripts on the page, then mount into any empty element.

## Radar

```js
const radar = RWRadar.mount(document.getElementById('radar'), {
  t: (key, params) => string,      // required in practice, see "Translation keys"
  onSelect: (event) => {},         // click or Enter on a blip
  reducedMotion: undefined         // true/false forces it, undefined follows prefers-reduced-motion
});
radar.update(data);                // call on every poll, cheap, merges by event id
radar.setPaused(true);             // freeze view and beam (the transport button does the same)
radar.seek(1800);                  // replay: put the playhead 30 min back, 0 or null = live
radar.destroy();
```

Data shape (`now` and `ts` are unix seconds):

```js
{ now: 1764400000, windowSec: 3600,
  devices: [{ id: 'mac', label: 'MacBook Pro', frozen: false, lastSeen: 1764399980 }],
  events:  [{ id: 812, ts: 1764399950, deviceId: 'mac', risk: 12 /* 0..100 */, bytes: 48213,
             kind: 'change' /* change|encrypted|ransom_name|decoy|download|share|delete */, name: 'Docs/budget.xlsx' }] }
```

* One lane per device, in the order given. Angle = time (12 o'clock is "now", older goes counter clockwise), radius = the device lane, dot size = log of `bytes`, colour = risk (under 35 green, 35 to 69 amber, 70 and up red). `encrypted` and `ransom_name` are always red, `decoy` at least amber.
* New red events pulse and flash for 7 s, the panel gets `.rw-sec-radar--alert`. A frozen device gets a grey dashed lane with a lock.
* Events are kept in a ring buffer (2400), anything older than the window is dropped. Events whose `deviceId` is not in `devices` are ignored. Sending the full window each time is fine (deduplicated by `id`); sending only new events also works because events stay in the buffer until they leave the window.
* Replay: drag the scrubber or call `seek()`. The beam follows the playhead and blips newer than it are hidden. Play runs the whole window in 14 s, "Live" returns.
* Perf: static layers (dial, lanes, labels) are cached, the beam is a pre-rendered sprite, dots are batched per colour, halos are cached sprites. The loop stops when the tab is hidden and does not run at all with reduced motion (renders on demand).

### Polling suggestion

```
GET /apps/rewind/api/radar?since=<ts of the newest event you have>&window=3600
-> { now, windowSec, devices:[...], events:[events with ts > since] }
```

Poll every 2 s while an incident is open, every 10 s otherwise, and call `radar.update(response)` (first call: omit `since`). `devices` is always the full list because the lane layout and `lastSeen` depend on it.

## Gauge

```js
const g = RWGauge.mount(el, { t, reducedMotion });
g.set(72, { grade: 'B', previous: 66 });   // animates from the shown value with an overshoot
g.destroy();
```

The element gets `role="meter"`, `data-band="bad|warn|ok"` (below 50, 50 to 79, 80 and up) and the CSS variable `--rw-sec-band`. Without `grade` a letter is derived from the score; without `previous` the delta chip is hidden.

```js
const s = RWGauge.sparkline(el, [{ ts: 1764300000, score: 61 }, { date: '2026-12-01', score: 66 }, 72], { t, locale: 'de', tipFormat: (p) => '...' });
s.update(newSeries); s.destroy();
```

Series items are numbers or `{ts|date, score}`. Give the element a width; the height comes from CSS (`.rw-sec-spark`, 84 px). Hover or Left/Right arrows show the tooltip. Re-renders on resize.

```js
parent.appendChild(RWGauge.checkRing('ok'));   // 'ok' | 'warn' | 'bad' | 'na', 28 px SVG, decorative (aria-hidden)
```

Put the status in text next to it, the ring carries no meaning for screen readers.

## CSS classes

`.rw-sec-radar` (+ `--alert`), `-radar-stage`, `-radar-canvas`, `-legend`, `-tip`, `-scrub`, `-btn`, `-btn--live`, `-range`, `-time`, `-dot--ok|warn|bad`; `.rw-sec-gauge` (+ `-svg`, `-center`, `-value`, `-label`, `-grade`, `-delta.is-up|is-down|is-flat`, `-band`); `.rw-sec-spark` (+ `-line`, `-area`, `-tip`, `-dot`); `.rw-sec-ring--ok|warn|bad|na`; `.rw-sec-sr` (visually hidden).

Theming follows Nextcloud: light by default, dark with `prefers-color-scheme: dark` unless the body has `data-theme-light` / `data-themes*="light"`, or `data-theme-dark` / `data-themes*="dark"`. Force a theme with `.rw-sec-theme-dark` or `.rw-sec-theme-light` on any ancestor. All colours are tokens (`--rw-sec-ok`, `-warn`, `-bad`, `-text`, `-accent`, `-panel`, ...), the radar reads them at mount and on theme changes. Layout works down to 390 px (square radar, wrapped transport bar), no horizontal overflow.

## Accessibility

* The radar canvas is focusable (`role="application"`, described by a hidden hint). Left/Right move through changes by time, Up/Down jump to the neighbouring device lane, Home/End first/last, Enter or Space selects (calls `onSelect`), Escape clears. The focused blip gets a double ring and its tooltip.
* A polite `role="status"` region announces new red events (`rad_alert`) and the blip the keyboard lands on (`rad_sel`).
* Scrubber is a real `input[type=range]` with `aria-valuetext`, play/pause and Live are buttons (`aria-pressed` on Live).
* The tooltip is also reachable by keyboard. Information is never colour only: the tooltip and announcements name the risk and kind.
* Reduced motion: no beam, no continuous loop, pulses become a single static ring, CSS animations are off, the gauge jumps to the value.
* Gauge is `role="meter"` with `aria-valuetext`; the sparkline is `role="img"` with a summary label.

## Translation keys

`t(key, params)` must return the localized string with `{param}` placeholders replaced. English texts:

| Key | English |
| --- | --- |
| `rad_title` | Live radar of file changes |
| `rad_kbd` | Arrow keys move between changes, Enter selects. |
| `rad_empty` | No devices yet |
| `rad_live` | Live |
| `rad_play` | Play |
| `rad_pause` | Pause |
| `rad_scrub` | Time scrubber, last 60 minutes |
| `rad_now` | now |
| `rad_seen` | seen {t} ago |
| `rad_frozen` | frozen |
| `rad_ago` | {t} ago |
| `rad_back` | {t} back |
| `rad_t_s` | {n} s |
| `rad_t_m` | {n} min |
| `rad_t_h` | {n} h |
| `rad_risk_ok` | Normal |
| `rad_risk_warn` | Unusual |
| `rad_risk_bad` | Dangerous |
| `rad_tip_risk` | Risk {n} |
| `rad_kind_change` | Change |
| `rad_kind_encrypted` | Encrypted write |
| `rad_kind_ransom_name` | Ransom-like name |
| `rad_kind_decoy` | Decoy touched |
| `rad_kind_download` | Download |
| `rad_kind_share` | Share |
| `rad_kind_delete` | Delete |
| `rad_alert` | Alert: {kind} on {device}: {name} |
| `rad_sel` | {device}, {name}, {kind}, risk {risk} |
| `gauge_label` | Security score |
| `gauge_grade` | Grade {g} |
| `gauge_delta` | {d} since the last check |
| `gauge_band_bad` | At risk |
| `gauge_band_warn` | Fair |
| `gauge_band_ok` | Strong |
| `spark_tip` | {date}: {score} |
| `spark_label` | Score history, {n} days, from {from} to {to} |

Only `rad_title`, `rad_kbd` and `gauge_label` have built-in fallbacks (for aria); everything else falls back to the key.

## Tests and harness

```
node tests/frontend/radar-gauge.test.js     # pure helpers + every t() key is documented here (not auto-run by run.js)
node tests/frontend/run.js                  # existing frontend checks (syntax-checks these scripts too)
```

`tests/frontend/harness-security.html` (open from disk, or serve the repo) simulates 5 devices, 140 changes and an attack starting after 5 s. Query: `?theme=dark|light`, `?n=500` (more blips), `?attack=-1` (no attack), `?reduce=1`. `window.__h.radar` exposes the instance (`_draw(ts)` renders one frame, for timing). Screenshots from the last run are in `docs/dev/shots/`.
