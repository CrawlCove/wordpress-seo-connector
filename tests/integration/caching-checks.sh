#!/usr/bin/env bash
#
# Caching-plugin compatibility verification — proves, against a real
# WordPress + real Rank Math install, which of CCC's writes fire the core
# `clean_post_cache` action that page-caching plugins hook to purge a
# stale cached page.
#
# WHY THIS EXISTS: a real post apply() calls clean_post_cache() (until
# 0.10.7 it re-saved the post via wp_update_post(), which fired it as a side
# effect but also re-ran the content through kses, see
# content-integrity-checks.sh) — the action WP Super Cache's own
# wp_cache_post_edit()/wp_cache_post_change() hook (confirmed against WP
# Super Cache's real source, wp-cache-phase2.php: both bail immediately on
# `$post_id === 0` and are registered ONLY on clean_post_cache, never on
# any term-edit hook). But the homepage (post_id 0, "your latest posts")
# and a taxonomy archive (a negative term-id sentinel) write through
# update_option()/update_term_meta() directly, with NO wp_update_post()
# call at all (core treats ID 0 as an INSERT signal — see the HOME_ID
# comments in class-ccc-service.php) — so before the fix this harness
# verifies, a caching plugin never learned those pages had changed, and a
# desktop-app "push to WordPress" for a homepage/category-archive title
# could sit behind a stale cache for as long as the cache's TTL. Same gap
# existed for EVERY revert(), including on an ordinary post: CrawlCove_Change_Log
# ::revert() wrote the reverted value directly and never called
# wp_update_post() at all, for any target.
#
# This harness doesn't stand up WP Super Cache's full page-cache machinery
# (its advanced-cache.php drop-in needs a wp-config.php WP_CACHE constant
# and writable cache dirs set up through its own admin-side activation
# flow, not wp-cli) — instead an mu-plugin probe hooks the exact actions/
# functions real caching plugins rely on (clean_post_cache; WP Super
# Cache's own wp_cache_clear_cache(); LiteSpeed Cache's documented
# litespeed_purge_all action) and logs when WordPress fires them, which is
# the actual signal any such plugin depends on. This is a stronger check of
# CCC's OWN behaviour than fighting a specific plugin's file-cache
# machinery would be.
#
# Self-contained harness (own site dir/port), like woocommerce-checks.sh —
# NOT wired into run.sh, this is a single cross-cutting behaviour, not a
# per-adapter one. Run manually: tests/integration/caching-checks.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-cache"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
PORT=8982
URL="http://127.0.0.1:$PORT"
SERVER_PID=""
LOG="$SITE/ccc-cache-probe.log"

log() { echo "[caching-checks] $*"; }

cleanup() {
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

for f in wordpress.zip sqlite.zip rankmath.zip wp-cli.phar; do
  if [[ ! -f "$CACHE/$f" ]]; then
    echo "missing $CACHE/$f" >&2
    exit 1
  fi
done

log "rebuilding site dir"
rm -rf "$SITE"
mkdir -p "$SITE"
unzip -q "$CACHE/wordpress.zip" -d "$SITE/_core"
cp -r "$SITE"/_core/wordpress/. "$SITE/"
rm -rf "$SITE/_core"

mkdir -p "$SITE/wp-content/plugins" "$SITE/wp-content/mu-plugins"
unzip -q "$CACHE/sqlite.zip" -d "$SITE/wp-content/plugins"
cp "$SITE/wp-content/plugins/sqlite-database-integration/db.copy" "$SITE/wp-content/db.php"
unzip -q "$CACHE/rankmath.zip" -d "$SITE/wp-content/plugins"
# A staged copy of the shipped file set, NOT a symlink to the repo root: the
# site lives inside the repo, so core's plugin_basename() rewrote every other
# plugin's path through the symlink and no plugin's activation hook ever fired
# (SEOPress never enabled its titles module, 21 Oct 2026).
bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$SITE/wp-content/plugins/crawl-cove-connector" >/dev/null

cat > "$SITE/wp-content/mu-plugins/ccc-test-harness.php" <<PHP
<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );

