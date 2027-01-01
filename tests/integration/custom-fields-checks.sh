#!/usr/bin/env bash
#
# /replace-urls and the links it cannot change: custom fields, page builder
# data and theme settings, with the real ACF and Beaver Builder.
#
# Pins: a link that stays is named in `left` with its field, so a change that
# fixed only part of a page never looks complete; those values are never
# written; copies, drafts and SEO settings are not named; a user hears only
# about posts and settings they may edit.
#
# Self-contained (own site dir and port), like shared-places-checks.sh.
# Run: bash tests/integration/custom-fields-checks.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-fields"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
PORT=9031
URL="http://127.0.0.1:$PORT"
SERVER_PID=""

log() { echo "[custom-fields] $*"; }

cleanup() {
  if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
}
trap cleanup EXIT

for f in wordpress.zip sqlite.zip acf.zip beaver-builder.zip wp-cli.phar; do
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
unzip -q "$CACHE/acf.zip" -d "$SITE/wp-content/plugins"
unzip -q "$CACHE/beaver-builder.zip" -d "$SITE/wp-content/plugins"
cp "$SITE/wp-content/plugins/sqlite-database-integration/db.copy" "$SITE/wp-content/db.php"
bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$SITE/wp-content/plugins/crawl-cove-connector" >/dev/null
cat > "$SITE/wp-content/mu-plugins/ccc-test-harness.php" <<'PHP'
<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );
add_action( 'acf/init', function () {
	acf_add_local_field_group( array( 'key' => 'group_ccc', 'title' => 'Hero', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ), 'fields' => array(
		array( 'key' => 'field_ccc_button', 'name' => 'hero_button', 'label' => 'Button', 'type' => 'link' ),
		array( 'key' => 'field_ccc_text', 'name' => 'hero_text', 'label' => 'Text', 'type' => 'wysiwyg' ),
	) ) );
} );
// Stand-ins for Divi's button and WPBakery's (both commercial), reading their links as those do.
add_shortcode( 'et_pb_button', function ( $a ) { return '<a class="divi" href="' . esc_url( $a['button_url'] ) . '">' . esc_html( $a['button_text'] ) . '</a>'; } );
add_shortcode( 'vc_btn', function ( $a ) {
	foreach ( explode( '|', $a['link'] ) as $pair ) {
		list( $k, $v ) = explode( ':', $pair, 2 );
		$link[ $k ]    = rawurldecode( $v );
	}
	return '<a class="wpb" href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['title'] ) . '</a>';
} );
// Enfold's (commercial too): link='manually,<url>', as its documentation shows it.
add_shortcode( 'av_button', function ( $a ) { return '<a class="avia" href="' . esc_url( explode( ',', $a['link'], 2 )[1] ) . '">' . esc_html( $a['label'] ) . '</a>'; } );
// A block that keeps its HTML in its settings and has no saved markup, as Divi 5's modules do.
add_action( 'init', function () {
	register_block_type( 'ccc/text', array( 'attributes' => array( 'content' => array( 'type' => 'object' ) ), 'render_callback' => function ( $a ) { return do_shortcode( $a['content']['desktop']['value'] ); } ) );
} );
// A builder nobody here has heard of.
add_shortcode( 'x_button', function ( $a ) { return '<a class="x" href="' . esc_url( explode( ';', $a['go'] )[1] ) . '">x</a>'; } );
add_filter( 'the_content', function ( $html ) {
	$b = function_exists( 'get_field' ) ? get_field( 'hero_button' ) : null;
	return $html . ( $b ? '<a class="hero" href="' . esc_url( $b['url'] ) . '">' . esc_html( $b['title'] ) . '</a>' . get_field( 'hero_text' ) : '' );
} );
PHP

WP=("${WPCLI[@]}" --path="$SITE")
"${WP[@]}" config create --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check --quiet
"${WP[@]}" core install --url="$URL" --title="CCC Custom fields" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
"${WP[@]}" plugin activate sqlite-database-integration advanced-custom-fields beaver-builder-lite-version crawl-cove-connector --quiet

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

