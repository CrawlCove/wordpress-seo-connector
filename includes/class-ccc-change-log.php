<?php
/**
 * Change log: every applied fix is recorded with its previous value so any
 * change can be reverted — from the desktop app or the admin page.
 *
 * Stored as a single capped option: this plugin is a low-volume conduit for
 * reviewed fixes, not a bulk editor, so a custom table would be overkill.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applied-change log, capped, with revert support.
 */
class CrawlCove_Change_Log {

	const OPTION     = 'crawlcove_change_log';
	const SEQ_OPTION = 'crawlcove_change_seq';

	/**
	 * Entries kept. A title and a description on one post are two entries,
	 * and the app sends up to CrawlCove_Service::MAX_BATCH changes per request, so
	 * 200 (the cap until 0.10.2) was one medium push: the oldest entries of
	 * that same push were already gone — unrevertable — when it finished.
	 * Worst case at the input caps (512 + 1024 chars per entry) is ~2MB in a
	 * non-autoloaded option that only /apply, /revert and the Tools page
	 * read; typical real titles and descriptions put it well under 500KB.
	 */
	const MAX_ENTRIES = 1000;

	/**
	 * Largest stored log. One site-wide link change can take 50 KB, so 1,000
	 * entries could pass MySQL's max_allowed_packet (4 MB by default in 5.7),
	 * and from then on no change would be logged at all.
	 */
	const MAX_BYTES = 3145728;

	/**
	 * Option row that names the request now writing the log, '' when none is,
	 * and how long, in seconds, a waiting request respects one name: a request
	 * that died while holding the lock can never give it up.
	 */
	const LOCK_OPTION = 'crawlcove_change_lock';
	const LOCK_WAIT   = 10;

