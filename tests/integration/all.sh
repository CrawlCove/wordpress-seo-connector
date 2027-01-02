#!/usr/bin/env bash
#
# The whole real-WordPress gate in one command: run.sh for each of the four
# adapters, then every self-contained scenario script (they build their own
# sites and are NOT run by run.sh). Run before every release bump.
#
# Why it exists: 0.10.7 shipped after the four run.sh passes only, and
# polylang-yoast-home-checks.sh, never run that day, would have caught its
# revert refusing a cleared French homepage title (21 Oct 2026).
#
# Suites run side by side, so each one needs its own site directory, its own
# port and its own temp files. A new suite must keep to that.
#
# Usage: bash tests/integration/all.sh   (logs in /tmp)
#        CCC_JOBS=1 bash tests/integration/all.sh   (one at a time)
#        CCC_ONLY="run-yoast migrate" bash tests/integration/all.sh   (a rerun; not the gate)

set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOGS="$(mktemp -d /tmp/ccc-integration-all.XXXXXX)"
CORES="$(nproc 2>/dev/null || echo 2)"
JOBS="${CCC_JOBS:-$(( CORES < 4 ? CORES : 4 ))}"
NAMES=()

# Every suite starts PHP a few hundred times, and most of each start is spent
# compiling WordPress. Keep the compiled files on disk for this run only: a new
# directory each time, so nothing compiled from older code is ever used. The
# leading colon keeps PHP's own ini directory.
OPCACHE="$(mktemp -d "$HERE/.opcache.XXXXXX")"
mkdir "$OPCACHE/ini" "$OPCACHE/files"
printf 'opcache.enable_cli=1\nopcache.file_cache="%s"\nopcache.file_cache_only=1\n' "$OPCACHE/files" > "$OPCACHE/ini/ccc.ini"
export PHP_INI_SCAN_DIR=":$OPCACHE/ini"
trap 'rm -rf "$OPCACHE"' EXIT

# Stop the running suites too when this script is interrupted.
trap 'trap - INT TERM; kill $(jobs -p) 2>/dev/null; wait; exit 130' INT TERM

run() {
  local name="$1"; shift
  [[ -z "${CCC_ONLY:-}" || " $CCC_ONLY " == *" $name "* ]] || return 0
  local log="$LOGS/$name.log"
  NAMES+=("$name")
  while (( $(jobs -rp | wc -l) >= JOBS )); do wait -n; done
  (
    start=$SECONDS
    if "$@" >"$log" 2>&1; then
      echo "  ok   $name ($(grep -c '^  ok' "$log") checks, $((SECONDS - start))s)"
      touch "$LOGS/$name.passed"
      # 150 to 250 MB each; kept after a failure. The scenario scripts name theirs in SITE.
      site="$(sed -n 's/^SITE="$HERE\/\(\.site-[a-z-]*\)"$/\1/p' "$HERE/$name-checks.sh" 2>/dev/null)"
      rm -rf "$HERE/${site:-.site-run-${name#run-}}"
    else
      echo "  FAIL $name (see $log)"
    fi
  ) &
}

# Longest first, so no slow suite is left running alone at the end.
port=8983
for adapter in yoast rankmath seopress aioseo; do
  run "run-$adapter" env CCC_RUN_SITE="$HERE/.site-run-$adapter" CCC_RUN_PORT="$port" \
    bash "$HERE/run.sh" --adapter="$adapter"
  port=$((port + 1))
done
for script in replace-urls no-seo-plugin shared-places custom-fields image-alt woocommerce site-settings indexnow multisite translatepress polylang-yoast-home polylang migrate caching; do
  run "$script" bash "$HERE/$script-checks.sh"
done
wait

# A suite passed only if it said so: one that was killed counts as failed.
FAILED=()
for name in "${NAMES[@]}"; do
  [[ -e "$LOGS/$name.passed" ]] || FAILED+=("$name")
done

echo
[[ ${#NAMES[@]} -gt 0 ]] || { echo "== no suite is called: $CCC_ONLY =="; exit 1; }
if [[ ${#FAILED[@]} -eq 0 ]]; then
  echo "== all ${#NAMES[@]} integration suites passed (logs: $LOGS) =="
else
  echo "== ${#FAILED[@]} failed: ${FAILED[*]} (logs: $LOGS) =="
  exit 1
fi
