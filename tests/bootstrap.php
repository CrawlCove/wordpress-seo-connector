<?php
/**
 * Test bootstrap: minimal WordPress stubs backed by globals, then the plugin
 * classes under test. The REST controller and admin page are exercised
 * against a real WordPress in the pre-release integration smoke, not here.
 */

define( 'ABSPATH', '/tmp/wp/' );

function cc_reset_wp() {
	$GLOBALS['cc_meta']    = array(); // post_id => key => value
	$GLOBALS['cc_options'] = array();
	$GLOBALS['cc_posts']   = array(); // post_id => ['title' => ..., 'url' => ...]
	$GLOBALS['cc_urls']    = array(); // url => post_id
	$GLOBALS['cc_deny']    = array(); // post_ids current user may NOT edit
	$GLOBALS['cc_deny_read'] = array(); // post_ids current user may NOT read (read_post)
	$GLOBALS['cc_purged']  = array(); // clean_post_cache calls
	$GLOBALS['cc_resaved'] = array(); // wp_update_post calls (must stay empty)
	$GLOBALS['cc_failed_writes'] = array(); // post ids $wpdb->update() fails for
	$GLOBALS['cc_db_writes'] = array(); // post ids whose post_content $wpdb->update() wrote
	$GLOBALS['cc_actions'] = array(); // do_action() calls (tag name only)
	$GLOBALS['cc_hooks']   = array(); // add_action() registrations: tag => callbacks
	$GLOBALS['cc_yoast_term_rebuilds'] = array(); // Yoast term watcher build_indexable() calls
	$GLOBALS['cc_home']    = 'https://example.com';
	$GLOBALS['is_apache']  = false;
	unset( $GLOBALS['cc_refused_option'], $GLOBALS['cc_refused_meta'], $GLOBALS['cc_lock_holder_finishes'], $GLOBALS['cc_deadlocks'] );
	$GLOBALS['cc_attachments'] = array(); // attachment_url_to_postid() stub: url => id
	$GLOBALS['cc_aioseo']  = array(); // post_id => ['title' => ..., 'description' => ...]
	$GLOBALS['cc_deny_manage_options'] = false;
	$GLOBALS['cc_logged_in']     = true;  // is_user_logged_in() stub
	$GLOBALS['cc_app_passwords'] = true;  // wp_is_application_passwords_available() stub
	$GLOBALS['cc_app_passwords_supported'] = true; // wp_is_application_passwords_supported() stub (HTTPS or local)
	$GLOBALS['cc_terms']            = array(); // term_id => ['taxonomy' => ..., 'name' => ..., 'link' => ...]
	$GLOBALS['cc_term_urls']        = array(); // url => term_id (CrawlCove_Term_Resolver::resolve_pretty_permalink() stub)
	$GLOBALS['cc_term_plain_urls']  = array(); // url => term_id (CrawlCove_Term_Resolver::resolve_plain_query_vars() stub)
	$GLOBALS['cc_term_meta']        = array(); // term_id => key => value
	$GLOBALS['cc_deny_terms']       = array(); // term_ids current user may NOT edit
	$GLOBALS['cc_taxonomy_public']  = array(); // taxonomy => bool (get_taxonomy() stub; default true)
	$GLOBALS['cc_pll_languages']    = array(); // active Polylang language slugs; empty = Polylang not active
	$GLOBALS['cc_pll_default_lang'] = ''; // pll_default_language() stub
	$GLOBALS['cc_pll_strings']      = array(); // lang slug => original string => translation (PLL_MO stub's persisted store)
	$GLOBALS['shortcode_tags']      = array(); // registered shortcode tag => callback (core's global)
}

/**
 * Test helper: activate the Polylang stubs with the given active language
 * slugs and default language — mirrors calling PLL()->model->add_language()
 * + update_default_lang() on a real install. Leaving this uncalled (the
 * cc_reset_wp() default) means pll_languages_list() is empty and every
 * function_exists( 'pll_languages_list' ) gate in the plugin behaves exactly
 * as if Polylang were not installed.
 */
