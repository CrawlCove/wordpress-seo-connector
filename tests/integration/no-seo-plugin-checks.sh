#!/usr/bin/env bash
#
# Titles and descriptions on a site with no SEO plugin (1.1.0, class-ccc-head.php).
#
# Reads the served pages: one title and one description each, on a block theme
# and on an old theme that prints its own; posts, front page, archives, shop,
# feed, page 2; undo; silence next to an SEO plugin; uninstall.
#
# Self-contained (own site dir and port), like site-settings-checks.sh.
# Run: bash tests/integration/no-seo-plugin-checks.sh
#      CCC_CORE_ONLY=1 leaves out the WooCommerce and Yoast steps, for WordPress
#      versions those no longer install on.

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-no-seo-plugin"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
PORT=9032
URL="http://127.0.0.1:$PORT"
SERVER_PID=""

log() { echo "[no-seo-plugin] $*"; }

cleanup() {
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

VENDORS=(yoast.zip woocommerce.zip)
[[ -n "${CCC_CORE_ONLY:-}" ]] && VENDORS=()
for f in wordpress.zip sqlite.zip wp-cli.phar "${VENDORS[@]}"; do
  [[ -f "$CACHE/$f" ]] || { echo "missing $CACHE/$f" >&2; exit 1; }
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
bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$SITE/wp-content/plugins/crawl-cove-connector" >/dev/null
for f in "${VENDORS[@]}"; do unzip -q "$CACHE/$f" -d "$SITE/wp-content/plugins"; done
cat > "$SITE/wp-content/mu-plugins/ccc-test-harness.php" <<'PHP'
<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );
if ( get_option( 'ccc_test_fake_slim_seo' ) ) {
	define( 'SLIM_SEO_VER', '4.11.8' );
}
// A plugin with pages of its own, built on a query var the way store finders do.
add_filter( 'query_vars', function ( $vars ) { return array_merge( $vars, array( 'store_city' ) ); } );
add_filter( 'pre_get_document_title', function ( $title ) { return get_query_var( 'store_city' ) ? 'Store page' : $title; } );
// Each of these broke an earlier version of class-ccc-head.php (review, 2 Jan 2027).
add_filter( 'esc_html', function ( $text ) { ob_start(); echo $text; return ob_get_clean(); } );
add_filter( 'template_include', function ( $template ) {
	if ( isset( $_GET['t_flush'] ) ) { add_action( 'get_header', 'flush' ); ob_start(); ob_end_flush(); }
	if ( isset( $_GET['t_die'] ) ) { wp_die( 'no', 'Denied', array( 'response' => 403 ) ); }
	if ( isset( $_GET['t_collect'] ) ) { add_action( 'shutdown', function () { $all = ''; while ( ob_get_level() ) { $all .= ob_get_clean(); } echo $all; }, 0 ); }
	if ( isset( $_GET['t_json'] ) ) { file_put_contents( WP_CONTENT_DIR . '/t-json.php', '<?php header( "Content-Type: application/json" ); echo json_encode( "<head></head><body>" );' ); return WP_CONTENT_DIR . '/t-json.php'; }
	if ( isset( $_GET['t_big'] ) ) { for ( $i = 0; $i < 200; $i++ ) { echo str_repeat( 'x', 1048576 ); flush(); } exit; }
	return $template;
} );
PHP
# An old theme: no title-tag support, its own title and description in header.php.
mkdir -p "$SITE/wp-content/themes/old-theme"
echo '/* Theme Name: Old Theme */' > "$SITE/wp-content/themes/old-theme/style.css"
cat > "$SITE/wp-content/themes/old-theme/index.php" <<'PHP'
<!DOCTYPE html><html><head><meta charset="utf-8">
<title><?php wp_title( '|', true, 'right' ); bloginfo( 'name' ); ?></title>
<meta name="description" content="<?php bloginfo( 'description' ); ?>" />
<?php wp_head(); ?></head><body><svg><title>icon</title></svg><?php while ( have_posts() ) { the_post(); the_content(); } wp_footer(); ?></body></html>
PHP

