#!/usr/bin/env bash
#
# Site-wide /replace-urls in the places many pages share (ticket #583): synced
# patterns, Site Editor headers and footers, category descriptions and footer
# widgets, against a real WordPress.
#
# Pins: an administrator's change reaches every one of them and no served page
# links to the old URL afterwards; a user who may not edit a place gets it back
# in `left` with the reason, never the count of somebody's draft; what cannot
# be unlinked is reported; one revert restores every byte; a widget edited
# since is refused (409) until forced and its neighbours are never touched; a
# template saved for another theme and a widget not in use are left alone.
#
# Self-contained (own site dir and port), like caching-checks.sh.
# Run: bash tests/integration/shared-places-checks.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-shared"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
PORT=8999
URL="http://127.0.0.1:$PORT"
SERVER_PID=""

log() { echo "[shared-places] $*"; }

cleanup() {
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

for f in wordpress.zip sqlite.zip wp-cli.phar; do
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
bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$SITE/wp-content/plugins/crawl-cove-connector" >/dev/null
cat > "$SITE/wp-content/mu-plugins/ccc-test-harness.php" <<'PHP'
<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );
// The default theme has no sidebar of its own; this one stands in for a classic theme's footer.
add_action( 'widgets_init', function () { register_sidebar( array( 'id' => 'ccc-footer', 'name' => 'Footer' ) ); } );
add_action( 'wp_footer', function () { dynamic_sidebar( 'ccc-footer' ); } );
PHP

WP=("${WPCLI[@]}" --path="$SITE")
"${WP[@]}" config create --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check --quiet
"${WP[@]}" core install --url="$URL" --title="CCC Shared places" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
"${WP[@]}" plugin activate sqlite-database-integration crawl-cove-connector --quiet

"${WP[@]}" user create ccc_editor editor@example.com --role=editor --user_pass=editor-pass --quiet
"${WP[@]}" user create ccc_author author@example.com --role=author --user_pass=author-pass --quiet
"${WP[@]}" user create ccc_subscriber sub@example.com --role=subscriber --user_pass=sub-pass --quiet
EDITOR_ID="$("${WP[@]}" user get ccc_editor --field=ID)"
AUTHOR_ID="$("${WP[@]}" user get ccc_author --field=ID)"
pw_for() { "${WP[@]}" user application-password create "$1" "ccc-test" --porcelain; }
export CCC_URL="$URL" CCC_EDITOR_PW="$(pw_for ccc_editor)" CCC_AUTHOR_PW="$(pw_for ccc_author)" CCC_SUBSCRIBER_PW="$(pw_for ccc_subscriber)"
export CCC_POST_EDITOR=0 CCC_POST_AUTHOR=0 CCC_POST_HOME=0 CCC_ADAPTER=none
ADMIN="admin:$(pw_for admin)"
source "$HERE/lib.sh"

