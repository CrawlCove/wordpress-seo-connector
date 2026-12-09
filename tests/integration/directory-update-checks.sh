#!/usr/bin/env bash
#
# Does WordPress offer the wordpress.org directory release to an installed
# copy? Runs core's own update check (wp_update_plugins(), which calls
# api.wordpress.org/plugins/update-check/1.1/) against two staged copies of
# this checkout:
#
#   1. Version forced to 0.0.1, no Update URI: must be offered the directory
#      version, with a downloads.wordpress.org package.
#   2. The same plus `Update URI: https://crawlcove.com/wordpress-plugin`, the
#      header GitHub releases 0.10.4 to 1.0.1 carry: core must not offer the
#      directory release (that is why those installs need one manual update).
#
# Needs the network, so it is NOT in all.sh: run it before filing a release
# and after a new version lands in SVN. The plugin itself still contacts no
# one; the request is core's normal update check.
# Self-contained (own site dir, no server).
# Run: bash tests/integration/directory-update-checks.sh

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ROOT="$(cd "$HERE/../.." && pwd)"
CACHE="$HERE/.cache"
SITE="$HERE/.site-dirupdate"
WPCLI=(php "$CACHE/wp-cli.phar" --context=cli)
SLUG="crawl-cove-connector"
FILE="$SLUG/$SLUG.php"
DEST="$SITE/wp-content/plugins/$SLUG"

log() { echo "[dir-update] $*"; }

for f in wordpress.zip sqlite.zip wp-cli.phar; do
  [[ -f "$CACHE/$f" ]] || { echo "missing $CACHE/$f" >&2; exit 1; }
done

DIR_VERSION="$(curl -s -g --max-time 20 "https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=$SLUG" \
  | php -r '$d = json_decode( stream_get_contents( STDIN ), true ); echo $d["version"] ?? "";')"
[[ -n "$DIR_VERSION" ]] || { echo "could not read the directory version for $SLUG" >&2; exit 1; }
log "directory version: $DIR_VERSION"

log "rebuilding site dir"
rm -rf "$SITE"
mkdir -p "$SITE"
unzip -q "$CACHE/wordpress.zip" -d "$SITE/_core"
cp -r "$SITE"/_core/wordpress/. "$SITE/"
rm -rf "$SITE/_core"
mkdir -p "$SITE/wp-content/plugins"
unzip -q "$CACHE/sqlite.zip" -d "$SITE/wp-content/plugins"
cp "$SITE/wp-content/plugins/sqlite-database-integration/db.copy" "$SITE/wp-content/db.php"

WP=("${WPCLI[@]}" --path="$SITE" --quiet)
"${WP[@]}" config create --dbname=irrelevant --dbuser=irrelevant --dbpass=irrelevant --skip-check
"${WP[@]}" core install --url="http://127.0.0.1:8999" --title="CCC Directory Update" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
"${WP[@]}" plugin activate sqlite-database-integration

PASS=0
FAIL=0
ok()   { PASS=$((PASS+1)); echo "  ok   $1"; }
fail() { FAIL=$((FAIL+1)); echo "  FAIL $1"; }
same() { if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 — want [$3], got [$2]"; fi; }

# Prints "offered <version> <package>", "no_update <version>" or "absent".
check_updates() {
  "${WP[@]}" eval "
    wp_clean_plugins_cache();
    delete_site_transient( 'update_plugins' );
    wp_update_plugins();
    \$t = get_site_transient( 'update_plugins' );
    \$f = '$FILE';
    if ( isset( \$t->response[ \$f ] ) ) { echo 'offered ', \$t->response[ \$f ]->new_version, ' ', \$t->response[ \$f ]->package; }
    elseif ( isset( \$t->no_update[ \$f ] ) ) { echo 'no_update ', \$t->no_update[ \$f ]->new_version; }
    else { echo 'absent'; }
  "
}

stage() {
  rm -rf "$DEST"
  bash "$PLUGIN_ROOT/bin/build-zip.sh" --stage-to "$DEST" >/dev/null
  sed -i -E 's/^( \* Version:[[:space:]]+).*/\10.0.1/' "$DEST/$SLUG.php"
}

echo "-- 0.0.1, no Update URI --"
stage
same "header has no Update URI" "$(grep -c 'Update URI' "$DEST/$SLUG.php")" "0"
got="$(check_updates)"
same "offered the directory release" "${got% *}" "offered $DIR_VERSION"
same "package is the directory zip" "${got##* }" "https://downloads.wordpress.org/plugin/$SLUG.$DIR_VERSION.zip"

echo "-- 0.0.1 with the GitHub-era Update URI --"
stage
sed -i -E 's#^( \* Version:[[:space:]]+0\.0\.1)$#\1\n * Update URI:  https://crawlcove.com/wordpress-plugin#' "$DEST/$SLUG.php"
same "header has the Update URI" "$(grep -c '^ \* Update URI:  https://crawlcove.com/wordpress-plugin$' "$DEST/$SLUG.php")" "1"
same "not offered the directory release" "$(check_updates)" "absent"

rm -rf "$SITE"
echo
echo "== $PASS passed, $FAIL failed =="
[[ $FAIL -eq 0 ]]
