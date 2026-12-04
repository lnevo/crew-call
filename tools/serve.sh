#!/usr/bin/env bash
# Run Crew Call locally in Docker (php:8.3-cli built-in server), on this computer only.
# usage: tools/serve.sh [--overlay DIR] [--site DIR] [--mount /sessions] [--port 8090] [--data DIR] [--stop]
#   --site   a static site to serve around the app (so a theme can use the site's CSS and nav)
#   --mount  where the app sits in that site (default /sessions)
#   --data   private data folder (default ~/.local/share/crew-call/default); never inside a repo
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
overlay="" site="" mount="/sessions" port=8090 data="" name="crew-call-dev"
while [[ $# -gt 0 ]]; do
  case "$1" in
    --overlay) overlay="$(cd "$2" && pwd)"; shift 2 ;;
    --site) site="$(cd "$2" && pwd)"; shift 2 ;;
    --mount) mount="/${2#/}"; mount="${mount%/}"; shift 2 ;;
    --port) port="$2"; shift 2 ;;
    --data) data="$2"; shift 2 ;;
    --name) name="$2"; shift 2 ;;
    --stop) docker rm -f "$name" >/dev/null 2>&1 && echo "stopped $name"; exit 0 ;;
    *) echo "unknown option $1" >&2; exit 2 ;;
  esac
done
data="${data:-$HOME/.local/share/crew-call/default}"
mkdir -p "$data" && chmod 700 "$data"
build="$here/build/public"
"$here/tools/assemble.sh" "$build" "$overlay" >/dev/null
siteargs=()
if [[ -n "$site" ]]; then siteargs=(-v "$site:/site:ro"); fi
docker rm -f "$name" >/dev/null 2>&1 || true
docker run -d --name "$name" -p "127.0.0.1:$port:8080" \
  "${siteargs[@]}" -v "$build:/site$mount:ro" -v "$here/lib:/app/lib:ro" -v "$here/bin:/app/bin:ro" -v "$data:/data" \
  -e CREWCALL_HOME=/app -e CREWCALL_DATA=/data -e "CREWCALL_LAYOUT=/site$mount/config.json" \
  php:8.3-cli php -S 0.0.0.0:8080 -t /site >/dev/null
echo "Crew Call: http://localhost:$port$mount/admin/   (data in $data)"
if [[ ! -f "$data/config.php" ]]; then
  echo "No admin password yet: docker exec -it $name php /app/bin/crewcall.php set-password"
fi