define( 'CCC_PROBE_LOG', '$LOG' );

function ccc_probe_log( \$line ) {
	file_put_contents( CCC_PROBE_LOG, \$line . "\n", FILE_APPEND | LOCK_EX );
}

add_action( 'clean_post_cache', function ( \$post_id ) {
	ccc_probe_log( "clean_post_cache:\$post_id" );
} );

// Mimics WP Super Cache's own public API — confirmed against its real
// source (wp-cache-phase2.php): \`function wp_cache_clear_cache( \$blog_id = 0 )\`.
// Not requiring the full plugin here means this probe doesn't depend on
// WP Super Cache's own admin-side activation flow (WP_CACHE constant +
// advanced-cache.php drop-in), which wp-cli can't drive.
function wp_cache_clear_cache( \$blog_id = 0 ) {
	ccc_probe_log( 'wp_cache_clear_cache' );
}

add_action( 'litespeed_purge_all', function () {
	ccc_probe_log( 'litespeed_purge_all' );
} );

add_action( 'wpfc_clear_all_cache', function () {
	ccc_probe_log( 'wpfc_clear_all_cache' );
} );

add_action( 'litespeed_purge_post', function ( \$post_id ) {
	ccc_probe_log( "litespeed_purge_post:\$post_id" );
	// LiteSpeed purges with a response header, so a purge after the reply is lost.
	if ( ! headers_sent() ) {
		header( "X-Probe-Purge: \$post_id" );
	}
} );

add_action( 'wpfc_clear_post_cache_by_id', function ( \$comment_id, \$post_id ) {
	ccc_probe_log( "wpfc_clear_post_cache_by_id:\$post_id" );
}, 10, 2 );

// The calls of caches that do not act on clean_post_cache, named as in their
// source (30 Dec 2026). WP Engine's plugin is not public.
function sg_cachepress_purge_cache( \$url = false ) { ccc_probe_log( 'siteground:' . url_to_postid( \$url ) ); }
function sg_cachepress_purge_everything() { ccc_probe_log( 'siteground:all' ); }
class WpeCommon { public static function purge_memcached() {} public static function clear_cdn_cache() {} public static function purge_varnish_cache( \$post_id = null ) { ccc_probe_log( 'wpengine:' . ( \$post_id ?? 'all' ) ); if ( ! defined( 'WP_CLI' ) ) { throw new Exception( 'a cache plugin that fails' ); } } }
class CCC_Probe_Purger {
	public function initiate_purge( \$post_id ) { ccc_probe_log( "kinsta:\$post_id" ); }
	public function purge_complete_caches() { ccc_probe_log( 'kinsta:all' ); }
	public function purge_post( \$post_id ) { ccc_probe_log( "nginx:\$post_id" ); }
	public function purgeCacheByRelevantURLs( \$ids ) { ccc_probe_log( 'cloudflare:' . implode( ',', \$ids ) ); }
	public function purgeCacheEverything() { ccc_probe_log( 'cloudflare:all' ); }
}
\$GLOBALS['kinsta_muplugin'] = (object) array( 'kinsta_cache_purge' => new CCC_Probe_Purger() );
\$GLOBALS['nginx_purger']    = new CCC_Probe_Purger();
\$GLOBALS['cloudflareHooks'] = new CCC_Probe_Purger();
class WPO_Page_Cache {
	public static function instance() { return new self(); }
	public static function delete_single_post_cache( \$post_id ) { ccc_probe_log( "wpoptimize:\$post_id" ); }
	public function purge() { ccc_probe_log( 'wpoptimize:all' ); }
}
foreach ( array( 'purge_post_cache', 'cache_enabler_clear_page_cache_by_post', 'wphb_clear_page_cache', 'breeze_clear_all_cache', 'cache_enabler_clear_site_cache', 'rt_nginx_helper_purge_all' ) as \$hook ) {
	add_action( \$hook, function ( \$post_id = '' ) use ( \$hook ) { ccc_probe_log( "\$hook:" . ( \$post_id ? \$post_id : 'all' ) ); } );
}