log "fixtures: ACF fields, a Beaver Builder page, theme settings"
cat > "$SITE/fixtures.php" <<'PHP'
<?php
kses_remove_filters();
list( $old, $editor ) = $args;
wp_set_current_user( 1 );
$link = "<a href=\"$old\">old</a>";
$post = function ( $title, $content, $more = array() ) use ( $editor ) {
	return wp_insert_post( wp_slash( $more + array( 'post_type' => 'page', 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_author' => $editor ) ) );
};
$ids['acf'] = $post( 'ACF', "<p>$link</p>" );
update_field( 'hero_button', array( 'title' => 'Go', 'url' => $old, 'target' => '' ), $ids['acf'] );
update_field( 'hero_text', "<p>Read $link</p>", $ids['acf'] );
$ids['quiet'] = $post( 'Quiet', '<p>x</p>' );
update_post_meta( $ids['quiet'], '_yoast_wpseo_canonical', $old );
update_post_meta( $ids['quiet'], '_genesis_canonical_uri', $old );
update_post_meta( $ids['quiet'], 'note', "See $old in the text" );
update_post_meta( $ids['quiet'], 'near', $old . 'two/' );
$ids['beaver'] = $post( 'Beaver', '' );
FLBuilderModel::set_post_id( $ids['beaver'] );
FLBuilderModel::enable();
// The editor works on a draft, which publishing copies over the layout.
add_filter( 'fl_builder_node_status', $draft = function () { return 'draft'; } );
$row    = FLBuilderModel::add_row( '1-col' );
$cols   = FLBuilderModel::get_nodes( 'column' );
$module = FLBuilderModel::add_default_module( key( $cols ), 'rich-text' );
FLBuilderModel::save_settings( $module->node, (object) array( 'text' => "<p>$link</p>" ) );
FLBuilderModel::save_layout();
remove_filter( 'fl_builder_node_status', $draft );
set_theme_mod( 'header_button_url', $old );
update_option( 'options_footer_link', array( 'title' => 'x', 'url' => $old, 'target' => '' ) );
echo wp_json_encode( $ids );
PHP
IDS="$("${WP[@]}" eval-file "$SITE/fixtures.php" "$OLD" "$EDITOR_ID")"
id() { jq -r ".$1" <<<"$IDS"; }
cat > "$SITE/images.php" <<'PHP'
<?php
// The same image where each page keeps its text: Beaver Builder's layout and its copy, an ACF field, plain content.
list( $img, $acf, $beaver, $quiet ) = $args;
kses_remove_filters();
wp_set_current_user( 1 );
$tag  = "<img src=\"$img\" alt=\"\">";
$data = get_post_meta( $beaver, '_fl_builder_data', true );
foreach ( $data as $node ) {
	if ( 'module' === $node->type ) {
		$node->settings->text .= $tag;
	}
}
update_post_meta( $beaver, '_fl_builder_data', $data );
wp_update_post( wp_slash( array( 'ID' => $beaver, 'post_content' => get_post( $beaver )->post_content . $tag ) ) );
update_field( 'hero_text', "<p>$tag</p>", $acf );
wp_update_post( wp_slash( array( 'ID' => $quiet, 'post_content' => $tag ) ) );
update_post_meta( $quiet, 'same', str_replace( 'alt=""', 'alt="A door"', $tag ) );
PHP
cat > "$SITE/shortcodes.php" <<'PHP'
<?php
kses_remove_filters();
wp_update_post( wp_slash( array( 'ID' => $args[1], 'post_content' => '[et_pb_button button_url="' . $args[0] . '" button_text="Divi"][/et_pb_button]' . "\n" . '[vc_btn title="x" link="url:' . rawurlencode( $args[0] ) . '|title:Go"]' ) ) );
PHP
cat > "$SITE/state.php" <<'PHP'
<?php
global $wpdb;
echo md5( serialize( array(
	$wpdb->get_results( "SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE meta_key NOT LIKE '\\_edit%' ORDER BY meta_id", ARRAY_N ),
	$wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE 'theme_mods%' OR option_name LIKE 'options_%' ORDER BY option_name", ARRAY_N ),
) ) );
PHP
state()  { "${WP[@]}" eval-file "$SITE/state.php"; }
old_links() { curl -sL --max-time 20 "$1" | grep -oF "href=\"$OLD\"" | wc -l; }
page()   { req POST /replace-urls "$1" "{\"dry_run\":$2,\"changes\":[{\"post_id\":$3,\"from\":\"$OLD\",$4,\"scope\":\"page\"}]}"; }
site()   { req POST /replace-urls "$1" "{\"dry_run\":$2,\"changes\":[{\"from\":\"$OLD\",\"to\":\"$NEW\",\"scope\":\"site\"}]}"; }
TO="\"to\":\"$NEW\""
LEFT='[.[0].left[] | "\(.where)=\(.count) \(.reason) \(.names | join(","))"] | sort'

log "starting php -S on $URL"
( cd "$SITE" && exec php -S "127.0.0.1:$PORT" -t "$SITE" "$HERE/router.php" >"$HERE/.server-fields.log" 2>&1 ) &
SERVER_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "$URL/index.php?rest_route=/" && break; sleep 0.3; done
same "fixture: the ACF page shows three old links" 3 "$(old_links "$URL/?page_id=$(id acf)")"
same "fixture: the Beaver Builder page shows its link" 1 "$(old_links "$URL/?page_id=$(id beaver)")"
has  "fixture: Beaver Builder keeps a copy in the page content" "$("${WP[@]}" post get "$(id beaver)" --field=post_content)" "$OLD"
BEFORE="$(state)"

echo "-- one page --"
page "$EDITOR" true "$(id acf)" "$TO"
check "ACF: the content link changes, the two field links are named" 200 "$RESP_HTTP" "[.[0].count, ($LEFT)]" '[1,["field=2 not_supported hero_button,hero_text"]]' "$RESP_BODY"
page "$EDITOR" true "$(id acf)" '"unlink":true'
check "ACF: the same for unlink" 200 "$RESP_HTTP" "$LEFT" '["field=2 not_supported hero_button,hero_text"]' "$RESP_BODY"
page "$EDITOR" true "$(id beaver)" "$TO"
check "Beaver Builder: the copy changes, the layout is named, its draft is not" 200 "$RESP_HTTP" "[.[0].count, ($LEFT)]" '[1,["field=1 not_supported _fl_builder_data"]]' "$RESP_BODY"
page "$EDITOR" true "$(id quiet)" "$TO"
check "a canonical, plain text and a longer address are not links" 200 "$RESP_HTTP" '.[0] | [.count, .left]' '[0,[]]' "$RESP_BODY"
page "$ADMIN" true "$(id quiet)" "$TO"
check "administrator: theme settings and the options page are named" 200 "$RESP_HTTP" "$LEFT" '["field=1 not_supported footer_link","theme=1 not_supported header_button_url"]' "$RESP_BODY"

echo "-- whole site --"
site "$ADMIN" false
check "admin: both page copies change, five links are named" 200 "$RESP_HTTP" '.[0] | [.count, ([.left[].count] | add)]' '[2,5]' "$RESP_BODY"
same "admin: the field links are still on the page, as the reply says" 2 "$(old_links "$URL/?page_id=$(id acf)")"
same "admin: so is the one in the Beaver Builder layout" 1 "$(old_links "$URL/?page_id=$(id beaver)")"
same "admin: no field or setting was written" "$BEFORE" "$(state)"
site "$EDITOR" true
check "editor: the pages' fields, not the settings" 200 "$RESP_HTTP" "$LEFT" '["field=3 not_supported hero_button,hero_text,_fl_builder_data"]' "$RESP_BODY"
site "$AUTHOR" true
check "author: nothing about pages they may not edit" 200 "$RESP_HTTP" '.[0].left' '[]' "$RESP_BODY"

echo "-- image alt text --"
IMG="$URL/wp-content/uploads/door.png"
alt() { req POST /image-alt "$EDITOR" "{\"dry_run\":$1,\"changes\":[{\"url\":\"$URL/?page_id=$2\",\"src\":\"$IMG\",\"alt\":\"A door\"}]}"; }
alts() { curl -sL --max-time 20 "$1" | grep -oE '<img[^>]*door\.png[^>]*>' | grep -c 'alt="A door"'; }
"${WP[@]}" eval-file "$SITE/images.php" "$IMG" "$(id acf)" "$(id beaver)" "$(id quiet)"
BEFORE="$(state)"
alt false "$(id beaver)"
check "Beaver Builder: the copy changes, the layout is named" 200 "$RESP_HTTP" "[.[0].inline, ($LEFT)]" '[1,["field=1 not_supported _fl_builder_data"]]' "$RESP_BODY"
same "Beaver Builder: visitors still get the old alt, as the reply says" 0 "$(alts "$URL/?page_id=$(id beaver)")"
alt false "$(id acf)"
check "ACF: an image only a field holds is refused with the field's name" 200 "$RESP_HTTP" '.[0] | [.error, (.message | contains("hero_text"))]' '["ccc_image_not_editable",true]' "$RESP_BODY"
"${WP[@]}" eval "update_post_meta( $(id acf), 'hero_text', str_replace( 'alt=\"\"', 'alt=\"A door\"', get_post_meta( $(id acf), 'hero_text', true ) ) );"
alt false "$(id acf)"
check "ACF: pushed again after somebody fixed the field, the same answer" 200 "$RESP_HTTP" '.[0].error' 'ccc_image_not_editable' "$RESP_BODY"
BEFORE="$(state)"
alt false "$(id quiet)"
check "a field whose image has this alt already is not named" 200 "$RESP_HTTP" '.[0] | [.inline, .left]' '[1,[]]' "$RESP_BODY"
same "images: no field was written" "$BEFORE" "$(state)"

echo "-- links in shortcodes (Divi, WPBakery) --"
"${WP[@]}" eval-file "$SITE/shortcodes.php" "$OLD" "$(id quiet)"
CONTENT="$("${WP[@]}" post get "$(id quiet)" --field=post_content)"
same "fixture: both buttons link to the old page" 2 "$(old_links "$URL/?page_id=$(id quiet)")"
page "$EDITOR" true "$(id quiet)" '"unlink":true'
check "a shortcode's link cannot be unlinked, and the reply says so" 200 "$RESP_HTTP" '.[0] | [.count, .left[0].count, .left[0].reason]' '[0,2,"cannot_unlink"]' "$RESP_BODY"
site "$ADMIN" false
check "site-wide: both are found and changed" 200 "$RESP_HTTP" ".[0].posts[] | select(.post_id == $(id quiet)) | .locations" '[{"where":"content","count":2}]' "$RESP_BODY"
S1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
same "the page links to the new address twice" "0 2" "$(old_links "$URL/?page_id=$(id quiet)") $(curl -sL "$URL/?page_id=$(id quiet)" | grep -oF "href=\"$NEW\"" | wc -l)"
req POST /revert "$ADMIN" "{\"change_id\":$S1}"
check "undo: ok" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
same "undo: every byte is back" "$CONTENT" "$("${WP[@]}" post get "$(id quiet)" --field=post_content)"

echo "-- Enfold's links, and a form this plugin does not know --"
put() { "${WP[@]}" eval-file "$SITE/put.php" "$1" "$2"; }
cat > "$SITE/put.php" <<'PHP'
<?php
kses_remove_filters();
wp_update_post( wp_slash( array( 'ID' => $args[0], 'post_content' => $args[1] ) ) );
PHP
CONTENT="<p><a href=\"$OLD\">text</a></p>[av_button label='Enfold' link='manually,$OLD' link_target='' ]"
put "$(id quiet)" "$CONTENT"
same "fixture: text link and button go to the old page" 2 "$(old_links "$URL/?page_id=$(id quiet)")"
page "$EDITOR" false "$(id quiet)" "$TO"
check "Enfold: text link and button change, nothing is left" 200 "$RESP_HTTP" '.[0] | [.count, .skipped, .left]' '[2,0,[]]' "$RESP_BODY"
S1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
same "Enfold: visitors get the new address twice" "0 2" "$(old_links "$URL/?page_id=$(id quiet)") $(curl -sL "$URL/?page_id=$(id quiet)" | grep -oF "href=\"$NEW\"" | wc -l)"
req POST /revert "$EDITOR" "{\"change_id\":$S1}"
same "Enfold: undo puts every byte back" "200 $CONTENT" "$RESP_HTTP $("${WP[@]}" post get "$(id quiet)" --field=post_content)"
put "$(id quiet)" "<p><a href=\"$OLD\">text</a></p>[x_button go='custom;$OLD;_blank']"
page "$EDITOR" false "$(id quiet)" "$TO"
check "unknown form: the text link changes, the shortcode is named" 200 "$RESP_HTTP" "[.[0].count, ($LEFT)]" '[1,["content=1 not_supported x_button"]]' "$RESP_BODY"
same "unknown form: the page still has that old link, as the reply says" 1 "$(old_links "$URL/?page_id=$(id quiet)")"
page "$EDITOR" false "$(id quiet)" "$TO"
check "unknown form alone: nothing changed, and the reply says where it is" 200 "$RESP_HTTP" "[.[0].changed, ($LEFT)]" '[false,["content=1 not_supported x_button"]]' "$RESP_BODY"
put "$(id quiet)" x

echo "-- HTML inside a block's settings --"
cat > "$SITE/block.php" <<'PHP'
<?php
$html = '<p>Жук 🪲 -- "x" &amp; <a href="' . $args[0] . '">old</a></p>[av_button label="Go" link="manually,' . $args[0] . '"]';
echo serialize_block( array( 'blockName' => 'ccc/text', 'attrs' => array( 'content' => array( 'desktop' => array( 'value' => $html ) ) ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
PHP
CONTENT="$("${WP[@]}" eval-file "$SITE/block.php" "$OLD")"
put "$(id quiet)" "$CONTENT"
same "fixture: core escaped the HTML, and visitors see two old links" "1 2" "$(grep -cF 'u003ca href=\u0022' <<<"$CONTENT") $(old_links "$URL/?page_id=$(id quiet)")"
page "$EDITOR" false "$(id quiet)" "$TO"
check "block settings: link and shortcode change, nothing is left" 200 "$RESP_HTTP" '.[0] | [.count, .skipped, .left]' '[2,0,[]]' "$RESP_BODY"
S1="$(echo "$RESP_BODY" | jq -r '.[0].change_id')"
same "block settings: stored as core would write the new page" "$("${WP[@]}" eval-file "$SITE/block.php" "$NEW")" "$("${WP[@]}" post get "$(id quiet)" --field=post_content)"
same "block settings: visitors get the new address twice" "0 2" "$(old_links "$URL/?page_id=$(id quiet)") $(curl -sL "$URL/?page_id=$(id quiet)" | grep -oF "href=\"$NEW\"" | wc -l)"
req POST /revert "$EDITOR" "{\"change_id\":$S1}"
same "block settings: undo puts every byte back" "200 $CONTENT" "$RESP_HTTP $("${WP[@]}" post get "$(id quiet)" --field=post_content)"
CONTENT="$("${WP[@]}" eval 'echo serialize_block( array( "blockName" => "ccc/text", "attrs" => array( "content" => array( "desktop" => array( "value" => "<img src=\"" . home_url( "/wp-content/uploads/cat.png" ) . "\" alt=\"\">" ) ) ), "innerBlocks" => array(), "innerHTML" => "", "innerContent" => array() ) );')"
put "$(id quiet)" "$CONTENT"
IMG="$URL/wp-content/uploads/cat.png"
alt false "$(id quiet)"
check "block settings: an image there is refused as not editable, not as missing" 200 "$RESP_HTTP" '.[0].error' 'ccc_image_not_editable' "$RESP_BODY"
put "$(id quiet)" x

