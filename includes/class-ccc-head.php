<?php
/**
 * Titles and meta descriptions on a site with no SEO plugin.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Puts the stored title and description into the page's head.
 *
 * Works on the finished HTML, because themes print a title or description in
 * their own ways (title-tag support, wp_title(), a line in header.php) and a
 * second tag next to theirs would be a new fault. Only pages that have a
 * stored value are touched.
 */
class CrawlCove_Head {

	/**
	 * Tags for the page being served, see tags(); null once they are in.
	 *
	 * @var string[]|null
	 */
	private static $tags = null;

	/**
	 * Output buffer level of our own buffer.
	 *
	 * @var int
	 */
	private static $level = 0;

	/**
	 * Start buffering when the page being served has a stored value. Runs as
	 * the last template_include filter, so a response that another plugin sends
	 * instead of a page (a redirect, a download, an error) is never held.
	 *
	 * @param string $template Template about to be loaded, passed through.
	 * @return string
	 */
	public static function start( $template ) {
		$adapter = CrawlCove_Adapter::detect();
		$target  = $adapter && 'builtin' === $adapter->id ? self::target() : null;
		if ( null === $target ) {
			return $template;
		}
		$title       = $adapter->get_title( $target );
		$description = $adapter->get_description( $target );
		if ( '' !== $title || '' !== $description ) {
			// Escaped here: nothing that runs inside the buffer's callback may buffer.
			self::$tags = self::tags( $title, $description );
			ob_start( array( __CLASS__, 'output' ) );
			self::$level = ob_get_level();
			add_action( 'wp_body_open', array( __CLASS__, 'finish' ), PHP_INT_MIN );
		}
		return $template;
	}

