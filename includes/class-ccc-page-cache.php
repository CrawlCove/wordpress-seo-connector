<?php
/**
 * Page-cache purges for what this plugin writes.
 *
 * Changes never re-save the post (see CrawlCove_Service::invalidate_caches_for()),
 * and most caches purge only on save_post or transition_post_status, so each
 * one's own purge is called here. Checked against each plugin's source on
 * 30 Dec 2026: only WP Super Cache, WP Rocket and Pantheon's plugin act on
 * core's clean_post_cache. WP Engine's plugin is not public; its call is the
 * one WP Rocket and Hummingbird make, with a post id to purge one page.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-post and whole-site purges, each a no-op without its cache.
 */
class CrawlCove_Page_Cache {

	/**
	 * Posts Cloudflare is told about at the end of the request.
	 *
	 * @var int[]
	 */
	private static $cloudflare = array();

	/**
	 * Purge one post's page.
	 *
	 * @param int $post_id Post id (> 0).
	 */
	public static function purge_post( $post_id ) {
		clean_post_cache( $post_id ); // WP Super Cache, WP Rocket, Pantheon.
		self::each(
			array(
				function () use ( $post_id ) {
					// W3 Total Cache.
					if ( function_exists( 'w3tc_flush_post' ) ) {
						w3tc_flush_post( $post_id );
					}
				},
				function () use ( $post_id ) {
					// SiteGround.
					if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
						sg_cachepress_purge_cache( get_permalink( $post_id ) );
					}
				},
				function () use ( $post_id ) {
					// WP Engine.
					if ( is_callable( array( 'WpeCommon', 'purge_varnish_cache' ) ) ) {
						\WpeCommon::purge_varnish_cache( $post_id );
					}
				},
				function () use ( $post_id ) {
					// Kinsta.
					$kinsta = self::kinsta();
					if ( is_callable( array( $kinsta, 'initiate_purge' ) ) ) {
						$kinsta->initiate_purge( $post_id );
					}
				},
				function () use ( $post_id ) {
					// WP-Optimize.
					if ( is_callable( array( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) ) {
						\WPO_Page_Cache::delete_single_post_cache( $post_id );
					}
				},
				function () use ( $post_id ) {
					// Nginx Helper.
					$nginx = isset( $GLOBALS['nginx_purger'] ) ? $GLOBALS['nginx_purger'] : null;
					if ( is_callable( array( $nginx, 'purge_post' ) ) ) {
						$nginx->purge_post( $post_id );
					}
				},
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Each cache's own purge hook.
				function () use ( $post_id ) {
					do_action( 'litespeed_purge_post', $post_id );
				},
				function () use ( $post_id ) {
					// WP Fastest Cache (comment id, post id).
					do_action( 'wpfc_clear_post_cache_by_id', false, $post_id );
				},
				function () use ( $post_id ) {
					// Breeze (Cloudways).
					do_action( 'purge_post_cache', $post_id );
				},
				function () use ( $post_id ) {
					// Cache Enabler.
					do_action( 'cache_enabler_clear_page_cache_by_post', $post_id );
				},
				function () use ( $post_id ) {
					// Hummingbird.
					do_action( 'wphb_clear_page_cache', $post_id );
				},
				// phpcs:enable
			)
		);
		// Several calls to Cloudflare's API per purge, so one purge for the
		// whole request instead of one per post.
		if ( self::cloudflare() ) {
			if ( ! self::$cloudflare ) {
				add_action( 'shutdown', array( __CLASS__, 'purge_cloudflare' ) );
			}
			self::$cloudflare[ $post_id ] = $post_id;
		}
	}

	/**
	 * Tell Cloudflare's plugin about every post changed in this request.
	 */
	public static function purge_cloudflare() {
		$ids              = array_values( self::$cloudflare );
		self::$cloudflare = array();
		self::each(
			array(
				function () use ( $ids ) {
					$cloudflare = self::cloudflare();
					if ( $ids && $cloudflare ) {
						$cloudflare->purgeCacheByRelevantURLs( $ids );
					}
				},
			)
		);
	}

	/**
	 * Purge the whole site: the homepage, an archive or a shared place changed.
	 */
	public static function purge_all() {
		self::each(
			array(
				function () {
					// WP Super Cache.
					if ( function_exists( 'wp_cache_clear_cache' ) ) {
						wp_cache_clear_cache();
					}
				},
				function () {
					// W3 Total Cache.
					if ( function_exists( 'w3tc_flush_all' ) ) {
						w3tc_flush_all();
					}
				},
				function () {
					// WP Rocket.
					if ( function_exists( 'rocket_clean_domain' ) ) {
						rocket_clean_domain();
					}
				},
				function () {
					// SiteGround.
					if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
						sg_cachepress_purge_everything();
					}
				},
				function () {
					// WP Engine.
					if ( is_callable( array( 'WpeCommon', 'purge_varnish_cache' ) ) ) {
						\WpeCommon::purge_varnish_cache();
					}
				},
				function () {
					// Kinsta.
					$kinsta = self::kinsta();
					if ( is_callable( array( $kinsta, 'purge_complete_caches' ) ) ) {
						$kinsta->purge_complete_caches();
					}
				},
				function () {
					// WP-Optimize.
					if ( is_callable( array( 'WPO_Page_Cache', 'instance' ) ) ) {
						\WPO_Page_Cache::instance()->purge();
					}
				},
				function () {
					// Cloudflare.
					$cloudflare = self::cloudflare();
					if ( $cloudflare ) {
						$cloudflare->purgeCacheEverything();
					}
				},
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Each cache's own purge hook.
				function () {
					// WP Fastest Cache.
					do_action( 'wpfc_clear_all_cache' );
				},
				function () {
					do_action( 'litespeed_purge_all' );
				},
				function () {
					// Breeze (Cloudways).
					do_action( 'breeze_clear_all_cache' );
				},
				function () {
					// Cache Enabler.
					do_action( 'cache_enabler_clear_site_cache' );
				},
				function () {
					// Hummingbird.
					do_action( 'wphb_clear_page_cache' );
				},
				function () {
					// Nginx Helper.
					do_action( 'rt_nginx_helper_purge_all' );
				},
				// phpcs:enable
			)
		);
	}

	/**
	 * Run every purge. The change is already saved, so a cache plugin that
	 * throws must not turn the reply into an error or stop the others.
	 *
	 * @param callable[] $purges Purges.
	 */
	private static function each( array $purges ) {
		foreach ( $purges as $purge ) {
			try {
				$purge();
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * The purger of Kinsta's must-use plugin.
	 *
	 * @return object|null
	 */
	private static function kinsta() {
		$plugin = isset( $GLOBALS['kinsta_muplugin'] ) ? $GLOBALS['kinsta_muplugin'] : null;
		return is_object( $plugin ) && isset( $plugin->kinsta_cache_purge ) ? $plugin->kinsta_cache_purge : null;
	}

	/**
	 * The hooks object of Cloudflare's plugin, which purges only when its
	 * page caching (APO) is on.
	 *
	 * @return object|null
	 */
	private static function cloudflare() {
		$hooks = isset( $GLOBALS['cloudflareHooks'] ) ? $GLOBALS['cloudflareHooks'] : null;
		return is_callable( array( $hooks, 'purgeCacheByRelevantURLs' ) ) && is_callable( array( $hooks, 'purgeCacheEverything' ) ) ? $hooks : null;
	}
}