echo "-- Breakdance: the page is JSON inside a JSON string --"
cat > "$SITE/breakdance.php" <<'PHP'
<?php
// As Breakdance 3.0.7 saves it (set_meta() in plugin/data/api/meta.php).
list( $id, $old, $img ) = $args;
$tree = wp_json_encode( array( 'root' => array( 'children' => array(
	array( 'data' => array( 'properties' => array( 'link' => array( 'type' => 'url', 'url' => $old ) ) ) ),
	array( 'data' => array( 'properties' => array( 'text' => "<p><img src=\"$img\" alt=\"\">See <a href=\"$old\">old</a> or $old</p>" ) ) ),
) ) ), JSON_UNESCAPED_SLASHES );
update_post_meta( $id, '_breakdance_data', wp_slash( wp_json_encode( array( 'tree_json_string' => $tree ) ) ) );
PHP
"${WP[@]}" eval-file "$SITE/breakdance.php" "$(id quiet)" "$OLD" "$URL/wp-content/uploads/cat.png"
page "$EDITOR" true "$(id quiet)" "$TO"
check "Breakdance: its two links are named" 200 "$RESP_HTTP" "$LEFT" '["field=2 not_supported _breakdance_data"]' "$RESP_BODY"
IMG="$URL/wp-content/uploads/cat.png"
alt true "$(id quiet)"
check "Breakdance: an image only it holds is refused with the field's name" 200 "$RESP_HTTP" '.[0] | [.error, (.message | contains("_breakdance_data"))]' '["ccc_image_not_editable",true]' "$RESP_BODY"
"${WP[@]}" post meta delete "$(id quiet)" _breakdance_data --quiet

