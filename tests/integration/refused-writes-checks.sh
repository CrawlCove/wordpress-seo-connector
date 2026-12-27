#!/usr/bin/env bash
#
# A write the database refuses (ticket #560): /apply must say so, keep the old
# value and leave no undo record; /revert must say so and stay open to a retry.
# Covers every place an SEO plugin keeps a value: post meta, term meta, its own
# option or its own table. Also a backslash in a title, which core's meta
# functions strip unless the value is slashed first. Run by run.sh.

set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/lib.sh"

WP=(php "$CCC_CACHE/wp-cli.phar" --context=cli --path="$CCC_SITE")
MU="$CCC_SITE/wp-content/mu-plugins/ccc-test-refuse.php"
NEEDLE="$CCC_SITE/wp-content/ccc-test-refuse.txt"

# wpdb::query() returns false for an empty query, exactly what it returns when
# the server refuses one, so everything above it behaves as on a broken site.
cat > "$MU" <<'PHP'
<?php
add_filter(
	'query',
	function ( $sql ) {
		$file   = WP_CONTENT_DIR . '/ccc-test-refuse.txt';
		$needle = is_file( $file ) ? trim( file_get_contents( $file ) ) : '';
		return '' !== $needle && preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) && false !== strpos( $sql, $needle ) ? '' : $sql;
	}
);
PHP

ORIGINAL_FRONT="$("${WP[@]}" option get show_on_front 2>/dev/null)"
cleanup() {
  rm -f "$MU" "$NEEDLE"
  "${WP[@]}" option update show_on_front "$ORIGINAL_FRONT" --quiet 2>/dev/null
}
trap cleanup EXIT
refuse() { echo "$1" > "$NEEDLE"; }
allow()  { rm -f "$NEEDLE"; }

LOG_TOP='[.[0].id, .[0].reverted]'
top() { req GET /changes "$EDITOR"; echo "$RESP_BODY" | jq -c "$LOG_TOP"; }

# refused <label> <needle> <post_id> <field> <first> <second>
# <first> and <second> are JSON values; <first> is pushed normally.
refused() {
  local label="$1" needle="$2" target="$3" field="$4" first="$5" second="$6" id before now
  allow
  req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":$target,\"$field\":$first}]}"
  check "$label: the first push is made" 200 "$RESP_HTTP" ".[0].applied.$field | [.changed, (.change_id > 0)]" '[true,true]' "$RESP_BODY"
  id="$(echo "$RESP_BODY" | jq -r ".[0].applied.$field.change_id")"
  before="$(top)"

  refuse "$needle"
  req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":$target,\"$field\":$second}]}"
  check "$label: a refused push says so" 200 "$RESP_HTTP" ".[0].applied.$field | [.changed, .error, has(\"change_id\")]" '[false,"ccc_write_failed",false]' "$RESP_BODY"
  now="$(top)"
  check "$label: a refused push leaves no undo record" 200 200 '.' "$before" "$now"
  req POST /revert "$EDITOR" "{\"change_id\":$id}"
  check "$label: a refused revert says so" 500 "$RESP_HTTP" '.code' 'ccc_write_failed' "$RESP_BODY"
  check "$label: a refused revert is not marked reverted" 200 200 '.' "$before" "$(top)"

  allow
  req POST /revert "$EDITOR" "{\"change_id\":$id}"
  check "$label: the revert works once the database does" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
}

"${WP[@]}" user add-cap ccc_editor manage_options --quiet
P="$("${WP[@]}" post create --post_type=page --post_title="Refused" --post_status=publish --porcelain 2>/dev/null)"
META="_postmeta"
[[ "$CCC_ADAPTER" == "aioseo" ]] && META="aioseo_posts"

echo "-- writes the database refuses (adapter=$CCC_ADAPTER) --"
refused "title" "$META" "$P" title '"First"' '"Second"'
refused "title cleared" "$META" "$P" title '"First"' '""'
refused "description" "$META" "$P" description '"First"' '"Second"'
refused "canonical" "$META" "$P" canonical '"https://example.com/a/"' '"https://example.com/b/"'
refused "robots" "$META" "$P" robots_index false null
refused "og:image" "$META" "$P" og_image '"https://example.com/a.jpg"' '"https://example.com/b.jpg"'
refused "twitter:title" "$META" "$P" twitter_title '"First"' '"Second"'

if [[ "$CCC_ADAPTER" != "aioseo" ]]; then
  case "$CCC_ADAPTER" in
    yoast)    HOME_AT="wpseo_titles";                TERM_AT="wpseo_taxonomy_meta" ;;
    rankmath) HOME_AT="rank-math-options-titles";    TERM_AT="_termmeta" ;;
    seopress) HOME_AT="seopress_titles_option_name"; TERM_AT="_termmeta" ;;
  esac
  TERM_ID="$("${WP[@]}" term create category "Refused" --porcelain 2>/dev/null)"
  refused "term" "$TERM_AT" "-$TERM_ID" title '"First"' '"Second"'
  "${WP[@]}" option update show_on_front posts --quiet
  refused "homepage" "$HOME_AT" 0 title '"First"' '"Second"'
fi

echo "-- a value that already reads that way is not an error --"
allow
req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":$P,\"robots_index\":true}]}"
if [[ "$CCC_ADAPTER" == "seopress" ]]; then
  check "robots true: SEOPress has no explicit index, so nothing changes" 200 "$RESP_HTTP" '.[0].applied.robots_index | [.from, .to, .changed, has("error")]' '["","index",false,false]' "$RESP_BODY"
else
  check "robots true: stored" 200 "$RESP_HTTP" '.[0].applied.robots_index | [.to, .changed]' '["index",true]' "$RESP_BODY"
fi

echo "-- a backslash survives a push and a revert --"
for target in "$P" ${TERM_ID:+"-$TERM_ID"}; do
  req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":$target,\"title\":\"AC\\\\DC live\"}]}"
  A="$(echo "$RESP_BODY" | jq -r '.[0].applied.title.change_id')"
  req POST /apply "$EDITOR" "{\"changes\":[{\"post_id\":$target,\"title\":\"Other\"}]}"
  check "backslash ($target): stored as typed" 200 "$RESP_HTTP" '.[0].applied.title.from' 'AC\DC live' "$RESP_BODY"
  B="$(echo "$RESP_BODY" | jq -r '.[0].applied.title.change_id')"
  req POST /revert "$EDITOR" "{\"change_id\":$B}"
  check "backslash ($target): put back by a revert, so the one before it still reverts" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
  req POST /revert "$EDITOR" "{\"change_id\":$A}"
  check "backslash ($target): the first push reverts" 200 "$RESP_HTTP" '.ok' 'true' "$RESP_BODY"
done
"${WP[@]}" user remove-cap ccc_editor manage_options --quiet

summary