	/**
	 * Output buffer callback.
	 *
	 * @param string $html  Buffered output.
	 * @param int    $phase PHP_OUTPUT_HANDLER_* flags.
	 * @return string
	 */
	public static function output( $html, $phase ) {
		if ( null === self::$tags || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) || '' === trim( $html ) ) {
			return $html;
		}
		// Only the first part: in a later one the theme's own tags may
		// already be out.
		$tags       = self::$tags;
		self::$tags = null;
		if ( (int) http_response_code() >= 400 ) {
			return $html; // An error page, not the page the title is for.
		}
		foreach ( headers_list() as $header ) {
			if ( preg_match( '~^content-type:(?!\s*(?:text/html|application/xhtml\+xml))~i', $header ) ) {
				return $html; // A page template that answers with JSON or a feed.
			}
		}
		$new = self::rewrite( $html, $tags );
		return null === $new ? $html : $new;
	}

	/**
	 * The head is out, so stop holding the page. Themes without wp_body_open()
	 * are held to the end.
	 */
	public static function finish() {
		$status = ob_get_status();
		if ( ob_get_level() === self::$level && isset( $status['name'] ) && __CLASS__ . '::output' === $status['name'] && preg_match( '~</head\s*>|<body\b~i', (string) ob_get_contents() ) ) {
			ob_end_flush();
		}
	}

	/**
	 * What is being served, as CrawlCove_Service::resolve_url() names it.
	 *
	 * @return int|null Post id, HOME_ID, minus a term id, or null for anything else.
	 */
	private static function target() {
		// Page 2 of an archive or a long post keeps its own title.
		if ( is_feed() || is_embed() || is_search() || is_paged() || (int) get_query_var( 'page' ) > 1 || self::is_virtual() ) {
			return null;
		}
		if ( is_home() && is_front_page() ) {
			return self::is_other_language() ? null : CrawlCove_Service::HOME_ID;
		}
		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
			$shop = (int) wc_get_page_id( 'shop' );
			return $shop > 0 ? $shop : null;
		}
		$id = (int) get_queried_object_id();
		if ( $id > 0 && ( is_singular() || is_home() ) ) {
			return $id;
		}
		if ( $id > 0 && ( is_category() || is_tag() || is_tax() ) && ! is_date() && ! is_author() ) {
			return -$id;
		}
		return null;
	}

	/**
	 * Whether the request carries a query var that is not WordPress's own, a
	 * post type's or a taxonomy's. Plugins build pages that way (a store finder's
	 * /stores/london/, WooCommerce's /my-account/lost-password/), and WordPress
	 * then reports the homepage or the parent page as the one being served.
	 *
	 * @return bool
	 */
	private static function is_virtual() {
		global $wp;
		$core  = get_class_vars( 'WP' );
		$known = array_merge( $core['public_query_vars'], $core['private_query_vars'], array( 'lang' ) ); // Polylang's.
		foreach ( array_merge( get_post_types( array(), 'objects' ), get_taxonomies( array(), 'objects' ) ) as $type ) {
			$known[] = (string) $type->query_var;
		}
		return (bool) array_diff( array_keys( (array) $wp->query_vars ), $known );
	}

	/**
	 * Whether a Polylang or WPML site is serving another language than its
	 * default one, which the homepage's one stored value belongs to.
	 *
	 * @return bool
	 */
	private static function is_other_language() {
		if ( function_exists( 'pll_current_language' ) && function_exists( 'pll_default_language' ) ) {
			return pll_current_language() !== pll_default_language();
		}
		// WPML's own filters; both stay null without it.
		return apply_filters( 'wpml_current_language', null ) !== apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * The tags to put in the head, escaped.
	 *
	 * @param string $title       Title, '' to leave the page's own.
	 * @param string $description Meta description, '' to leave the page's own.
	 * @return string[]
	 */
	public static function tags( $title, $description ) {
		return array(
			'title' => '' === $title ? '' : '<title>' . esc_html( $title ) . '</title>',
			'meta'  => '' === $description ? '' : '<meta name="description" content="' . esc_attr( $description ) . '" />',
		);
	}

	/**
	 * Set the title and description in a page's head.
	 *
	 * The first tag of each kind is replaced, further ones are removed, and a
	 * missing one is added before </head> (or <body>, as HTML lets a theme leave
	 * out </head>). Comments, scripts, styles, templates and inline SVG (which
	 * has its own <title>) are skipped.
	 *
	 * @param string   $html The page, or its first part.
	 * @param string[] $tags See tags().
	 * @return string|null Null when there is no complete head to work on.
	 */
	public static function rewrite( $html, array $tags ) {
		// Opening tags only; a closing tag is found with stripos(), because PCRE
		// gives up on an inline script of a megabyte.
		$tag_re = '~<!--|<(script|style|noscript|template|svg|title)\b[^>]*+>|<(meta)\b(?:[^>=]++|=\s*+"[^"]*+"|=\s*+\'[^\']*+\'|=)*+>|</(head)\s*>|<(body)\b~i';
		$out    = '';
		$from   = 0;
		$next   = 0;
		$seen   = array(
			'title' => false,
			'meta'  => false,
		);
		while ( preg_match( $tag_re, $html, $match, PREG_OFFSET_CAPTURE, $next ) ) {
			list( $text, $at ) = $match[0];

			$next = $at + strlen( $text );
			$name = strtolower( (string) end( $match )[0] );
			if ( 'head' === $name || 'body' === $name ) {
				$add = '';
				foreach ( $tags as $kind => $tag ) {
					$add .= $seen[ $kind ] || '' === $tag ? '' : $tag . "\n";
				}
				return $out . substr( $html, $from, $at - $from ) . $add . substr( $html, $at );
			}
			if ( 'meta' !== $name && ! ( 'svg' === $name && '/>' === substr( $text, -2 ) ) ) {
				$close = '<!--' === $name ? '-->' : '</' . $name;
				$end   = stripos( $html, $close, $next );
				$end   = false === $end || '-->' === $close ? $end : strpos( $html, '>', $end );
				if ( false === $end ) {
					return null;
				}
				$next = $end + ( '-->' === $close ? 3 : 1 );
			}
			$kind = '';
			if ( 'title' === $name || ( 'meta' === $name && self::is_description( $text ) ) ) {
				$kind = $name;
			}
			if ( '' === $kind || '' === $tags[ $kind ] ) {
				continue;
			}
			$out          .= substr( $html, $from, $at - $from ) . ( $seen[ $kind ] ? '' : $tags[ $kind ] );
			$from          = $next;
			$seen[ $kind ] = true;
		}
		return null;
	}

	/**
	 * Whether a <meta> tag is the meta description.
	 *
	 * @param string $tag The tag.
	 * @return bool
	 */
	private static function is_description( $tag ) {
		$attributes = CrawlCove_Url_Replacer::attributes( $tag );
		if ( null === $attributes ) {
			// A slip such as an unescaped quote in the text; browsers still read the name.
			return (bool) preg_match( '~\sname\s*=\s*(?:"\s*description\s*"|\'\s*description\s*\'|description(?=[\s/>]))~i', $tag );
		}
		foreach ( $attributes as $attribute ) {
			if ( 'name' === strtolower( $attribute['name'] ) ) {
				return 'description' === strtolower( trim( $attribute['value'] ) );
			}
		}
		return false;
	}
}
