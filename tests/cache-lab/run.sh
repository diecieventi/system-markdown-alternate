#!/bin/bash
# Cache Check lab. Boots WordPress behind the cache layers, runs both checks on
# every scenario with all caches cleared before each run, and checks the
# results against expectations (expect.py).
#
#   bash tests/cache-lab/run.sh                 # the plugin as it is in this tree
#   NEGATIVE=hit-guard   bash tests/cache-lab/run.sh   # negative control: standard check without the HIT guard
#   NEGATIVE=retry-guard bash tests/cache-lab/run.sh   # negative control: curl allowed to re-send a request
#   BROWSER=1 bash tests/cache-lab/run.sh       # boots and installs only, then publishes the site on
#                                                # http://127.0.0.1:18095 (user lab / lab-local-only) and
#                                                # leaves it running; stop it with the printed command
set -euo pipefail
cd "$(dirname "$0")"
LAB="$(pwd)"
OUT="${OUT:-$LAB/out}"
rm -rf "$OUT" && mkdir -p "$OUT"
export COMPOSE_PROJECT_NAME="sysmda-cache-lab-$$"
NEGATIVE="${NEGATIVE:-}"

PLUGIN="$(cd ../../system-markdown-alternate && pwd)"
test -f "$PLUGIN/vendor/autoload.php" || { echo "Run composer install in system-markdown-alternate first."; exit 1; }
if [ -n "$NEGATIVE" ]; then
  COPY="$OUT/plugin" && mkdir -p "$COPY" && cp -R "$PLUGIN/." "$COPY/"
  case "$NEGATIVE" in
    hit-guard)   perl -0pi -e "s/return CacheResponseInspector::guard_allows\( \\\$rows\['R3'\] \) \? 'run' : 'guard';/return 'run';/" "$COPY/src/CacheCheckRunner.php" ;;
    retry-guard) perl -0pi -e 's/\$guard->attach\(\);/\/\/ guard disabled (negative control)/' "$COPY/src/CacheCheckRunner.php" ;;
    *) echo "Unknown NEGATIVE=$NEGATIVE"; exit 1 ;;
  esac
  cmp -s "$PLUGIN/src/CacheCheckRunner.php" "$COPY/src/CacheCheckRunner.php" && { echo "Patch for $NEGATIVE did not apply"; exit 1; }
  PLUGIN="$COPY"
fi
export SYSMDA_PLUGIN_DIR="$PLUGIN"

cleanup() { [ "${BROWSER:-0}" = 1 ] || docker compose --profile browser --profile tools down -v >/dev/null 2>&1; }
trap cleanup EXIT

docker compose up -d >/dev/null
for i in $(seq 1 60); do docker compose exec -T wp test -f /var/www/html/wp-config.php 2>/dev/null && break; sleep 1; done
docker compose run --rm -T --entrypoint sh cli /lab/install.sh > "$OUT/install.log" 2>&1 || { cat "$OUT/install.log"; exit 1; }
WP="$(docker compose ps -q wp)"

if [ "${BROWSER:-0}" = 1 ]; then
  docker compose --profile browser up -d gate >/dev/null
  echo "Site: http://127.0.0.1:18095/wp-admin/options-general.php?page=sysmda-settings (lab / lab-local-only)"
  echo "Stop: (cd $LAB && COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME docker compose --profile browser --profile tools down -v)"
  exit 0
fi

reset_caches() {
  # Clears every layer and the codec's scenario state, like purging host and CDN.
  docker compose exec -T proxy sh -c 'rm -rf /tmp/sma-cache/*' >/dev/null
  docker compose restart proxy outer codec >/dev/null 2>&1
  for i in $(seq 1 30); do
    docker compose exec -T wp sh -c 'exec 3<>/dev/tcp/127.0.0.1/18095' 2>/dev/null && break || sleep 0.5
  done
  sleep 1
}

driver() { docker run --rm -i --network "container:$WP" python:3.13-alpine python -I -u - "$@" < driver.py; }
codec_log() { docker compose logs --no-log-prefix codec 2>/dev/null | grep '^{' || true; }

SCENARIOS="healthy deflated brotli zstandard off mixed runcloud uncached split masked guardonly late loginpage quoted headers reused broken"
for kind in standard deep; do
  for slug in $SCENARIOS; do
    reset_caches
    printf '%s %s … ' "$kind" "$slug"
    before=$(codec_log | wc -l)
    driver check "$slug" "$kind" > "$OUT/$kind-$slug.json" 2>&1 || true
    codec_log | tail -n +$((before + 1)) > "$OUT/$kind-$slug.wire"
    grep -o '"level":"[a-z]*"' "$OUT/$kind-$slug.json" | head -1 || echo "(no result)"
  done
done

reset_caches
before=$(codec_log | wc -l)
driver security > "$OUT/security.json" 2>&1 || true
codec_log | tail -n +$((before + 1)) > "$OUT/security.wire"

docker compose exec -T wp sh -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null || true' > "$OUT/debug.log"

python3 -I expect.py "$OUT" "$NEGATIVE"