function cc_enable_polylang( $languages, $default_lang ) {
	$GLOBALS['cc_pll_languages']    = $languages;
	$GLOBALS['cc_pll_default_lang'] = $default_lang;
}

/**
 * Test helper: activate the TranslatePress stub with the given default
 * language and non-default-language => URL-slug map — mirrors saving
 * `trp_settings` via `TRP_Settings::sanitize_settings()` on a real install.
 * Leaving this uncalled (the cc_reset_wp() default, no `trp_settings`
 * option) means CrawlCove_Service::strip_translatepress_language_prefix()
 * returns every URL unchanged, same as a real site with TranslatePress not
 * installed or not yet configured.
 */
function cc_enable_translatepress( $default_lang, $url_slugs ) {
	$GLOBALS['cc_options']['trp_settings'] = array(
		'default-language' => $default_lang,
		'url-slugs'         => $url_slugs,
	);
}
cc_reset_wp();

// Real TranslatePress always defines this class when active; CCC only ever
// calls class_exists() on it, never instantiates it, so an empty stub is
// enough. Defined unconditionally (unlike the pll_* function stubs, which
// gate Polylang-active behaviour via their own globals) because the
// actually-meaningful gate is the `trp_settings` option above, not the
// class's mere existence — matching a real site, where TranslatePress being
// installed but never configured behaves the same as not installed at all.
class TRP_Translate_Press {}

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

function __( $text, $domain = null ) { return $text; }

function get_post_meta( $post_id, $key, $single = false ) {
	return isset( $GLOBALS['cc_meta'][ $post_id ][ $key ] ) ? $GLOBALS['cc_meta'][ $post_id ][ $key ] : '';
}
function update_post_meta( $post_id, $key, $value ) {
	if ( ! empty( $GLOBALS['cc_refused_meta'] ) ) {
		return false; // As core does when the database refuses the value.
	}
	$GLOBALS['cc_meta'][ $post_id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value; // Core unslashes.
	return true;
}
function delete_post_meta( $post_id, $key ) {
	if ( ! empty( $GLOBALS['cc_refused_meta'] ) ) {
		return false;
	}
	unset( $GLOBALS['cc_meta'][ $post_id ][ $key ] );
	return true;
}

function maybe_serialize( $data ) { return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; }
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['cc_options'] ) ? $GLOBALS['cc_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	if ( isset( $GLOBALS['cc_refused_option'] ) && $GLOBALS['cc_refused_option'] === $name ) {
		return false; // As core does when wpdb or the database refuses the value.
	}
	$GLOBALS['cc_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	if ( isset( $GLOBALS['cc_refused_option'] ) && $GLOBALS['cc_refused_option'] === $name ) {
		return false;
	}
	$existed = array_key_exists( $name, $GLOBALS['cc_options'] );
	unset( $GLOBALS['cc_options'][ $name ] );
	return $existed;
}
/** Stub: records tag => callback in $GLOBALS['cc_hooks'] (nothing runs). */
function add_action( $tag, $callback, $priority = 10 ) {
	$GLOBALS['cc_hooks'][ $tag ][] = $callback;
	return true;
}

