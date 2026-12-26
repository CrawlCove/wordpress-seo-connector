#!/usr/bin/env bash
#
# Run the integration suites on a real MySQL or MariaDB server instead of
# SQLite. Every suite installs its database layer from .cache/sqlite.zip; this
# replaces that file with a stand-in of the same name whose db.php connects
# core's own wpdb to a server, one database per test site.
#
# Why: strangers' sites run MySQL, and what it does with text (collations,
# LIKE, values it refuses, max_allowed_packet) decides whether a fix is found
# and whether its undo record is saved.
#
# Usage (CI only, it overwrites the cached zip):
#   CCC_DB_HOST=db CCC_DB_USER=root CCC_DB_PASS=root bash tests/integration/mysql-dropin.sh

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
: "${CCC_DB_HOST:?}" "${CCC_DB_USER:?}" "${CCC_DB_PASS:?}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir "$TMP/sqlite-database-integration"
cat > "$TMP/sqlite-database-integration/load.php" <<'PHP'
<?php
/* Plugin Name: Test stand-in: a real database server */
PHP
cat > "$TMP/sqlite-database-integration/db.copy" <<PHP
<?php
\$crawlcove_db   = 'ccc_' . substr( md5( ABSPATH ), 0, 12 );
\$crawlcove_link = mysqli_connect( '$CCC_DB_HOST', '$CCC_DB_USER', '$CCC_DB_PASS' );
mysqli_query( \$crawlcove_link, "CREATE DATABASE IF NOT EXISTS \$crawlcove_db CHARACTER SET utf8mb4" );
mysqli_close( \$crawlcove_link );
\$wpdb = new wpdb( '$CCC_DB_USER', '$CCC_DB_PASS', \$crawlcove_db, '$CCC_DB_HOST' );
PHP
rm -f "$HERE/.cache/sqlite.zip"
( cd "$TMP" && zip -qr "$HERE/.cache/sqlite.zip" sqlite-database-integration )
php -r '$l = mysqli_connect( $argv[1], $argv[2], $argv[3] ); echo "database server: ", mysqli_get_server_info( $l ), ", max_allowed_packet ", mysqli_fetch_row( mysqli_query( $l, "select @@max_allowed_packet" ) )[0], "\n";' "$CCC_DB_HOST" "$CCC_DB_USER" "$CCC_DB_PASS"
