=== Crawl Cove Connector: Bulk Meta Description and SEO Title Fixes ===
Contributors: crawlcove
Tags: seo, meta description, bulk edit, yoast, rank math
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bulk edit SEO titles and meta descriptions in Yoast, Rank Math, SEOPress or AIOSEO, plus link and alt text fixes, each with one-click revert.

== Description ==

Editing SEO titles and meta descriptions one post at a time is slow. Crawl Cove Connector lets you bulk-apply the fixes you approved in the [Crawl Cove](https://crawlcove.com/?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=wporg-readme) desktop crawler straight to your WordPress site. Titles and meta descriptions go into the SEO plugin you already use (Yoast SEO, Rank Math, SEOPress or AIOSEO), and every change is logged so you can revert it in one click.

The plugin is free. The Crawl Cove desktop app it works with has a Free plan that crawls your site and lists the fixes. Pushing fixes to WordPress needs a paid Crawl Cove plan or the free trial, no card needed: see [Crawl Cove pricing](https://crawlcove.com/pricing?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=wporg-readme).

= What it fixes =

* **Titles and meta descriptions** for posts, pages, WooCommerce products, the homepage and category and tag archives (homepage and archive support varies by SEO plugin). They are written to your SEO plugin's own fields, so nothing is duplicated or overridden when the page renders. No SEO plugin? This plugin adds them to the page itself.
* **Canonical URLs, index or noindex, and Open Graph and Twitter tags**, through the same SEO plugin.
* **Links that point at a redirect**, repointed to the final URL or unlinked, across posts, Elementor layouts, menus, footers, widgets and category descriptions.
* **Image alt text**, on the image and in the page that shows it.
* **Four hardening switches** for administrators: XML-RPC off, WordPress version hidden, security headers, no upload folder listing.
* **Faster recrawls through IndexNow.** With Crawl Cove desktop v1.3.16 or newer, an administrator can switch on IndexNow for the site. The plugin serves the key file, and the app tells Bing and other IndexNow search engines when a fix is verified. The plugin itself contacts no one.

= You stay in control =

* Nothing is applied unless you approved it in the crawler.
* **Dry-run mode** shows exactly what would change before anything is written.
* Every change is logged with its previous value. Revert any of them with one click from Tools → Crawl Cove, or from the app. The log keeps the most recent 1,000 entries, up to 3 MB. Once it is full, each new push drops the oldest (already-reverted ones first).
* A connected user can only change the posts, pages or taxonomy terms they are allowed to edit.

= Security and privacy =

Sign-in uses WordPress core **Application Passwords**, so the plugin stores no passwords and needs no extra account. You can revoke access any time from your profile. The code is a small bridge you can audit, written in plain PHP without a framework and released under the GPL. It makes no external requests and does no tracking. It adds nine REST routes under `crawlcove/v1`, all documented in the [GitHub repository](https://github.com/CrawlCove/wordpress-seo-connector).

== Installation ==

1. Download `crawl-cove-connector.zip` from the latest GitHub release at https://github.com/CrawlCove/wordpress-seo-connector/releases/latest, then in your WordPress admin go to Plugins → Add Plugin → Upload Plugin, choose the zip and activate it. Or install it from the wordpress.org directory: search for "Crawl Cove Connector" under Plugins → Add Plugin, and updates then arrive under Plugins → Updates.
2. Go to Tools → Crawl Cove and press "Create the password". WordPress asks you to approve it, then shows an application password once: copy it.
3. In the [Crawl Cove desktop app](https://crawlcove.com/download?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=wporg-readme), open the project for this site (a client on Studio and Agency), then Connections, and fill in the WordPress card with that password and the site URL and username shown on the same Tools page.
4. Crawl, review the suggested fixes, and push the approved ones: one at a time, or every open title and description finding at once from the Findings list. Review or revert them any time under Tools → Crawl Cove.

== Frequently Asked Questions ==

= Can I bulk edit meta descriptions in Yoast or Rank Math with it? =

Yes. Approve the fixes in the Crawl Cove desktop app, then push them one at a time or every open title and description finding at once. The plugin writes each one into Yoast SEO, Rank Math, SEOPress or AIOSEO and logs it so you can revert it.

= How do I fix missing meta descriptions on hundreds of pages? =

Crawl the site with the Crawl Cove desktop app. It lists every page whose title or meta description is missing, duplicated or the wrong length. Write or accept a fix for each, then push every open title and description finding at once.

= Does it work with WooCommerce products? =

Yes. Product and product category titles and descriptions go into your SEO plugin the same way as posts. WooCommerce only lets Shop Managers and Administrators edit products, so connect the app as one of those to push product fixes.

= Can it fix internal links that point to a redirect? =

Yes. A link fix repoints the link to the final URL, or removes the link, in posts, Elementor layouts, menus, footers, widgets and category descriptions. Changing menus, footers and widgets needs an administrator's connection. Only the matching link changes, and each change can be reverted.

= Does it work with Elementor, Divi, WPBakery or Beaver Builder? =

Titles, meta descriptions and the other SEO fields work with any page builder, because they live in your SEO plugin. Link fixes also reach Elementor layouts, Divi 4 buttons, WPBakery links and Enfold buttons. Links inside Beaver Builder, Bricks or Breakdance layouts, custom fields (ACF) and theme settings are not changed, so edit those in WordPress.

= How do I fix missing image alt text? =

The crawler lists images with no alt text. Push the alt text you approve, and the plugin sets it on the media library image and in the page that shows it, also inside Elementor text and HTML widgets.

= I changed a title or description. Why does my site still show the old one? =

Usually a page cache. The plugin tells the common ones which page changed: WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, Cache Enabler, Hummingbird, Nginx Helper, and the caches of SiteGround, WP Engine, Kinsta, Cloudways and Cloudflare's plugin. With any other cache, clear it once after a push. On Rank Math, finish or skip its setup wizard first: until then it adds no titles or descriptions to your pages, and the plugin refuses the push and says so.

= Is the plugin free? =

Yes, the plugin is free and GPL. The fixes come from the Crawl Cove desktop app, which has a Free plan for crawling and listing fixes. Pushing those fixes to your site through this plugin needs a paid Crawl Cove plan or the free trial.

= Does it work without Yoast, Rank Math, SEOPress or AIOSEO? =

Yes, for most fixes. On a site with no SEO plugin, this plugin stores the titles and meta descriptions you push and adds them to your pages itself, in place of the ones your theme prints. They show while the plugin is active: deactivate it, or switch to an SEO plugin, and your site goes back to its own. Link fixes, image alt text and the site hardening switches work on any site. Canonical URLs, index/noindex and social fields need one of the four. With another SEO plugin, such as The SEO Framework, SureRank or Slim SEO, titles and descriptions are refused, because that plugin prints its own.

= Can it change my content? =

Only where you approved a fix that lives in the content, and only that part. A title, description, canonical, robots or social push writes only those SEO fields: the post body and its modified date are left exactly as they were. A link fix changes only the matching link (the exact URL, never other text) and an alt text fix only the matching image's alt attribute; the rest of the page is untouched and never goes back through the editor, so embeds stay. Every change can be reverted to the exact previous content. Each changed post or page has its cache purged so the new values show straight away; the homepage and taxonomy archives get a best-effort full cache purge instead.

= Is this safe on a live site? =

Every write is capability-checked, validated, length-capped and logged with its previous value; reverting is one click. Authentication is core WordPress Application Passwords over HTTPS. Login rate limiting is left to WordPress core and your host. If you do not run a login-throttling plugin yet, consider one.

= Does my site need HTTPS? =

For the desktop app to log in, yes. WordPress only enables Application Passwords when the site is served over HTTPS (or WP_ENVIRONMENT_TYPE is set to local); on a plain http site, or an HTTPS site behind a proxy that does not pass the scheme through, core ignores the login and the app is told the site rejected it. Tools, then Crawl Cove, shows whether Application Passwords are on and what to change if they are not.

= My site is on HTTPS but Application Passwords are off. Why? =

A security plugin has switched them off. Wordfence does this by default: untick Firewall, All Firewall Options, "Disable WordPress application passwords", then save. On another security plugin, look for a setting with a similar name. Tools, then Crawl Cove, tells you which of the two causes applies to your site.

= What happens to the change log if I delete the plugin? =

Deleting the plugin (Plugins → Delete) removes everything it stored, including the change log, so the revert history goes with it. The fixes it applied stay on your site as they are, with one exception: titles and descriptions pushed to a site with no SEO plugin are stored by this plugin, so they go too. The site hardening switches stop applying, and the upload-folder line it added to .htaccess is removed. Deactivating the plugin keeps the log.

== Screenshots ==

1. Tools → Crawl Cove: the detected SEO plugin, Application Passwords and desktop app status, setup steps, and the change log of pushed title, description, link and alt text fixes with one-click revert.
2. Push a fixed meta description from a Crawl Cove finding straight to your WordPress site, with a preview first and one-click undo.

== Changelog ==

= 1.1.0 =
* Feature: titles and meta descriptions also work on a site with no SEO plugin, with undo.
* Fix: an unsupported SEO plugin is named.

= 1.0.10 =
* Fix: links in text that a block keeps in its settings are changed.

= 1.0.9 =
* Fix: button links on Elementor pages with a long text are changed.
* Fix: old http:// links on an https site and links in Enfold buttons are changed.
* Fix: the app is told about shortcodes and Breakdance pages that keep a link.

= 1.0.8 =
* Feature: links in Divi buttons, WPBakery elements and other shortcodes are changed, with undo.
* Fix: the app is told about links and images it cannot change: custom fields (ACF), Beaver Builder, Bricks, theme settings.

= 1.0.7 =
* Feature: Tools → Crawl Cove creates the application password with one button.
* Fix: nine more page caches show a pushed change at once, SiteGround and Cloudflare among them.
* Fix: image alt text inside Elementor text and HTML widgets is changed, with undo.
* Fix: the app is told when Rank Math's setup is unfinished.

= 1.0.0 to 1.0.6 =
* Feature: a link fix for the whole site also reaches footers, widgets and category descriptions.
* Fix: a change is only made when it can be undone.
* Fix: the Revert and Remove key buttons on Tools → Crawl Cove work again.

= 0.1.0 to 0.11.4 =
* GitHub only: adapters for Yoast SEO, Rank Math, SEOPress and AIOSEO; links, image alt text, canonical, robots, social fields and hardening settings; WooCommerce, Polylang and TranslatePress support. The full history is in [CHANGELOG.md](https://github.com/CrawlCove/wordpress-seo-connector/blob/main/CHANGELOG.md).