add_action( 'save_post', function ( \$post_id ) {
	ccc_probe_log( "save_post:\$post_id" );
} );

add_action( 'crawlcove_after_uncached_write', function () {
	ccc_probe_log( 'crawlcove_after_uncached_write' );
} );
PHP

log "wp core config + install"
"${WPCLI[@]}" config create --path="$SITE" --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check --quiet
"${WPCLI[@]}" core install --path="$SITE" --url="$URL" --title="CCC Caching Check" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
"${WPCLI[@]}" plugin activate sqlite-database-integration crawl-cove-connector seo-by-rank-math --path="$SITE" --quiet
"${WPCLI[@]}" option update rank_math_registration_skip 1 --path="$SITE" --quiet # Its setup, or /apply is refused.

log "editor user (manage_options, so homepage writes aren't blocked on capability) + application password"
"${WPCLI[@]}" user create ccc_editor editor@example.com --role=editor --user_pass=editor-pass --path="$SITE" --quiet
"${WPCLI[@]}" user add-cap ccc_editor manage_options --path="$SITE" --quiet
EDITOR_PW="$("${WPCLI[@]}" user application-password create ccc_editor ccc-test --porcelain --path="$SITE")"

log "content: one ordinary post, one category term; homepage set to 'your latest posts'"
POST_ID="$("${WPCLI[@]}" post create --post_title="Ordinary Post" --post_status=publish --porcelain --path="$SITE")"
"${WPCLI[@]}" term create category News --path="$SITE" --quiet
TERM_ID="$("${WPCLI[@]}" term list category --field=term_id --path="$SITE" | tail -1)"
"${WPCLI[@]}" option update show_on_front posts --path="$SITE" --quiet

log "starting php -S on $URL"
( cd "$SITE" && exec php -S "127.0.0.1:$PORT" -t "$SITE" "$HERE/router.php" >"$HERE/.server-cache.log" 2>&1 ) &
SERVER_PID=$!
UP=0
for i in $(seq 1 30); do
  if curl -s -o /dev/null "$URL/index.php?rest_route=/"; then UP=1; break; fi
  sleep 0.3
done
if [[ "$UP" -ne 1 ]]; then
  echo "php -S never came up — see $HERE/.server-cache.log" >&2
  exit 1
fi

BASE="$URL/index.php?rest_route=/crawlcove/v1"
AUTH="ccc_editor:$EDITOR_PW"
PASS=0
FAIL=0

req() {
  local method="$1" path="$2" data="${3:-}"
  local out
  local -a curlargs=(-s -X "$method" "$BASE$path" -w '\n%{http_code}' --max-time 10 -u "$AUTH")
  [[ -n "$data" ]] && curlargs+=(-H 'Content-Type: application/json' --data-binary "$data")
  out="$(curl "${curlargs[@]}")"
  RESP_HTTP="$(echo "$out" | tail -1)"
  RESP_BODY="$(echo "$out" | sed '$d')"
}

reset_log() { : > "$LOG"; }
probe_has() { grep -qxF "$1" "$LOG"; }

expect_contains() {
  local label="$1" marker="$2"
  if probe_has "$marker"; then
    PASS=$((PASS+1)); echo "  ok   $label"
  else
    FAIL=$((FAIL+1)); echo "  FAIL $label — '$marker' not found in probe log:"
    sed 's/^/       /' "$LOG"
  fi
}

expect_absent() {
  local label="$1" marker="$2"
  if probe_has "$marker"; then
    FAIL=$((FAIL+1)); echo "  FAIL $label — '$marker' unexpectedly found in probe log:"
    sed 's/^/       /' "$LOG"
  else
    PASS=$((PASS+1)); echo "  ok   $label"
  fi
}