echo "-- the site's own address written as http:// --"
# Only without a port, so the site address is filtered for these calls.
cat > "$SITE/scheme.php" <<'PHP'
<?php
add_filter( 'option_home', function () { return 'https://shop.example'; } );
kses_remove_filters();
$id   = (int) $args[0];
$text = '<a href="http://shop.example/old/">a</a><a href="/old/">b</a><a href="http://other.example/old/">c</a><img src="http://shop.example/old/">';
wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $text ) ) );
$r     = CrawlCove_Url_Replacer::run( array( array( 'post_id' => $id, 'from' => 'https://shop.example/old/', 'to' => 'https://shop.example/new/', 'scope' => 'site' ) ), false, 'x' )[0];
$after = get_post( $id )->post_content;
$back  = CrawlCove_Url_Replacer::revert( CrawlCove_Change_Log::find( $r['change_id'] ), false );
echo wp_json_encode( array( $r['count'], substr_count( $after, 'https://shop.example/new/' ), substr_count( $after, 'http://other.example/old/' ), true === $back && get_post( $id )->post_content === $text ) );
PHP
same "three copies change, another site's stays, undo is exact" '[3,3,1,true]' "$("${WP[@]}" --user=admin eval-file "$SITE/scheme.php" "$(id quiet)")"
put "$(id quiet)" x

