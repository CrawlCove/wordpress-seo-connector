<?php
/**
 * REST API: namespace crawlcove/v1.
 *
 * Authentication is WordPress core's own (Application Passwords over HTTPS is
 * what the desktop app uses). Every route additionally requires edit_posts,
 * and apply/revert re-check edit_post per post.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for the crawlcove/v1 namespace.
 */
class CrawlCove_Rest {

	const NS = 'crawlcove/v1';

	/**
	 * Register all nine REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
			)
		);

		register_rest_route(
			self::NS,
			'/resolve',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'resolve' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'urls' => array(
						'required' => true,
						'type'     => 'array',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'apply' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'changes' => array(
						'required' => true,
						'type'     => 'array',
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/replace-urls',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'replace_urls' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'changes' => array(
						'required' => true,
						'type'     => 'array',
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/image-alt',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'image_alt' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'changes' => array(
						'required' => true,
						'type'     => 'array',
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/site-settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'site_settings' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'settings' => array(
						'required' => true,
						'type'     => 'object',
					),
					'dry_run'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/indexnow-key',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'indexnow_key' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'indexnow_key' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'key' => array(
							'required' => true,
							'type'     => 'string',
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'indexnow_key' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/changes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'changes' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
			)
		);

		register_rest_route(
			self::NS,
			'/revert',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'revert' ),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'args'                => array(
					'change_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
					'force'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Permission callback shared by every route: the base requirement to use
	 * the API at all. apply()/revert() re-check edit_post per post on top.
	 *
	 * @param WP_REST_Request|null $request Current request.
	 * @return bool|WP_Error A 401 that names the cause when nobody is signed
	 *                       in, see CrawlCove_App_Passwords::guard().
	 */
	public static function can_use( $request = null ) {
		$guard = CrawlCove_App_Passwords::guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		// Only an authorised call reaches here, so the Tools page's
		// "last connected" row can never be moved by an anonymous request.
		$route = $request instanceof WP_REST_Request ? $request->get_route() : '';
		CrawlCove_Connection::touch( wp_get_current_user()->user_login, $route, time() );
		return true;
	}

	/**
	 * GET /status — plugin/site/detected-adapter info, no side effects.
	 *
	 * @return WP_REST_Response
	 */
	public static function status() {
		$adapter = CrawlCove_Adapter::detect();
		$problem = $adapter ? $adapter->problem() : null;
		return rest_ensure_response(
			array(
				'plugin_version' => CRAWLCOVE_VERSION,
				'wp_version'     => get_bloginfo( 'version' ),
				'site_url'       => home_url(),
				'seo_plugin'     => $adapter ? $adapter->id : 'none',
				'seo_version'    => $adapter ? $adapter->plugin_version : '',
				'can_apply'      => (bool) $adapter,
				'seo_problem'    => $problem ? array(
					'code'    => $problem->get_error_code(),
					'message' => $problem->get_error_message(),
				) : null,
				'capabilities'   => self::capabilities( $adapter ),
				'site_settings'  => CrawlCove_Site_Settings::get(),
			)
		);
	}

	/**
	 * The fix kinds this install can apply, so the desktop app offers only
	 * those. title and description need a supported SEO plugin; replace_urls,
	 * site_settings, image_alt and indexnow work on any site.
	 *
	 * @param CrawlCove_Adapter|null $adapter Detected SEO adapter.
	 * @return string[]
	 */
	public static function capabilities( $adapter ) {
		$caps   = $adapter ? array( 'title', 'description', 'canonical', 'robots', 'social' ) : array();
		$caps[] = 'replace_urls';
		$caps[] = 'site_settings';
		$caps[] = 'image_alt';
		$caps[] = 'indexnow';
		return $caps;
	}