	/**
	 * All logged changes, newest first.
	 *
	 * @return array[]
	 */
	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * The logged changes the current user may see, newest first: everything
	 * for an administrator (the Tools page already shows them the full log),
	 * otherwise only entries on targets this user may edit. The log carries
	 * from/to values and the login that made each change, so an Author must
	 * not read another user's history through /changes (review #227).
	 *
	 * @return array[]
	 */
	public static function visible() {
		$log = self::all();
		if ( current_user_can( 'manage_options' ) ) {
			return $log;
		}
		$out = array();
		foreach ( $log as $entry ) {
			if ( self::can_edit_entry( $entry ) ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Find one logged change by id.
	 *
	 * @param int $change_id Change id.
	 * @return array|null
	 */
	public static function find( $change_id ) {
		foreach ( self::all() as $entry ) {
			if ( (int) $entry['id'] === (int) $change_id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Record one applied change and return its entry.
	 *
	 * @param int         $post_id Post the change was applied to.
	 * @param string      $field   'title' or 'description'.
	 * @param string      $from    Previous stored value ('' = was unset).
	 * @param string      $to      New stored value ('' = override removed).
	 * @param string      $source  Who applied it (REST user login).
	 * @param string      $lang    Non-default Polylang language slug, HOME_ID
	 *                             changes only (see CrawlCove_Adapter::
	 *                             supports_language_home()); '' otherwise.
	 * @param string|null $after   What the SEO plugin reads back right after
	 *                             the write, when that differs from $to: a
	 *                             cleared value that falls back (an empty
	 *                             Polylang title reads as the default
	 *                             language's), or a saver that rewrites the
	 *                             text. revert() compares the current value
	 *                             against this. Null = same as $to.
	 * @param string      $seo     Adapter id that stored it; revert() needs the same one.
	 * @return array|WP_Error The stored entry, including its id; see store().
	 */
	public static function record( $post_id, $field, $from, $to, $source, $lang = '', $after = null, $seo = '' ) {
		$fields = array(
			'post_id' => (int) $post_id,
			'lang'    => $lang,
			'field'   => $field,
			'from'    => $from,
			'to'      => $to,
		);
		if ( null !== $after && (string) $after !== (string) $to ) {
			$fields['after'] = (string) $after;
		}
		if ( '' !== $seo ) {
			$fields['seo'] = $seo;
		}

		return self::record_entry( $fields, $source );
	}

	/**
	 * Record a change of another kind (e.g. replace_urls), whose fields the
	 * caller supplies; id, source, time and reverted are added here.
	 *
	 * @param array  $fields Entry fields, including kind, post_id, field, from and to.
	 * @param string $source Who applied it (REST user login).
	 * @return array|WP_Error The stored entry, including its id; see store().
	 */
	public static function record_entry( array $fields, $source ) {
		$lock = self::lock();
		if ( ! $lock ) {
			return self::log_failed();
		}
		$id = (int) get_option( self::SEQ_OPTION, 0 ) + 1;
		update_option( self::SEQ_OPTION, $id, false );

		$entry = array_merge(
			$fields,
			array(
				'id'       => $id,
				'source'   => $source,
				'time'     => time(),
				'reverted' => false,
			)
		);

		$stored = self::store( $entry );
		self::unlock( $lock );
		return $stored;
	}

	/**
	 * Correct a logged change once it has been written: what the SEO plugin
	 * reads back (`after`, see record()), or the `targets` really saved.
	 *
	 * @param int        $change_id Change id.
	 * @param array|null $fields    Fields to set, or null to drop the entry of a change that was not made.
	 */
	public static function amend( $change_id, $fields ) {
		$lock = self::lock();
		$log  = self::all();
		foreach ( $log as $i => $e ) {
			if ( (int) $e['id'] === (int) $change_id ) {
				if ( null === $fields ) {
					unset( $log[ $i ] );
				} else {
					$log[ $i ] = array_merge( $e, $fields );
				}
				update_option( self::OPTION, array_values( $log ), false );
				break;
			}
		}
		self::unlock( $lock );
	}

	/**
	 * Wait for the right to write the log, then forget the copy this request
	 * holds. The log is one option, read once per request: without this, two
	 * pushes at the same time (two people, or the app and the Tools page)
	 * each wrote back their own copy, the other's undo records were gone and
	 * two changes could get the same id.
	 *
	 * The row stays, and an UPDATE of a free row succeeds for one request only.
	 * Adding and deleting it instead, as core's WP_Upgrader::create_lock()
	 * does, made MySQL and MariaDB refuse parallel requests as deadlocks.
	 *
	 * An SEO plugin that keeps many targets in one option has the same
	 * problem, so CrawlCove_Adapter takes this lock for those writes too.
	 *
	 * @param string[] $options Options to read afresh; the log's own by default.
	 * @return string The lock's value, for unlock(); '' if the database refused it.
	 */
	public static function lock( array $options = array( self::OPTION, self::SEQ_OPTION ) ) {
		global $wpdb;
		$mine  = uniqid( '', true );
		$other = '';
		$since = 0;
		$tries = 0;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the options API cannot write "only if free", and a cached answer is the bug this prevents.
			$got = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = ''", $mine, self::LOCK_OPTION ) );
			if ( $got ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
			$holder = false === $got ? null : $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
			if ( null === $holder ) {
				// The first change on this site, or the database said no.
				if ( ++$tries > 5 ) {
					return '';
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '', 'no')", self::LOCK_OPTION ) );
			} elseif ( $holder !== $other ) {
				$other = $holder;
				$since = microtime( true );
			} elseif ( microtime( true ) - $since > self::LOCK_WAIT ) {
				self::unlock( $holder );
			}
			usleep( 20000 );
		}
		// Core keeps autoloaded options, and names known to be missing, in one entry each.
		foreach ( array_merge( $options, array( 'alloptions', 'notoptions' ) ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		return $mine;
	}

	/**
	 * Give up a lock, only if it is still the one named.
	 *
	 * @param string $lock Value from lock().
	 */
	public static function unlock( $lock ) {
		global $wpdb;
		if ( '' !== $lock ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as in lock().
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = '' WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $lock ) );
		}
	}

	/**
	 * The error for a change whose undo record cannot be saved.
	 *
	 * @return WP_Error
	 */
	private static function log_failed() {
		return new WP_Error( 'ccc_log_failed', __( 'WordPress could not save the undo record for this change, so the change was not made.', 'crawl-cove-connector' ), array( 'status' => 500 ) );
	}

	/**
	 * The error for a change or revert the database did not take.
	 *
	 * @return WP_Error
	 */
	public static function write_failed() {
		return new WP_Error( 'ccc_write_failed', __( 'WordPress could not save this to the database, so it was not changed.', 'crawl-cove-connector' ), array( 'status' => 500 ) );
	}

	/**
	 * Save a new entry at the top of the log.
	 *
	 * @param array $entry Entry.
	 * @return array|WP_Error The entry, or an error when the database refused
	 *                        the log: the change must then not stay on the
	 *                        site, because it could never be reverted.
	 */
	private static function store( array $entry ) {
		$log = self::all();
		array_unshift( $log, $entry );
		// One entry over the size cap would push out everybody's history.
		if ( strlen( maybe_serialize( $entry ) ) > self::MAX_BYTES || ! update_option( self::OPTION, self::evict( $log ), false ) ) {
			return self::log_failed();
		}
		return $entry;
	}

	/**
	 * Whether the current user may see and revert an entry: edit rights on
	 * its target, or on every location a URL replace touched.
	 *
	 * @param array $entry Log entry.
	 * @return bool
	 */
	public static function can_edit_entry( array $entry ) {
		if ( isset( $entry['kind'] ) && 'replace_urls' === $entry['kind'] ) {
			return CrawlCove_Url_Replacer::can_edit_entry( $entry );
		}
		if ( isset( $entry['kind'] ) && 'site_setting' === $entry['kind'] ) {
			return current_user_can( 'manage_options' );
		}
		if ( isset( $entry['kind'] ) && 'image_alt' === $entry['kind'] ) {
			return CrawlCove_Image_Alt::can_edit_entry( $entry );
		}
		return isset( $entry['post_id'] ) && CrawlCove_Service::can_edit_target( (int) $entry['post_id'] );
	}

	/**
	 * Bring an over-cap log back to MAX_ENTRIES and MAX_BYTES.
	 *
	 * Already-reverted entries go first (oldest first): their "before" value
	 * is back on the site and nothing further can be done with them, so they
	 * are history, not a safety net. Only if the log is still over the cap
	 * after that are live entries dropped, each time the oldest one of the
	 * user who holds the most (the oldest overall on a tie), so one user
	 * filling the log cannot push out anyone else's revert history. With a
	 * single user that is simply the oldest. The newest entry, the change
	 * being made, always stays. Order (newest first) is preserved throughout.
	 *
	 * @param array $log Log entries, newest first.
	 * @return array The entries that fit, newest first.
	 */
	public static function evict( array $log ) {
		$log = array_values( $log );
		if ( count( $log ) > self::MAX_ENTRIES ) {
			$log = self::trim( $log, array_fill( 0, count( $log ), 1 ), self::MAX_ENTRIES );
		}
		$sizes = array();
		foreach ( $log as $entry ) {
			$sizes[] = strlen( maybe_serialize( $entry ) ) + 16; // Its key in the stored array.
		}
		return array_sum( $sizes ) > self::MAX_BYTES ? self::trim( $log, $sizes, self::MAX_BYTES ) : $log;
	}

	/**
	 * Drop entries, in evict()'s order, until their weights fit the cap.
	 *
	 * @param array $log     Log entries, newest first, keys 0 to n.
	 * @param int[] $weights What each entry counts for, same keys.
	 * @param int   $cap     Most the kept entries may add up to.
	 * @return array Kept entries, newest first, keys 0 to n.
	 */
	private static function trim( array $log, array $weights, $cap ) {
		$excess = array_sum( $weights ) - $cap;
		$held   = array();
		foreach ( array_reverse( array_keys( $log ) ) as $i ) {
			if ( $excess > 0 && $i > 0 && ! empty( $log[ $i ]['reverted'] ) ) {
				$excess -= $weights[ $i ];
				unset( $log[ $i ] );
				continue;
			}
			$who          = isset( $log[ $i ]['source'] ) ? (string) $log[ $i ]['source'] : '';
			$held[ $who ] = ( isset( $held[ $who ] ) ? $held[ $who ] : 0 ) + $weights[ $i ];
		}
		while ( $excess > 0 ) {
			$drop = 0;
			$from = '';
			foreach ( array_reverse( array_keys( $log ) ) as $i ) {
				$who = isset( $log[ $i ]['source'] ) ? (string) $log[ $i ]['source'] : '';
				if ( $i > 0 && ( 0 === $drop || $held[ $who ] > $held[ $from ] ) ) {
					$drop = $i;
					$from = $who;
				}
			}
			if ( 0 === $drop ) {
				break;
			}
			unset( $log[ $drop ] );
			$held[ $from ] -= $weights[ $drop ];
			$excess        -= $weights[ $drop ];
		}
		return array_values( $log );
	}

	/**
	 * Revert one change: write its previous value back through the adapter.
	 *
	 * Only while the field still holds what this change wrote: undoing an
	 * older push after a newer one, or after a hand edit in the SEO plugin,
	 * would otherwise silently overwrite the newer value (review #248). On a
	 * mismatch nothing is written and the error carries the current value;
	 * $force reverts anyway.
	 *
	 * A URL replace (kind replace_urls), a site setting (site_setting) or an
	 * image alt (image_alt) needs no SEO plugin and goes through its own
	 * class's revert() instead.
	 *
	 * @param int                    $change_id Change id.
	 * @param CrawlCove_Adapter|null $adapter   Active SEO adapter to write the reverted value through.
	 * @param bool                   $force     Revert even if the value changed since.
	 * @return true|WP_Error
	 */
	public static function revert( $change_id, $adapter, $force = false ) {
		$entry = self::find( $change_id );
		if ( ! $entry ) {
			return new WP_Error( 'ccc_not_found', __( 'No change with that id.', 'crawl-cove-connector' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $entry['reverted'] ) ) {
			return new WP_Error( 'ccc_already_reverted', __( 'That change has already been reverted.', 'crawl-cove-connector' ), array( 'status' => 409 ) );
		}
		if ( isset( $entry['kind'] ) ) {
			if ( 'site_setting' === $entry['kind'] ) {
				$done = CrawlCove_Site_Settings::revert( $entry, (bool) $force );
			} elseif ( 'image_alt' === $entry['kind'] ) {
				$done = CrawlCove_Image_Alt::revert( $entry, (bool) $force );
			} else {
				$done = CrawlCove_Url_Replacer::revert( $entry, (bool) $force );
			}
			if ( true === $done ) {
				self::mark_reverted( $change_id );
			}
			return $done;
		}
		if ( ! $adapter instanceof CrawlCove_Adapter || ! $adapter->supports_field( $entry['field'] ) ) {
			return self::no_seo_plugin();
		}
		// The homepage (post_id 0) always "exists" — it has no post to check.
		$target_id = (int) $entry['post_id'];
		if ( CrawlCove_Service::HOME_ID !== $target_id ) {
			if ( $target_id < 0 ) {
				$term = get_term( -$target_id );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'ccc_term_gone', __( 'The term this change belongs to no longer exists.', 'crawl-cove-connector' ), array( 'status' => 410 ) );
				}
			} elseif ( ! get_post( $target_id ) ) {
				return new WP_Error( 'ccc_post_gone', __( 'The post this change belongs to no longer exists.', 'crawl-cove-connector' ), array( 'status' => 410 ) );
			}
		}

		// isset(), not array_key_exists(): entries logged before the
		// per-language homepage feature shipped have no 'lang' key at all,
		// and must revert exactly as they always did (the plain/default-
		// language target), not error or misbehave.
		$lang = isset( $entry['lang'] ) ? $entry['lang'] : '';
		// A per-language homepage entry can only go back where it came from.
		// With Polylang gone the Yoast writer silently does nothing, and Rank
		// Math or SEOPress would write the translation over the default
		// language's title. Refused even with force: force overrides a value
		// that drifted, not a target that no longer exists.
		if ( '' !== $lang && ! ( $adapter->supports_language_home() && function_exists( 'pll_languages_list' ) && in_array( $lang, (array) pll_languages_list(), true ) ) ) {
			return new WP_Error( 'ccc_language_unavailable', __( 'That change was made for a language this site no longer serves through a supported SEO plugin, so it cannot be reverted from here.', 'crawl-cove-connector' ), array( 'status' => 409 ) );
		}
		// The old value may hold another SEO plugin's template code, such as
		// %%title%%, which this one would print as it is. Entries from before
		// 1.1.0 do not say, but none of them came from the built-in one.
		$seo = isset( $entry['seo'] ) ? $entry['seo'] : '';
		if ( '' === $seo ? 'builtin' === $adapter->id : $seo !== $adapter->id ) {
			return self::other_seo_plugin();
		}
		$current = self::current_value( $entry, $adapter );
		if ( ! $force ) {
			$expected = isset( $entry['after'] ) ? (string) $entry['after'] : (string) $entry['to'];
			if ( $expected !== $current ) {
				return new WP_Error(
					'ccc_value_changed',
					__( 'The value has changed since this change was made, so reverting it would overwrite the newer value. Nothing was written.', 'crawl-cove-connector' ),
					array(
						'status'   => 409,
						'current'  => $current,
						'expected' => $expected,
					)
				);
			}
		}
		$adapter->set_value( (int) $entry['post_id'], $entry['field'], $entry['from'], $lang );
		$now = self::current_value( $entry, $adapter );
		if ( $now === $current && ! $adapter->reads_as( (int) $entry['post_id'], $entry['field'], (string) $entry['from'], $now, $lang ) ) {
			return self::write_failed();
		}
		// Same cache invalidation apply() runs after a real write: without
		// this a revert silently leaves stale cached HTML exactly like an
		// un-invalidated apply would. See CrawlCove_Service::invalidate_caches_for().
		CrawlCove_Service::invalidate_caches_for( (int) $entry['post_id'] );
		self::mark_reverted( $change_id );

		return true;
	}

	/**
	 * Nothing on this site can store the value: another SEO plugin is in
	 * charge, or a canonical, robots or social value needs one.
	 *
	 * @return WP_Error
	 */
	public static function no_seo_plugin() {
		$other = CrawlCove_Adapter::unsupported_plugin();
		return new WP_Error(
			'ccc_no_seo_plugin',
			'' === $other
				? __( 'This field needs Yoast SEO, Rank Math, SEOPress or AIOSEO, and none of them is active.', 'crawl-cove-connector' )
				/* translators: %s: name of an SEO plugin, such as "Slim SEO" */
				: sprintf( __( '%s is active and this plugin cannot write to it. Supported: Yoast SEO, Rank Math, SEOPress and AIOSEO.', 'crawl-cove-connector' ), $other ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The change was saved in an SEO plugin this site no longer uses.
	 *
	 * @return WP_Error
	 */
	public static function other_seo_plugin() {
		return new WP_Error( 'ccc_seo_plugin_changed', __( 'This site used another SEO plugin when that change was made, so it cannot be reverted here. Nothing was written.', 'crawl-cove-connector' ), array( 'status' => 409 ) );
	}

	/**
	 * Flag one entry as reverted.
	 *
	 * @param int $change_id Change id.
	 */
	private static function mark_reverted( $change_id ) {
		self::amend( $change_id, array( 'reverted' => true ) );
	}

	/**
	 * The value a logged change's field holds right now.
	 *
	 * @param array             $entry   Log entry.
	 * @param CrawlCove_Adapter $adapter Active SEO adapter.
	 * @return string
	 */
	public static function current_value( array $entry, CrawlCove_Adapter $adapter ) {
		$lang = isset( $entry['lang'] ) ? $entry['lang'] : '';
		return (string) $adapter->get_value( (int) $entry['post_id'], $entry['field'], $lang );
	}

	/**
	 * For each live entry that a later live change on the same target, field
	 * and language has overwritten, the id of the next such change. Reverting
	 * the later one first makes the earlier one revertable again, so
	 * reverted entries never supersede.
	 *
	 * @param array[] $log Log entries, newest first (all()).
	 * @return int[] Superseded entry id => id of the change that superseded it.
	 */
	public static function superseded( array $log ) {
		$newer = array();
		$out   = array();
		foreach ( $log as $entry ) {
			// A URL replace has no single field to supersede (its own revert
			// checks every location it touched). A site setting is one
			// switch, keyed by its name like a field; an alt change is keyed
			// by its page and image, since a later push to the same pair
			// rewrites the very alt and bytes the earlier revert checks.
			$kind = isset( $entry['kind'] ) ? $entry['kind'] : '';
			if ( ! empty( $entry['reverted'] ) || ! in_array( $kind, array( '', 'site_setting', 'image_alt' ), true ) ) {
				continue;
			}
			$key = (int) $entry['post_id'] . '|' . $entry['field'] . '|' . ( isset( $entry['lang'] ) ? $entry['lang'] : '' );
			if ( 'image_alt' === $kind ) {
				$key .= ! empty( $entry['attachment'] ) ? 'a' . (int) $entry['attachment'] : 's' . ( isset( $entry['src'] ) ? $entry['src'] : '' );
			}
			// Each SEO plugin has its own value. Entries from before 1.1.0 do not
			// name theirs; only the built-in one is ruled out.
			$seo  = isset( $entry['seo'] ) ? $entry['seo'] : '';
			$same = $key . '|' . ( '' === $seo ? '*' : $seo );
			if ( isset( $newer[ $same ] ) ) {
				$out[ (int) $entry['id'] ] = $newer[ $same ];
			}
			$newer[ $key . '|' . $seo ] = (int) $entry['id'];
			if ( 'builtin' !== $seo ) {
				$newer[ $key . '|*' ] = (int) $entry['id'];
			}
		}
		return $out;
	}
}