echo "-- limits --"
"${WP[@]}" eval "for ( \$i = 0; \$i < 510; \$i++ ) { add_post_meta( $(id quiet), 'many', '$OLD' ); } delete_post_meta( $(id quiet), 'note' ); delete_post_meta( $(id quiet), 'near' );"
page "$EDITOR" true "$(id quiet)" "$TO"
check "a search that was cut short says so" 200 "$RESP_HTTP" '.[0] | [.fields_checked, .left[0].count]' '[false,500]' "$RESP_BODY"
page "$EDITOR" true "$(id acf)" "$TO"
check "a complete one too" 200 "$RESP_HTTP" '.[0].fields_checked' 'true' "$RESP_BODY"
BATCH="$("${WP[@]}" --user=admin eval "
\$seconds = new ReflectionProperty( 'CrawlCove_Url_Replacer', 'field_seconds' );
if ( PHP_VERSION_ID < 80100 ) { \$seconds->setAccessible( true ); }
\$seconds->setValue( null, 11.0 );
\$r = CrawlCove_Url_Replacer::run( array( array( 'from' => '$OLD', 'to' => '$NEW', 'scope' => 'site' ) ), true, 'x' );
echo wp_json_encode( \$r[0]['fields_checked'] );")"
same "out of time: the change still runs and says it did not look" false "$BATCH"
summary
