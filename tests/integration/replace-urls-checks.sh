#!/usr/bin/env bash
#
# POST /replace-urls (0.11, ticket #262) against a real WordPress with real
# Elementor and NO SEO plugin (the route must not need one).
#
# Pins: /status advertises replace_urls; dry-run writes nothing; a page-scope
# replace changes the served href and nothing else, and reverts to the exact
# original bytes; an Author's replace keeps an admin's iframe (no kses re-save)
# and the modified date; an Author cannot touch someone else's page, and a
# site-scope run by an Author only reaches the Author's own posts; a site-scope
# run by an admin reaches post content, Elementor data (front end re-rendered)
# a classic menu custom link and the block theme's wp_navigation menu, as ONE change with one revert; a revert after a hand
# edit is refused (409) until forced; unlink keeps the text and leaves a
# Gutenberg button alone; rel_strip removes nofollow only.
#
# Self-contained (own site dir and port), like caching-checks.sh.
# Run: bash tests/integration/replace-urls-checks.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-replace"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
PORT=8994
URL="http://127.0.0.1:$PORT"
SERVER_PID=""

log() { echo "[replace-urls] $*"; }

cleanup() {
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

for f in wordpress.zip sqlite.zip elementor.zip wp-cli.phar; do
  if [[ ! -f "$CACHE/$f" ]]; then
    echo "missing $CACHE/$f (elementor: curl -sL -o $CACHE/elementor.zip https://downloads.wordpress.org/plugin/elementor.latest-stable.zip)" >&2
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
unzip -q "$CACHE/elementor.zip" -d "$SITE/wp-content/plugins"
cp "$SITE/wp-content/plugins/sqlite-database-integration/db.copy" "$SITE/wp-content/db.php"
bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$SITE/wp-content/plugins/crawl-cove-connector" >/dev/null
cat > "$SITE/wp-content/mu-plugins/ccc-test-harness.php" <<'PHP'
<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );
add_shortcode( 'ccc_btn', function ( $a, $text ) { return '<a class="sc" href="' . esc_url( $a['url'] ) . '">' . $text . '</a>'; } );
// Elementor logs the last PHP error at shutdown and, under wp-cli, prints it
// to stdout (a PHP 8.5 deprecation in its own code), which would land in
// every captured post id. WordPress's shutdown hook runs before Elementor's.
add_action( 'shutdown', function () { error_clear_last(); }, PHP_INT_MAX );
// Stands in for a database that refuses the change log: core's update_option()
// returns false for an unchanged value just as it does for a failed write.
add_filter( 'pre_update_option_crawlcove_change_log', function ( $new, $old ) { return get_option( 'ccc_test_refuse_log' ) ? $old : $new; }, 10, 2 );
PHP

WP=("${WPCLI[@]}" --path="$SITE")
"${WP[@]}" config create --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check --quiet
"${WP[@]}" core install --url="$URL" --title="CCC Replace URLs" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
"${WP[@]}" plugin activate sqlite-database-integration crawl-cove-connector elementor --quiet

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

OLD="$URL/old-page/"
NEW="$URL/new-page/"