echo "-- ordinary post: apply fires clean_post_cache for that post --"
reset_log
req POST /apply "{\"changes\":[{\"post_id\":$POST_ID,\"title\":\"Post Title v1\"}]}"
CHANGE_ID_POST="$(echo "$RESP_BODY" | jq -r '.[0].applied.title.change_id')"
expect_contains "apply(real post): clean_post_cache fired for post $POST_ID" "clean_post_cache:$POST_ID"
expect_contains "apply(real post): LiteSpeed per-post purge fired" "litespeed_purge_post:$POST_ID"
expect_contains "apply(real post): WP Fastest Cache per-post purge fired" "wpfc_clear_post_cache_by_id:$POST_ID"
for cache in siteground wpengine kinsta wpoptimize nginx cloudflare purge_post_cache cache_enabler_clear_page_cache_by_post wphb_clear_page_cache; do
  expect_contains "apply(real post): $cache told about the post, though WP Engine's purge threw" "$cache:$POST_ID"
done
expect_absent "apply(real post): the post is never re-saved (save_post would mean wp_update_post ran)" "save_post:$POST_ID"

echo "-- ordinary post: revert ALSO fires clean_post_cache (previously it fired nothing at all) --"
reset_log
req POST /revert "{\"change_id\":$CHANGE_ID_POST}"
expect_contains "revert(real post): clean_post_cache fired for post $POST_ID" "clean_post_cache:$POST_ID"

echo "-- two posts in one request: Cloudflare is told once --"
POST_ID2="$("${WPCLI[@]}" post create --post_title="Second Post" --post_status=publish --porcelain --path="$SITE")"
reset_log
req POST /apply "{\"changes\":[{\"post_id\":$POST_ID,\"title\":\"Batch 1\"},{\"post_id\":$POST_ID2,\"title\":\"Batch 2\"}]}"
expect_contains "apply(two posts): one Cloudflare purge for both" "cloudflare:$POST_ID,$POST_ID2"
reset_log
req POST /apply "{\"changes\":[{\"post_id\":$POST_ID,\"title\":\"Batch 3\"},{\"post_id\":$POST_ID,\"title\":\"Batch 4\"}]}"
if [[ "$(grep -c "^kinsta:$POST_ID$" "$LOG")" == 1 ]]; then PASS=$((PASS+1)); echo "  ok   one post changed twice in a request: purged once"; else FAIL=$((FAIL+1)); echo "  FAIL one post changed twice: $(grep -c kinsta "$LOG") purges"; fi

echo "-- the purge goes out with the reply, not after it (LiteSpeed sends it as a header) --"
sent_with() { # label, headers
  if grep -qi "^x-probe-purge: $POST_ID" <<<"$2"; then PASS=$((PASS+1)); echo "  ok   $1"; else FAIL=$((FAIL+1)); echo "  FAIL $1: $2"; fi
}
# 50 changes: a shorter reply waits in PHP's output buffer and would hide a late purge.
FIFTY="$(jq -nc --argjson id "$POST_ID" '{changes: [range(50) | {post_id: $id, title: "Header \(.)"}]}')"
sent_with "apply: the purge header is in the reply" "$(curl -s -D - -o "$SITE/reply.json" -u "ccc_editor:$EDITOR_PW" -H 'Content-Type: application/json' -d "$FIFTY" "$URL/?rest_route=/crawlcove/v1/apply")"
CHANGE_ID="$(jq -r '.[49].applied.title.change_id' "$SITE/reply.json")"
JAR="$SITE/jar.txt"
curl -s -o /dev/null -c "$JAR" -b "wordpress_test_cookie=WP%20Cookie%20check" --data-urlencode "log=admin" --data-urlencode "pwd=admin" -d testcookie=1 "$URL/wp-login.php"
NONCE="$(curl -s -b "$JAR" "$URL/wp-admin/tools.php?page=crawl-cove-connector" | tr '\n\t' '  ' | grep -oE "<form[^>]*>([^<]|<[^/]|</[^f])*</form>" | grep -E "name=\"change_id\" value=\"$CHANGE_ID\"" | grep -oE 'name="_wpnonce" value="[^"]*"' | head -1 | cut -d'"' -f4)"
UNDO="$(curl -s -D - -o /dev/null -b "$JAR" -d action=crawlcove_revert -d "change_id=$CHANGE_ID" -d "_wpnonce=$NONCE" "$URL/wp-admin/admin-post.php")"
sent_with "Tools page Revert: the purge header is in the redirect" "$UNDO"
if grep -q "crawlcove_notice=reverted" <<<"$UNDO"; then PASS=$((PASS+1)); echo "  ok   Tools page Revert: reverted"; else FAIL=$((FAIL+1)); echo "  FAIL Tools page Revert: $UNDO"; fi

