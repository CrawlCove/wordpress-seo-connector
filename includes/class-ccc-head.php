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
	 * Start buffering when the page being served has a stored value.
	 */
	public static function start() {
		$adapter = CrawlCove_Adapter::detect();
		if ( ! $adapter || 'builtin' !== $adapter->id || is_feed() || is_embed() || is_paged() || (int) get_query_var( 'page' ) > 1 ) {
			return; // Page 2 of an archive or a long post keeps its own title.
		}
		$target = self::target();
		if ( null === $target ) {
			return;
		}
		$title       = $adapter->get_title( $target );
		$description = $adapter->get_description( $target );
		if ( '' === $title && '' === $description ) {
			return;
		}
		$done = false;
		ob_start(
			static function ( $html, $phase ) use ( $title, $description, &$done ) {
				if ( $done || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
					return $html;
				}
				// Only the first part: in a later one the theme's own tags
				// may already be out.
				$done = true;
				$new  = self::rewrite( $html, $title, $description );
				return null === $new ? $html : $new;
			}
		);
	}

	/**
	 * What is being served, as CrawlCove_Service::resolve_url() names it.
	 *
	 * @return int|null Post id, HOME_ID, minus a term id, or null for anything else.
	 */
	private static function target() {
		if ( is_home() && is_front_page() ) {
			// One stored value, and it belongs to the default language.
			$other = function_exists( 'pll_current_language' ) && function_exists( 'pll_default_language' ) && pll_current_language() !== pll_default_language();
			return $other ? null : CrawlCove_Service::HOME_ID;
		}
		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() && ! is_search() ) {
			$shop = (int) wc_get_page_id( 'shop' );
			return $shop > 0 ? $shop : null;
		}
		if ( is_singular() || is_home() ) {
			$id = (int) get_queried_object_id();
			return $id > 0 ? $id : null;
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$id = (int) get_queried_object_id();
			return $id > 0 ? -$id : null;
		}
		return null;
	}

	/**
	 * Set the title and description in a page's head.
	 *
	 * The first tag of each kind gets the value, further ones are removed, and a missing tag is added before </head> (or <body>, as
	 * HTML lets a theme leave out </head>). Comments, scripts,
	 * styles, templates and inline SVG (which has its own <title>) are skipped.
	 *
	 * @param string $html        The page, or its first part.
	 * @param string $title       Title, '' to leave it.
	 * @param string $description Meta description, '' to leave it.
	 * @return string|null Null when there is no complete head to work on.
	 */
	public static function rewrite( $html, $title, $description ) {
		$tags = array(
			'title' => '' === $title ? '' : '<title>' . esc_html( $title ) . '</title>',
			'meta'  => '' === $description ? '' : '<meta name="description" content="' . esc_attr( $description ) . '" />',
		);
		// Opening tags only; a closing tag is found with stripos(), because PCRE
		// gives up on an inline script of a megabyte.
		$tag_re = '~<!--|<(script|style|noscript|template|svg|title)\b[^>]*+>|<(meta)\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|</(head)\s*>|<(body)\b~i';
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
			if ( 'meta' !== $name ) {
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
		foreach ( (array) CrawlCove_Url_Replacer::attributes( $tag ) as $attribute ) {
			if ( 'name' === strtolower( $attribute['name'] ) ) {
				return 'description' === strtolower( trim( $attribute['value'] ) );
			}
		}
		return false;
	}
}