	/**
	 * POST /resolve — map up to 100 URLs to post ids and their current SEO values.
	 *
	 * @param WP_REST_Request $request Request with a 'urls' array param.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function resolve( $request ) {
		$adapter = self::require_adapter();
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}

		$urls = $request->get_param( 'urls' );
		if ( ! is_array( $urls ) || ! $urls ) {
			return new WP_Error( 'ccc_bad_request', __( 'urls must be a non-empty array.', 'crawl-cove-connector' ), array( 'status' => 400 ) );
		}
		if ( count( $urls ) > 100 ) {
			return new WP_Error( 'ccc_batch_too_big', __( 'At most 100 urls per request.', 'crawl-cove-connector' ), array( 'status' => 400 ) );
		}

		$out = array();
		foreach ( $urls as $url ) {
			$url     = is_string( $url ) ? esc_url_raw( $url ) : '';
			$post_id = CrawlCove_Service::resolve_url( $url, $lang );
			if ( is_wp_error( $post_id ) ) {
				$out[] = array(
					'url'     => $url,
					'ok'      => false,
					'error'   => $post_id->get_error_code(),
					'message' => $post_id->get_error_message(),
				);
				continue;
			}
			$out[] = array_merge(
				array(
					'url' => $url,
					'ok'  => true,
				),
				CrawlCove_Service::describe( $post_id, $adapter, $lang )
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * POST /apply — write up to 50 title/description changes, dry-run or real.
	 *
	 * @param WP_REST_Request $request Request with 'changes' array and optional 'dry_run' bool.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function apply( $request ) {
		$adapter = self::require_adapter();
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}

		$user    = wp_get_current_user();
		$results = CrawlCove_Service::apply(
			$request->get_param( 'changes' ),
			(bool) $request->get_param( 'dry_run' ),
			$adapter,
			$user ? $user->user_login : 'unknown'
		);
		return is_wp_error( $results ) ? $results : rest_ensure_response( $results );
	}

	/**
	 * POST /replace-urls: repoint, unlink or un-nofollow links to one URL in a
	 * page or across the site. Needs no SEO plugin.
	 *
	 * @param WP_REST_Request $request Request with 'changes' array and optional 'dry_run' bool.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function replace_urls( $request ) {
		$user    = wp_get_current_user();
		$results = CrawlCove_Url_Replacer::run(
			$request->get_param( 'changes' ),
			(bool) $request->get_param( 'dry_run' ),
			$user ? $user->user_login : 'unknown'
		);
		return is_wp_error( $results ) ? $results : rest_ensure_response( $results );
	}

	/**
	 * POST /image-alt: set alt text on the media library image and on its
	 * <img> tags in the page that shows it. Needs no SEO plugin.
	 *
	 * @param WP_REST_Request $request Request with 'changes' array and optional 'dry_run' bool.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function image_alt( $request ) {
		$user    = wp_get_current_user();
		$results = CrawlCove_Image_Alt::run(
			$request->get_param( 'changes' ),
			(bool) $request->get_param( 'dry_run' ),
			$user ? $user->user_login : 'unknown'
		);
		return is_wp_error( $results ) ? $results : rest_ensure_response( $results );
	}

	/**
	 * POST /site-settings: switch the hardening settings on or off.
	 * Administrators only.
	 *
	 * @param WP_REST_Request $request Request with a 'settings' object and optional 'dry_run' bool.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function site_settings( $request ) {
		$user   = wp_get_current_user();
		$result = CrawlCove_Site_Settings::run(
			$request->get_param( 'settings' ),
			(bool) $request->get_param( 'dry_run' ),
			$user ? $user->user_login : 'unknown'
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * GET, POST or DELETE /indexnow-key: read, set or remove the IndexNow key
	 * the site serves at /<key>.txt. Setting and removing need an administrator.
	 *
	 * @param WP_REST_Request $request Request; POST carries a 'key' string.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function indexnow_key( $request ) {
		switch ( $request->get_method() ) {
			case 'POST':
				$result = CrawlCove_IndexNow::store( $request->get_param( 'key' ) );
				break;
			case 'DELETE':
				$result = CrawlCove_IndexNow::remove();
				break;
			default:
				$result = CrawlCove_IndexNow::read();
		}
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * GET /changes — the change log entries this user may see, newest first.
	 *
	 * @return WP_REST_Response
	 */
	public static function changes() {
		return rest_ensure_response( CrawlCove_Change_Log::visible() );
	}

	/**
	 * POST /revert — write a logged change's previous value back. Refused
	 * with ccc_value_changed if the field no longer holds the change's value,
	 * unless 'force' is true.
	 *
	 * @param WP_REST_Request $request Request with a 'change_id' integer param and an optional 'force' boolean.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function revert( $request ) {
		$change_id = (int) $request->get_param( 'change_id' );
		$entry     = CrawlCove_Change_Log::find( $change_id );
		// A URL replace needs no SEO plugin, so only other kinds require one.
		$adapter = ( $entry && isset( $entry['kind'] ) ) ? null : self::require_adapter();
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		if ( $entry && ! CrawlCove_Change_Log::can_edit_entry( $entry ) ) {
			return new WP_Error( 'ccc_forbidden', __( 'This user may not edit that target.', 'crawl-cove-connector' ), array( 'status' => 403 ) );
		}

		$done = CrawlCove_Change_Log::revert( $change_id, $adapter, (bool) $request->get_param( 'force' ) );
		return is_wp_error( $done ) ? $done : rest_ensure_response(
			array(
				'ok'        => true,
				'change_id' => $change_id,
			)
		);
	}

	/**
	 * The active SEO adapter, or a WP_Error if no supported SEO plugin is active.
	 *
	 * @return CrawlCove_Adapter|WP_Error
	 */
	private static function require_adapter() {
		$adapter = CrawlCove_Adapter::detect();
		if ( ! $adapter ) {
			return new WP_Error(
				'ccc_no_seo_plugin',
				__( 'No supported SEO plugin is active (Yoast SEO, Rank Math, SEOPress or AIOSEO), so there is nothing to write to.', 'crawl-cove-connector' ),
				array( 'status' => 409 )
			);
		}
		return $adapter;
	}
}
