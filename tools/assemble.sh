#!/usr/bin/env bash
# Build the public folder a host serves: the app's public/ with a layout's overlay laid on top.
# usage: tools/assemble.sh OUT_DIR [OVERLAY_DIR]
# The overlay holds config.json, theme.css and theme.js (and any extra files); nothing else is needed.
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
out="${1:?usage: tools/assemble.sh OUT_DIR [OVERLAY_DIR]}"
overlay="${2:-}"
# Empty the folder rather than remove it, so a running server's bind mount keeps working.
mkdir -p "$out"
find "$out" -mindepth 1 -delete
cp -R "$here/public/." "$out/"
if [[ -n "$overlay" ]]; then
  [[ -f "$overlay/config.json" ]] || { echo "assemble: $overlay has no config.json" >&2; exit 1; }
  cp -R "$overlay/." "$out/"
  rm -f "$out/README.md"
fi
python3 -c 'import json,sys; json.load(open(sys.argv[1]))' "$out/config.json"
echo "assembled $out${overlay:+ with overlay $overlay}"