echo "-- homepage (your latest posts, post_id 0): apply triggers a full-cache purge, never clean_post_cache --"
reset_log
req POST /apply "{\"changes\":[{\"post_id\":0,\"title\":\"Home Title v1\"}]}"
CHANGE_ID_HOME="$(echo "$RESP_BODY" | jq -r '.[0].applied.title.change_id')"
expect_contains "apply(home): WP Super Cache's wp_cache_clear_cache() called" "wp_cache_clear_cache"
expect_contains "apply(home): LiteSpeed's litespeed_purge_all fired" "litespeed_purge_all"
expect_contains "apply(home): WP Fastest Cache's wpfc_clear_all_cache fired" "wpfc_clear_all_cache"
for cache in siteground wpengine kinsta wpoptimize cloudflare breeze_clear_all_cache cache_enabler_clear_site_cache wphb_clear_page_cache rt_nginx_helper_purge_all; do
  expect_contains "apply(home): $cache purged whole" "$cache:all"
done
expect_contains "apply(home): plugin-agnostic crawlcove_after_uncached_write fired" "crawlcove_after_uncached_write"
expect_absent "apply(home): clean_post_cache never fires for post_id 0 (would be core's INSERT signal)" "clean_post_cache:0"

echo "-- homepage: revert ALSO triggers the full-cache purge (previously nothing fired) --"
reset_log
req POST /revert "{\"change_id\":$CHANGE_ID_HOME}"
expect_contains "revert(home): wp_cache_clear_cache() called" "wp_cache_clear_cache"
expect_contains "revert(home): crawlcove_after_uncached_write fired" "crawlcove_after_uncached_write"

echo "-- taxonomy term: apply triggers a full-cache purge --"
reset_log
req POST /apply "{\"changes\":[{\"post_id\":-$TERM_ID,\"title\":\"Term Title v1\"}]}"
CHANGE_ID_TERM="$(echo "$RESP_BODY" | jq -r '.[0].applied.title.change_id')"
expect_contains "apply(term): wp_cache_clear_cache() called" "wp_cache_clear_cache"
expect_contains "apply(term): crawlcove_after_uncached_write fired" "crawlcove_after_uncached_write"

echo "-- taxonomy term: revert ALSO triggers the full-cache purge (previously nothing fired) --"
reset_log
req POST /revert "{\"change_id\":$CHANGE_ID_TERM}"
expect_contains "revert(term): wp_cache_clear_cache() called" "wp_cache_clear_cache"
expect_contains "revert(term): crawlcove_after_uncached_write fired" "crawlcove_after_uncached_write"

echo
echo "== $PASS passed, $FAIL failed =="
[[ $FAIL -eq 0 ]]
STATUS=$?

if [[ $STATUS -eq 0 ]]; then
  log "ALL CHECKS PASSED"
else
  log "CHECKS FAILED — see output above; server log: $HERE/.server-cache.log"
fi
exit $STATUS
