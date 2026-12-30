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
 * Some of these wait for the host's or Cloudflare's answer, and a batch can
 * touch one page 50 times, so they run once, after the last change. That is
 * still before the reply: LiteSpeed purges with a response header, and the app
 * reads the page again as soon as it has the reply.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-post and whole-site purges, each a no-op without its cache.
 */
class CrawlCove_Page_Cache {

	/**
	 * A site-wide link change can touch more pages than this; the whole site
	 * is purged then. No other request changes more: 50 images with their pages.
	 */
	const MAX_POSTS = 100;

	/**
	 * Posts to purge.
	 *
	 * @var int[]
	 */
	private static $posts = array();

	/**
	 * Whether to purge the whole site instead.
	 *
	 * @var bool
	 */
	private static $all = false;

	/**
	 * A post's page changed.
	 *
	 * @param int $post_id Post id (> 0).
	 */
	public static function purge_post( $post_id ) {
		clean_post_cache( $post_id ); // The object cache, WP Super Cache, WP Rocket, Pantheon.
		self::schedule();
		self::$posts[ $post_id ] = (int) $post_id;
	}

	/**
	 * The homepage, an archive or a place shown on many pages changed.
	 */
	public static function purge_all() {
		self::schedule();
		self::$all = true;
	}

	/**
	 * Run flush() once the changes are done; on shutdown for an undo in
	 * wp-admin and for WP-CLI, before WordPress sends its output (priority 1).
	 */
	private static function schedule() {
		if ( ! self::$posts && ! self::$all ) {
			add_filter( 'rest_post_dispatch', array( __CLASS__, 'flush' ) );
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 0 );
		}
	}

	/**
	 * Run the purges this request asked for.
	 *
	 * @param mixed $response What rest_post_dispatch filters.
	 * @return mixed The same.
	 */
	public static function flush( $response = null ) {
		$posts       = array_values( self::$posts );
		$all         = self::$all;
		self::$posts = array();
		self::$all   = false;
		if ( $posts ) {
			CrawlCove_Adapter::finish_yoast_posts( $posts );
		}
		if ( $all || count( $posts ) > self::MAX_POSTS ) {
			self::flush_site();
			return $response;
		}
		foreach ( $posts as $post_id ) {
			self::flush_post( $post_id );
		}
		self::each(
			array(
				function () use ( $posts ) {
					// Several API calls per purge, so all posts in one.
					$cloudflare = self::cloudflare();
					if ( $posts && $cloudflare ) {
						$cloudflare->purgeCacheByRelevantURLs( $posts );
					}
				},
			)
		);
		return $response;
	}

	/**
	 * Purge one post's page.
	 *
	 * @param int $post_id Post id.
	 */
	private static function flush_post( $post_id ) {
		self::each(
			array(
				function () use ( $post_id ) {
					// W3 Total Cache.
					if ( function_exists( 'w3tc_flush_post' ) ) {
						w3tc_flush_post( $post_id );
					}
				},
				function () use ( $post_id ) {
					// WP Rocket purges a post on clean_post_cache only once per
					// request, so not after the last of several changes.
					$url = get_permalink( $post_id );
					if ( ! function_exists( 'rocket_clean_files' ) || ! function_exists( 'rocket_clean_home' ) ) {
						return;
					}
					if ( self::is_home( $url ) ) {
						rocket_clean_home(); // The other call would delete every page's file under this address.
					} else {
						rocket_clean_files( $url );
					}
				},
				function () use ( $post_id ) {
					// SiteGround.
					$url = get_permalink( $post_id );
					$sg  = array( 'SiteGround_Optimizer\\Supercacher\\Supercacher', 'get_instance' );
					if ( self::is_home( $url ) && is_callable( $sg ) ) {
						// The call below would clear every page under the homepage's address.
						call_user_func( $sg )->purge_index_cache();
					} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
						sg_cachepress_purge_cache( $url );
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
	}

	/**
	 * Purge the whole site.
	 */
	private static function flush_site() {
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
					if ( is_multisite() && is_callable( array( 'WPO_Page_Cache', 'delete_cache_by_url' ) ) ) {
						\WPO_Page_Cache::delete_cache_by_url( home_url( '/' ), true ); // purge() empties the whole network's.
					} elseif ( is_callable( array( 'WPO_Page_Cache', 'instance' ) ) ) {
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
	 * Whether this is the address of the homepage (a static front page's).
	 *
	 * @param string $url Page URL.
	 * @return bool
	 */
	private static function is_home( $url ) {
		return untrailingslashit( $url ) === untrailingslashit( home_url() );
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
