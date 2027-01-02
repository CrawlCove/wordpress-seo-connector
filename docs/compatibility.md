# Compatibility

What Crawl Cove Connector is tested against, and how. Every row below is a
real WordPress site built by `tests/integration/` (SQLite, `php -S`), with the
real plugin installed, pushed to over the REST API and read back. Nothing here
is assumed from a plugin's documentation.

Last full run: 2 Jan 2027, connector 1.1.0 on WordPress 7.2, with the SQLite
database driver 3.2.1. The same suites also pass on MySQL 5.7, MySQL 8.4 and
MariaDB 11.4 (`tests/integration/mysql-dropin.sh`, run by the compat workflow).

## SEO plugins

| Setup | Version tested | Suite | Checks | Result |
|---|---|---|---|---|
| Yoast SEO | 29.1 | `run.sh --adapter=yoast` | 309 | pass |
| Rank Math | 1.0.285 | `run.sh --adapter=rankmath` | 313 | pass |
| SEOPress | 10.5.2 | `run.sh --adapter=seopress` | 306 | pass |
| All in One SEO (AIOSEO) | 5.0.7 | `run.sh --adapter=aioseo` | 278 | pass |
| No SEO plugin | | `no-seo-plugin`, `replace-urls`, `shared-places`, `image-alt`, `site-settings`, `indexnow` | 324 | pass |

With no SEO plugin the connector serves titles and descriptions itself; canonical,
robots and social pushes are refused with a reason. Next to an SEO plugin it does not
support, it refuses titles and descriptions too. Checked by hand on 2 Jan 2027 with the real
The SEO Framework 5.2.3, SiteSEO 1.4.3, SureRank 1.11.4, Slim SEO 4.11.8, SEO SIMPLE PACK
3.7.0, BoldGrid Easy SEO 1.6.19, Squirrly 14.2.20 and SmartCrawl 3.17.4.
The code that edits the head was also run over the saved home pages of 48 real WordPress sites:
one title and one description on each, every other tag unchanged.

## Other plugins and setups

| Setup | Version tested | Suite | Checks | Result |
|---|---|---|---|---|
| WordPress Multisite (subdirectory) | | `multisite-checks.sh` | 7 | pass |
| WooCommerce products and categories | 11.4.2 | `woocommerce-checks.sh` | 11 | pass |
| Polylang (Rank Math, Yoast homepage) | 3.9.3 | `polylang-checks.sh`, `polylang-yoast-home-checks.sh` | 41 | pass |
| TranslatePress | 3.4.5 | `translatepress-checks.sh` | 9 | pass |
| Elementor layouts (links, alt text) | 4.4.6 | `replace-urls-checks.sh`, `image-alt-checks.sh` | 146 | pass |
| ACF fields and Beaver Builder layouts (links and images there are reported, not changed) | 6.8.13.1, 2.12.0.2 | `custom-fields-checks.sh` | 45 | pass |
| Blocks that keep HTML in their settings (a test block, written by core's `serialize_block()`; Divi 5 itself is commercial and not tested) | | `custom-fields-checks.sh` | in the 45 above | pass |
| Breakdance pages (links there are reported, not changed) | 3.0.7 | by hand on 1 Jan 2027; its saved format is pinned in `custom-fields-checks.sh` | in the 45 above | pass |
| Divi 4 buttons, WPBakery links and Enfold buttons (stand-ins that read their links the same way; all are commercial) | | `custom-fields-checks.sh` | in the 45 above | pass |
| WP Super Cache purge, and one call per page to nine others (stand-ins) | 3.1.7 | `caching-checks.sh` | 39 | pass |
| Breeze, Cache Enabler, WP-Optimize, Nginx Helper, Hummingbird, SiteGround, Kinsta: the real plugin is asked to purge the page | current, 30 Dec 2026 | by hand | 7 | pass |
| Upgrade from 1.0.0 (`ccc_` to `crawlcove_` options) | | `migrate-checks.sh` | 15 | pass |

## WordPress

| WordPress | What ran | Result |
|---|---|---|
| 7.2 (current) | everything above | pass |
| 6.2 (`Requires at least`), on PHP 7.4 | `no-seo-plugin`, `shared-places`, `site-settings`, `indexnow`, `migrate` (current SEO plugins no longer install on 6.2) | pass (148 checks) |

## PHP

| PHP | How | Result |
|---|---|---|
| 7.4 (`Requires PHP`) | the full suite in CI | pass (1,636 checks) |
| 8.0, 8.1, 8.2 | the full suite in CI | pass (1,636 checks each) |
| 8.3 | the full suite, locally and in CI | pass (1,636 checks) |
| 8.4 | the full suite in CI | pass (1,636 checks) |
| 8.5 | the full suite, locally and in CI | pass (1,636 checks) |

The CI matrix is `.github/workflows/compat.yml`: it runs on every code push
and every Monday, so a new WordPress or SEO plugin release is tested within a
week. Each PHP version runs in the official `php:<version>-cli` Docker image. [Latest runs](https://github.com/CrawlCove/wordpress-seo-connector/actions/workflows/compat.yml).
Its first run found a real PHP 7.4 bug (TranslatePress translated URLs did not
resolve), fixed the same night.

Every push also runs PHPCompatibility for PHP 7.4 and later (`composer
phpcompat`), so syntax or functions newer than 7.4 fail the build before any
site is built.

## Standards

- WordPress Plugin Check (the wordpress.org review tool), experimental checks
  included: no errors, no warnings, on the exact file set that ships.
- PHP_CodeSniffer with WordPress-Extra and WordPress-Docs: clean.

## Run it yourself

Fetch the downloads listed in [CONTRIBUTING.md](../CONTRIBUTING.md) into
`tests/integration/.cache/`, then `bash tests/integration/all.sh` (about
two and a half minutes on 4 or more cores; `CCC_JOBS=1` runs one suite at a time). To use another PHP, put its binary first on `PATH` as `php`. The
harness servers go through `tests/integration/router.php`, because PHP's
built-in server before 8.5 answers its own 404 for a missing path with a file
extension instead of handing it to WordPress.