/** Stub: filters are recorded like actions (nothing runs). */
function add_filter( $tag, $callback, $priority = 10 ) {
	return add_action( $tag, $callback, $priority );
}
function wp_date( $format, $timestamp = null ) { return gmdate( $format, (int) $timestamp ); }
function plugin_basename( $file ) { return 'crawl-cove-connector/' . basename( $file ); } // The installed folder, whatever the checkout is called.
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
function esc_html__( $text, $domain = null ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
if ( ! defined( 'CRAWLCOVE_PLUGIN_FILE' ) ) {
	define( 'CRAWLCOVE_PLUGIN_FILE', dirname( __DIR__ ) . '/crawl-cove-connector.php' );
}

function get_post( $post_id ) {
	if ( ! isset( $GLOBALS['cc_posts'][ $post_id ] ) ) {
		return null;
	}
	$content = isset( $GLOBALS['cc_posts'][ $post_id ]['content'] ) ? $GLOBALS['cc_posts'][ $post_id ]['content'] : '';
	return (object) array( 'ID' => $post_id, 'post_content' => $content, 'post_status' => 'publish' );
}
function metadata_exists( $type, $post_id, $key ) {
	return isset( $GLOBALS['cc_meta'][ $post_id ] ) && array_key_exists( $key, $GLOBALS['cc_meta'][ $post_id ] );
}
function wp_slash( $value ) { return addslashes( $value ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
/** Stub: url => attachment id, from $GLOBALS['cc_attachments']. */
function attachment_url_to_postid( $url ) {
	return isset( $GLOBALS['cc_attachments'][ $url ] ) ? $GLOBALS['cc_attachments'][ $url ] : 0;
}
function esc_url_raw( $url ) { return preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', $url ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_list_pluck( $list, $field ) { return array_map( function ( $row ) use ( $field ) { return $row[ $field ]; }, $list ); }
function wp_cache_delete( $key, $group = '' ) { return true; } // The option stubs have no cache.
function get_template() { return $GLOBALS['cc_options']['template'] ?? 'test-theme'; }
function get_theme_mods() { return get_option( 'theme_mods_test-theme' ); }
function is_serialized( $data ) { return is_string( $data ) && 1 === preg_match( '/^(N;|[abdisOC]:.*[;}])$/s', $data ); }

/** Stub $wpdb: the post_content write CrawlCove_Url_Replacer makes, and the change log's lock row. */
class CC_Test_Wpdb {
	public $posts   = 'wp_posts';
	public $options = 'wp_options';
	public $postmeta = 'wp_postmeta';
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	/** Searches find nothing here; shared-places-checks.sh runs them for real. */
	public function get_col( $query ) { return array(); }
	public function get_results( $query ) { return array(); }
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	public function query( $query ) {
		list( $sql, $args ) = $query;
		$name = CrawlCove_Change_Log::LOCK_OPTION;
		if ( isset( $GLOBALS['cc_refused_option'] ) && $GLOBALS['cc_refused_option'] === $name ) {
			return false;
		}
		if ( ! empty( $GLOBALS['cc_deadlocks'] ) ) {
			--$GLOBALS['cc_deadlocks'];
			return false;
		}
		$held = $GLOBALS['cc_options'][ $name ] ?? null;
		if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) {
			$GLOBALS['cc_options'][ $name ] = (string) $held;
			return null === $held ? 1 : 0;
		}
		$take = $args[1] === $name; // lock() has the new value first, unlock() the name.
		if ( $held !== ( $take ? '' : $args[1] ) ) {
			return 0;
		}
		$GLOBALS['cc_options'][ $name ] = $take ? $args[0] : '';
		return 1;
	}
	/** Reads the lock's holder, who then finishes: set cc_lock_holder_finishes to what that request still writes. */
	public function get_var( $query ) {
		$name  = $query[1][0];
		$value = $GLOBALS['cc_options'][ $name ] ?? null;
		if ( ! empty( $GLOBALS['cc_lock_holder_finishes'] ) ) {
			call_user_func( $GLOBALS['cc_lock_holder_finishes'] );
			$GLOBALS['cc_options'][ $name ] = '';
			unset( $GLOBALS['cc_lock_holder_finishes'] );
		}
		return $value;
	}
	public function update( $table, $data, $where ) {
		if ( in_array( $where['ID'], $GLOBALS['cc_failed_writes'], true ) ) {
			return false; // As core does when the database refuses the text.
		}
		// MySQL's usual collations ignore case.
		if ( strtolower( $GLOBALS['cc_posts'][ $where['ID'] ]['content'] ?? '' ) !== strtolower( $where['post_content'] ) ) {
			return 0; // Edited since it was read.
		}
		$GLOBALS['cc_posts'][ $where['ID'] ]['content'] = $data['post_content'];
		$GLOBALS['cc_db_writes'][] = $where['ID'];
		return 1;
	}
}
$GLOBALS['wpdb'] = new CC_Test_Wpdb();
/** Stub: core's bundled Requests encoder, for the one test domain. */
class CC_Test_Idna {
	public static function encode( $host ) { return str_replace( 'müller', 'xn--mller-kva', $host ); }
}
class_alias( 'CC_Test_Idna', 'WpOrg\Requests\IdnaEncoder' );
function get_post_type( $post_id ) {
	return isset( $GLOBALS['cc_posts'][ $post_id ]['type'] ) ? $GLOBALS['cc_posts'][ $post_id ]['type'] : 'post';
}
/** Stub: only core's internal types used in tests are non-viewable. */
function is_post_type_viewable( $post_type ) {
	return ! in_array( $post_type, array( 'user_request', 'wp_block', 'revision' ), true );
}
function get_post_status( $post_id ) { return isset( $GLOBALS['cc_posts'][ $post_id ] ) ? 'publish' : false; }
function get_taxonomies( $args = array() ) { return array(); }
function is_registered_sidebar( $id ) { return true; }
function get_the_title( $post_id ) {
	return isset( $GLOBALS['cc_posts'][ $post_id ]['title'] ) ? $GLOBALS['cc_posts'][ $post_id ]['title'] : '';
}
function get_permalink( $post_id ) {
	return isset( $GLOBALS['cc_posts'][ $post_id ]['url'] ) ? $GLOBALS['cc_posts'][ $post_id ]['url'] : '';
}
function wp_update_post( $args ) {
	$GLOBALS['cc_resaved'][] = $args['ID'];
	return $args['ID'];
}
function clean_post_cache( $post_id ) {
	$GLOBALS['cc_purged'][] = $post_id;
}

function home_url( $path = '' ) { return rtrim( $GLOBALS['cc_home'], '/' ) . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function untrailingslashit( $str ) { return rtrim( (string) $str, '/' ); }
function url_to_postid( $url ) {
	return isset( $GLOBALS['cc_urls'][ $url ] ) ? $GLOBALS['cc_urls'][ $url ] : 0;
}

function current_user_can( $cap, $post_id = null ) {
	if ( 'edit_post' === $cap ) {
		return ! in_array( (int) $post_id, $GLOBALS['cc_deny'], true );
	}
	if ( 'read_post' === $cap ) {
		return ! in_array( (int) $post_id, $GLOBALS['cc_deny_read'], true );
	}
	if ( 'edit_term' === $cap ) {
		return ! in_array( (int) $post_id, $GLOBALS['cc_deny_terms'], true );
	}
	if ( 'manage_options' === $cap ) {
		return empty( $GLOBALS['cc_deny_manage_options'] );
	}
	return true;
}

function is_user_logged_in() { return ! empty( $GLOBALS['cc_logged_in'] ); }
function wp_is_application_passwords_supported() { return ! empty( $GLOBALS['cc_app_passwords_supported'] ); }
function wp_is_application_passwords_available() { return ! empty( $GLOBALS['cc_app_passwords'] ); }

// Mirrors core _sanitize_text_fields(), octet removal included, so a call
// site that reaches for sanitize_text_field() on SEO text sees the same
// %category% -> tegory% damage here that it does on a real site.
function sanitize_text_field( $str ) {
	$filtered = wp_check_invalid_utf8( (string) $str );
	if ( false !== strpos( $filtered, '<' ) ) {
		$filtered = wp_strip_all_tags( wp_pre_kses_less_than( $filtered ), false );
		$filtered = str_replace( "<\n", "&lt;\n", $filtered );
	}
	$filtered = trim( preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
	$found    = false;
	while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
		$filtered = str_replace( $match[0], '', $filtered );
		$found    = true;
	}
	return $found ? trim( preg_replace( '/ +/', ' ', $filtered ) ) : $filtered;
}

function wp_check_invalid_utf8( $str ) {
	return ( '' === $str || preg_match( '/^./su', $str ) ) ? $str : '';
}

// Core: a "<" that cannot open a tag becomes &lt; so strip_tags keeps it.
function wp_pre_kses_less_than( $text ) {
	return preg_replace_callback(
		'%<[^>]*?((?=<)|>|$)%',
		function ( $m ) {
			return false === strpos( $m[0], '>' ) ? htmlspecialchars( $m[0] ) : $m[0];
		},
		$text
	);
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	$text = strip_tags( $text );
	if ( $remove_breaks ) {
		$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
	}
	return trim( $text );
}

// Core's get_shortcode_regex() (wp-includes/shortcodes.php), verbatim apart
// from the filter-free tag list.
function get_shortcode_regex( $tagnames = null ) {
	if ( empty( $tagnames ) ) {
		$tagnames = array_keys( $GLOBALS['shortcode_tags'] );
	}
	$tagregexp = implode( '|', array_map( 'preg_quote', $tagnames ) );
	return '\\[(\\[?)(' . $tagregexp . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
}
function apply_filters( $tag, $value ) { return $value; }
function is_multisite() { return false; }
function delete_post_meta_by_key( $key ) {
	foreach ( array_keys( $GLOBALS['cc_meta'] ) as $id ) {
		unset( $GLOBALS['cc_meta'][ $id ][ $key ] );
	}
	return true;
}
function do_action( $tag ) { $GLOBALS['cc_actions'][] = $tag; }

/** Test helper: register a post with a resolvable URL. */
function cc_add_post( $post_id, $url, $title = 'A post', $type = 'post' ) {
	$GLOBALS['cc_posts'][ $post_id ] = array( 'title' => $title, 'url' => $url, 'type' => $type );
	$GLOBALS['cc_urls'][ $url ]      = $post_id;
}

/** Test helper: register a taxonomy term with a resolvable archive URL. */
function cc_add_term( $term_id, $taxonomy, $name, $url = null, $link = null ) {
	$GLOBALS['cc_terms'][ $term_id ] = array(
		'taxonomy' => $taxonomy,
		'name'     => $name,
		'link'     => null !== $link ? $link : $name,
	);
	if ( null !== $url ) {
		$GLOBALS['cc_term_urls'][ $url ] = $term_id;
	}
}

function get_term( $term, $taxonomy = '' ) {
	$term_id = is_object( $term ) ? $term->term_id : (int) $term;
	if ( ! isset( $GLOBALS['cc_terms'][ $term_id ] ) ) {
		return null;
	}
	$row = $GLOBALS['cc_terms'][ $term_id ];
	if ( $taxonomy && $taxonomy !== $row['taxonomy'] ) {
		return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
	}
	return (object) array(
		'term_id'  => $term_id,
		'name'     => $row['name'],
		'taxonomy' => $row['taxonomy'],
	);
}

function get_term_link( $term ) {
	$term_id = is_object( $term ) ? $term->term_id : (int) $term;
	return isset( $GLOBALS['cc_terms'][ $term_id ] ) ? $GLOBALS['cc_terms'][ $term_id ]['link'] : '';
}

/**
 * Test helper: mark a taxonomy as non-public, e.g. Polylang's own internal
 * "language" taxonomy — public by default, matching every real content
 * taxonomy (category, post_tag, custom) a unit test registers via
 * cc_add_term().
 */
function cc_set_taxonomy_public( $taxonomy, $public ) {
	$GLOBALS['cc_taxonomy_public'][ $taxonomy ] = $public;
}

function get_taxonomy( $taxonomy ) {
	$public = isset( $GLOBALS['cc_taxonomy_public'][ $taxonomy ] ) ? $GLOBALS['cc_taxonomy_public'][ $taxonomy ] : true;
	return (object) array(
		'name'   => $taxonomy,
		'public' => $public,
	);
}

function get_term_meta( $term_id, $key, $single = false ) {
	return isset( $GLOBALS['cc_term_meta'][ $term_id ][ $key ] ) ? $GLOBALS['cc_term_meta'][ $term_id ][ $key ] : '';
}
function update_term_meta( $term_id, $key, $value ) {
	$GLOBALS['cc_term_meta'][ $term_id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value; // Core unslashes.
	return true;
}
function delete_term_meta( $term_id, $key ) {
	unset( $GLOBALS['cc_term_meta'][ $term_id ][ $key ] );
	return true;
}

/**
 * CrawlCove_Term_Resolver's real implementation drives $wp_rewrite/WP_Query rewrite
 * matching (and get_taxonomies()/get_term_by() query-var matching) that
 * cannot be meaningfully stubbed — real behaviour, including the
 * plain-query-vars-must-run-before-url_to_postid() ordering fix, is proven
 * against a live WordPress install in tests/integration/taxonomy-checks.sh,
 * same split as WPSEO_Options/WPSEO_Taxonomy_Meta below. This stand-in lets
 * CrawlCove_Service::resolve_url()'s own logic (calling both in the right order,
 * building the negative sentinel, re-verifying via get_term()) be
 * unit-tested without the real URL-matching mechanism.
 */
class CrawlCove_Term_Resolver {
	public static function resolve_plain_query_vars( $url ) {
		return isset( $GLOBALS['cc_term_plain_urls'][ $url ] ) ? $GLOBALS['cc_term_plain_urls'][ $url ] : 0;
	}
	public static function resolve_pretty_permalink( $url ) {
		return isset( $GLOBALS['cc_term_urls'][ $url ] ) ? $GLOBALS['cc_term_urls'][ $url ] : 0;
	}
}

/**
 * Minimal stand-in for Yoast's \WPSEO_Taxonomy_Meta, shaped like the real
 * get_term_meta()/set_value() (read-modify-write onto the
 * 'wpseo_taxonomy_meta' option, shaped [taxonomy][term_id][wpseo_*], via the
 * same get_option()/update_option() stubs above) so CrawlCove_Adapter's term-title
 * code path is unit-testable without the real plugin installed.
 */
class WPSEO_Taxonomy_Meta {
	private static $defaults_per_term = array(
		'wpseo_title' => '',
		'wpseo_desc'  => '',
	);

	// Real signature is ( $term, $taxonomy, $meta = null ) — omitting $meta
	// returns the full per-term array (every key, defaults merged in), the
	// same "no true single-field patch" shape CrawlCove_Adapter's Yoast term-write
	// path depends on (see includes/class-ccc-adapter.php's set_term_field()
	// for why that distinction matters).
	public static function get_term_meta( $term_id, $taxonomy, $meta = null ) {
		$all   = get_option( 'wpseo_taxonomy_meta', array() );
		$stored = isset( $all[ $taxonomy ][ $term_id ] ) ? $all[ $taxonomy ][ $term_id ] : array();
		if ( null === $meta ) {
			return array_merge( self::$defaults_per_term, $stored );
		}
		$key = 'wpseo_' . $meta;
		return isset( $stored[ $key ] ) ? $stored[ $key ] : false;
	}

	public static function set_value( $term_id, $taxonomy, $meta, $value ) {
		self::set_values( $term_id, $taxonomy, array( 'wpseo_' . $meta => $value ) );
	}

	public static function set_values( $term_id, $taxonomy, array $meta_values ) {
		$all = get_option( 'wpseo_taxonomy_meta', array() );
		if ( ! isset( $all[ $taxonomy ][ $term_id ] ) ) {
			$all[ $taxonomy ][ $term_id ] = array();
		}
		foreach ( $meta_values as $key => $value ) {
			$all[ $taxonomy ][ $term_id ][ $key ] = $value;
		}
		update_option( 'wpseo_taxonomy_meta', $all );
	}
}

/**
 * Minimal stand-in for AIOSEO's own \AIOSEO\Plugin\Common\Models\Post,
 * shaped like the real getPost()/savePost() (patch-style: savePost() only
 * overwrites keys present in $data) so CrawlCove_Adapter's aioseo branch is
 * unit-testable without the real plugin installed. Real-plugin behaviour
 * (defaults on first save, the 38 other columns, empty-string-falls-back-
 * to-template rendering) is proven in tests/integration/, not here.
 */
class CC_Test_Aioseo_Post {
	public $post_id;
	public $title               = '';
	public $description         = '';
	public $canonical_url       = null;
	public $og_title            = '';
	public $og_description      = '';
	public $og_image_type       = 'default';
	public $og_image_custom_url = '';
	public $twitter_title       = '';
	public $twitter_description = '';
	public $twitter_use_og      = true;
	public $robots_default      = true;
	public $robots_noindex      = false;

	public static function getPost( $post_id ) {
		$post          = new self();
		$post->post_id = $post_id;
		$row           = isset( $GLOBALS['cc_aioseo'][ $post_id ] ) ? $GLOBALS['cc_aioseo'][ $post_id ] : array();
		foreach ( $row as $key => $value ) {
			$post->$key = $value;
		}
		return $post;
	}

	/** Mirrors the real patch API: only passed keys change; 'default'/'noindex' are robots_* columns. */
	public static function savePost( $post_id, $data ) {
		if ( ! isset( $GLOBALS['cc_aioseo'][ $post_id ] ) ) {
			$GLOBALS['cc_aioseo'][ $post_id ] = array(
				'title'       => '',
				'description' => '',
			);
		}
		$columns = array( 'default' => 'robots_default', 'noindex' => 'robots_noindex' );
		foreach ( $data as $key => $value ) {
			$GLOBALS['cc_aioseo'][ $post_id ][ isset( $columns[ $key ] ) ? $columns[ $key ] : $key ] = $value;
		}
	}
}
class_alias( 'CC_Test_Aioseo_Post', 'AIOSEO\\Plugin\\Common\\Models\\Post' );

/**
 * Stand-in for Yoast's term watcher, reached the way the adapter reaches the
 * real one: YoastSEO()->classes->get( <class name> ). Records rebuilt term ids.
 */
class CC_Test_Yoast_Term_Watcher {
	public function build_indexable( $term_id ) {
		$GLOBALS['cc_yoast_term_rebuilds'][] = $term_id;
	}
}
class_alias( 'CC_Test_Yoast_Term_Watcher', 'Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Term_Watcher' );
class CC_Test_Yoast_Classes {
	public function get( $class ) {
		return 'Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Term_Watcher' === $class ? new CC_Test_Yoast_Term_Watcher() : null;
	}
}
function YoastSEO() {
	return (object) array( 'classes' => new CC_Test_Yoast_Classes() );
}

/**
 * Minimal stand-in for Yoast's \WPSEO_Options, shaped like the real
 * get()/save_option() (read-modify-write onto the named option array, via
 * the same get_option()/update_option() stubs above) so CrawlCove_Adapter's
 * homepage-title code path is unit-testable without the real plugin
 * installed. Real-plugin behaviour (indexable rebuild watcher, the
 * empty-falls-back-to-template render) is proven in tests/integration/.
 */
class WPSEO_Options {
	public static function get( $key, $default = null ) {
		$opts = get_option( 'wpseo_titles', array() );
		return array_key_exists( $key, $opts ) ? $opts[ $key ] : $default;
	}

	public static function save_option( $group, $key, $value ) {
		$opts         = get_option( $group, array() );
		$opts[ $key ] = $value;
		update_option( $group, $opts );
		return true;
	}
}

/**
 * Minimal stand-in for Polylang's multilingual API, backed by the
 * cc_pll_* globals `cc_enable_polylang()` sets. Real behaviour — PLL_MO's
 * actual on-disk/DB format, PLL()'s real context classes
 * (PLL_Admin/PLL_Frontend/PLL_REST_Request), pll_home_url()'s three URL
 * modes — is proven against a real Polylang(+Yoast) install in
 * tests/integration/, same split as WPSEO_Options/WPSEO_Taxonomy_Meta
 * above. This stand-in only needs to be faithful to the ONE behaviour
 * CrawlCove_Adapter/CrawlCove_Service actually depend on: an untranslated string falls
 * back to itself (real gettext semantics, confirmed against a real
 * Yoast+Polylang install — see SECURITY-NOTES.md's 26 Sept addendum),
 * never to ''.
 */
function pll_languages_list() {
	return $GLOBALS['cc_pll_languages'];
}
function pll_default_language() {
	return $GLOBALS['cc_pll_default_lang'];
}
function pll_home_url( $lang = '' ) {
	return home_url( '/' . $lang . '/' );
}
function pll_translate_string( $string, $lang ) {
	$entries = isset( $GLOBALS['cc_pll_strings'][ $lang ] ) ? $GLOBALS['cc_pll_strings'][ $lang ] : array();
	return array_key_exists( $string, $entries ) ? $entries[ $string ] : $string;
}

class CC_Test_PLL_Language {
	public $slug;
	public function __construct( $slug ) {
		$this->slug = $slug;
	}
}
class CC_Test_PLL_Model {
	public function get_language( $slug ) {
		return in_array( $slug, $GLOBALS['cc_pll_languages'], true ) ? new CC_Test_PLL_Language( $slug ) : false;
	}
}
class CC_Test_PLL {
	public $model;
	public function __construct() {
		$this->model = new CC_Test_PLL_Model();
	}
}
function PLL() {
	static $instance = null;
	if ( null === $instance ) {
		$instance = new CC_Test_PLL();
	}
	return $instance;
}

/**
 * Minimal stand-in for Polylang's PLL_MO — the same import/add_entry/
 * export_to_db round trip CrawlCove_Adapter::set_home_field() drives, verified
 * against the real class end-to-end (write via one REST request, read back
 * via pll_translate_string() in a separate one) in SECURITY-NOTES.md's 26
 * Sept addendum.
 */
class PLL_MO {
	private $lang    = '';
	private $entries = array();

	public function import_from_db( $language ) {
		$this->lang    = is_object( $language ) ? $language->slug : $language;
		$this->entries = isset( $GLOBALS['cc_pll_strings'][ $this->lang ] ) ? $GLOBALS['cc_pll_strings'][ $this->lang ] : array();
	}
	public function make_entry( $original, $translation ) {
		return array( $original, $translation );
	}
	public function add_entry( $entry ) {
		list( $original, $translation )       = $entry;
		$this->entries[ $original ] = $translation;
	}
	public function export_to_db( $language ) {
		$lang                             = is_object( $language ) ? $language->slug : $language;
		$GLOBALS['cc_pll_strings'][ $lang ] = $this->entries;
	}
}

require __DIR__ . '/../includes/class-ccc-app-passwords.php';
require __DIR__ . '/../includes/class-ccc-adapter.php';
require __DIR__ . '/../includes/class-ccc-head.php';
require __DIR__ . '/../includes/class-ccc-change-log.php';
require __DIR__ . '/../includes/class-ccc-connection.php';
require __DIR__ . '/../includes/class-ccc-page-cache.php';
require __DIR__ . '/../includes/class-ccc-service.php';
require __DIR__ . '/../includes/class-ccc-url-replacer.php';
require __DIR__ . '/../includes/class-ccc-site-settings.php';
require __DIR__ . '/../includes/class-ccc-image-alt.php';
require __DIR__ . '/../includes/class-ccc-indexnow.php';
require __DIR__ . '/../includes/class-ccc-migrate.php';
require __DIR__ . '/../admin/class-ccc-admin.php';
