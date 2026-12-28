#!/usr/bin/env bash
#
# Several requests changing the site at the same moment: every change must keep
# its own undo record and its own id. The log is one option that each request
# reads once, so before the lock four parallel pushes kept 29 of 100 records.
# Real processes against the real database, because unit stubs have neither a
# second request nor an option cache. Run by run.sh.

set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/lib.sh"

WP=(php "$CCC_CACHE/wp-cli.phar" --context=cli --path="$CCC_SITE")
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
EACH=10

cat > "$TMP/push.php" <<'PHP'
<?php
// All start on the same tick, whatever each one's WordPress took to load.
list( $who, $post, $each, $start ) = $args;
while ( microtime( true ) < (float) $start ) {
	usleep( 1000 );
}
for ( $i = 1; $i <= $each; $i++ ) {
	$r = CrawlCove_Service::apply( array( array( 'post_id' => (int) $post, 'title' => "$who $i" ) ), false, CrawlCove_Adapter::detect(), $who );
	echo empty( $r[0]['applied']['title']['change_id'] ) ? 'lost ' . wp_json_encode( $r ) . "\n" : "made\n";
}
PHP

echo "-- four requests at once (adapter=$CCC_ADAPTER) --"
"${WP[@]}" option delete crawlcove_change_log --quiet 2>/dev/null
POSTS=()
for who in a b c d; do
  POSTS+=("$("${WP[@]}" post create --post_type=page --post_title="Push $who" --post_status=publish --porcelain 2>/dev/null)")
done
START="$(php -r 'echo microtime( true ) + 6;')"
n=0
for who in a b c d; do
  "${WP[@]}" --user=admin eval-file "$TMP/push.php" "$who" "${POSTS[$n]}" "$EACH" "$START" > "$TMP/$who.out" 2>&1 &
  n=$((n+1))
done
wait
MADE="$(cat "$TMP"/*.out | grep -c '^made$')"
check "every push is made" 200 200 '.' "$((4 * EACH))" "$MADE"
[[ "$MADE" == "$((4 * EACH))" ]] || head -c 600 "$TMP"/*.out
"${WP[@]}" eval 'echo wp_json_encode( CrawlCove_Change_Log::all() );' > "$TMP/log.json" 2>/dev/null
check "every push has its undo record" 200 200 'length' "$((4 * EACH))" "$(cat "$TMP/log.json")"
check "every undo record has its own id" 200 200 'map(.id) | unique | length' "$((4 * EACH))" "$(cat "$TMP/log.json")"
check "the lock is gone afterwards" 200 200 '.' 0 \
  "$("${WP[@]}" eval 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = \"crawlcove_change_lock\"" );' 2>/dev/null)"
ID="$(jq -r 'map(select(.source == "a"))[0].id' "$TMP/log.json")"
req POST /revert "$EDITOR" "{\"change_id\":$ID}"
check "the last push of one of them reverts" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"

echo "-- somebody saves the page while a link change is on its way --"
MU="$CCC_SITE/wp-content/mu-plugins/ccc-test-edit.php"
FLAG="$CCC_SITE/wp-content/ccc-test-edit.txt"
trap 'rm -rf "$TMP" "$MU" "$FLAG"' EXIT
cat > "$MU" <<'PHP'
<?php
// The lock is taken after the page was read and before it is written.
add_filter(
	'query',
	function ( $sql ) {
		$file = WP_CONTENT_DIR . '/ccc-test-edit.txt';
		if ( is_file( $file ) && 0 === strpos( $sql, 'INSERT IGNORE' ) && strpos( $sql, 'crawlcove_change_lock' ) ) {
			list( $what, $id ) = explode( ' ', trim( file_get_contents( $file ) ) );
			unlink( $file );
			global $wpdb;
			if ( 'content' === $what ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => 'Saved by its author.' ), array( 'ID' => $id ) );
			} else {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '["edited"]' ), array( 'post_id' => $id, 'meta_key' => '_elementor_data' ) );
			}
		}
		return $sql;
	}
);
PHP
LINK="$CCC_URL/old-page/"
E="$("${WP[@]}" post create --post_type=page --post_title="Edited" --post_status=publish --post_content="<a href=\"$LINK\">x</a>" --porcelain 2>/dev/null)"
CHANGE="{\"changes\":[{\"from\":\"$LINK\",\"to\":\"$CCC_URL/new-page/\",\"scope\":\"page\",\"post_id\":$E}]}"
echo "content $E" > "$FLAG"
req POST /replace-urls "$EDITOR" "$CHANGE"
check "a page saved meanwhile is not overwritten" 200 "$RESP_HTTP" '.[0] | [.ok, .error]' '[false,"ccc_write_failed"]' "$RESP_BODY"
check "it holds what its author saved" 200 200 '.' 'Saved by its author.' "$("${WP[@]}" post get "$E" --field=post_content --format=json 2>/dev/null)"

"${WP[@]}" post update "$E" --post_content="<a href=\"$LINK\">x</a>" --quiet 2>/dev/null
req POST /replace-urls "$EDITOR" "$CHANGE"
check "the same change works when nobody interferes" 200 "$RESP_HTTP" '.[0] | [.ok, .count]' '[true,1]' "$RESP_BODY"

"${WP[@]}" post update "$E" --post_content="none" --quiet 2>/dev/null
"${WP[@]}" post meta update "$E" _elementor_data "[{\"settings\":{\"editor\":\"<a href='$LINK'>x</a>\"}}]" --quiet 2>/dev/null
echo "elementor $E" > "$FLAG"
req POST /replace-urls "$EDITOR" "$CHANGE"
check "an Elementor layout saved meanwhile is not overwritten" 200 "$RESP_HTTP" '.[0] | [.ok, .error]' '[false,"ccc_write_failed"]' "$RESP_BODY"
check "it holds the newer layout" 200 200 '.[0]' 'edited' "$("${WP[@]}" post meta get "$E" _elementor_data 2>/dev/null)"

# One adapter is enough: this waits out the full LOCK_WAIT.
if [[ "$CCC_ADAPTER" == "seopress" ]]; then
  echo "-- a request that died while holding the lock --"
  "${WP[@]}" option add crawlcove_change_lock dead --autoload=no --quiet
  req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":${POSTS[0]},\"title\":\"After a crash\"}]}" --max-time 30
  check "the next push waits, then is made and logged" 200 "$RESP_HTTP" '.[0].applied.title | [.changed, (.change_id > 0)]' '[true,true]' "$RESP_BODY"
fi

summary