ok()   { PASS=$((PASS+1)); echo "  ok   $1"; }
fail() { FAIL=$((FAIL+1)); echo "  FAIL $1"; }
same() { if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 — want [$2], got [$3]"; fi; }
has()  { if grep -qF -- "$3" <<<"$2"; then ok "$1"; else fail "$1 — [$3] missing"; fi; }

OLD="$URL/old-page/"
NEW="$URL/new-page/"

log "fixtures: the old link once in each place"
cat > "$SITE/fixtures.php" <<'PHP'
<?php
// Written with kses off, as an administrator saving in the editor would.
kses_remove_filters();
list( $old, $editor ) = $args;
$link = "<a href=\"$old\">old</a>";
$para = "<!-- wp:paragraph --><p>See $link.</p><!-- /wp:paragraph -->";
$post = function ( $type, $title, $content, $more = array() ) use ( $editor ) {
	return wp_insert_post( wp_slash( $more + array( 'post_type' => $type, 'post_title' => $title, 'post_name' => sanitize_title( $title ), 'post_content' => $content, 'post_status' => 'publish', 'post_author' => $editor ) ) );
};
$ids['pattern'] = $post( 'wp_block', 'Call to action', $para );
$ids['page']    = $post( 'page', 'Uses it', "<!-- wp:block {\"ref\":{$ids['pattern']}} /-->" );
$ids['footer']  = $post( 'wp_template_part', 'footer', $para );
wp_set_object_terms( $ids['footer'], get_stylesheet(), 'wp_theme' );
wp_set_object_terms( $ids['footer'], 'footer', 'wp_template_part_area' );
$ids['other'] = $post( 'wp_template_part', 'header', $para );
wp_set_object_terms( $ids['other'], 'another-theme', 'wp_theme' );
$ids['draft'] = $post( 'page', 'Secret plan', $para, array( 'post_status' => 'draft', 'post_author' => 1 ) );
remove_all_filters( 'pre_term_description' );
$term        = wp_insert_term( 'Guides', 'category', array( 'description' => wp_slash( "All guides. $link <iframe src=\"https://maps.example/\"></iframe>" ) ) );
$ids['term'] = $term['term_id'];
$ids['post'] = $post( 'post', 'A guide', '<p>Text.</p>', array( 'post_category' => array( $ids['term'] ) ) );
$menu        = wp_create_nav_menu( 'Main' );
$ids['item'] = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Old', 'menu-item-url' => $old, 'menu-item-status' => 'publish' ) );
update_option( 'widget_block', array( 21 => array( 'content' => "<p>Block widget $link</p>" ), 22 => array( 'content' => '<p>Neighbour \ "quoted"</p>' ), 23 => array( 'content' => "<p>Unused $link</p>" ), '_multiwidget' => 1 ) );
update_option( 'widget_text', array( 21 => array( 'title' => 'T', 'text' => "Text widget $link", 'filter' => true, 'visual' => true ), '_multiwidget' => 1 ) );
update_option( 'widget_custom_html', array( 21 => array( 'title' => '', 'content' => "HTML widget $link <script>var a = 1;</script>" ), '_multiwidget' => 1 ) );
update_option( 'widget_media_image', array( 21 => array( 'attachment_id' => 0, 'url' => 'https://img.example/a.png', 'link_type' => 'custom', 'link_url' => $old, 'alt' => '' ), '_multiwidget' => 1 ) );
update_option( 'sidebars_widgets', array( 'wp_inactive_widgets' => array( 'block-23' ), 'ccc-footer' => array( 'block-21', 'block-22', 'text-21', 'custom_html-21', 'media_image-21' ), 'array_version' => 3 ) );
echo wp_json_encode( $ids );
PHP
IDS="$("${WP[@]}" eval-file "$SITE/fixtures.php" "$OLD" "$EDITOR_ID")"
id() { jq -r ".$1" <<<"$IDS"; }
cat > "$SITE/state.php" <<'PHP'
<?php
// Every stored value a change may touch, read past all caches.
global $wpdb;
$out = array(
	$wpdb->get_results( "SELECT ID, post_content, post_modified FROM $wpdb->posts WHERE post_type NOT IN ('revision') ORDER BY ID", ARRAY_N ),
	$wpdb->get_results( "SELECT term_id, description FROM $wpdb->term_taxonomy ORDER BY term_id", ARRAY_N ),
	$wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE 'widget\\_%' ORDER BY option_name", ARRAY_N ),
	$wpdb->get_results( "SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = '_menu_item_url' ORDER BY post_id", ARRAY_N ),
);
echo md5( serialize( $out ) );
PHP
state()  { "${WP[@]}" eval-file "$SITE/state.php"; }
widget() { "${WP[@]}" eval "echo get_option( 'widget_$1' )[$2]['$3'];"; }
old_links() { curl -sL --max-time 20 "$1" | grep -oF "href=\"$OLD\"" | wc -l; }
replace()   { req POST /replace-urls "$1" "{\"dry_run\":$2,\"changes\":[{\"from\":\"$OLD\",$3,\"scope\":\"site\"}]}"; }
TO="\"to\":\"$NEW\""
WHERE='[.[0].locations[] | "\(.where)=\(.count)"] | sort'
LEFT='[.[0].left[] | "\(.where)=\(.count) \(.reason)"] | sort'

log "starting php -S on $URL"
( cd "$SITE" && exec php -S "127.0.0.1:$PORT" -t "$SITE" "$HERE/router.php" >"$HERE/.server-shared.log" 2>&1 ) &
SERVER_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "$URL/index.php?rest_route=/" && break; sleep 0.3; done
# The first page view may turn the classic menu into a wp_navigation post.
same "fixture: the page shows the pattern, the footer and four widgets" 6 "$(( $(old_links "$URL/?page_id=$(id page)") - $(curl -sL "$URL/?page_id=$(id page)" | grep -o 'wp-block-navigation-item__content"[^>]*' | grep -cF "$OLD") ))"
[[ "$(old_links "$URL/?cat=$(id term)")" -ge 6 ]] && ok "fixture: the category page shows its description" || fail "fixture: category page"
BEFORE="$(state)"

echo "-- who may edit what --"
replace "$AUTHOR" true "$TO"
check "author: nothing to change" 200 "$RESP_HTTP" '.[0] | [.changed, .count]' '[false,0]' "$RESP_BODY"
check "author: every place is reported, the draft is not" 200 "$RESP_HTTP" "$LEFT" '["menu=1 not_allowed","navigation=1 not_allowed","pattern=1 not_allowed","template=1 not_allowed","term=1 not_allowed","widget=4 not_allowed"]' "$RESP_BODY"
replace "$EDITOR" true "$TO"
check "editor: the draft, the pattern and the category description" 200 "$RESP_HTTP" "$WHERE" '["content=1","pattern=1","term=1"]' "$RESP_BODY"
check "editor: menus, footer and widgets need an administrator" 200 "$RESP_HTTP" "$LEFT" '["menu=1 not_allowed","navigation=1 not_allowed","template=1 not_allowed","widget=4 not_allowed"]' "$RESP_BODY"
same "previews wrote nothing" "$BEFORE" "$(state)"

echo "-- unlink says what keeps its link --"
replace "$ADMIN" true '"unlink":true'
check "unlink: every place with a real link" 200 "$RESP_HTTP" "$WHERE" '["content=1","pattern=1","template=1","term=1","widget=3"]' "$RESP_BODY"
check "unlink: menu items and the image widget cannot lose theirs" 200 "$RESP_HTTP" "$LEFT" '["menu=1 cannot_unlink","navigation=1 cannot_unlink","widget=1 cannot_unlink"]' "$RESP_BODY"
replace "$ADMIN" false '"unlink":true'
U1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
same "unlink: the widget keeps its text" "<p>Block widget old</p>" "$(widget block 21 content)"
req POST /revert "$ADMIN" "{\"change_id\":$U1}"
check "unlink: revert ok" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "unlink: revert restores every byte" "$BEFORE" "$(state)"

echo "-- administrator --"
replace "$ADMIN" false "$TO"
check "admin: every place" 200 "$RESP_HTTP" "$WHERE" '["content=1","menu=1","navigation=1","pattern=1","template=1","term=1","widget=4"]' "$RESP_BODY"
check "admin: nothing left" 200 "$RESP_HTTP" '.[0].left' '[]' "$RESP_BODY"
C1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
for p in "?page_id=$(id page)" "?cat=$(id term)" "?p=$(id post)" ""; do
  same "admin: no old link is served on /$p" 0 "$(old_links "$URL/$p")"
done
has  "admin: the description keeps its iframe (no kses re-save)" "$("${WP[@]}" term get category "$(id term)" --field=description)" '<iframe src="https://maps.example/"></iframe>'
has  "admin: the HTML widget keeps its script" "$(widget custom_html 21 content)" '<script>var a = 1;</script>'
same "admin: the next widget is untouched" '<p>Neighbour \ "quoted"</p>' "$(widget block 22 content)"
has  "admin: a widget not in use is left alone" "$(widget block 23 content)" "$OLD"
has  "admin: a template of another theme is left alone" "$("${WP[@]}" post get "$(id other)" --field=post_content)" "$OLD"
replace "$ADMIN" true "$TO"
check "admin: a second run finds nothing" 200 "$RESP_HTTP" '.[0] | [.count, .left]' '[0,[]]' "$RESP_BODY"
req POST /revert "$EDITOR" "{\"change_id\":$C1}"
check_http "revert: an editor may not" 403 "$RESP_HTTP" "$RESP_BODY"
req POST /revert "$ADMIN" "{\"change_id\":$C1}"
check "revert: ok" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "revert: every byte is back" "$BEFORE" "$(state)"

echo "-- edited since --"
replace "$ADMIN" false "$TO"
C2="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
"${WP[@]}" eval "\$w = get_option( 'widget_block' ); \$w[21]['content'] .= '<p>Edited.</p>'; update_option( 'widget_block', \$w );"
req POST /revert "$ADMIN" "{\"change_id\":$C2}"
check "drift: an edited widget refuses the revert" 409 "$RESP_HTTP" '.code' 'ccc_value_changed' "$RESP_BODY"
has "drift: nothing was written" "$("${WP[@]}" post get "$(id footer)" --field=post_content)" "$NEW"
req POST /revert "$ADMIN" "{\"change_id\":$C2,\"force\":true}"
check "drift: force reverts" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "drift: the edit survives with the old link back" "<p>Block widget <a href=\"$OLD\">old</a></p><p>Edited.</p>" "$(widget block 21 content)"

echo "-- one page: a link it shows but does not hold --"
page_replace() { req POST /replace-urls "$1" "{\"dry_run\":true,\"changes\":[{\"post_id\":$2,\"from\":\"$OLD\",$TO,\"scope\":\"page\"}]}"; }
page_replace "$EDITOR" "$(id page)"
check "page: the pattern and the site-wide places are named" 200 "$RESP_HTTP" "$LEFT" '["menu=1 shared","navigation=1 shared","pattern=1 shared","template=1 shared","widget=4 shared"]' "$RESP_BODY"
page_replace "$EDITOR" "$(id post)"
check "page: a pattern this page does not show is not named" 200 "$RESP_HTTP" '[.[0].left[].where] | index("pattern")' 'null' "$RESP_BODY"
page_replace "$EDITOR" "$(id draft)"
check "page: a link in the page itself is changed, nothing else is named" 200 "$RESP_HTTP" '.[0] | [.count, .left]' '[1,[]]' "$RESP_BODY"
"${WP[@]}" eval "wp_update_post( array( 'ID' => $(id pattern), 'post_content' => '<!-- wp:html --><img src=\"$URL/wp-content/uploads/a.png\" alt=\"\"><!-- /wp:html -->' ) );"
req POST /image-alt "$EDITOR" "{\"changes\":[{\"url\":\"$URL/?page_id=$(id page)\",\"src\":\"$URL/wp-content/uploads/a.png\",\"alt\":\"A door\"}]}"
check "image alt: an image in a synced pattern is refused with the reason" 200 "$RESP_HTTP" '.[0].error' 'ccc_image_not_editable' "$RESP_BODY"

echo "-- review of 1.0.6 --"
CASE="$("${WP[@]}" eval "
\$t = array( 'post_id' => $(id post), 'where' => 'content' );
\$c = array( 'post_id' => -$(id term), 'where' => 'term' );
global \$wpdb;
\$wpdb->update( \$wpdb->posts, array( 'post_content' => 'Café' ), array( 'ID' => $(id post) ) );
\$wpdb->update( \$wpdb->term_taxonomy, array( 'description' => 'Café' ), array( 'term_id' => $(id term) ) );
echo wp_json_encode( array( CrawlCove_Url_Replacer::write( \$t, 'new', 'cafe' ), CrawlCove_Url_Replacer::write( \$c, 'new', 'cafe' ), 'Café' === CrawlCove_Url_Replacer::read( \$t ), 'Café' === CrawlCove_Url_Replacer::read( \$c ), CrawlCove_Url_Replacer::write( \$t, 'new', 'Café' ) ) );")"
same "an edit MySQL calls equal is kept" '[false,false,true,true,true]' "$CASE"
"${WP[@]}" eval "
wp_update_post( array( 'ID' => $(id item), 'post_status' => 'draft' ) );
\$u = wp_insert_post( array( 'post_type' => 'wp_block', 'post_title' => 'Starter', 'post_status' => 'publish', 'post_author' => 1, 'post_content' => '<a href=\"$OLD\">x</a>' ) );
update_post_meta( \$u, 'wp_pattern_sync_status', 'unsynced' );"
replace "$AUTHOR" true "$TO"
check "author: a draft menu item and an unsynced pattern are not counted" 200 "$RESP_HTTP" '[.[0].left[].where] | sort' '["navigation","template","widget"]' "$RESP_BODY"
"${WP[@]}" eval "wp_update_term( $(id term), 'category', array( 'description' => 'x' ) ); global \$wpdb; \$wpdb->update( \$wpdb->term_taxonomy, array( 'description' => '<a href=\"$OLD\">x</a>' ), array( 'term_id' => $(id term) ) );"
replace "$ADMIN" false "$TO"
C3="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
"${WP[@]}" term delete category "$(id term)" --quiet
req POST /revert "$ADMIN" "{\"change_id\":$C3}"
check "a deleted category: the undo asks first" 409 "$RESP_HTTP" '.code' 'ccc_value_changed' "$RESP_BODY"
req POST /revert "$ADMIN" "{\"change_id\":$C3,\"force\":true}"
check "a deleted category: the rest can still be undone" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
has "a deleted category: the footer is back" "$("${WP[@]}" post get "$(id footer)" --field=post_content)" "$OLD"
summary
