#!/usr/bin/env bash
# Renders the real interface (css/js of this repository) with demo data in headless Chrome. Output: docs/screenshots/*.png
set -euo pipefail
cd "$(dirname "$0")/.."
CHROME="${CHROME:-/Applications/Google Chrome.app/Contents/MacOS/Google Chrome}"
H="file://$PWD/tests/screenshots/harness.html"
shot() { # name state width height budget-ms [extra chrome flags]
  "$CHROME" --headless=new ${6:-} --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size="$3,$4" --virtual-time-budget="$5" \
    --screenshot="docs/screenshots/$1.png" "$H?state=$2" >/dev/null 2>&1
  echo "docs/screenshots/$1.png"
}
STILL=--force-prefers-reduced-motion   # still frames: counters and entrance animations are already in their final state
rm -f docs/screenshots/[0-9]*.png docs/screenshots/sec-*.png
shot 1-protected ok 1280 1500 4000 "$STILL"
shot 2-attack attack 1280 1750 6000 "$STILL"
shot 3-compare compare 1280 1000 5000 "$STILL"
shot 4-report report 1280 1400 4000 "$STILL"
shot 5-drill drill 1280 1000 4000 "$STILL"
shot 6-done done 1280 760 4700 "$STILL"
shot 7-rewinding rewinding 1280 760 3000
"$CHROME" --headless=new $STILL --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=600,1700 --virtual-time-budget=4000 \
  --screenshot=docs/screenshots/8-phone.png "file://$PWD/tests/screenshots/phone.html" >/dev/null 2>&1
sips -c 1700 400 --cropOffset 0 0 docs/screenshots/8-phone.png >/dev/null && echo docs/screenshots/8-phone.png

# 0.4.0 Security Center (tests/screenshots/harness-security.html: real css/js, demo data)
HS="file://$PWD/tests/screenshots/harness-security.html"
sshot() { # name state width height budget-ms
  "$CHROME" --headless=new $STILL --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size="$3,$4" --virtual-time-budget="$5" \
    --screenshot="docs/screenshots/$1.png" "$HS?state=$2" >/dev/null 2>&1
  echo "docs/screenshots/$1.png"
}
sshot security-score security 1280 1500 6000
sshot security-radar radar 1280 1180 7000
sshot security-drill drillrun 1280 1000 14000
sshot security-lockdown lockdown 1280 900 6000
sshot security-report report 1280 1260 6000
