<?php
/**
 * Admin page (Tools → Crawl Cove): connection status, setup instructions,
 * and the change log with one-click revert.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page controller: Tools → Crawl Cove.
 */
class CrawlCove_Admin {

	/**
	 * Where the "get the desktop app" step on the Tools page sends people.
	 *
	 * The utm_* parameters are plain, user-visible query parameters on a
	 * link the site owner chooses to click — not a request this plugin makes,
	 * not a beacon, no identifier of the site or user is carried. They only
	 * let crawlcove.com count how many of its visitors arrived from an
	 * installed copy of this plugin rather than from a search engine.
	 */
	const APP_URL = 'https://crawlcove.com/download?utm_source=wordpress-plugin&utm_medium=referral&utm_campaign=connector-admin';

	/**
	 * Change-log rows per Tools page. Each row costs a post (or term) lookup
	 * for its link and title; with CrawlCove_Change_Log::MAX_ENTRIES at 1,000 an
	 * unpaginated table would be a thousand of them on one admin request.
	 */
	const PER_PAGE = 100;

	/**
	 * Hook the admin menu and the revert form handler.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_crawlcove_revert', array( __CLASS__, 'handle_revert' ) );
		add_action( 'admin_post_crawlcove_indexnow_remove', array( __CLASS__, 'handle_indexnow_remove' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRAWLCOVE_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * A timestamp in the site's own date and time format (Settings → General),
	 * so the Status row and the change log read the same way and the way the
	 * rest of the admin does.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function when( $timestamp ) {
		return implode( ' ', self::when_parts( $timestamp ) );
	}

	/**
	 * The same timestamp as [date, time], for the change log, which prints
	 * them on two lines so a long date format ("November 19, 2026") never
	 * breaks in the middle of the date.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string[] Date, then time.
	 */
	public static function when_parts( $timestamp ) {
		$date = trim( (string) get_option( 'date_format', '' ) );
		$time = trim( (string) get_option( 'time_format', '' ) );
		return array(
			(string) wp_date( '' !== $date ? $date : 'j M Y', (int) $timestamp ),
			(string) wp_date( '' !== $time ? $time : 'H:i', (int) $timestamp ),
		);
	}

