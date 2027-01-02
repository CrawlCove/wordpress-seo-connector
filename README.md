<a href="https://crawlcove.com/download?utm_source=github&utm_medium=referral&utm_campaign=wordpress-seo-connector"><img src="https://raw.githubusercontent.com/CrawlCove/.github/main/banners/wordpress-seo-connector.svg" width="1200" alt="wordpress-seo-connector: Bulk-apply fixes from the Crawl Cove desktop crawler to Yoast SEO, Rank Math, SEOPress or AIOSEO, with a change log and one-click revert." /></a>

# Crawl Cove Connector: WordPress SEO Plugin for Bulk Title & Meta Description Fixes

[![tests](https://github.com/CrawlCove/wordpress-seo-connector/actions/workflows/tests.yml/badge.svg)](https://github.com/CrawlCove/wordpress-seo-connector/actions/workflows/tests.yml) [![PHP 7.4 to 8.5 on real WordPress](https://github.com/CrawlCove/wordpress-seo-connector/actions/workflows/compat.yml/badge.svg)](docs/compatibility.md) [![WordPress.org](https://img.shields.io/wordpress/plugin/v/crawl-cove-connector?label=wordpress.org)](https://wordpress.org/plugins/crawl-cove-connector/) [![Latest release](https://img.shields.io/github/v/release/CrawlCove/wordpress-seo-connector)](https://github.com/CrawlCove/wordpress-seo-connector/releases/latest) [![License: GPL v2+](https://img.shields.io/badge/license-GPLv2%2B-blue)](LICENSE)

The official WordPress companion plugin for [Crawl Cove](https://crawlcove.com/?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=github-readme), the desktop SEO crawler. Push approved title, meta description, canonical, indexing, social tag, link and image alt text fixes from your SEO audit straight into **Yoast SEO**, **Rank Math**, **SEOPress** or **All in One SEO (AIOSEO)**, with a full change log and one-click revert.

Crawl your site, review the suggested fixes in the app, and push the ones you approve, without exporting a CSV or pasting into the post editor one page at a time.

![Tools → Crawl Cove change log in the WordPress admin](wordpress-org/screenshot-1.png)

## Why this plugin exists

Every SEO crawler can find missing, duplicate, too-long or too-short titles and meta descriptions. Almost none of them can fix any of it. The usual workflow is: export a CSV, open each post in the WordPress editor, find the SEO plugin's meta box, paste, save, repeat a few hundred times.

The [Crawl Cove desktop crawler](https://crawlcove.com) sends the fixes you approved to your site over the WordPress REST API, and this plugin writes them into the native fields of whichever SEO plugin you already use. Nothing is duplicated or overridden at render time; your SEO plugin keeps working exactly as before, just with better values.

The plugin is free. The Crawl Cove desktop app it works with has a Free plan that crawls your site and lists the fixes. Pushing fixes to WordPress needs a paid Crawl Cove plan or the free trial, no card needed: see [Crawl Cove pricing](https://crawlcove.com/pricing?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=github-readme).

## Features

- **Bulk-apply title and meta description fixes** approved in the Crawl Cove app, in batches, with per-item results.
- **More than titles** (0.11): canonical URLs, index/noindex and Open Graph/Twitter fields; links to a redirect repointed to the final URL (or unlinked) across post content, Elementor data and menus; image alt text on the media library image and the page; four admin-only hardening switches (XML-RPC, generator tag, security headers, uploads listing).
- **Works with the four major WordPress SEO plugins**: Yoast SEO, Rank Math, SEOPress and AIOSEO. The connector detects which one is active and writes its native fields.
- **Works without an SEO plugin too** (1.1.0): titles and meta descriptions are then stored by the connector and put into the page's head.
- **Full change log with one-click revert**: every write records the previous value. Undo any change from **Tools → Crawl Cove** or from the app. The log keeps the most recent 1,000 entries, up to 3 MB (a title and a description on one post are two); once it is full, each new push drops the oldest entries, already-reverted ones first.
- **Dry-run mode** shows exactly what would change before anything is written.
- **Authentication via WordPress core Application Passwords**: no extra accounts, no API keys stored by the plugin, revoke access any time from your user profile.
- **Respects WordPress permissions**: a connected user can only change posts they are allowed to edit (`edit_post` checked per post).
- **Private by design**: no external requests, no tracking, no data leaves your site. The plugin only receives what you send it.
- **Small and auditable**: plain GPL PHP with no framework or dependencies, unit- and integration-tested, PHPCS-clean against WordPress-Extra and WordPress-Docs.

## Compatibility

Tested on real WordPress sites with Yoast SEO, Rank Math, SEOPress, AIOSEO and no SEO plugin, on PHP 7.4 to 8.5, WordPress 7.2 and 6.2 (the minimum), MySQL 5.7 and 8.4, MariaDB 11.4, multisite, WooCommerce, Polylang, TranslatePress and Elementor. Versions, check counts and how to rerun it: [docs/compatibility.md](docs/compatibility.md).

## Installation

1. In your WordPress admin go to **Plugins → Add Plugin**, search for "Crawl Cove Connector" and click **Install Now**, then **Activate** (requires WordPress 6.2+ and PHP 7.4+). It is the [wordpress.org listing](https://wordpress.org/plugins/crawl-cove-connector/), so updates arrive under Plugins → Updates like any other plugin. To install by hand instead, upload **[crawl-cove-connector.zip](https://github.com/CrawlCove/wordpress-seo-connector/releases/latest/download/crawl-cove-connector.zip)** from the [latest GitHub release](https://github.com/CrawlCove/wordpress-seo-connector/releases/latest) under **Plugins → Add Plugin → Upload Plugin**. Don't use GitHub's "Download ZIP" of the source tree: it unpacks under the wrong folder name and includes the test suite.
2. Go to **Tools → Crawl Cove** and press **Create the password**: WordPress asks you to approve it, then shows an application password once. (Or create one by hand under Users → Profile → Application Passwords.)
3. In the [Crawl Cove desktop app](https://crawlcove.com/download?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=github-readme), open the project for this site (a client on Studio and Agency), then Connections, and fill in the WordPress card: site URL, username and application password.
4. Crawl, review the suggested fixes, and push the approved ones: one at a time, or every open title and description finding at once from the Findings list. Review or revert them any time under **Tools → Crawl Cove**.

## How it works

The plugin registers a REST API under `crawlcove/v1` (auth: WordPress core Application Passwords):

| Route | Method | Purpose |
|---|---|---|
| `/status` | GET | Plugin + detected SEO plugin info |
| `/resolve` | POST | Map crawled URLs to posts, return current title/description |
| `/apply` | POST | Apply a batch of reviewed fixes (`dry_run` supported) |
| `/replace-urls` | POST | Repoint, unlink or un-nofollow links to one URL in a page or across the site (`dry_run` supported; needs no SEO plugin) |
| `/image-alt` | POST | Set an image's alt text on the media library image and in the page that shows it (`dry_run` supported; needs no SEO plugin) |
| `/site-settings` | POST | Switch site hardening settings on or off: XML-RPC, generator tag, security headers, uploads listing (administrators only) |
| `/indexnow-key` | GET, POST, DELETE | Read, set or remove the IndexNow key the site serves at `/<key>.txt` (setting and removing: administrators only; needs no SEO plugin) |
| `/changes` | GET | The change log (entries this user may edit; all of it for an administrator) |
| `/revert` | POST | Restore a change's previous value (refused if the value has changed since, unless `force`) |

Safety model:

- Nothing is written that wasn't sent by an authenticated user with the right capability for that specific target: `edit_post` for a post/page (of a type with a public page, so never a privacy request or revision), `manage_options` for the homepage, `edit_term` for a taxonomy term. Only SEO fields are written; the post itself is never re-saved.
- Nothing is read back that the user could not read in WordPress itself: `/resolve` answers `ccc_unresolvable` (the same reply as a missing post) for a post the user may not `read_post` (another user's draft or private post) or whose type has no public page (a privacy request, a reusable block), and `/changes` lists only the entries on targets the user may edit (administrators, `manage_options`, see the whole log).
- Values are sanitized and length-capped; batches are capped at 50 changes. Sanitizing strips tags and collapses whitespace but keeps SEO template variables (`%category%`, `%%date%%`) exactly as sent. Core `sanitize_text_field()` would delete `%ca`, `%da` and any other `%` plus two hex digits. SEOPress and AIOSEO still run core sanitizing in their own savers, so on those sites only their native variables (`%%post_title%%`, `#post_title`) survive, the same as in their editors.
- Every write records the previous value; revert from the app or from **Tools → Crawl Cove**. A revert never silently overwrites a newer value: if the field no longer holds what that change wrote, nothing is written.
- Empty string means "remove the override, fall back to the SEO plugin's template".
- No external requests, no tracking, no data leaves the site.

### When the site cannot accept Application Passwords at all

WordPress core only enables Application Passwords when `is_ssl()` is true or
`WP_ENVIRONMENT_TYPE` is `local` (`wp_is_application_passwords_supported()`):
every plain-http staging/local site and every HTTPS site behind a proxy that
does not pass the scheme through. On such a site core ignores the Basic auth
header, the request arrives anonymous, and WordPress alone would answer a
generic `rest_forbidden` 401 that looks exactly like a wrong password.

The same state has a second, common cause on sites that ARE on HTTPS: a
plugin or theme filtering `wp_is_application_passwords_available` to false.
Wordfence does this by default (its "Disable WordPress application
passwords" option, under Firewall, All Firewall Options, ships switched
on). The plugin tells the two apart with core's
`wp_is_application_passwords_supported()`: if core would allow them here, a
filter turned them off, and the message names that cause instead of HTTPS.

Every route therefore answers an anonymous request on such a site with its
own error, before any credential is judged (same code for both causes; only
the message differs):

```json
{"code":"ccc_app_passwords_unavailable","message":"Application Passwords are switched off on this WordPress site, ...","data":{"status":401}}
```

The client should show that message as the site's problem, not the user's
credentials, and point at **Tools → Crawl Cove** on the site, whose Status
table shows the same state with the fix (proxy: set `HTTPS` from
`HTTP_X_FORWARDED_PROTO` in `wp-config.php`; last resort: the
`wp_is_application_passwords_available` filter; on an HTTPS site, the
security plugin's setting instead). A genuine bad username or
password on a site where they ARE enabled answers 401 `ccc_bad_credentials`
(since 1.0.7; before, a bare `rest_forbidden`). It does not say which of the
two is wrong, or that application passwords are off for that user, so nobody can
use it to find usernames. If another plugin asked
for the user early, core answers first with its own `invalid_username`,
`invalid_email` or `incorrect_password`. Any other refusal keeps WordPress's
code and message. A request that reaches WordPress without any login answers
401 `ccc_no_credentials`: when the app did send one, the web server or a proxy
dropped the `Authorization` header.

### Finding the REST root (do not hard-code `/wp-json/`)

WordPress serves its REST API at one of three URL shapes, chosen by the
site's permalink setting, and the plugin's routes live under whichever one
the site uses:

| Permalink setting | REST root | `/status` for example |
|---|---|---|
| Pretty (`/%postname%/` etc.) | `https://example.com/wp-json/` | `https://example.com/wp-json/crawlcove/v1/status` |
| Pretty, index-style (IIS, some nginx) | `https://example.com/index.php/wp-json/` | `https://example.com/index.php/wp-json/crawlcove/v1/status` |
| Plain (`?p=123`, the WordPress default) | `https://example.com/index.php?rest_route=/` | `https://example.com/index.php?rest_route=/crawlcove/v1/status` |

A client that only builds `<site>/wp-json/crawlcove/v1/...` works on the
first row only. On a plain-permalink site that URL is not routed to
WordPress at all: Apache returns its own HTML 404 and a `php -S` or
misconfigured host returns the HTML front page with a 200, so "install the
plugin" or "could not reach that site" would be the wrong diagnosis. The
plugin is installed and fine; the client asked the wrong URL.

Discover the root instead. Every WordPress front-end response carries a
`Link` header naming it, so one unauthenticated request to the site URL is
enough:

```
GET https://example.com/
Link: <https://example.com/index.php?rest_route=/>; rel="https://api.w.org/"
```

Use that root plus `crawlcove/v1/<route>`. When the root ends in `?rest_route=/`
the route is appended to the query value (`?rest_route=/crawlcove/v1/status`),
never as a second path. If the `Link` header is missing (a security plugin
can strip it), try `<site>/wp-json/crawlcove/v1/status` and then
`<site>/index.php?rest_route=/crawlcove/v1/status`, and treat any 2xx whose
body is not JSON as "not the REST API", not as success. The
`?rest_route=` form works on every permalink setting, so it is the safe last
resort. The integration harness checks the `Link` header and the route under
it on both the plain and the pretty permalink setting
(`tests/integration/rest-root-checks.sh`).

### The homepage target (`post_id: 0`)

A site with no static front page set (Settings → Reading → **"Your latest posts"**)
has no post to hold a title/description override for `/`. Yoast and Rank Math each
keep it in their own settings instead. `/resolve` reports the site root as
`post_id: 0` in that case (a static front page still resolves to its own real
post id, exactly like any other page, so nothing changes there); pass `post_id: 0`
back to `/apply` or `/revert` to target it.

- **Supported adapters**: Yoast SEO, Rank Math, SEOPress and no SEO plugin. AIOSEO changes to
  `post_id: 0` fail with `ccc_home_unsupported`: the change is reported, not
  silently dropped. AIOSEO isn't just unresearched: its "homepage" title and
  description read the *same* site-wide template used to fill in every other
  page's title/description, so writing to it to "fix the homepage" would
  silently change titles across the whole site, not just `/`.
- **Capability**: `manage_options`, not `edit_post`. There is no post to check
  `edit_post` against, and Settings → Reading (where this value lives natively)
  already requires it.
- **Rank Math's homepage title cannot be cleared**: unlike every other
  title/description field in this plugin, an empty string sent for Rank Math's
  homepage title is rejected with `ccc_home_title_clear_unsupported` instead of
  being written. Verified against real Rank Math source: its homepage title has
  no fallback template applied at render time (an empty stored value renders as
  a literally empty `<title>` tag), unlike Yoast's homepage title/description and
  Rank Math's own homepage description, which do fall back safely. Set a new
  title instead of clearing it, or clear it from Rank Math's own settings page.
- Sending `post_id: 0` on a site that **does** have a static front page returns
  `ccc_no_homepage_target`; pass that page's own post id instead.
- On a Polylang site, `post_id: 0` can also carry an optional `lang` field
  to target a non-default language's own homepage (see
  [Multilingual sites](#multilingual-sites-polylang-wpml-etc) below).

### The taxonomy term target (a negative `post_id`)

A category, tag or custom-taxonomy archive (e.g. `/category/news/`) has no
post to hold a title/description override. Yoast, Rank Math and SEOPress
each keep per-term SEO data in their own storage instead. `/resolve` reports
a term archive URL as `post_id: -$term_id` (term ids are always positive, so
a negative number is unambiguous and free to repurpose, the same trick
`post_id: 0` already uses for the homepage); pass that same negative number
back to `/apply` or `/revert` to target it.

This is deliberately a **per-term** override, not the taxonomy's site-wide
default title *template* (Settings the SEO plugin itself exposes, e.g.
"Category archives" in Yoast's Search Appearance). A template change would
affect every term in that taxonomy at once, which is wrong for a fix aimed at
one crawled URL, so this plugin never touches it.

- **Supported adapters**: Yoast SEO, Rank Math, SEOPress and no SEO plugin. AIOSEO changes
  to a term fail with `ccc_term_unsupported`: the change is reported, not
  silently dropped. AIOSEO isn't just unresearched: its own source confirms
  per-term SEO fields are a Pro-only feature (`app/Common/Main/
  BulkActions.php`: "Pro only. The term analysis columns live on the Pro
  aioseo_terms table"), so nothing exists to write to in the free plugin
  this connector supports.
- **Capability**: `edit_term`, WordPress core's own meta capability for
  editing a specific term, since there is no post to check `edit_post`
  against.
  It maps through to the term's taxonomy (e.g. `manage_categories` for
  `category`/`post_tag`; a custom taxonomy can register its own capability
  type). Editor-role users have this by default; Author-role users do not.
- Sending a negative `post_id` with no matching term returns `ccc_no_term`.
- Unlike Rank Math's homepage title, clearing a term's title or description
  to `''` is safe for all three supported adapters: each falls back to the
  taxonomy's own default title template, verified against real source
  (Rank Math's `Paper\Taxonomy::title()`; Yoast's term-archive indexable
  presentation follows the same pattern as its homepage description;
  SEOPress's `TaxonomySpecification::getValue()` falls through to its own
  per-taxonomy default the same way).

See [SECURITY-NOTES.md](SECURITY-NOTES.md) for the full security pass (capability matrix, fuzzing, findings).

### WooCommerce products and categories

Nothing in this plugin special-cases a post type or taxonomy, so WooCommerce
products (`post_type: product`) and product categories (the `product_cat`
taxonomy, via the negative-`post_id` term target above) already work exactly
like any other post/page or category. This was verified against a real
WooCommerce install, not assumed from its being "just" a custom post type.

One real difference from ordinary posts: **WooCommerce only grants product
edit capabilities (`edit_products`, `edit_product_terms`, etc.) to the Shop
Manager and Administrator roles, not Editor** (confirmed against
WooCommerce's own `WC_Install::create_roles()` source). An Editor-role user
who can push fixes to ordinary posts/pages will get `ccc_forbidden` on
WooCommerce products/categories. Connect as a Shop Manager or Administrator
if you want those pushed too. This is WooCommerce's own capability model,
not a plugin limitation.

### Multilingual sites (Polylang, WPML, etc.)

Ordinary translated content works with zero special handling. A post's
translation is its own real post, with its own `post_id` and its own SEO
postmeta, so it resolves, applies and reverts exactly like any other post.
The same is true for a translated category/tag term (each language's term
is its own real `term_id`, so it already gets its own SEO title/description
via the negative-`post_id` target above).

**The "your latest posts" homepage is the one target with no post or term
of its own to hold a per-language value**, so it needs a small REST
contract addition: an optional `lang` field, sent alongside `post_id: 0`.

- `/resolve` reports a non-default language's homepage URL (for example
  `/fr/` under Polylang's directory URL mode) as `post_id: 0` with
  `lang: "fr"`. The default language's own homepage still reports
  `lang: ""`, exactly as before this field existed. (An earlier version
  either misresolved `/fr/` to the wrong internal target or, once that
  was fixed, reported it as `ccc_unresolvable`; both are now `post_id: 0`,
  see the changelog.) A static front page in another language is
  unaffected either way, since that's just an ordinary page with its own
  `post_id`.
- To push a fix, send that same `lang` back: `{"post_id": 0, "lang": "fr",
  "title": "..."}` on `/apply`/`/revert`. Omitting `lang` (or sending your
  site's own default language code) targets the plain/default-language
  homepage exactly as it always has. This is fully additive: nothing
  about the existing `post_id: 0` contract changed.
- **Supported adapters: Yoast SEO only.** Verified against Polylang's own
  source: it ships a dedicated compatibility module *only* for Yoast
  (`integrations/wpseo/`, registering `title-home-wpseo`/
  `metadesc-home-wpseo` with Polylang's own string-translation system).
  There is no such module for Rank Math, SEOPress or AIOSEO, because none
  of them has a per-language slot to put a value into: their homepage
  title/description is one value shared across every language, full stop.
  Sending `lang` to any of those three returns `ccc_language_unsupported`:
  reported, not silently written as a site-wide change nobody asked for.
- `lang` on any target other than `post_id: 0` returns
  `ccc_language_requires_home`. A `lang` that isn't one of the site's
  active Polylang language codes returns `ccc_no_such_language`; `lang`
  sent with no supported multilingual plugin active returns
  `ccc_multilingual_required`.
- Pushing a fix to the **default**-language homepage target (`lang`
  omitted) only ever affects your default language's title. It was verified
  against a real install that this does not corrupt or overwrite a
  non-default language's already-translated homepage title (Polylang's
  own string-translation system reattaches it to the new original string,
  the same mechanism `lang`-qualified writes use directly).

**TranslatePress is architecturally different from Polylang/WPML, and needs
no `lang` field at all.** It has no separate post or SEO storage per
language. It translates the SAME post's SAME Yoast/Rank Math/SEOPress/
AIOSEO postmeta at render time, by swapping the rendered *string* (its own
gettext-style dictionary, keyed on the literal original text). There is
nothing per-language for `lang` to mean here, so it's simply never sent or
returned for a TranslatePress site.

- A URL under TranslatePress's language prefix (e.g. `/fr/some-post/`, or
  the `/fr/` homepage) resolves to the exact same target (the same
  `post_id`, or `HOME_ID`) as its default-language counterpart, verified
  end-to-end against a real install. Confirmed against TranslatePress's own
  source that this is safe rather than assumed: it manages the language
  prefix with plain string manipulation (`includes/class-url-converter.php`),
  not a WordPress rewrite rule (there is no `add_rewrite_rule()` call
  anywhere in the plugin), so there is no Polylang-style risk of colliding
  with a real (or internal) taxonomy's own rewrite rule.
- Before this was handled, EVERY URL under a non-default language's prefix
  was `ccc_unresolvable`: not a homepage-only gap, but every translated post,
  page, and term archive on the whole site. See the 0.10.0 changelog entry.
- One consequence of TranslatePress's design, not a CCC bug: because its
  translation lookup is keyed on the literal original string, any edit to
  that string (from this plugin, or from a site owner's own hand-edit in
  the SEO plugin's metabox, no difference) orphans whatever translation
  already existed for the old string until a human re-translates it in
  TranslatePress's own editor.

### Capabilities (`/status`)

`/status` also carries `seo_problem` (since 1.0.7): `null`, or `{"code",
"message"}` when the SEO plugin is active but would keep a change off the
pages. The one case today is `ccc_seo_plugin_not_set_up`: Rank Math prints
nothing until its setup is finished or skipped. `/apply` answers the same code
with a 409, dry run included; reverts still work.

`/status` carries `capabilities`, the fix kinds this install can apply:
`title` and `description` (with a supported SEO plugin or, since 1.1.0, with
none), `canonical`, `robots` and `social` (only while a supported SEO plugin is active), `replace_urls`, `site_settings`,
`image_alt` and `indexnow` (always; `indexnow` since 0.11.3). `/status` also carries
`site_settings`, the current value of each switch. A connector older than 0.11 sends no list at all,
which means title and description only. Gate each fix kind on its name and
ignore names you do not know.

### Sites with no SEO plugin

Since 1.1.0 `/resolve`, `/apply` and `/revert` handle `title` and `description` on
a site with no SEO plugin. `/status` then answers `seo_plugin: "none"` with
`can_apply: true`, so read `can_apply` and `capabilities`, not the name. Any other
SEO field in the change answers `ccc_no_seo_plugin` inside `applied`, next to the fields that worked.

The values live in `_crawlcove_title` and `_crawlcove_description` (post and term
meta) and, for a latest-posts homepage, the options `crawlcove_home_title` and
`crawlcove_home_description`. Only a page with a stored value is touched: its HTML
is buffered, the first `<title>` and meta description in the head are replaced, further ones
are removed, and a missing one is added before `</head>` (or `<body>`, for a theme that leaves `</head>` out). Feeds, embeds, searches, error pages and page 2
onwards stay as they are. So do pages another plugin builds from its own query var (a store
finder's `/stores/london/`, WooCommerce's `/my-account/lost-password/`): WordPress reports those as the
homepage or the parent page. A WooCommerce shop or category page with a filter switched on keeps its own title too. With Polylang or WPML, the homepage value is for the default language only.

The values are served while the connector is active and no SEO plugin is. They are not copied
into an SEO plugin installed later, and deleting the connector deletes them.

With an SEO plugin the connector knows but does not support (The SEO Framework, SiteSEO,
SureRank, Slim SEO, SEO SIMPLE PACK, BoldGrid Easy SEO, Squirrly, SmartCrawl, SEO
Ultimate) `can_apply` is `false` and the 409 `ccc_no_seo_plugin` message names it.

### Canonical, robots and social fields (`/apply`)

Since 0.11 a change item on an ordinary post or page can carry, next to
`title` and `description`:

| Field | Value | Capability |
|---|---|---|
| `canonical` | absolute http(s) URL, `""` clears | `canonical` |
| `robots_index` | `true` index, `false` noindex, `null` back to the SEO plugin's default for the post type | `robots` |
| `og_title`, `og_description` | text, same caps as title (512) and description (1,024) | `social` |
| `og_image` | absolute http(s) URL, `""` clears | `social` |
| `twitter_title`, `twitter_description` | text, same caps | `social` |

Each field is its own entry in `applied` and in the change log (`field` is
the name above; `robots_index` logs `""`, `"index"` or `"noindex"`), with the
same `from`/`to`/`changed`/`change_id` shape and the same revert rules as a
title. A URL that is not absolute http(s) answers `ccc_bad_url`; a
`robots_index` that is not a boolean or null answers `ccc_bad_value`; any of
these fields on the homepage (`post_id` 0) or a term answers
`ccc_field_unsupported` (title and description still work there).

Where each plugin keeps them, confirmed in its source: Yoast
`_yoast_wpseo_canonical`, `_yoast_wpseo_meta-robots-noindex` (`1` noindex,
`2` index), `_yoast_wpseo_{opengraph,twitter}-{title,description}`,
`_yoast_wpseo_opengraph-image` (+ `-image-id`); Rank Math
`rank_math_canonical_url`, `rank_math_robots` (a token array, other
directives kept), `rank_math_facebook_*`, `rank_math_twitter_*` (and
`rank_math_twitter_use_facebook` off, or Rank Math serves the Facebook values
on Twitter); SEOPress `_seopress_robots_canonical`, `_seopress_robots_index`
(`yes` = noindex; SEOPress has no explicit "index", so `true` reads back as
the default `""`, and on a page that already has the default it answers
`changed: false`), `_seopress_social_fb_*`, `_seopress_social_twitter_*`;
AIOSEO's `aioseo_posts` columns through its `savePost()` patch API
(`canonical_url`, `robots_default`/`robots_noindex`, `og_*` with
`og_image_type` `custom_image`, `twitter_*` with `twitter_use_og` off). All
three of Yoast, Rank Math and SEOPress leave the canonical tag out of a
noindex page, so a push of both shows only the noindex.

### Replacing links (`/replace-urls`)

For a link to a redirect (point it at the final URL), a broken link (point it
elsewhere, or unlink it) or a nofollowed internal link. Request:

```json
{"dry_run": true, "changes": [
  {"url": "https://example.com/about/", "from": "https://example.com/old/",
   "to": "https://example.com/new/", "scope": "page"},
  {"from": "https://example.com/gone/", "unlink": true, "scope": "site"},
  {"url": "https://example.com/blog/", "from": "https://example.com/team/",
   "to": "https://example.com/team/", "rel_strip": "nofollow", "scope": "page"}
]}
```

- `from` and `to` are absolute http(s) URLs with no quotes, angle brackets,
  backslashes, backticks or spaces (`ccc_bad_url`; a forced revert writes
  `from` back, so it gets the same rules). `from` also matches its
  root-relative form (`/old/`) when it is on this site, except the bare
  homepage `/`, and (since 1.0.9) the same address on the other scheme
  (`http://` for an `https://` `from`, and the reverse), unless it or the site has a port. Accented and non-Latin characters match in any spelling
  (`/k%C3%B6ln/`, `/k%c3%b6ln/`, `/köln/`); encoded ASCII such as `%2F` is
  compared as it is. Attributes are read in order the way a browser does, so
  `href=` inside another attribute's value is never taken for a link. Only exact
  matches are changed, and only where a URL belongs: `href`, `src`, `srcset`
  and `poster` values, CSS `url()`, whole JSON string values in Gutenberg
  block comments and Elementor data, a menu item's URL, and (since 1.0.8) a
  shortcode attribute that holds only the URL, such as a Divi button's
  `button_url`, WPBakery's `link="url:..."`, or (since 1.0.9) Enfold's
  `link='manually,...'`. (One that cannot
  hold the new URL, because of a bracket in it, is counted in `skipped`.) Since 1.0.10 the same
  goes for HTML and shortcodes that a block keeps in its own settings. `/old/` never
  touches `/old/two/`, and the URL written as plain text is left alone.
- `scope: "page"` (the default) needs `url` (or `post_id`) of the page that
  holds the link and `edit_post` on it; it edits that post's content and its
  Elementor data. A homepage or archive URL answers `ccc_no_content_target`.
- `scope: "site"` searches every public post type (drafts, pending,
  scheduled and private posts included), Elementor data, classic menu custom
  links and block theme `wp_navigation` menus, synced patterns, templates and
  template parts (headers, footers) saved in the Site Editor for the current
  theme, descriptions of categories, tags and other public taxonomies, and
  WordPress's own block, text, HTML and image widgets in the theme's sidebars.
  It changes only what this user may edit: `edit_post` per post or pattern,
  `edit_term` per term, `edit_theme_options` (administrators) for menus,
  templates and widgets. The rest is reported in `left`. More than 200
  places answers `ccc_too_many_targets`. Links written in a theme's or
  plugin's own files are not found.
- `unlink: true` removes the `<a>` tags and keeps their text. Gutenberg
  buttons are left alone (a button without a link is an invalid block) and
  counted in `skipped`. Menu items and other links that are not `<a>` tags keep
  the address and are counted in `left`.
- `rel_strip: "nofollow"` removes `nofollow` from the matching anchors' `rel`
  (dropping `rel` if it ends up empty). With `to` equal to `from`, that is
  all it does.
- `from` equal to `to` without `rel_strip` answers `ccc_nothing_to_do`.

Reply, one item per change, in order:

```json
[{"index": 0, "ok": true, "dry_run": false, "scope": "page", "post_id": 12,
  "from": "https://example.com/old/", "to": "https://example.com/new/",
  "unlink": false, "changed": true, "count": 3, "skipped": 0,
  "locations": [{"where": "content", "count": 2}, {"where": "elementor", "count": 1}],
  "posts": [{"post_id": 12, "locations": [{"where": "content", "count": 2},
                                          {"where": "elementor", "count": 1}]}],
  "left": [{"where": "template", "count": 1, "reason": "not_allowed"}],
  "fields_checked": true,
  "change_id": 41}]
```

`where` is `content`, `elementor`, `menu` (a classic menu item; its
`post_id` is the menu item's), `navigation` (a block theme menu), `pattern`,
`template`, `term` (its `post_id` is minus the term id) or `widget` (its
`post_id` is 0). `left` (since 1.0.6) lists links that were found and stay,
per place and `reason`: `not_allowed` (this user may not edit it; an
administrator can), `cannot_unlink` (see `unlink` above) or `shared` (page
scope only: the page itself does not hold the link, but a synced pattern it
shows, or a menu, template or widget on the site, does; use `scope: "site"` to change it)
or `not_supported` (since 1.0.8: the link is in a place this plugin never writes, so
somebody has to change it in WordPress). `not_supported` has `where: "field"` (a custom
field or another page builder's data, such as ACF, Beaver Builder or Bricks; also
an ACF options page) or `where: "theme"` (the active theme's mods, and Astra's and GeneratePress's own
settings; another theme that keeps its own option is not searched), and `names`,
up to five field or setting names: `{"where": "field", "count": 2, "reason":
"not_supported", "names": ["hero_button", "hero_text"]}`. It can come with
`changed: true`: Beaver Builder keeps a plain copy of the page in the post content, which
changes, while visitors see the layout, which does not. Fields are named only for posts
this user may edit, settings only for administrators. A field may be one the theme
no longer shows. Since 1.0.9 `not_supported` can also have the `where` of the text
itself (`content`, `elementor`, `widget` and so on): a shortcode there holds the URL
among other things, in a form this plugin does not know, such as
`link='custom;https://example.com/old/;_blank'`. `names` then has the shortcodes' names.
For `unlink` these count as `cannot_unlink`. A longer address that goes on after a comma or
semicolon can be named by mistake. Breakdance's data (`_breakdance_data`) is named as a
field since 1.0.9 too. `fields_checked` (since 1.0.8) is `false` when that search was cut short:
a request spends about 10 seconds on it, as each site-wide change reads the whole
`postmeta` table, and a change reads at most 500 fields. A `nofollow` that a page
builder keeps as a setting of its own is not reported for `rel_strip`.
It is empty when nothing was left. For `not_allowed` it counts only what visitors can see, never
somebody else's draft, and reads at most 1,000 candidate places, menus and
footers first. `count`
is how many URLs changed; `count: 0` with `changed: false` is a valid answer
(the link was not found) and logs nothing. `post_id` is present for page
scope only. A refused item is `{"index", "ok": false, "error", "message"}`.
`change_id` is present only after a real write: a site-wide change is ONE log
entry, so one `/revert` undoes all of it.

Content is written straight to the row, never re-saved through
`wp_update_post()`, so kses never touches an admin's embeds and the modified
date is unchanged. Changed posts get the per-post cache purge; a change to
anything shared by many pages (menus, patterns, templates, terms, widgets)
gets the full purge. Elementor's element and CSS
caches for the post are dropped so it re-renders.

Revert puts back the exact original bytes as long as every location still
holds exactly what the change left there. If any was edited since, nothing is
written and it answers 409 `ccc_value_changed` with `data.post_ids` (the
edited posts; minus the id for a term, 0 for a widget). With `force` the edited locations get the new URL rewritten
back to the old one (spelled as `from` was sent) and the rest are restored
exactly; a place that no longer exists is skipped.
WordPress may give a new widget the number of a deleted one, so a forced revert
can reach a new widget that links to the new URL. A forced revert answers 409 `ccc_content_changed`
(show its message, nothing was written) when it could not be exact: an
unlink or nofollow strip, or an edited place that has other links to the new
URL, from before the change or (since 1.0.8) added after it (those cannot be
told apart from the changed ones).

### Image alt text (`/image-alt`)

```json
{"dry_run": false, "changes": [
  {"url": "https://example.com/about/", "src": "https://example.com/wp-content/uploads/2026/10/door-300x225.jpg",
   "alt": "A red front door"}]}
```

`url` is the page that shows the image, `src` the image URL from the crawl
(a resized copy such as `-300x225` or core's `-scaled` copy finds its
original), `alt` at most 250 characters, tags stripped. An empty `alt` marks
the image decorative and is written as `alt=""`, never dropped. One change
sets both places WordPress keeps alt text:

- the media library image's alt (`_wp_attachment_image_alt`), which page
  builders and new insertions read, if `src` is a media library image and the
  user may `edit_post` it;
- the `alt` of every `<img>` with that `src` in the page's content (needs
  `edit_post` on the page; Gutenberg reads image alt from that attribute, so
  the block stays valid). On an Elementor page (since 1.0.7) that is the
  `<img>` in a Text Editor, HTML or similar widget; the page's plain copy in
  `post_content` is kept in step.

Reply per item:

```json
[{"index": 0, "ok": true, "dry_run": false, "post_id": 12,
  "attachment": {"id": 40, "from": "", "to": "A red front door", "changed": true},
  "inline": 1, "left": [], "change_id": 61}]
```

`attachment` is `null` when `src` is not a media library image, or
`{"error": "ccc_forbidden", "message"}` when the user may not edit it (the
page is still patched). `inline` is the number of `<img>` tags changed.
`left` (since 1.0.6) is `[{"where": "pattern", "count": 1, "reason": "shared"}]`
when the page also shows the image through a synced pattern: that copy keeps
its alt, because other pages show it too, and is edited in WordPress. When a
pattern is the only place and the image is not in the media library, the item
answers `ccc_image_not_editable`.
Since 1.0.8 `left` also has `{"where": "field", "count": 1, "reason": "not_supported",
"names": ["hero_text"]}` for an `<img>` in a custom field or another page builder's
data, which keeps its alt, as for `/replace-urls`. When that is the only place and the image is not in
the media library, the item answers `ccc_image_not_editable` with the field names in `message`.
`post_id` is 0 when `url` is a homepage or archive (attachment only). An
image found in neither place answers `ok: false`, `ccc_image_not_found`.
On an Elementor page, an image from outside the media library that a widget
shows from its own setting answers `ccc_image_not_editable`.
One that is not in the media library and appears in the page only where it
is not a real tag (inside a shortcode's opening tag, another tag's
attribute, a script or a comment) answers `ok: false`,
`ccc_image_not_editable`, and nothing is written.
`change_id` appears only after a real write; one entry (`kind:
"image_alt"`) covers both places, and `/revert` restores both: the
attachment alt to `from` and the page to its exact previous bytes. If the
attachment alt was edited since, 409 `ccc_value_changed` with `current`
(`force` overrides); if the page content was edited since, 409
`ccc_value_changed` with `post_ids`, and a forced revert answers
`ccc_content_changed`. When Elementor is active, an attachment alt change
drops Elementor's rendered-widget cache so its image widgets serve the new
alt straight away.

### Site settings (`/site-settings`)

Administrators only (`manage_options`; anyone else gets 403
`ccc_forbidden`). Send only the switches to change, `true` for on and
`false` to undo:

```json
{"dry_run": false, "settings": {"disable_xmlrpc": true, "hide_generator": true}}
```

| Setting | While on |
|---|---|
| `disable_xmlrpc` | `xmlrpc.php` answers 403 before WordPress serves it, XML-RPC methods are off, the `X-Pingback` header and RSD link are gone. Refused (`ccc_xmlrpc_in_use`) while Jetpack is active, since Jetpack needs it. |
| `hide_generator` | No WordPress version in the generator meta tag or feeds. |
| `security_headers` | Front-end responses carry `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN` and `Referrer-Policy: strict-origin-when-cross-origin`, each only if nothing set it already. Never HSTS or CSP: both belong in the server config. |
| `uploads_no_index` | A marked `Options -Indexes` block in `wp-content/uploads/.htaccess` (other lines kept). Apache and LiteSpeed only; anywhere else it is refused with `ccc_server_unsupported`, because the file would do nothing. |

Reply:

```json
{"dry_run": false, "settings": {
  "disable_xmlrpc": {"from": false, "to": true, "changed": true, "change_id": 52},
  "uploads_no_index": {"error": "ccc_server_unsupported", "message": "..."}}}
```

A setting missing from the reply was not sent. `change_id` is present only
after a real change; each setting is its own log entry (`kind:
"site_setting"`, `field` the setting name, `from`/`to` `"on"`/`"off"`,
`post_id` 0), visible to administrators only. `/revert` puts the previous
value back, and answers 409 `ccc_value_changed` with `current` if the
switch was changed again since (`force` overrides).

### IndexNow key (`/indexnow-key`)

Lets the desktop app ping IndexNow (Bing, Yandex) when a fix is verified.
IndexNow only accepts a ping for a host that serves the key at a URL on
that host, so the plugin stores the key the app chose and answers
`https://site/<key>.txt` itself. The plugin never contacts IndexNow; the
app sends the ping. Opt-in: nothing is served until a key is set.

- `POST {"key": "..."}` stores the key, replacing any earlier one.
  Administrators only (403 `ccc_forbidden` otherwise). The key must be 8 to
  128 characters of `a-z`, `A-Z`, `0-9` and `-` (400 `ccc_bad_indexnow_key`).
  Reply: `{"key": "...", "keyLocation": "https://site/<key>.txt"}`.
- `GET` returns the same object, or 404 `ccc_no_indexnow_key` when no key is
  set. Any user who may use the API can read it (the key is public at its URL).
- `DELETE` stops serving the key. Administrators only. Reply
  `{"deleted": true}`, or `false` when there was no key.
- A key the database refuses to save or remove answers 500 `ccc_write_failed`.

The key file answers `200`, `Content-Type: text/plain; charset=utf-8`,
`X-Robots-Tag: noindex`, body exactly the key, no redirect, with plain or
pretty permalinks. On a site in a subdirectory it lives under the home path
(`keyLocation` says where). It is answered by WordPress, not written to
disk, so the web server must hand unknown paths to WordPress: true on nginx
and LiteSpeed with the usual WordPress config, and on Apache with pretty
permalinks. On Apache with plain permalinks and no WordPress rewrite block
the server answers 404 itself, so fetch `keyLocation` once before the first
ping and skip IndexNow for that site if it does not return the key.
Key changes are not change-log entries. While a key is set, **Tools → Crawl Cove** shows it
with a Remove button (administrators, nonce-checked), and deleting the plugin removes it.

### The change log

Every write `/apply` makes is recorded with its previous value, one entry per
field (a title and a description on the same post are two entries), and
`/changes` returns the log newest first. Each entry has `id`, `post_id`,
`lang`, `field`, `from`, `to`, `source`, `time` and `reverted`, plus `after`
when the SEO plugin read the value back differently from `to` right after
the write (a cleared value showing its fallback) and, since 1.1.0, `seo`, the
SEO plugin it was saved in (`builtin` for none); clients should ignore keys
they do not know. A `/replace-urls` entry also has `kind: "replace_urls"`,
`field: "links"`, `scope`, `unlink`, `rel_strip` and `targets` (each
`post_id`, `where`, `count`, plus revert data); its `to` is empty for an
unlink, and its `post_id` is the page for page scope and 0 for site scope.
Entries without `kind` are title or description changes. A user sees a
replace entry only if they may edit every place it touched that still exists. The log is a single non-autoloaded
option capped at **1,000 entries** and 3 MB (one site-wide link change can take
50 KB). When a new entry would take it past either
cap, already-reverted entries are dropped first (oldest first) and only then
live ones, so the entries that can still undo something survive longest.
A live entry is dropped from the user who holds the most (their
oldest; the oldest overall on a tie), so one user filling the log only
evicts their own history, never an administrator's. On a site with one
pushing user that is simply the oldest. `/revert` with an id that has been dropped returns `ccc_not_found`
(HTTP 404), the same as an id that never existed; the app should treat that
as "no longer revertable from here", not as a transport error. The Tools page
shows 100 rows a page and says so when it holds 1,000 entries.

If WordPress cannot save the log (the database refuses it), the change is not
made: the item, field or setting carries `error: "ccc_log_failed"` and a
`message`, and the site keeps its old value. A change is never left on the site
without its undo record.

Requests that arrive together take turns to write the log, so each change keeps
its own entry and `id`. A request can wait up to about 10 seconds for one that
died halfway.

If the database refuses the change itself, or a link or image alt change finds
the page was edited after it was read, the item, field or setting answers
`ccc_write_failed` with a `message`, and nothing is logged. Send it again to
work from the new text. An `/image-alt`
item whose page was saved but whose media library image was not is `ok`, with
the error in `attachment`; its `change_id` undoes the page only. When only some places of a
`/replace-urls` change could be saved, the item is `ok` with `failed` (how many
were not), and `count`, `locations`, `posts` and the log entry list only the
places that were. A `/revert` that could not be saved answers `ccc_write_failed`
(HTTP 500) and can be tried again.

`/revert` takes `{"change_id": 12}` and an optional `"force": true`. It first
reads the field's current value. If that is no longer what the SEO plugin
served right after the push (normally the entry's `to`; a cleared value can
read back as a fallback, such as an empty Polylang homepage title reading as
the default language's), because of a later push to the same field or a hand
edit in the SEO plugin, it writes nothing and returns HTTP 409:

```json
{"code": "ccc_value_changed", "message": "The value has changed since ...",
 "data": {"status": 409, "current": "Typed in Yoast", "expected": "Pushed title"}}
```

The app should show `current` and offer "Revert anyway", which re-sends with
`"force": true`. A per-language homepage entry (`lang` set) that the site can
no longer write (Polylang deactivated, or the site moved off Yoast) answers
409 `ccc_language_unavailable` even with `force`; show its `message`, there
is nothing to retry. The same goes for `ccc_seo_plugin_changed` (since 1.1.0): the
change was made while the site used another SEO plugin, so reactivate that one to undo it. Undoing pushes newest first always works without `force`:
reverting the later change puts its `from` back, which is the earlier
change's `to`. On the Tools page a live entry with a later live change on the
same target, field and language says "replaced by a later change" instead of
offering Revert; a refused Revert shows the current value and a "Revert
anyway" button.

### The connection status

Tools → Crawl Cove has a "Desktop app" row: "Not connected yet" until an
authenticated user (one that passes the shared `edit_posts` check) calls any
`crawlcove/v1` route, then "Last connected <date> by <user>". It is written
from the routes' permission callback, so anonymous, wrong-password and
under-privileged requests never move it. One small non-autoloaded option
(`crawlcove_last_connection`: time, user, route), written at most once a minute per
user and deleted on uninstall. No REST contract change; the app needs to do
nothing, and a successful `GET /status` is enough to flip it.

### Caching plugins

Every applied or reverted change tells WordPress (and, in turn, most page
caching plugins) that the affected page is stale:

- **An ordinary post or page**: core's `clean_post_cache()`, which WP Super
  Cache, WP Rocket and Pantheon's plugin purge on, then the per-post purge of
  every cache in the table below, once per page after the last change and before the reply (the
  whole site when a site-wide link change touched more than 100 pages). The post itself
  is never re-saved: its content and modified date stay exactly as they
  were. (Before 0.10.8 it was re-saved with `wp_update_post()`, which ran the
  body through WordPress's HTML filter as the pushing user and could delete
  embeds an admin had added.)
- **The homepage (`post_id: 0`) or a taxonomy archive**: neither has a post
  row for `clean_post_cache` to fire against, so instead this plugin runs a
  best-effort full-site purge of WP Super Cache, W3 Total Cache, WP Rocket
  and every cache in the table.

| Cache | One page | Whole site |
|---|---|---|
| W3 Total Cache | `w3tc_flush_post()` | `w3tc_flush_all()` |
| LiteSpeed Cache | `litespeed_purge_post` | `litespeed_purge_all` |
| WP Fastest Cache | `wpfc_clear_post_cache_by_id` | `wpfc_clear_all_cache` |
| SiteGround (Speed Optimizer) | `sg_cachepress_purge_cache()` | `sg_cachepress_purge_everything()` |
| WP Engine | `WpeCommon::purge_varnish_cache()` | the same, without a post id |
| Kinsta | its must-use plugin's `initiate_purge()` | `purge_complete_caches()` |
| Cloudflare's plugin (with APO on) | one purge for all posts changed in the request | the whole zone |
| Breeze (Cloudways) | `purge_post_cache` | `breeze_clear_all_cache` |
| WP-Optimize | `WPO_Page_Cache::delete_single_post_cache()` | `purge()` |
| Cache Enabler | `cache_enabler_clear_page_cache_by_post` | `cache_enabler_clear_site_cache` |
| Hummingbird | `wphb_clear_page_cache` | `wphb_clear_page_cache` |
| Nginx Helper | `purge_post()` | `rt_nginx_helper_purge_all` |

The rows from SiteGround down are new in 1.0.7. WP Engine's plugin is not
public, so that call has not been tested on their hosting. A Cloudflare cache
set up without its WordPress plugin, and hosts not listed here, keep the old
page until they expire or are cleared by hand.

For anything else, hook the plugin-agnostic `crawlcove_after_post_write` action
(fires after every post write, with the post id) or `crawlcove_after_uncached_write`
(fires after every homepage/taxonomy write), or filter
`crawlcove_touch_post_after_apply`/`crawlcove_clear_full_cache_after_write` (both
default `true`; return `false` to opt out of the automatic per-post or
full-site purge). Before 1.0.0 these four hooks were named `ccc_*`; the old names
no longer fire.

## Frequently asked questions

**Does it work without the Crawl Cove app?**
The plugin is the receiving end; fixes are reviewed and sent from the desktop crawler. The change log and revert work standalone in wp-admin.

**Will it conflict with my SEO plugin?**
No. It writes the same post meta fields your SEO plugin owns (for example Yoast's `_yoast_wpseo_title`), then gets out of the way. There is nothing to keep in sync. Without an SEO plugin it adds the titles and descriptions itself, and it stops as soon as you activate one.

**Can it change content or anything besides SEO fields?**
Only the fixes you approve that live there, and only the matching part: a link fix changes the exact URL in that link, an alt text fix only that image's `alt`, and the rest of the post is untouched (it is written directly, never through the editor's save, so embeds survive). Site settings change only for an administrator. Everything else it writes is your SEO plugin's own fields, and only on posts the authenticated user can edit.

**What happens to the change log if I delete the plugin?**
Deleting the plugin (Plugins → Delete) removes everything it stored, including the change log, so the revert history goes with it. The fixes it applied stay on your site as they are, except titles and descriptions on a site with no SEO plugin, which the connector itself was serving; the site hardening switches stop applying and the line it added to `uploads/.htaccess` is removed. Deactivating the plugin keeps the log.

## Development

```
composer install
composer test     # PHPUnit against lightweight WP stubs (tests/bootstrap.php)
composer lint     # php -l over all plugin files
composer phpcompat  # PHP 7.4 compatibility
composer phpcs     # WordPress coding standards
```

The core logic (`CrawlCove_Service`, `CrawlCove_Adapter`, `CrawlCove_Change_Log`) is deliberately free of `WP_REST_*` types so it unit-tests without a WordPress install. Integration smoke-testing against a real WordPress (all four adapters, plus a security check suite) runs before each release: see `tests/integration/`.

See [CONTRIBUTING.md](CONTRIBUTING.md) for the full setup and the rules the code follows, and [SECURITY.md](SECURITY.md) to report a vulnerability privately.

## Releasing

Versions are tagged `vX.Y.Z` on `main`. See [CHANGELOG.md](CHANGELOG.md).

## About Crawl Cove

[Crawl Cove](https://crawlcove.com) is a desktop SEO crawler for auditing sites of any size: broken links, redirects, duplicate content, titles and meta descriptions, structured data and more, with your data staying on your machine.

License: [GPLv2 or later](LICENSE).