# Content written with kses off, as an admin saving it in the editor would.
put_content() { # post_id, php string literal
  "${WP[@]}" eval "kses_remove_filters(); global \$wpdb; \$wpdb->update( \$wpdb->posts, array( 'post_content' => $2 ), array( 'ID' => $1 ) ); clean_post_cache( $1 );" >/dev/null
}
content()  { "${WP[@]}" post get "$1" --field=post_content; }
md5of()    { content "$1" | md5sum | cut -d' ' -f1; }
modified() { "${WP[@]}" post get "$1" --field=post_modified_gmt; }
page()     { curl -sL --max-time 15 "$URL/?p=$1"; }
# The page's own links: the theme's navigation block renders the classic menu on every page.
own_links() { page "$1" | grep -o '<a [^>]*>[^<]*' | grep -v 'wp-block-navigation-item__content'; }
ok()   { PASS=$((PASS+1)); echo "  ok   $1"; }
fail() { FAIL=$((FAIL+1)); echo "  FAIL $1"; }
has()    { if grep -qF -- "$3" <<<"$2"; then ok "$1"; else fail "$1 — [$3] missing"; fi; }
hasnt()  { if grep -qF -- "$3" <<<"$2"; then fail "$1 — [$3] still there"; else ok "$1"; fi; }
same()   { if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 — want [$2], got [$3]"; fi; }

log "fixtures: editor page (Gutenberg), author post (iframe), Elementor page, nofollow post, menu link"
P1="$("${WP[@]}" post create --post_type=page --post_title="Links page" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P1" "'<!-- wp:paragraph --><p>Read <a href=\"$OLD\">the old page</a> or <a href=\"/old-page/\">this one</a>. Not <a href=\"${OLD}two/\">this</a>. Text $OLD stays.</p><!-- /wp:paragraph --><!-- wp:buttons --><div class=\"wp-block-buttons\"><!-- wp:button --><div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"$OLD\">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'"
P2="$("${WP[@]}" post create --post_title="Author post" --post_status=publish --post_author="$AUTHOR_ID" --porcelain)"
put_content "$P2" "'<p>Watch:</p><iframe src=\"https://www.youtube.com/embed/abc\"></iframe><p><a href=\"$OLD\">old</a></p>'"
P3="$("${WP[@]}" post create --post_type=page --post_title="Elementor page" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
"${WP[@]}" eval "
\$data = array( array( 'id' => 'a1b2c3d', 'elType' => 'section', 'settings' => array(), 'isInner' => false, 'elements' => array(
  array( 'id' => 'b2c3d4e', 'elType' => 'column', 'settings' => array( '_column_size' => 100 ), 'isInner' => false, 'elements' => array(
    array( 'id' => 'c3d4e5f', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => array( 'text' => 'Elementor button', 'link' => array( 'url' => '$OLD', 'is_external' => '', 'nofollow' => '', 'custom_attributes' => '' ) ), 'elements' => array() ),
    array( 'id' => 'd4e5f6a', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p><a href=\"$OLD\">elementor inline</a></p>' ), 'elements' => array() ),
    array( 'id' => 'e5f6a7b', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p>' . str_repeat( 'A long text. ', 2500 ) . '</p>' ), 'elements' => array() ), // Until 1.0.9 a text over 10 KB hid every link around it.
  ) ),
) ) );
update_post_meta( $P3, '_elementor_edit_mode', 'builder' );
update_post_meta( $P3, '_elementor_template_type', 'wp-page' );
update_post_meta( $P3, '_elementor_version', ELEMENTOR_VERSION );
update_post_meta( $P3, '_elementor_data', wp_slash( wp_json_encode( \$data ) ) );
" >/dev/null
P4="$("${WP[@]}" post create --post_title="Nofollow post" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P4" "'<p><a href=\"/old-page/\" rel=\"nofollow noopener\">a</a> <a href=\"/elsewhere/\" rel=\"nofollow\">b</a></p>'"
MENU="$("${WP[@]}" menu create "Main" --porcelain)"
ITEM="$("${WP[@]}" menu item add-custom "$MENU" "Old page" "$OLD" --porcelain)"
menu_html() { "${WP[@]}" eval "echo wp_nav_menu( array( 'menu' => $MENU, 'echo' => false, 'fallback_cb' => false ) );"; }

log "starting php -S on $URL"
( cd "$SITE" && exec php -S "127.0.0.1:$PORT" -t "$SITE" "$HERE/router.php" >"$HERE/.server-replace.log" 2>&1 ) &
SERVER_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "$URL/index.php?rest_route=/" && break; sleep 0.3; done

echo "-- fixtures render --"
E_PAGE="$(page "$P3")"
has "fixture: Elementor renders the button from _elementor_data" "$E_PAGE" "href=\"$OLD\""
has "fixture: Elementor rendered its own markup (not post_content)" "$E_PAGE" "elementor-button"
has "fixture: menu renders the custom link" "$(menu_html)" "href=\"$OLD\""

echo "-- status and auth --"
req GET /status "$EDITOR" ""
check "status: capabilities with no SEO plugin skip canonical, robots and social" 200 "$RESP_HTTP" '.capabilities' '["title","description","replace_urls","site_settings","image_alt","indexnow"]' "$RESP_BODY"
req POST /replace-urls "$SUBSCRIBER" "{\"changes\":[{\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check_http "subscriber: refused" 403 "$RESP_HTTP" "$RESP_BODY"
req POST /replace-urls "" "{\"changes\":[{\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check_http "anonymous: refused" 401 "$RESP_HTTP" "$RESP_BODY"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"from\":\"$OLD\",\"to\":\"javascript:alert(1)\",\"scope\":\"site\"},{\"from\":\"$OLD\",\"to\":\"$URL/x\\\"onmouseover=\\\"y\",\"scope\":\"site\"}]}"
check "bad to: javascript: refused" 200 "$RESP_HTTP" '[.[].error]' '["ccc_bad_url","ccc_bad_url"]' "$RESP_BODY"

echo "-- page scope (editor, P1) --"
P1_MD5="$(md5of "$P1")"
req POST /replace-urls "$EDITOR" "{\"dry_run\":true,\"changes\":[{\"url\":\"$URL/?page_id=$P1\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "dry run: 3 links counted (absolute, relative, button)" 200 "$RESP_HTTP" '.[0] | [.post_id == '"$P1"', .count, .locations[0].where, has("change_id")]' '[true,3,"content",false]' "$RESP_BODY"
same "dry run: content untouched" "$P1_MD5" "$(md5of "$P1")"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"url\":\"$URL/?page_id=$P1\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "apply: ok with a change_id" 200 "$RESP_HTTP" '.[0] | [.ok, .count, (.change_id|type)]' '[true,3,"number"]' "$RESP_BODY"
C1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
P1_PAGE="$(page "$P1")"
has   "front end: link now points at the final URL" "$P1_PAGE" "<a href=\"$NEW\">the old page</a>"
hasnt "front end: no href to the old URL is left in the page body" "$(own_links "$P1")" "href=\"$OLD\""
has   "front end: a longer URL sharing the prefix is untouched" "$P1_PAGE" "href=\"${OLD}two/\""
has   "front end: the URL as plain text is untouched" "$P1_PAGE" "Text $OLD stays."
req POST /revert "$EDITOR" "{\"change_id\":$C1}"
check "revert: ok" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "revert: post_content is byte-identical to before" "$P1_MD5" "$(md5of "$P1")"

echo "-- author --"
P2_BEFORE="$(content "$P2")"; P2_MOD="$(modified "$P2")"; sleep 1
req POST /replace-urls "$AUTHOR" "{\"changes\":[{\"url\":\"$URL/?p=$P2\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "author: own post ok" 200 "$RESP_HTTP" '.[0].count' '1' "$RESP_BODY"
C2="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
has  "author: admin's iframe kept (no kses re-save)" "$(content "$P2")" '<iframe src="https://www.youtube.com/embed/abc"></iframe>'
same "author: post_modified unchanged" "$P2_MOD" "$(modified "$P2")"
req POST /revert "$AUTHOR" "{\"change_id\":$C2}"
same "author: revert restores the exact content" "$P2_BEFORE" "$(content "$P2")"
req POST /replace-urls "$AUTHOR" "{\"changes\":[{\"url\":\"$URL/?page_id=$P1\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "author: editor's page refused" 200 "$RESP_HTTP" '.[0].error' 'ccc_forbidden' "$RESP_BODY"
req POST /replace-urls "$AUTHOR" "{\"dry_run\":true,\"changes\":[{\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check "author: site scope reaches only the author's own post" 200 "$RESP_HTTP" '[.[0].posts[].post_id]' "[$P2]" "$RESP_BODY"

echo "-- site scope (admin: content + Elementor + menu, one change) --"
req POST /replace-urls "$ADMIN" "{\"changes\":[{\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check "site: content, elementor and menu all reached" 200 "$RESP_HTTP" '[.[0].locations[] | "\(.where)=\(.count)"] | sort' '["content=5","elementor=2","menu=1","navigation=1"]' "$RESP_BODY"
C3="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
E_PAGE="$(page "$P3")"
has   "site: Elementor front end serves the new button URL" "$E_PAGE" "elementor-size-sm\" href=\"$NEW\""
has   "site: Elementor front end serves the new inline URL" "$E_PAGE" "<a href=\"$NEW\">elementor inline"
hasnt "site: Elementor front end has no old URL in its own links" "$(own_links "$P3")" "href=\"$OLD\""
has   "site: the theme's navigation serves the new menu URL" "$E_PAGE" "wp-block-navigation-item__content\"  href=\"$NEW\""
has   "site: menu renders the new URL" "$(menu_html)" "href=\"$NEW\""
"${WP[@]}" eval "json_decode( get_post_meta( $P3, '_elementor_data', true ), true ) or exit( 1 );" >/dev/null 2>&1 && ok "site: _elementor_data is still valid JSON" || fail "site: _elementor_data no longer decodes"
req GET /changes "$AUTHOR" ""
check "site: the author cannot see the admin's site-wide change" 200 "$RESP_HTTP" "[.[] | select(.id == $C3)] | length" '0' "$RESP_BODY"
req POST /revert "$EDITOR" "{\"change_id\":$C3}"
check_http "site: an editor (no menu rights) cannot revert it" 403 "$RESP_HTTP" "$RESP_BODY"

echo "-- revert after a hand edit --"
put_content "$P1" "'<p>Edited intro.</p>' . get_post( $P1 )->post_content"
req POST /revert "$ADMIN" "{\"change_id\":$C3}"
check "drift: refused with ccc_value_changed naming the post" 409 "$RESP_HTTP" '[.code, (.data.post_ids | index('"$P1"') != null)]' '["ccc_value_changed",true]' "$RESP_BODY"
has "drift: nothing was written (menu still new)" "$(menu_html)" "href=\"$NEW\""
req POST /revert "$ADMIN" "{\"change_id\":$C3,\"force\":true}"
check "drift: force reverts" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
has   "drift: the hand edit survives the forced revert" "$(content "$P1")" "Edited intro."
hasnt "drift: no new URL is left in P1" "$(content "$P1")" "$NEW"
has   "drift: Elementor is back on the old URL" "$(page "$P3")" "elementor-size-sm\" href=\"$OLD\""
has   "drift: menu is back on the old URL" "$(menu_html)" "href=\"$OLD\""
has   "drift: the theme's navigation is back on the old URL" "$(page "$P3")" "wp-block-navigation-item__content\"  href=\"$OLD\""

echo "-- unlink and rel_strip --"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"post_id\":$P1,\"from\":\"$OLD\",\"unlink\":true,\"scope\":\"page\"}]}"
check "unlink: two text links unlinked, the button skipped" 200 "$RESP_HTTP" '.[0] | [.count, .skipped]' '[2,1]' "$RESP_BODY"
P1_NOW="$(content "$P1")"
has "unlink: the link text stays" "$P1_NOW" "Read the old page or this one."
has "unlink: the button keeps its link" "$P1_NOW" "wp-element-button\" href=\"$OLD\">Buy</a>"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"post_id\":$P4,\"from\":\"$OLD\",\"to\":\"$OLD\",\"rel_strip\":\"nofollow\",\"scope\":\"page\"}]}"
check "rel_strip: one anchor changed" 200 "$RESP_HTTP" '.[0].count' '1' "$RESP_BODY"
same "rel_strip: nofollow gone, noopener and the other link kept, href stays relative" '<p><a href="/old-page/" rel="noopener">a</a> <a href="/elsewhere/" rel="nofollow">b</a></p>' "$(content "$P4")"
RS_ID="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"

echo "-- Tools page: Revert anyway only where a forced revert can work --"
notice() { "${WP[@]}" eval "\$_GET['crawlcove_notice'] = 'changed'; \$_GET['change_id'] = '$1'; require_once WP_PLUGIN_DIR . '/crawl-cove-connector/admin/class-ccc-admin.php'; wp_set_current_user( 1 ); CrawlCove_Admin::render();" 2>/dev/null | tr '\n\t' '  ' | grep -o 'notice-warning.*Change log'; }
put_content "$P4" "get_post( $P4 )->post_content . '<p>edited</p>'"
N="$(notice "$RS_ID")"
has   "notice: an edited nofollow strip says it cannot be put back" "$N" "cannot be put back safely"
hasnt "notice: an edited nofollow strip offers no Revert anyway" "$N" 'name="force"'
P5="$("${WP[@]}" post create --post_title="Plain drift post" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P5" "'<p><a href=\"$OLD\">x</a></p>'"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"post_id\":$P5,\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
P5_ID="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
put_content "$P5" "get_post( $P5 )->post_content . '<p>edited</p>'"
N="$(notice "$P5_ID")"
has   "notice: an edited plain replace still offers Revert anyway" "$N" 'name="force" value="1"'
hasnt "notice: an edited plain replace is not called unrecoverable" "$N" "cannot be put back safely"

echo "-- Tools page change log --"
# Each row as "field|post|before|after", rendered by the real admin page.
TOOLS_ROWS="$("${WP[@]}" eval 'require_once WP_PLUGIN_DIR . "/crawl-cove-connector/admin/class-ccc-admin.php"; require_once ABSPATH . "wp-admin/includes/template.php"; wp_set_current_user( 1 ); ob_start(); CrawlCove_Admin::render(); $h = ob_get_clean(); $h = substr( $h, strpos( $h, "<tbody>", strpos( $h, "widefat striped\">" ) ) ); preg_match_all( "#<tr>\s*<td>.*?</td>\s*<td>(.*?)</td>\s*<td>([^<]*)</td>\s*<td>([^<]*)</td>\s*<td>([^<]*)</td>#s", $h, $m ); foreach ( $m[1] as $i => $c ) { echo trim( $m[2][ $i ] ), "|", trim( preg_replace( "/\s+/", " ", wp_strip_all_tags( $c ) ) ), "|", trim( $m[3][ $i ] ), "|", trim( $m[4][ $i ] ), "\n"; }')"
has "tools: a page-scope links row names its page" "$TOOLS_ROWS" "Link|Links page"
has "tools: a site-wide links row counts its places" "$TOOLS_ROWS" "Link|Links in "
has "tools: the nofollow-strip row says what changed" "$TOOLS_ROWS" "|$OLD|(nofollow removed)"
has "tools: the unlink row says the link went" "$TOOLS_ROWS" "|$OLD|(link removed)"
hasnt "tools: no row shows the raw links key" "$TOOLS_ROWS" "links|"
echo "-- a '>' inside a quoted value does not hide the link (review #354 minor) --"
P7="$("${WP[@]}" post create --post_type=page --post_title="Breadcrumb links" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P7" "'<p><a title=\"Home > Shop\" href=\"$OLD\">shop</a></p>'"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"url\":\"$URL/?page_id=$P7\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "'>' in title: the link is repointed" 200 "$RESP_HTTP" '.[0].count' '1' "$RESP_BODY"
same "'>' in title: only the href changed" "<p><a title=\"Home > Shop\" href=\"$NEW\">shop</a></p>" "$("${WP[@]}" post get "$P7" --field=post_content)"
echo "-- accented and non-Latin addresses match however they were typed (ticket #545) --"
ACC_SENT="$URL/%D0%BA%D0%BE%D1%82/"
P8="$("${WP[@]}" post create --post_type=page --post_title="Accent links" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P8" "'<p><a href=\"/кот/\">typed</a> <a href=\"$URL/%d0%ba%d0%be%d1%82/\">stored</a> <a href=\"$ACC_SENT\">sent</a> <a href=\"/кот/два/\">longer</a></p>'"
P9="$("${WP[@]}" post create --post_type=page --post_title="Accent Elementor" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
"${WP[@]}" eval "update_post_meta( $P9, '_elementor_data', wp_slash( wp_json_encode( array( array( 'id' => 'e1', 'settings' => array( 'link' => array( 'url' => '$URL/кот/' ), 'html' => '<a href=\"/кот/\">x</a>' ) ) ) ) ) );" >/dev/null
ACC_ITEM="$("${WP[@]}" menu item add-custom "$MENU" "Cat" "$URL/кот/" --porcelain)"
ACC_BEFORE="$(content "$P8")"
el_raw() { "${WP[@]}" eval "echo get_post_meta( $P9, '_elementor_data', true );"; }
EL_BEFORE="$(el_raw)"
has "accents: fixture: Elementor stores the address with \\u escapes" "$EL_BEFORE" '\u043a\u043e\u0442'
req POST /replace-urls "$ADMIN" "{\"changes\":[{\"from\":\"$ACC_SENT\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check "accents: site scope finds content, Elementor and menu" 200 "$RESP_HTTP" '[.[0].locations[] | "\(.where)=\(.count)"] | sort' '["content=3","elementor=2","menu=1"]' "$RESP_BODY"
ACC_ID="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
same "accents: every spelling repointed, the longer address left alone" "<p><a href=\"$NEW\">typed</a> <a href=\"$NEW\">stored</a> <a href=\"$NEW\">sent</a> <a href=\"/кот/два/\">longer</a></p>" "$(content "$P8")"
same "accents: the menu item is repointed" "$NEW" "$("${WP[@]}" post meta get "$ACC_ITEM" _menu_item_url)"
req POST /revert "$ADMIN" "{\"change_id\":$ACC_ID}"
check "accents: revert ok" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "accents: revert restores the content bytes" "$ACC_BEFORE" "$(content "$P8")"
same "accents: revert restores the Elementor bytes" "$EL_BEFORE" "$(el_raw)"
same "accents: revert restores the menu item" "$URL/кот/" "$("${WP[@]}" post meta get "$ACC_ITEM" _menu_item_url)"
echo "-- no undo record, no change --"
"${WP[@]}" option update ccc_test_refuse_log 1 --quiet
req POST /replace-urls "$ADMIN" "{\"changes\":[{\"from\":\"$ACC_SENT\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
check "log refused: the change is refused too" 200 "$RESP_HTTP" '.[0] | [.ok, .error]' '[false,"ccc_log_failed"]' "$RESP_BODY"
same "log refused: the content is untouched" "$ACC_BEFORE" "$(content "$P8")"
same "log refused: the menu item is untouched" "$URL/кот/" "$("${WP[@]}" post meta get "$ACC_ITEM" _menu_item_url)"
"${WP[@]}" option delete ccc_test_refuse_log --quiet
echo "-- a site address with an accented domain, in either spelling --"
IDN="$("${WP[@]}" eval "
wp_set_current_user( 1 );
foreach ( array( 'https://müller.de', 'https://xn--mller-kva.de' ) as \$home ) {
  add_filter( 'pre_option_home', \$f = function () use ( \$home ) { return \$home; } );
  foreach ( array( 'https://müller.de/', 'https://xn--mller-kva.de/' ) as \$u ) {
    \$r = CrawlCove_Service::resolve_url( \$u . '?page_id=$P1' );
    echo is_wp_error( \$r ) ? \$r->get_error_code() : \$r, ' ';
  }
  remove_filter( 'pre_option_home', \$f );
}")"
same "accented domain: the page is found all four ways" "$P1 $P1 $P1 $P1 " "$IDN"
echo "-- a full log still saves (MySQL 5.7 takes 4 MB in one write) --"
FULL_LOG="$("${WP[@]}" eval '
$t = array_fill( 0, 200, array( "post_id" => 1, "where" => "content", "count" => 1, "hash" => md5( "x" ), "splices" => array( array( 1, 2, str_repeat( "<a href=\"/x/\">", 12 ) ) ), "to_before" => 0 ) );
$refused = 0;
for ( $i = 0; $i < 90; $i++ ) {
	$e = CrawlCove_Change_Log::record_entry( array( "kind" => "replace_urls", "post_id" => 0, "field" => "links", "from" => "a", "to" => "b", "scope" => "site", "unlink" => false, "rel_strip" => "", "targets" => $t ), "admin" );
	$refused += is_wp_error( $e ) ? 1 : 0;
}
wp_cache_flush();
$log = CrawlCove_Change_Log::all();
echo $refused, " refused, newest ", $log[0]["id"] === $e["id"] ? "kept" : "lost", ", ", strlen( serialize( $log ) ) > 2500000 ? "full" : "not full";')"
same "full log: every change is recorded, the newest is there" "0 refused, newest kept, full" "$FULL_LOG"