WP=("${WPCLI[@]}" --path="$SITE")
"${WP[@]}" config create --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check --quiet
"${WP[@]}" core install --url="$URL" --title="CCC Plain" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
"${WP[@]}" plugin activate sqlite-database-integration crawl-cove-connector --quiet
"${WP[@]}" user create ccc_editor editor@example.com --role=editor --user_pass=editor-pass --quiet
"${WP[@]}" user create ccc_author author@example.com --role=author --user_pass=author-pass --quiet
"${WP[@]}" user create ccc_subscriber sub@example.com --role=subscriber --user_pass=sub-pass --quiet
pw_for() { "${WP[@]}" user application-password create "$1" "ccc-test" --porcelain; }
export CCC_URL="$URL" CCC_EDITOR_PW="$(pw_for ccc_editor)" CCC_AUTHOR_PW="$(pw_for ccc_author)" CCC_SUBSCRIBER_PW="$(pw_for ccc_subscriber)"
export CCC_POST_EDITOR=0 CCC_POST_AUTHOR=0 CCC_POST_HOME=0 CCC_ADAPTER=none
ADMIN="admin:$(pw_for admin)"
source "$HERE/lib.sh"

ok()    { PASS=$((PASS+1)); echo "  ok   $1"; }
fail()  { FAIL=$((FAIL+1)); echo "  FAIL $1"; }
page()  { curl -s --max-time 30 "$URL/$1"; }
# tags URL -> the titles and descriptions in the head, one per line
tags()  { page "$1" | tr '\n' ' ' | sed 's#</head>.*##' | grep -oE '<title>[^<]*</title>|<meta name="description"[^>]*>'; }
same()  { if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1: want [$3], got [$2]"; fi; }
apply() { req POST /apply "$ADMIN" "{\"changes\":[$1]}"; }

POST="$("${WP[@]}" post create --post_title='Hello' --post_content='one<!--nextpage-->two' --post_status=publish --porcelain)"
PLAIN="$("${WP[@]}" post create --post_title='Untouched' --post_status=publish --porcelain)"
PAGE="$("${WP[@]}" post create --post_type=page --post_title='Front' --post_status=publish --porcelain)"
BLOG="$("${WP[@]}" post create --post_type=page --post_title='Blog' --post_status=publish --porcelain)"
"${WP[@]}" option update posts_per_page 1 --quiet

log "starting php -S on $URL"
( cd "$SITE" && exec php -S "127.0.0.1:$PORT" -t "$SITE" "$HERE/router.php" >"$HERE/.server-no-seo-plugin.log" 2>&1 ) &
SERVER_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "$URL/index.php?rest_route=/" && break; sleep 0.3; done

T='<title>New &amp; &quot;T&quot;</title>'
D='<meta name="description" content="New &quot;D&quot; 50% &lt;b $1" />'
NEW='"title":"New & \"T\"","description":"New \"D\" 50% <b $1"'

echo "-- contract --"
req GET /status "$EDITOR" ""
check "status: no SEO plugin, titles can be set" 200 "$RESP_HTTP" '[.seo_plugin, .can_apply, .seo_problem]' '["none",true,null]' "$RESP_BODY"
check "status: title and description, not canonical, robots or social" 200 "$RESP_HTTP" '.capabilities' '["title","description","replace_urls","site_settings","image_alt","indexnow"]' "$RESP_BODY"
BEFORE="$(tags "?p=$POST")"
req POST /apply "$ADMIN" "{\"dry_run\":true,\"changes\":[{\"post_id\":$POST,$NEW}]}"
check "dry run: would change" 200 "$RESP_HTTP" '[.[0].applied[].changed]' '[true,true]' "$RESP_BODY"
same "dry run: page unchanged" "$(tags "?p=$POST")" "$BEFORE"
req POST /apply "$AUTHOR" "{\"changes\":[{\"post_id\":$POST,$NEW}]}"
check "author: refused on another user's post" 200 "$RESP_HTTP" '.[0].error' 'ccc_forbidden' "$RESP_BODY"
apply "{\"post_id\":$POST,\"canonical\":\"$URL/x/\"}"
check "canonical: refused, needs an SEO plugin" 200 "$RESP_HTTP" '.[0].applied.canonical.error' 'ccc_no_seo_plugin' "$RESP_BODY"

echo "-- block theme --"
apply "{\"url\":\"$URL/?p=$POST\",$NEW}"
check "post: applied" 200 "$RESP_HTTP" '[.[0].applied[].changed]' '[true,true]' "$RESP_BODY"
IDS="$(echo "$RESP_BODY" | jq -r '.[0].applied[].change_id')"
same "post: one title, one description, escaped" "$(tags "?p=$POST")" "$T"$'\n'"$D"
same "post: page 2 keeps its own title" "$(tags "?p=$POST&page=2" | grep -c 'New &amp;')" 0
same "other post: untouched" "$(tags "?p=$PLAIN" | grep -c 'New &amp;')" 0
req POST /resolve "$EDITOR" "{\"urls\":[\"$URL/?p=$POST\"]}"
check "resolve: reads the value back" 200 "$RESP_HTTP" '.[0].current.title' 'New & "T"' "$RESP_BODY"
apply "{\"url\":\"$URL/\",$NEW}"
check "latest-posts homepage: applied" 200 "$RESP_HTTP" '[.[0].post_id, .[0].applied.title.changed]' '[0,true]' "$RESP_BODY"
same "latest-posts homepage: served" "$(tags "")" "$T"$'\n'"$D"
same "latest-posts homepage: page 2 untouched" "$(tags "?paged=2" | grep -c 'New &amp;')" 0
apply "{\"url\":\"$URL/?cat=1\",$NEW}"
same "category: served" "$(tags "?cat=1")" "$T"$'\n'"$D"
same "category: page 2 untouched" "$(tags "?cat=1&paged=2" | grep -c 'New &amp;')" 0
same "category feed: still XML, untouched" "$(page "?cat=1&feed=rss2" | grep -c 'New &amp;\|</html>')" 0
same "search: untouched" "$(tags "?s=Hello" | grep -c 'New &amp;')" 0

echo "-- pages that are not the page --"
same "another plugin's page on the homepage query: its own title" "$(tags "?store_city=london")" "<title>Store page</title>"
same "another plugin's page on a post: its own title" "$(tags "?p=$POST&store_city=london" | head -1)" "<title>Store page</title>"
same "category with a search: untouched" "$(tags "?cat=1&s=Hello" | grep -c 'New &amp;')" 0
same "error page: untouched" "$(page "?p=$POST&t_die=1" | grep -c 'New &amp;')" 0
same "a page template that answers JSON: untouched" "$(page "?p=$POST&t_json=1")" '"<head><\/head><body>"'
same "a snippet that collects all buffers: still served" "$(tags "?p=$POST&t_collect=1")" "$T"$'\n'"$D"
same "a 200 MB response is not held in memory" "$(page "?p=$POST&t_big=1" | wc -c)" 209715200

echo "-- old theme that prints its own --"
BLOCK="$("${WP[@]}" option get stylesheet)"
"${WP[@]}" theme activate old-theme --quiet
same "its own tags on a page with no change" "$(tags "?p=$PLAIN" | wc -l)" 2
same "post: replaced, not doubled" "$(tags "?p=$POST")" "$T"$'\n'"$D"
same "post: the icon's title in the body is kept" "$(page "?p=$POST" | grep -c '<svg><title>icon</title></svg>')" 1
"${WP[@]}" theme activate "$BLOCK" --quiet

echo "-- undo --"
for id in $IDS; do
  req POST /revert "$ADMIN" "{\"change_id\":$id}"
  check "revert $id" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
done
same "post: as before the push" "$(tags "?p=$POST")" "$BEFORE"
same "post: nothing left in the database" "$("${WP[@]}" post meta list "$POST" --format=json | grep -c _crawlcove_)" 0

echo "-- static front page and posts page --"
"${WP[@]}" option update show_on_front page --quiet
"${WP[@]}" option update page_on_front "$PAGE" --quiet
"${WP[@]}" option update page_for_posts "$BLOG" --quiet
same "front page: the latest-posts value is not shown" "$(tags "" | grep -c 'New &amp;')" 0
apply "{\"url\":\"$URL/\",$NEW},{\"post_id\":$BLOG,$NEW}"
check "front page: resolves to its page" 200 "$RESP_HTTP" '.[0].post_id' "$PAGE" "$RESP_BODY"
same "front page: served" "$(tags "")" "$T"$'\n'"$D"
same "posts page: served" "$(tags "?page_id=$BLOG")" "$T"$'\n'"$D"

if [[ -z "${CCC_CORE_ONLY:-}" ]]; then
echo "-- WooCommerce shop page --"
"${WP[@]}" plugin activate woocommerce --quiet
SHOP="$("${WP[@]}" post create --post_type=page --post_title='Shop' --post_status=publish --porcelain)"
"${WP[@]}" option update woocommerce_shop_page_id "$SHOP" --quiet
"${WP[@]}" option update woocommerce_coming_soon no --quiet
apply "{\"post_id\":$SHOP,$NEW}"
same "shop: served" "$(tags "?post_type=product")" "$T"$'\n'"$D"
"${WP[@]}" plugin deactivate woocommerce --quiet
fi

echo "-- another SEO plugin --"
"${WP[@]}" option update ccc_test_fake_slim_seo 1 --quiet
same "unsupported one active: our values are not printed" "$(tags "" | grep -c 'New &amp;')" 0
req GET /status "$EDITOR" ""
check "unsupported one active: titles not offered" 200 "$RESP_HTTP" '[.can_apply, (.capabilities | index("title"))]' '[false,null]' "$RESP_BODY"
apply "{\"post_id\":$POST,$NEW}"
check "unsupported one active: refused, by name" 409 "$RESP_HTTP" '[.code, (.message | test("Slim SEO"))]' '["ccc_no_seo_plugin",true]' "$RESP_BODY"
"${WP[@]}" option delete ccc_test_fake_slim_seo --quiet
if [[ -z "${CCC_CORE_ONLY:-}" ]]; then
"${WP[@]}" plugin activate wordpress-seo --quiet
same "Yoast activated later: our values are not printed" "$(tags "" | grep -c 'New &amp;')" 0
req GET /status "$EDITOR" ""
check "Yoast activated later: it takes over" 200 "$RESP_HTTP" '.seo_plugin' 'yoast' "$RESP_BODY"
"${WP[@]}" plugin deactivate wordpress-seo --quiet
fi

echo "-- Tools page and uninstall --"
TOOLS="$("${WP[@]}" eval 'require_once WP_PLUGIN_DIR . "/crawl-cove-connector/admin/class-ccc-admin.php"; require_once ABSPATH . "wp-admin/includes/template.php"; wp_set_current_user( 1 ); CrawlCove_Admin::render();')"
same "tools: says this plugin prints them" "$(grep -c 'so keep it active' <<<"$TOOLS")" 1
"${WP[@]}" plugin deactivate crawl-cove-connector --quiet
same "deactivated: the page is the theme's again" "$(tags "" | grep -c 'New &amp;')" 0
"${WP[@]}" plugin uninstall crawl-cove-connector --quiet
LEFT="$("${WP[@]}" eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key LIKE \"%crawlcove%\"" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->termmeta WHERE meta_key LIKE \"%crawlcove%\"" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE \"crawlcove%\"" );')"
same "uninstall: nothing of ours left" "$LEFT" 0
same "no PHP warnings or errors served" "$(grep -ciE 'PHP (Warning|Fatal|Notice|Deprecated).*crawl-cove' "$HERE/.server-no-seo-plugin.log")" 0

summary