	/**
	 * A "Settings" link on the Plugins screen row, pointing at Tools → Crawl
	 * Cove. Without it, the row offers only Deactivate and a new user has to
	 * find the setup steps in the Tools menu on their own (stranger walk,
	 * 19 Nov 2026).
	 *
	 * @param string[] $links Action links WordPress already shows for the row.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'tools.php?page=crawl-cove-connector' ) ),
				esc_html__( 'Settings', 'crawl-cove-connector' )
			)
		);
		return $links;
	}

	/**
	 * Register the Tools → Crawl Cove submenu page.
	 */
	public static function menu() {
		add_management_page(
			__( 'Crawl Cove Connector', 'crawl-cove-connector' ),
			__( 'Crawl Cove', 'crawl-cove-connector' ),
			'manage_options',
			'crawl-cove-connector',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Admin-post.php handler for the per-row "Revert" button.
	 */
	public static function handle_revert() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'crawl-cove-connector' ) );
		}
		$change_id = isset( $_POST['change_id'] ) ? (int) $_POST['change_id'] : 0;
		check_admin_referer( 'crawlcove_revert_' . $change_id );
		$paged = isset( $_POST['paged'] ) ? max( 1, (int) $_POST['paged'] ) : 1;
		$force = ! empty( $_POST['force'] );

		$adapter = CrawlCove_Adapter::detect();
		$notice  = 'error';
		$entry   = CrawlCove_Change_Log::find( $change_id );
		$done    = ( $adapter || ( $entry && isset( $entry['kind'] ) ) ) ? CrawlCove_Change_Log::revert( $change_id, $adapter, $force ) : null;
		if ( true === $done ) {
			$notice = 'reverted';
		} elseif ( is_wp_error( $done ) && 'ccc_value_changed' === $done->get_error_code() ) {
			$notice = 'changed';
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'crawlcove_why'    => is_wp_error( $done ) ? $done->get_error_code() : false,
					'page'             => 'crawl-cove-connector',
					'crawlcove_notice' => $notice,
					'change_id'        => $change_id,
					'paged'            => $paged,
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Why a revert was refused, for the notice.
	 *
	 * @param string $code Error code from CrawlCove_Change_Log::revert().
	 * @return string '' for a code with nothing useful to add.
	 */
	public static function why( $code ) {
		switch ( $code ) {
			case 'ccc_write_failed':
				return CrawlCove_Change_Log::write_failed()->get_error_message();
			case 'ccc_already_reverted':
				return __( 'That change has already been reverted.', 'crawl-cove-connector' );
			case 'ccc_post_gone':
				return __( 'The post this change belongs to no longer exists.', 'crawl-cove-connector' );
			case 'ccc_term_gone':
				return __( 'The term this change belongs to no longer exists.', 'crawl-cove-connector' );
			case 'ccc_no_seo_plugin':
				return CrawlCove_Change_Log::no_seo_plugin()->get_error_message();
			case 'ccc_seo_plugin_changed':
				return CrawlCove_Change_Log::other_seo_plugin()->get_error_message();
			case 'ccc_language_unavailable':
				return __( 'That change was made for a language this site no longer serves through a supported SEO plugin, so it cannot be reverted from here.', 'crawl-cove-connector' );
			case 'ccc_content_changed':
				return __( 'The page has been edited since this change, so the old alt text cannot be put back into it safely. Nothing was written.', 'crawl-cove-connector' );
		}
		return '';
	}

	/**
	 * Admin-post.php handler for the IndexNow row's "Remove" button: stop
	 * serving the key file without needing the desktop app.
	 */
	public static function handle_indexnow_remove() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'crawl-cove-connector' ) );
		}
		check_admin_referer( 'crawlcove_indexnow_remove' );
		$done = CrawlCove_IndexNow::remove();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'crawl-cove-connector',
					'crawlcove_notice' => is_wp_error( $done ) ? 'error' : 'indexnow_removed',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Print a change log row's post: its title linked to the editor, or its
	 * id when this user cannot edit it (or it is gone).
	 *
	 * @param int $post_id Post id.
	 */
	private static function post_link( $post_id ) {
		$edit = get_edit_post_link( $post_id );
		if ( $edit ) {
			echo '<a href="' . esc_url( $edit ) . '">' . esc_html( get_the_title( $post_id ) ) . '</a>';
		} else {
			echo '#' . (int) $post_id;
		}
	}

	/**
	 * The change log's Field column in words. Entries store the API key
	 * (og_title, disable_xmlrpc); the readme names them, so the log does too.
	 * An unknown key is shown as stored.
	 *
	 * @param string $field Stored field key.
	 * @return string
	 */
	public static function field_label( $field ) {
		$labels = array(
			'title'               => __( 'Title', 'crawl-cove-connector' ),
			'description'         => __( 'Meta description', 'crawl-cove-connector' ),
			'canonical'           => __( 'Canonical URL', 'crawl-cove-connector' ),
			'robots_index'        => __( 'Index or noindex', 'crawl-cove-connector' ),
			'og_title'            => __( 'Open Graph title', 'crawl-cove-connector' ),
			'og_description'      => __( 'Open Graph description', 'crawl-cove-connector' ),
			'og_image'            => __( 'Open Graph image', 'crawl-cove-connector' ),
			'twitter_title'       => __( 'Twitter title', 'crawl-cove-connector' ),
			'twitter_description' => __( 'Twitter description', 'crawl-cove-connector' ),
			'links'               => __( 'Link', 'crawl-cove-connector' ),
			'alt'                 => __( 'Image alt text', 'crawl-cove-connector' ),
			'disable_xmlrpc'      => __( 'XML-RPC off', 'crawl-cove-connector' ),
			'hide_generator'      => __( 'WordPress version hidden', 'crawl-cove-connector' ),
			'security_headers'    => __( 'Security headers', 'crawl-cove-connector' ),
			'uploads_no_index'    => __( 'No upload folder listing', 'crawl-cove-connector' ),
		);
		return isset( $labels[ $field ] ) ? $labels[ $field ] : (string) $field;
	}

	/**
	 * The change log's After column. A link entry that only stripped
	 * nofollow stores the same URL as from and to, so it says what changed.
	 *
	 * @param array $e Change log entry.
	 * @return string
	 */
	public static function after_text( array $e ) {
		if ( ! empty( $e['unlink'] ) ) {
			return __( '(link removed)', 'crawl-cove-connector' );
		}
		$to = isset( $e['to'] ) ? (string) $e['to'] : '';
		if ( ! empty( $e['rel_strip'] ) ) {
			if ( isset( $e['from'] ) && $to === (string) $e['from'] ) {
				return __( '(nofollow removed)', 'crawl-cove-connector' );
			}
			/* translators: %s: the URL the links now point to */
			return sprintf( __( '%s (nofollow removed)', 'crawl-cove-connector' ), $to );
		}
		return '' === $to ? '—' : $to;
	}

	/**
	 * The Revert anyway button text. An empty old value gets words, not a
	 * quoted dash.
	 *
	 * @param string $from The value the revert would restore.
	 * @return string
	 */
	public static function revert_anyway_label( $from ) {
		if ( '' === (string) $from ) {
			return __( 'Revert anyway (leaves it empty)', 'crawl-cove-connector' );
		}
		/* translators: %s: the value the revert would restore */
		return sprintf( __( 'Revert anyway to "%s"', 'crawl-cove-connector' ), $from );
	}

	/**
	 * The notice for a revert refused because the value changed since the
	 * push. A value emptied since then is said in words.
	 *
	 * @param string $field Stored field key (title, description, alt, og_title...).
	 * @param string $now   The value as it is now.
	 * @return string
	 */
	public static function changed_notice( $field, $now ) {
		$now = (string) $now;
		if ( '' === $now ) {
			if ( 'title' === $field ) {
				return __( 'Not reverted: this title has been emptied since that push. Reverting would fill it in again.', 'crawl-cove-connector' );
			}
			if ( 'description' === $field ) {
				return __( 'Not reverted: this description has been emptied since that push. Reverting would fill it in again.', 'crawl-cove-connector' );
			}
			if ( 'alt' === $field ) {
				return __( 'Not reverted: this image\'s alt text has been emptied since that push. Reverting would fill it in again.', 'crawl-cove-connector' );
			}
			/* translators: %s: field name, such as "Open Graph title" */
			return sprintf( __( 'Not reverted: this %s has been emptied since that push. Reverting would fill it in again.', 'crawl-cove-connector' ), self::field_label( $field ) );
		}
		if ( 'title' === $field ) {
			/* translators: %s: the title currently stored in the SEO plugin */
			return sprintf( __( 'Not reverted: this title has changed since that push and now reads "%s". Reverting would overwrite it.', 'crawl-cove-connector' ), $now );
		}
		if ( 'description' === $field ) {
			/* translators: %s: the description currently stored in the SEO plugin */
			return sprintf( __( 'Not reverted: this description has changed since that push and now reads "%s". Reverting would overwrite it.', 'crawl-cove-connector' ), $now );
		}
		if ( 'alt' === $field ) {
			/* translators: %s: the image's alt text as it is now */
			return sprintf( __( 'Not reverted: this image\'s alt text has changed since that push and now reads "%s". Reverting would overwrite it.', 'crawl-cove-connector' ), $now );
		}
		/* translators: 1: field name, such as "Open Graph title"; 2: the value currently stored in the SEO plugin */
		return sprintf( __( 'Not reverted: this %1$s has changed since that push and now reads "%2$s". Reverting would overwrite it.', 'crawl-cove-connector' ), self::field_label( $field ), $now );
	}

	/**
	 * Render the Tools → Crawl Cove page: status, setup steps, change log.
	 */
	public static function render() {
		$adapter  = CrawlCove_Adapter::detect();
		$log      = CrawlCove_Change_Log::all();
		$conn     = CrawlCove_Connection::last();
		$indexnow = CrawlCove_IndexNow::get_key();
		// Read-only display flags from our own redirect / pagination links
		// (handle_revert() already nonce-checked the action that set the
		// notice); nothing here changes state.
		$notice = isset( $_GET['crawlcove_notice'] ) ? sanitize_key( wp_unslash( $_GET['crawlcove_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$why    = isset( $_GET['crawlcove_why'] ) ? sanitize_key( wp_unslash( $_GET['crawlcove_why'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$failed = isset( $_GET['change_id'] ) ? CrawlCove_Change_Log::find( (int) $_GET['change_id'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$superseded = CrawlCove_Change_Log::superseded( $log );

		$total = count( $log );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged = min( $paged, $pages );
		$rows  = array_slice( $log, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE );

		// One query for every post on this page instead of one per row.
		$post_ids = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['post_id'] > 0 && ! isset( $row['kind'] ) ) {
				$post_ids[] = (int) $row['post_id'];
			}
		}
		if ( $post_ids ) {
			_prime_post_caches( array_unique( $post_ids ), false, false );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Crawl Cove Connector', 'crawl-cove-connector' ); ?></h1>

			<?php if ( 'indexnow_removed' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'IndexNow key removed. The key file is no longer served.', 'crawl-cove-connector' ); ?></p></div>
			<?php elseif ( 'reverted' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Change reverted.', 'crawl-cove-connector' ); ?></p></div>
			<?php elseif ( 'changed' === $notice && $failed && isset( $failed['kind'] ) && 'replace_urls' === $failed['kind'] && empty( $failed['reverted'] ) && ! CrawlCove_Url_Replacer::can_force( $failed ) ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Not reverted: the content holding these links has been edited since that change, and a removed link or nofollow, or a link that already pointed at the new URL, cannot be put back safely. Nothing was written.', 'crawl-cove-connector' ); ?></p>
				</div>
			<?php elseif ( 'changed' === $notice && $failed && isset( $failed['kind'] ) && 'replace_urls' === $failed['kind'] && empty( $failed['reverted'] ) ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Not reverted: the content holding these links has been edited since that change. Reverting anyway changes the new URL back to the old one wherever it now appears.', 'crawl-cove-connector' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 8px">
						<input type="hidden" name="action" value="crawlcove_revert" />
						<input type="hidden" name="change_id" value="<?php echo (int) $failed['id']; ?>" />
						<input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
						<input type="hidden" name="force" value="1" />
						<?php wp_nonce_field( 'crawlcove_revert_' . (int) $failed['id'] ); ?>
						<button type="submit" class="button button-small"><?php esc_html_e( 'Revert anyway', 'crawl-cove-connector' ); ?></button>
					</form>
				</div>
			<?php elseif ( 'changed' === $notice && $failed && isset( $failed['kind'] ) && 'image_alt' === $failed['kind'] && empty( $failed['reverted'] ) && 'page' === CrawlCove_Image_Alt::conflict( $failed ) ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Not reverted: the page showing this image has been edited since that push, so its old alt text cannot be put back into it safely. Nothing was written.', 'crawl-cove-connector' ); ?></p>
				</div>
			<?php elseif ( 'changed' === $notice && $failed && isset( $failed['kind'] ) && 'image_alt' === $failed['kind'] && empty( $failed['reverted'] ) ) : ?>
				<div class="notice notice-warning">
					<p>
					<?php echo esc_html( self::changed_notice( 'alt', (string) get_post_meta( (int) $failed['attachment'], CrawlCove_Image_Alt::META_KEY, true ) ) ); ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 8px">
						<input type="hidden" name="action" value="crawlcove_revert" />
						<input type="hidden" name="change_id" value="<?php echo (int) $failed['id']; ?>" />
						<input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
						<input type="hidden" name="force" value="1" />
						<?php wp_nonce_field( 'crawlcove_revert_' . (int) $failed['id'] ); ?>
						<button type="submit" class="button button-small">
						<?php echo esc_html( self::revert_anyway_label( $failed['from'] ) ); ?>
						</button>
					</form>
				</div>
			<?php elseif ( 'changed' === $notice && $failed && $adapter && ! isset( $failed['kind'] ) && empty( $failed['reverted'] ) ) : ?>
				<?php $now = CrawlCove_Change_Log::current_value( $failed, $adapter ); ?>
				<div class="notice notice-warning">
					<p>
					<?php echo esc_html( self::changed_notice( $failed['field'], $now ) ); ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 8px">
						<input type="hidden" name="action" value="crawlcove_revert" />
						<input type="hidden" name="change_id" value="<?php echo (int) $failed['id']; ?>" />
						<input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
						<input type="hidden" name="force" value="1" />
						<?php wp_nonce_field( 'crawlcove_revert_' . (int) $failed['id'] ); ?>
						<button type="submit" class="button button-small">
						<?php echo esc_html( self::revert_anyway_label( $failed['from'] ) ); ?>
						</button>
					</form>
				</div>
			<?php elseif ( 'error' === $notice || 'changed' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( trim( __( 'Could not revert that change.', 'crawl-cove-connector' ) . ' ' . self::why( $why ) ) ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'crawl-cove-connector' ); ?></h2>
			<table class="widefat striped" style="max-width:700px">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'SEO plugin detected', 'crawl-cove-connector' ); ?></td>
						<td>
							<?php if ( $adapter && 'builtin' === $adapter->id ) : ?>
								<strong><?php esc_html_e( 'None', 'crawl-cove-connector' ); ?></strong>
								<?php esc_html_e( '(this plugin adds the titles and descriptions you push to your pages itself, so keep it active; canonical, index and social fields need Yoast SEO, Rank Math, SEOPress or AIOSEO)', 'crawl-cove-connector' ); ?>
							<?php elseif ( $adapter ) : ?>
								<strong><?php echo esc_html( $adapter->label() ); ?></strong>
								<?php echo esc_html( $adapter->plugin_version ? ' v' . $adapter->plugin_version : '' ); ?>
								<?php $problem = $adapter->problem(); ?>
								<?php if ( $problem ) : ?>
									<br>
									<?php echo esc_html( $problem->get_error_message() ); ?>
								<?php endif; ?>
							<?php else : ?>
								<strong><?php echo esc_html( CrawlCove_Adapter::unsupported_plugin() ); ?></strong>
								<?php esc_html_e( '(not supported: titles, descriptions, canonical, index and social fields need Yoast SEO, Rank Math, SEOPress or AIOSEO; link, image alt text and site hardening fixes work without one)', 'crawl-cove-connector' ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Application Passwords', 'crawl-cove-connector' ); ?></td>
						<td>
							<?php if ( CrawlCove_App_Passwords::available() ) : ?>
								<strong><?php esc_html_e( 'On', 'crawl-cove-connector' ); ?></strong>
							<?php else : ?>
								<strong><?php esc_html_e( 'Off', 'crawl-cove-connector' ); ?></strong>
								<?php if ( CrawlCove_App_Passwords::off_by_filter() ) : ?>
									<?php esc_html_e( 'The desktop app cannot log in until they are on. WordPress itself allows them on this site, so a plugin or theme has switched them off.', 'crawl-cove-connector' ); ?>
									<br>
									<?php esc_html_e( 'Wordfence does this by default: untick Firewall, All Firewall Options, Disable WordPress application passwords, then save. On another security plugin, look for a setting with a similar name.', 'crawl-cove-connector' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'The desktop app cannot log in until they are on. WordPress only enables Application Passwords when the site is served over HTTPS (is_ssl()) or WP_ENVIRONMENT_TYPE is local.', 'crawl-cove-connector' ); ?>
									<br>
									<?php esc_html_e( 'If a proxy or load balancer terminates HTTPS in front of WordPress, tell it so in wp-config.php:', 'crawl-cove-connector' ); ?>
									<code>if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) &amp;&amp; 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) { $_SERVER['HTTPS'] = 'on'; }</code>
									<br>
									<?php esc_html_e( 'Last resort for a trusted local or staging site:', 'crawl-cove-connector' ); ?>
									<code>add_filter( 'wp_is_application_passwords_available', '__return_true' );</code>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'REST endpoint', 'crawl-cove-connector' ); ?></td>
						<td><code><?php echo esc_html( rest_url( CrawlCove_Rest::NS ) ); ?></code></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Desktop app', 'crawl-cove-connector' ); ?></td>
						<td>
							<?php if ( $conn ) : ?>
								<?php
								printf(
									/* translators: 1: date and time, 2: WordPress username */
									esc_html__( 'Last connected %1$s by %2$s', 'crawl-cove-connector' ),
									'<strong>' . esc_html( self::when( $conn['time'] ) ) . '</strong>',
									'<strong>' . esc_html( $conn['user'] ) . '</strong>'
								);
								?>
							<?php else : ?>
								<strong><?php esc_html_e( 'Not connected yet.', 'crawl-cove-connector' ); ?></strong>
								<?php esc_html_e( 'Nothing has called the REST API. Follow the steps below.', 'crawl-cove-connector' ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( '' !== $indexnow ) : ?>
						<tr>
							<td><?php esc_html_e( 'IndexNow key', 'crawl-cove-connector' ); ?></td>
							<td>
								<?php
								printf(
									/* translators: %s: URL of the IndexNow key file */
									esc_html__( 'Served at %s, so the desktop app can ask Bing and other IndexNow search engines to recrawl a page once its fix is verified. This plugin contacts no one itself.', 'crawl-cove-connector' ),
									'<a href="' . esc_url( CrawlCove_IndexNow::key_location( $indexnow ) ) . '"><code>' . esc_html( CrawlCove_IndexNow::key_location( $indexnow ) ) . '</code></a>'
								);
								?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:6px">
									<input type="hidden" name="action" value="crawlcove_indexnow_remove">
									<?php wp_nonce_field( 'crawlcove_indexnow_remove' ); ?>
									<button type="submit" class="button"><?php esc_html_e( 'Remove the key', 'crawl-cove-connector' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Connect the Crawl Cove desktop app', 'crawl-cove-connector' ); ?></h2>
			<ol style="max-width:700px">
				<li>
				<?php
					printf(
						/* translators: %s: link to the Crawl Cove download page */
						wp_kses( __( 'Install the <a href="%s">Crawl Cove desktop app</a> on your computer, if you have not already. It is the crawler that finds the problems (titles and descriptions, links, image alt text, canonical, indexing and social tags); this plugin only applies the fixes you approve there. The app has a Free plan for crawling. Pushing fixes to WordPress needs a paid Crawl Cove plan or the free trial.', 'crawl-cove-connector' ), array( 'a' => array( 'href' => array() ) ) ),
						esc_url( self::APP_URL )
					);
				?>
				</li>
				<li>
				<?php if ( CrawlCove_App_Passwords::available() ) : ?>
					<?php esc_html_e( 'Create an application password for the app. WordPress asks you to approve it, then shows the password once: copy it.', 'crawl-cove-connector' ); ?>
					<br>
					<?php // WordPress's own screen for this, since 5.6. A new tab, as step 3 is needed next to it. ?>
					<a class="button" style="margin:6px 0" target="_blank" rel="noopener" href="<?php echo esc_url( admin_url( 'authorize-application.php?app_name=Crawl+Cove' ) ); ?>"><?php esc_html_e( 'Create the password (opens in a new tab)', 'crawl-cove-connector' ); ?></a>
				<?php else : ?>
					<?php esc_html_e( 'Switch Application Passwords on first: see the table above. Then come back here to create one for the app.', 'crawl-cove-connector' ); ?>
				<?php endif; ?>
				</li>
				<li>
					<?php esc_html_e( 'In Crawl Cove, open the project for this site (a client on Studio and Agency), then Connections, and fill in the WordPress card with that password and:', 'crawl-cove-connector' ); ?>
					<br>
					<?php esc_html_e( 'Site URL:', 'crawl-cove-connector' ); ?> <code><?php echo esc_html( home_url( '/' ) ); ?></code>
					<br>
					<?php esc_html_e( 'Username:', 'crawl-cove-connector' ); ?> <code><?php echo esc_html( wp_get_current_user()->user_login ); ?></code>
				</li>
				<li><?php esc_html_e( 'Crawl, review the suggested fixes, and push the approved ones. Every push lands in the log below and can be reverted.', 'crawl-cove-connector' ); ?></li>
			</ol>

			<h2><?php esc_html_e( 'Change log', 'crawl-cove-connector' ); ?></h2>
			<?php if ( count( $log ) >= CrawlCove_Change_Log::MAX_ENTRIES ) : ?>
				<p>
				<?php
					printf(
						/* translators: %s: number of entries the change log keeps */
						esc_html__( 'The log keeps the most recent %s changes. It is full, so each new push drops the oldest entries (already-reverted ones first); dropped entries can no longer be reverted from here.', 'crawl-cove-connector' ),
						esc_html( number_format_i18n( CrawlCove_Change_Log::MAX_ENTRIES ) )
					);
				?>
				</p>
			<?php endif; ?>
			<?php if ( ! $log ) : ?>
				<p><?php esc_html_e( 'No changes pushed yet.', 'crawl-cove-connector' ); ?></p>
			<?php else : ?>
				<?php if ( $pages > 1 ) : ?>
					<p class="tablenav-pages" style="margin:0 0 8px">
						<?php
						printf(
							/* translators: 1: first row number shown, 2: last row number shown, 3: total number of logged changes */
							esc_html__( 'Showing changes %1$s to %2$s of %3$s.', 'crawl-cove-connector' ),
							esc_html( number_format_i18n( ( $paged - 1 ) * self::PER_PAGE + 1 ) ),
							esc_html( number_format_i18n( ( $paged - 1 ) * self::PER_PAGE + count( $rows ) ) ),
							esc_html( number_format_i18n( $total ) )
						);
						?>
						<span class="pagination-links" style="margin-left:8px">
						<?php
						echo wp_kses_post(
							paginate_links(
								array(
									'base'    => add_query_arg( 'paged', '%#%', admin_url( 'tools.php?page=crawl-cove-connector' ) ),
									'format'  => '',
									'current' => $paged,
									'total'   => $pages,
									'type'    => 'plain',
								)
							)
						);
						?>
						</span>
					</p>
				<?php endif; ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'crawl-cove-connector' ); ?></th>
							<th><?php esc_html_e( 'Post', 'crawl-cove-connector' ); ?></th>
							<th><?php esc_html_e( 'Field', 'crawl-cove-connector' ); ?></th>
							<th><?php esc_html_e( 'Before', 'crawl-cove-connector' ); ?></th>
							<th><?php esc_html_e( 'After', 'crawl-cove-connector' ); ?></th>
							<th><?php esc_html_e( 'By', 'crawl-cove-connector' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $rows as $e ) : ?>
						<tr>
							<?php $crawlcove_when = self::when_parts( (int) $e['time'] ); ?>
							<td><span style="white-space:nowrap"><?php echo esc_html( $crawlcove_when[0] ); ?></span><br><?php echo esc_html( $crawlcove_when[1] ); ?></td>
							<td>
								<?php if ( isset( $e['kind'] ) && 'site_setting' === $e['kind'] ) : ?>
									<?php esc_html_e( 'Site setting', 'crawl-cove-connector' ); ?>
								<?php elseif ( isset( $e['kind'] ) && 'image_alt' === $e['kind'] ) : ?>
									<?php if ( (int) $e['post_id'] > 0 ) : ?>
										<?php self::post_link( (int) $e['post_id'] ); ?><br>
									<?php endif; ?>
									<?php echo esc_html( isset( $e['src'] ) ? wp_basename( $e['src'] ) : '' ); ?>
								<?php elseif ( isset( $e['kind'] ) && 'page' === ( isset( $e['scope'] ) ? $e['scope'] : '' ) && (int) $e['post_id'] > 0 ) : ?>
									<?php self::post_link( (int) $e['post_id'] ); ?>
								<?php elseif ( isset( $e['kind'] ) ) : ?>
									<?php
									$crawlcove_places = isset( $e['targets'] ) && is_array( $e['targets'] ) ? count( $e['targets'] ) : 0;
									/* translators: %d: number of posts, Elementor layouts and menu items the change edited */
									echo esc_html( sprintf( _n( 'Links in %d place', 'Links in %d places', $crawlcove_places, 'crawl-cove-connector' ), $crawlcove_places ) );
									?>
								<?php elseif ( CrawlCove_Service::HOME_ID === (int) $e['post_id'] ) : ?>
									<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Homepage', 'crawl-cove-connector' ); ?></a>
								<?php elseif ( (int) $e['post_id'] < 0 ) : ?>
									<?php
									$term      = get_term( - (int) $e['post_id'] );
									$term_edit = ( $term && ! is_wp_error( $term ) ) ? get_edit_term_link( $term ) : '';
									?>
									<?php if ( $term && ! is_wp_error( $term ) && $term_edit ) : ?>
										<a href="<?php echo esc_url( $term_edit ); ?>"><?php echo esc_html( $term->name ); ?></a>
									<?php elseif ( $term && ! is_wp_error( $term ) ) : ?>
										<?php echo esc_html( $term->name ); ?>
									<?php else : ?>
										#<?php echo (int) $e['post_id']; ?>
									<?php endif; ?>
								<?php else : ?>
									<?php self::post_link( (int) $e['post_id'] ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( self::field_label( $e['field'] ) ); ?></td>
							<td><?php echo esc_html( '' === $e['from'] ? '—' : $e['from'] ); ?></td>
							<td><?php echo esc_html( self::after_text( $e ) ); ?></td>
							<td><?php echo esc_html( $e['source'] ); ?></td>
							<td>
								<?php if ( isset( $superseded[ (int) $e['id'] ] ) ) : ?>
									<em><?php esc_html_e( 'replaced by a later change', 'crawl-cove-connector' ); ?></em>
								<?php elseif ( empty( $e['reverted'] ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="crawlcove_revert" />
										<input type="hidden" name="change_id" value="<?php echo (int) $e['id']; ?>" />
										<input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
										<?php wp_nonce_field( 'crawlcove_revert_' . (int) $e['id'] ); ?>
										<button type="submit" class="button button-small"><?php esc_html_e( 'Revert', 'crawl-cove-connector' ); ?></button>
									</form>
								<?php else : ?>
									<em><?php esc_html_e( 'reverted', 'crawl-cove-connector' ); ?></em>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