echo "-- a shortcode on an Elementor page --"
P10="$("${WP[@]}" post create --post_type=page --post_title="Elementor shortcode" --post_status=publish --post_author="$EDITOR_ID" --porcelain)"
put_content "$P10" "'[ccc_btn url=$OLD size=2]Go[/ccc_btn]'"
"${WP[@]}" eval "
\$data = array( array( 'id' => 'f1b2c3d', 'elType' => 'container', 'settings' => array(), 'isInner' => false, 'elements' => array(
  array( 'id' => 'f3d4e5f', 'elType' => 'widget', 'widgetType' => 'shortcode', 'settings' => array( 'shortcode' => '[ccc_btn url=$OLD size=2]Go[/ccc_btn]' ), 'elements' => array() ),
  array( 'id' => 'f4d4e5f', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p>[ccc_btn url=\"/old-page/\"]Quoted[/ccc_btn]</p>' ), 'elements' => array() ),
) ) );
update_post_meta( $P10, '_elementor_edit_mode', 'builder' );
update_post_meta( $P10, '_elementor_template_type', 'wp-page' );
update_post_meta( $P10, '_elementor_version', ELEMENTOR_VERSION );
update_post_meta( $P10, '_elementor_data', wp_slash( wp_json_encode( \$data ) ) );
" >/dev/null
sc_state() { "${WP[@]}" eval "echo md5( get_post( $P10 )->post_content . get_post_meta( $P10, '_elementor_data', true ) );"; }
SC_WAS="$(sc_state)"
req POST /replace-urls "$EDITOR" "{\"changes\":[{\"url\":\"$URL/?page_id=$P10\",\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"page\"}]}"
check "shortcode: Elementor's data and the plain copy both change" 200 "$RESP_HTTP" '[.[0].locations[] | "\(.where)=\(.count)"] | sort' '["content=1","elementor=2"]' "$RESP_BODY"
C10="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
E_PAGE="$(page "$P10")"
has "shortcode: visitors get the new link, whole" "$E_PAGE" "<a class=\"sc\" href=\"$NEW\">Go</a>"
has "shortcode: also in the text widget" "$E_PAGE" "<a class=\"sc\" href=\"$NEW\">Quoted</a>"
req POST /revert "$EDITOR" "{\"change_id\":$C10}"
check "shortcode: undo" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "shortcode: undo restores every byte" "$SC_WAS" "$(sc_state)"

if [[ "$("${WP[@]}" eval 'echo get_class( $GLOBALS["wpdb"] );')" == wpdb ]]; then
  echo "-- an emoji address on a table from before WordPress 4.2 (real database server only) --"
  "${WP[@]}" eval "global \$wpdb; \$wpdb->query( \"ALTER TABLE \$wpdb->posts MODIFY post_content longtext CHARACTER SET utf8 COLLATE utf8_unicode_ci NOT NULL\" );"
  put_content "$P8" "'<a href=\"/%F0%9F%98%80/\">x</a>'"
  req POST /replace-urls "$ADMIN" "{\"dry_run\":true,\"changes\":[{\"from\":\"$URL/%F0%9F%98%80/\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"
  check "emoji: the encoded link is found" 200 "$RESP_HTTP" '.[0].count' '1' "$RESP_BODY"
fi
summary
