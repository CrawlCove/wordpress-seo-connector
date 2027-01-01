<?php
/**
 * POST /replace-urls: repoint links from one URL to another (a redirect's
 * final URL), unlink them, or strip rel="nofollow" from them, in post content,
 * Elementor data, nav menu custom links, synced patterns, Site Editor
 * templates, category descriptions and widgets.
 *
 * Only exact URL matches in URL contexts are touched: href/src/srcset/poster
 * attribute values, CSS url(), whole JSON string values (Gutenberg block
 * comment attributes, Elementor data) and a menu item's whole URL. Never a
 * bare substring replace, so "/page" never rewrites "/page-two".
 *
 * Every rewrite is a list of splices on the stored string. The change log
 * keeps the splices (offset, inserted length, original text) and a hash of
 * the value they produced, not a copy of the content, so a revert puts back
 * exactly the original bytes while the value is unchanged, and refuses
 * (ccc_value_changed) once anything else has edited it.
 *
 * @package crawl-cove-connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL search-and-replace in content, Elementor data and menus, with revert.
 */
class CrawlCove_Url_Replacer {

	const MAX_URL_LEN = 2048;

	/**
	 * Which links a change finds, kept in its log entry: an undo of an edited
	 * page must not touch a link the change itself could not see. 0: before
	 * 1.0.8. 1: shortcodes too. 2 (1.0.9): also Enfold's "manually,<url>",
	 * and a setting next to a text of over 10 KB. 3 (1.0.10): also HTML and
	 * shortcodes inside a block's settings.
	 */
	const RULES = 3;

	/**
	 * Longest shortcode opening tag to read. Page builders' own are a few KB;
	 * reading one of several MB takes 100 times its size in memory.
	 */
	const MAX_SHORTCODE_LEN = 200000;

	/**
	 * Most posts plus menu items one site-scope change may rewrite. Each one
	 * is a row in the change entry, and the whole entry is one Undo.
	 */
	const MAX_SITE_TARGETS = 200;

	/**
	 * Post statuses a site-scope change looks at. Trash, auto-drafts and
	 * revisions are left alone.
	 */
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * A block's delimiter with its settings, read as core's parser does. A lazy
	 * ".*?" gives up on a block of 1 MB, and on every other one with it.
	 * Unlike core's it stops at the next "<!--", which WordPress escapes inside
	 * settings; else many unclosed ones would each read to the end of the page.
	 */
	const BLOCK_SETTINGS = '/<!--\s+\/?wp:[^\s]+\s+(\{(?:[^}<]++|<(?!!--)|\}++(?=\})|(?![<]|\}\s+\/?-->).)*+\})\s+\/?-->/s';

	const ELEMENTOR_KEY = '_elementor_data';
	const MENU_KEY      = '_menu_item_url';

	/**
	 * Post fields (as LIKE patterns, "_" escaped below) that hold an address
	 * without being a link in the page: what this class changes itself, copies
	 * other plugins rebuild or keep as a draft or history, and SEO settings.
	 */
	const NOT_A_LINK_FIELD = array( '_elementor_data', '_elementor_css', '_elementor_element_cache', '_menu_item_%', '_oembed_%', '_fl_builder_draft%', '_fl_builder_history%', '_wp_%', '_edit_%', '_yoast_wpseo_%', 'rank_math_%', '_seopress_%', '_aioseo_%', '_genesis_%', '_social_image_%', 'slim_seo' );

	/**
	 * Themes that keep their settings in an option of their own, not in theme mods.
	 */
	const THEME_OPTIONS = array(
		'astra'         => 'astra-settings',
		'generatepress' => 'generate_settings',
	);

	/**
	 * Limits on the search of other fields: how many one change reads, how many
	 * names it reports, how many items inside one field it looks at, and the
	 * seconds one request may spend on it site-wide. Each site-wide search reads
	 * the whole postmeta table (2 seconds for a million rows).
	 */
	const MAX_FIELDS        = 500;
	const MAX_FIELD_NAMES   = 5;
	const MAX_FIELD_ITEMS   = 1000000;
	const MAX_FIELD_SECONDS = 10;

	/**
	 * Whether the last change's search of other fields was complete.
	 *
	 * @var bool
	 */
	private static $fields_checked = true;

	/**
	 * Seconds this request has spent searching other fields.
	 *
	 * @var float
	 */
	private static $field_seconds = 0.0;

	/**
	 * Post types that hold blocks but no page of their own, and the name their
	 * location has in replies. Classic menus convert to wp_navigation on a
	 * block theme's first render, so the header can still link to the old URL
	 * after every _menu_item_url is fixed.
	 */
	const PARTS = array(
		'wp_navigation'    => 'navigation',
		'wp_block'         => 'pattern',
		'wp_template_part' => 'template',
		'wp_template'      => 'template',
	);

	/**
	 * Core's widgets that can hold a link, and the setting that holds it.
	 */
	const WIDGETS = array(
		'block'       => 'content',
		'text'        => 'text',
		'custom_html' => 'content',
		'media_image' => 'link_url',
	);

	/**
	 * Validate one /replace-urls item.
	 *
	 * Shape: { from, to | unlink: true, scope: 'page'|'site', url (page scope),
	 * rel_strip?: 'nofollow' }.
	 *
	 * @param mixed $item Raw item from the request body.
	 * @return array|WP_Error { from, to, unlink, rel_strip, scope, post_id, forms }
	 */
	public static function validate( $item ) {
		if ( ! is_array( $item ) ) {
			return self::error( 'ccc_bad_change', __( 'Each change must be an object.', 'crawl-cove-connector' ) );
		}

		$from = isset( $item['from'] ) && is_string( $item['from'] ) ? trim( $item['from'] ) : '';
		// A forced revert writes from back into the content, so it gets the
		// same character rules as to.
		if ( ! self::is_http_url( $from ) || preg_match( '/["\'<>\\\\\s`]/', $from ) ) {
			return self::error( 'ccc_bad_url', __( 'from must be an absolute http or https URL.', 'crawl-cove-connector' ) );
		}

		$unlink = ! empty( $item['unlink'] );
		$to     = '';
		if ( ! $unlink ) {
			$to = isset( $item['to'] ) && is_string( $item['to'] ) ? trim( $item['to'] ) : '';
			// The new URL is written into stored HTML and JSON as-is, so it must
			// be a plain http(s) URL with nothing that could close an attribute,
			// a tag, a JSON string or a block comment.
			if ( ! self::is_http_url( $to ) || esc_url_raw( $to ) !== $to || preg_match( '/["\'<>\\\\\s`]/', $to ) ) {
				return self::error( 'ccc_bad_url', __( 'to must be an absolute http or https URL (or send unlink: true).', 'crawl-cove-connector' ) );
			}
		}

		$rel_strip = '';
		if ( isset( $item['rel_strip'] ) && null !== $item['rel_strip'] && '' !== $item['rel_strip'] ) {
			if ( 'nofollow' !== $item['rel_strip'] ) {
				return self::error( 'ccc_bad_value', __( 'rel_strip can only be "nofollow".', 'crawl-cove-connector' ) );
			}
			$rel_strip = 'nofollow';
		}
		if ( ! $unlink && $from === $to && '' === $rel_strip ) {
			return self::error( 'ccc_nothing_to_do', __( 'from and to are the same URL, so there is nothing to change.', 'crawl-cove-connector' ) );
		}

		$scope = isset( $item['scope'] ) ? $item['scope'] : 'page';
		if ( 'page' !== $scope && 'site' !== $scope ) {
			return self::error( 'ccc_bad_value', __( 'scope must be "page" or "site".', 'crawl-cove-connector' ) );
		}

		$post_id = 0;
		if ( 'page' === $scope ) {
			if ( isset( $item['post_id'] ) && is_numeric( $item['post_id'] ) ) {
				$post_id = (int) $item['post_id'];
				if ( $post_id <= 0 || ! get_post( $post_id ) || ! is_post_type_viewable( get_post_type( $post_id ) ) ) {
					return self::error( 'ccc_no_post', __( 'No post with that id.', 'crawl-cove-connector' ), 404 );
				}
			} elseif ( isset( $item['url'] ) ) {
				$post_id = CrawlCove_Service::resolve_url( $item['url'] );
				if ( is_wp_error( $post_id ) ) {
					return $post_id;
				}
				if ( $post_id <= 0 ) {
					return self::error( 'ccc_no_content_target', __( 'That URL is a homepage or archive listing, which has no content of its own to edit. Use scope "site" to change the link everywhere.', 'crawl-cove-connector' ) );
				}
			} else {
				return self::error( 'ccc_no_target', __( 'A page-scope change needs the url (or post_id) of the page that holds the link.', 'crawl-cove-connector' ) );
			}
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return self::error( 'ccc_forbidden', __( 'This user may not edit that target.', 'crawl-cove-connector' ), 403 );
			}
		}

		return array(
			'from'      => $from,
			'to'        => $to,
			'unlink'    => $unlink,
			'rel_strip' => $unlink ? '' : $rel_strip,
			'scope'     => $scope,
			'post_id'   => $post_id,
			'forms'     => self::forms( $from ),
		);
	}

	/**
	 * Whether $url is an absolute http(s) URL with a host, within the length cap.
	 *
	 * @param string $url Candidate.
	 * @return bool
	 */
	private static function is_http_url( $url ) {
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LEN ) {
			return false;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		return ( 'http' === $scheme || 'https' === $scheme ) && '' !== (string) wp_parse_url( $url, PHP_URL_HOST );
	}

	/**
	 * The exact strings that count as "a link to $from": the URL itself and,
	 * when it is on this site, its root-relative form ("/old-page/"), which
	 * hand-written HTML and menus often use, and the same address on the other
	 * scheme, which a site that moved to https still holds.
	 *
	 * Given as spell() writes them; test a stored URL with is_form().
	 *
	 * @param string $from         Absolute URL.
	 * @param bool   $other_scheme Whether the other scheme counts. Not for an undo: a change writes one.
	 * @return string[]
	 */
	public static function forms( $from, $other_scheme = true ) {
		$host      = self::ascii_host( (string) wp_parse_url( $from, PHP_URL_HOST ) );
		$from      = self::spell( $from );
		$forms     = array( $from );
		$site_host = self::ascii_host( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( $host === $site_host ) {
			$path     = (string) wp_parse_url( $from, PHP_URL_PATH );
			$query    = (string) wp_parse_url( $from, PHP_URL_QUERY );
			$fragment = (string) wp_parse_url( $from, PHP_URL_FRAGMENT );
			$relative = ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' ) . ( '' !== $fragment ? '#' . $fragment : '' );
			// A port in from would make the relative form match links on another
			// port; a bare "/" would match any JSON value that is just a slash.
			if ( '/' !== $relative && ( null === wp_parse_url( $from, PHP_URL_PORT ) || wp_parse_url( $from, PHP_URL_PORT ) === wp_parse_url( home_url(), PHP_URL_PORT ) ) ) {
				$forms[] = $relative;
			}
			if ( $other_scheme && null === wp_parse_url( $from, PHP_URL_PORT ) && null === wp_parse_url( home_url(), PHP_URL_PORT ) ) {
				$forms[] = 0 === stripos( $from, 'https:' ) ? 'http' . substr( $from, 5 ) : 'https' . substr( $from, 4 );
			}
		}
		return $forms;
	}

	/**
	 * Whether a stored URL is one of a URL's forms(), however its accented or
	 * non-Latin characters are written.
	 *
	 * @param string $url   Stored URL, decoded from its HTML or JSON.
	 * @param array  $forms From forms().
	 * @return bool
	 */
	public static function is_form( $url, array $forms ) {
		if ( in_array( $url, $forms, true ) ) {
			return true;
		}
		// Every string in Elementor's data comes through here; body text is
		// never a URL and is too long to spell out byte by byte.
		if ( strlen( $url ) > self::MAX_URL_LEN * 3 || false !== strpbrk( $url, " \t\r\n<" ) ) {
			return false;
		}
		return in_array( self::spell( $url ), $forms, true );
	}

	/**
	 * One spelling for the ways the same address is written: "/köln/" as
	 * typed in the editor, "/k%c3%b6ln/" as WordPress stores a slug and
	 * "/k%C3%B6ln/" as a browser sends it. Encoded ASCII stays encoded: "%2F"
	 * is not a slash and "%26" does not separate parameters.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function spell( $url ) {
		if ( preg_match( '#^(https?://)([^/?\#:]*[\x80-\xff][^/?\#:]*)#i', $url, $m ) ) {
			$url = $m[1] . self::ascii_host( $m[2] ) . substr( $url, strlen( $m[0] ) );
		}
		return (string) preg_replace_callback(
			'/%[0-9a-f]{2}|[\x80-\xff]/i',
			function ( $m ) {
				return 1 === strlen( $m[0] ) ? sprintf( '%%%02X', ord( $m[0] ) ) : strtoupper( $m[0] );
			},
			$url
		);
	}

	/**
	 * A host name as browsers send it: lower case, an accented domain in its
	 * "xn--" form. WordPress may have either one saved as the site address.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	public static function ascii_host( $host ) {
		if ( ! preg_match( '/[\x80-\xff]/', $host ) ) {
			return strtolower( $host );
		}
		$host = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : $host;
		try {
			return \WpOrg\Requests\IdnaEncoder::encode( $host ); // Bundled with core since 6.2, this plugin's minimum.
		} catch ( \Exception $e ) {
			return $host;
		}
	}

	/**
	 * A URL on this site with its host written as in the site address, which
	 * core compares with as text. Any other URL comes back unchanged.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function on_site_host( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host || strtolower( $host ) === strtolower( $site ) || self::ascii_host( $host ) !== self::ascii_host( $site ) ) {
			return $url;
		}
		return substr_replace( $url, $site, strpos( $url, $host ), strlen( $host ) );
	}

	/**
	 * A URL with its encoded non-ASCII characters written out ("k%C3%B6ln" to
	 * "köln"), the way WordPress stores an upload's file name. Encoded ASCII
	 * stays encoded.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function written_out( $url ) {
		return (string) preg_replace_callback(
			'/(?:%[89a-f][0-9a-f])+/i',
			function ( $m ) {
				$text = rawurldecode( $m[0] );
				return preg_match( '//u', $text ) ? $text : $m[0];
			},
			$url
		);
	}

	/**
	 * Core's attachment_url_to_postid() for a URL as a browser sends it. Core
	 * compares with the stored file name as text, and WordPress keeps a
	 * Cyrillic or Japanese file name as it was typed.
	 *
	 * @param string $url File URL.
	 * @return int Attachment id, or 0.
	 */
	public static function attachment_id( $url ) {
		$url   = self::on_site_host( $url );
		$id    = (int) attachment_url_to_postid( $url );
		$plain = self::written_out( $url );
		return $id || $plain === $url ? $id : (int) attachment_url_to_postid( $plain );
	}

	/**
	 * Rewrite one stored string.
	 *
	 * @param string $text  Stored value.
	 * @param string $where 'menu' (the whole value is one URL), 'elementor' (_elementor_data JSON), or any other location, which holds HTML.
	 * @param array  $op    Validated item: forms, to, unlink, rel_strip, and rules when it undoes an older change.
	 * @return array { text, count, skipped, splices: list of [ offset in new text, inserted length, original text ], held: links that stay, per shortcode }
	 */
	public static function rewrite( $text, $where, array $op ) {
		$text  = (string) $text;
		$edits = array(); // [ offset, length, replacement ] on the original text.
		$skip  = 0;
		$held  = array();

		if ( 'menu' === $where ) {
			if ( ! $op['unlink'] && self::is_form( $text, $op['forms'] ) && ! self::keeps( $text, $op ) ) {
				$edits[] = array( 0, strlen( $text ), $op['to'], 1 );
			}
			return self::splice( $text, $edits, $skip ) + array( 'held' => $held );
		}

		$json = ( 'elementor' === $where );
		$page = $text;
		if ( ! $json && preg_match_all( self::BLOCK_SETTINGS, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$parts = array();
			$end   = 0;
			// Gutenberg block attributes live in the comment delimiters.
			foreach ( $m[1] as $span ) {
				if ( ! $op['unlink'] ) {
					self::rewrite_json_strings( $text, $span[1], strlen( $span[0] ), true, $op, $edits );
				}
				if ( ! isset( $op['rules'] ) || $op['rules'] >= 3 ) {
					self::rewrite_block_html( $span[0], $span[1], $op, $edits, $skip, $held );
					// Done: blank for the passes over the page, or a link there counts twice.
					$parts[] = substr( $text, $end, $span[1] - $end ) . str_repeat( ' ', strlen( $span[0] ) );
					$end     = $span[1] + strlen( $span[0] );
				}
			}
			$page = implode( '', $parts ) . substr( $text, $end );
		}
		self::rewrite_tags( $page, $json, $op, $edits, $skip );
		if ( ! $op['unlink'] ) {
			self::rewrite_css_urls( $page, $op, $edits, $skip );
			if ( $json ) {
				self::rewrite_json_strings( $text, 0, strlen( $text ), false, $op, $edits );
			}
			if ( ! isset( $op['rules'] ) || $op['rules'] >= 1 ) {
				self::rewrite_shortcodes( $page, $json, $op, $edits, $skip, $held );
			}
		}
		return self::splice( $text, $edits, $skip ) + array( 'held' => $held );
	}

	/**
	 * Rewrite shortcode attributes whose whole value is the URL (a Divi
	 * button's button_url), WPBakery's link value, "url:<encoded>|title:...",
	 * or Enfold's, "manually,<url>".
	 * The shortcode need not be registered: Divi registers its own only when
	 * it shows a page.
	 *
	 * @param string $text  Stored value.
	 * @param bool   $json  Whether the shortcodes are inside JSON strings.
	 * @param array  $op    Validated item.
	 * @param array  $edits Edits collected so far (by reference).
	 * @param int    $skip  Matches deliberately left alone (by reference).
	 * @param array  $held  Links in a form that is not known here, so they stay: shortcode name => count (by reference).
	 */
	private static function rewrite_shortcodes( $text, $json, array $op, array &$edits, &$skip, array &$held ) {
		// "[[x]]" is shown as text. In JSON a bare '"' ends the string, so no shortcode reaches past one.
		$scan = $json ? '/(?<!\[)\[([a-zA-Z][\w-]*)(\s(?>[^\[\]"\\\\]+|\\\\.)*+)\]/' : '/(?<!\[)\[([a-zA-Z][\w-]*)(\s[^\[\]]*)\]/';
		if ( ! preg_match_all( $scan, $text, $tags, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		// Read in order, so that url= inside another value is not taken for an attribute.
		$double = $json ? '\\\\"((?>[^"\\\\]+|\\\\[^"])*+)\\\\"' : '"([^"]*)"';
		$bare   = $json ? '((?>[^\s"\'\\\\]+|\\\\\/)++)' : '([^\s"\']+)';
		$attrs  = '/(?:' . $double . '|\'[^\']*\')(*SKIP)(*F)|[\w-]+\s*=\s*(?|' . $double . '|\'([^\']*)\'|' . $bare . ')/';
		$code   = self::code_spans( $text );
		$taken  = $edits;
		$done   = 0;
		$next   = 0;
		sort( $taken );
		// Whether an earlier pass changed what is at an offset. Asked in order.
		$covered = function ( $at ) use ( $taken, &$done ) {
			while ( isset( $taken[ $done ] ) && $taken[ $done ][0] + $taken[ $done ][1] <= $at ) {
				++$done;
			}
			return isset( $taken[ $done ] ) && $taken[ $done ][0] <= $at;
		};
		foreach ( $tags[2] as $n => $tag ) {
			while ( isset( $code[ $next ] ) && $code[ $next ][1] <= $tag[1] ) {
				++$next;
			}
			if ( strlen( $tag[0] ) > self::MAX_SHORTCODE_LEN || ( isset( $code[ $next ] ) && $code[ $next ][0] < $tag[1] ) ) {
				continue;
			}
			if ( false === preg_match_all( $attrs, $tag[0], $values, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				++$skip;
				continue;
			}
			foreach ( $values as $v ) {
				$value  = end( $v );
				$at     = $tag[1] + $value[1];
				$old    = $value[0];
				$bare   = '' !== $old && substr( $v[0][0], -1 ) === substr( $old, -1 );
				$encode = (bool) preg_match( '/(?:^|\|)url:([^|]+)/', $old, $m, PREG_OFFSET_CAPTURE );
				if ( $encode ) {
					$at += $m[1][1];
					$old = $m[1][0];
				} elseif ( 0 === strpos( $old, 'manually,' ) && ( ! isset( $op['rules'] ) || $op['rules'] >= 2 ) ) {
					$at += 9;
					$old = (string) substr( $old, 9 );
				}
				$url  = $encode ? rawurldecode( $old ) : self::decode_attr( $old, $json );
				$last = $bare && ! $encode && $at + strlen( $old ) === $tag[1] + strlen( $tag[0] );
				if ( $last && '/' === substr( $url, -1 ) && ! self::is_form( $url, $op['forms'] ) ) {
					$url = substr( $url, 0, -1 ); // That "/" closes the shortcode.
				}
				if ( ! self::is_form( $url, $op['forms'] ) ) {
					foreach ( self::addresses_in( $old, $op ) as $inside ) {
						if ( ! $covered( $at + $inside ) ) {
							$name          = $tags[1][ $n ][0];
							$held[ $name ] = ( isset( $held[ $name ] ) ? $held[ $name ] : 0 ) + 1;
						}
					}
					continue;
				}
				if ( self::keeps( $url, $op ) ) {
					continue;
				}
				if ( $covered( $at ) ) {
					continue; // A link in brackets, not a shortcode: changed with its tag.
				}
				$divi = 'et_pb_' === substr( $tags[1][ $n ][0], 0, 6 );
				$new  = self::shortcode_value( $op['to'], $old, $encode, $divi );
				if ( null === $new ) {
					++$skip;
					continue;
				}
				if ( $last ) {
					// A "/" right before the "]" closes the shortcode: keep it as it was.
					if ( '/' === substr( $old, -1 ) ) {
						$new .= '/' === substr( $new, -1 ) ? '' : '/';
					} elseif ( '/' === substr( $new, -1 ) ) {
						$new .= ' ';
					}
				}
				$edits[] = array( $at, strlen( $old ), $new, 1 );
			}
		}
	}

	/**
	 * Where a shortcode value holds the URL among other things, as in
	 * "custom;<url>;_blank", JSON, or a WPBakery group (JSON, encoded whole).
	 * Not where it is words on the page (a space, a tag or a bracket next to
	 * it), in CSS, which has its own pass, or a piece of a longer address.
	 *
	 * @param string $value Attribute value, as stored.
	 * @param array  $op    Validated item.
	 * @return int[] Offsets in $value.
	 */
	private static function addresses_in( $value, array $op ) {
		$out = array();
		if ( false === stripos( $value, 'http' ) ) {
			return $out;
		}
		$group = 1 === preg_match( '/^%(?:5B|7B)/i', $value );
		$value = $group ? rawurldecode( $value ) : $value;
		// "\/" and "\u00f6" belong to an address; any other backslash, a quote or a "|" ends it.
		$address = '~(?<![\s>(/])(?<!\\\\[nrt])(?<!url\(["\'])(?<!url\(\\\\")(?<!url\(&quot;)https?(?::(?:\\\\*/){2}|%3A%2F%2F)'
			. '(?:&(?:amp|\#0?38);|\\\\+/|\\\\u(?!00(?:2[27]|3[ce]))[0-9a-f]{4}|(?!&(?:quot|\#0?3[49]);|%22|%7C|[,;]https?(?::|%3A))[^\s"\'<>|\\\\])++(?![\s<]|\\\\[nrt])~i';
		preg_match_all( $address, $value, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $a ) {
			if ( preg_match( '/\?[^\s"\'<>|]*=$/', substr( $value, max( 0, $a[1] - 100 ), min( 100, $a[1] ) ) ) ) {
				continue; // A parameter of another address, such as a share link.
			}
			$url = preg_match( '/^https?%/i', $a[0] ) ? rawurldecode( $a[0] ) : self::decode_attr( preg_replace( '~\\\\+/~', '/', $a[0] ), true );
			$url = strlen( $url ) <= self::MAX_URL_LEN * 3 ? self::spell( $url ) : '';
			$hit = in_array( $url, $op['forms'], true ) ? $url : '';
			// These may be in an address, or end one.
			if ( '' === $hit && preg_match_all( '/[,;)}\]]/', $url, $ends, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $ends[0] as $end ) {
					$part = substr( $url, 0, $end[1] );
					if ( in_array( $part, $op['forms'], true ) ) {
						$hit = $part;
						break;
					}
				}
			}
			if ( '' !== $hit && ! self::keeps( $hit, $op ) ) {
				$out[] = $group ? 0 : $a[1];
			}
		}
		return $out;
	}

	/**
	 * A URL as a shortcode attribute holds it, or null when it cannot.
	 *
	 * @param string $url    New URL.
	 * @param string $was    The value it replaces, as stored.
	 * @param bool   $encode WPBakery's form, encoded whole.
	 * @param bool   $divi   In one of Divi's shortcodes.
	 * @return string|null
	 */
	private static function shortcode_value( $url, $was, $encode, $divi ) {
		if ( $encode ) {
			return rawurlencode( $url );
		}
		if ( $divi ) {
			// Divi turns these codes into quotes and brackets, also inside "%D1%91" ("ё").
			$url = self::written_out( $url );
			if ( preg_match( '/%(?:22|9[123]|5c)/i', $url ) ) {
				return null;
			}
		}
		if ( false !== strpbrk( $url, '[]' ) ) {
			return null; // Would end the shortcode.
		}
		// Shortcode values are not HTML: "&" is written out only where it was.
		if ( false !== strpos( $was, '&' ) || false !== strpos( $was, '\\u0026' ) ) {
			return self::encode_attr( $url, $was, true );
		}
		return false === strpos( $was, '\\/' ) ? $url : str_replace( '/', '\\/', $url );
	}

	/**
	 * Where scripts and styles are, whose brackets are no shortcodes.
	 *
	 * @param string $text Stored value.
	 * @return array[] [ start, end ], in order.
	 */
	private static function code_spans( $text ) {
		$spans = array();
		foreach ( array( 'script', 'style' ) as $tag ) {
			preg_match_all( '/<' . $tag . '\b/i', $text, $open, PREG_OFFSET_CAPTURE );
			preg_match_all( '/<\\\\?\/' . $tag . '\b/i', $text, $close, PREG_OFFSET_CAPTURE );
			$n   = 0;
			$end = 0;
			foreach ( $open[0] as $o ) {
				if ( $o[1] < $end ) {
					continue; // Inside the one before.
				}
				while ( isset( $close[0][ $n ] ) && $close[0][ $n ][1] < $o[1] ) {
					++$n;
				}
				if ( ! isset( $close[0][ $n ] ) ) {
					break;
				}
				$end     = $close[0][ $n ][1];
				$spans[] = array( $o[1], $end );
			}
		}
		sort( $spans );
		return $spans;
	}

	/**
	 * A start tag's attributes, read one after another the way a browser
	 * does, so "alt=" or "href=" inside another attribute's quoted value is
	 * part of that value, never an attribute of its own. In Elementor JSON
	 * the quotes arrive as \". Null when the tag does not parse cleanly (an
	 * unclosed quote, a ">" inside a value cut the tag short): such a tag is
	 * left alone.
	 *
	 * @param string $tag  A start tag, "<name ...>".
	 * @param bool   $json Inside a JSON string.
	 * @return array[]|null Each: name (lower case), value (raw), vstart and vlen (the value's span in $tag; vstart -1 if it has none), astart and alen (the whole attribute, leading space included).
	 */
	public static function attributes( $tag, $json = false ) {
		if ( ! preg_match( '/^<[a-zA-Z][a-zA-Z0-9-]*/', $tag, $m ) || '>' !== substr( $tag, -1 ) ) {
			return null;
		}
		// Possessive ("++", "*+"): otherwise PCRE gives up on a value of about 10 KB.
		$double = $json ? '\\\\"((?:[^"\\\\]++|\\\\[^"])*+)\\\\"' : '"([^"]*)"';
		$re     = '/\G(\s+)([^\s"\'>\/=\\\\]+)(?:(\s*=\s*)(?:' . $double . '|\'([^\']*)\'|([^\s"\'=<>`\\\\]+)))?/';
		$pos    = strlen( $m[0] );
		$end    = strlen( $tag ) - 1;
		$out    = array();
		while ( $pos < $end ) {
			if ( ! preg_match( $re, $tag, $a, PREG_OFFSET_CAPTURE, $pos ) || $a[0][1] !== $pos || $a[0][1] + strlen( $a[0][0] ) > $end ) {
				return preg_match( '/^\s*\/?\s*$/', substr( $tag, $pos, $end - $pos ) ) ? $out : null;
			}
			$value  = '';
			$vstart = -1;
			foreach ( array( 4, 5, 6 ) as $g ) {
				if ( isset( $a[ $g ] ) && -1 !== $a[ $g ][1] ) {
					$value  = $a[ $g ][0];
					$vstart = $a[ $g ][1];
					break;
				}
			}
			$out[] = array(
				'name'   => strtolower( $a[2][0] ),
				'value'  => $value,
				'vstart' => $vstart,
				'vlen'   => strlen( $value ),
				'astart' => $pos,
				'alen'   => strlen( $a[0][0] ),
			);
			$pos  += strlen( $a[0][0] );
		}
		return $out;
	}

	/**
	 * Rewrite href/src/srcset/poster values in HTML start tags; unlink or
	 * strip nofollow on matching anchors. In Elementor JSON the HTML sits
	 * inside JSON strings, so quotes arrive as \" and slashes may be \/.
	 *
	 * @param string $text  Stored value.
	 * @param bool   $json  Whether the HTML is inside JSON strings.
	 * @param array  $op    Validated item.
	 * @param array  $edits Edits collected so far (by reference): [ offset, length, replacement, matches it counts as ].
	 * @param int    $skip  Matches deliberately left alone (by reference).
	 */
	private static function rewrite_tags( $text, $json, array $op, array &$edits, &$skip ) {
		// In HTML a quoted value may hold '>' (title="Home > Shop"). As in a
		// browser, a quote opens a value only right after '='; atomic groups
		// keep a stray quote from backtracking without end. In JSON a bare
		// '"' ends the JSON string, so there the old scan stays.
		$scan = $json ? '/<([a-zA-Z][a-zA-Z0-9-]*)(\s[^<>]*)?>/' : '/<([a-zA-Z][a-zA-Z0-9-]*)(\s(?>\s*=\s*(?:"[^"]*"|\'[^\']*\')|[^<>"\'=]+|["\'=])*+)?>/';
		if ( ! preg_match_all( $scan, $text, $tags, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $tags[0] as $n => $tag ) {
			$old    = $tag[0];
			$offset = $tag[1];
			$name   = strtolower( $tags[1][ $n ][0] );
			$attrs  = self::attributes( $old, $json );
			if ( ! $attrs ) {
				continue;
			}
			$repl     = array(); // [ start, length, replacement ] within the tag.
			$replaced = 0;
			$href     = false;
			$rel      = null;
			$class    = '';
			foreach ( $attrs as $at ) {
				if ( 'rel' === $at['name'] ) {
					$rel = $at;
				}
				if ( 'class' === $at['name'] ) {
					$class = $at['value'];
				}
				if ( ! in_array( $at['name'], array( 'href', 'src', 'srcset', 'poster' ), true ) || -1 === $at['vstart'] ) {
					continue;
				}
				if ( 'srcset' === $at['name'] ) {
					if ( $op['unlink'] || false !== strpos( $op['to'], ',' ) ) {
						continue; // A comma would split the new URL into two srcset candidates.
					}
					$parts = explode( ',', $at['value'] );
					$hits  = 0;
					foreach ( $parts as $i => $part ) {
						if ( preg_match( '/^(\s*)(\S+)(.*)$/s', $part, $p ) ) {
							$decoded = self::decode_attr( $p[2], $json );
							if ( self::is_form( $decoded, $op['forms'] ) && ! self::keeps( $decoded, $op ) ) {
								$parts[ $i ] = $p[1] . self::encode_attr( $op['to'], $p[2], $json ) . $p[3];
								++$hits;
							}
						}
					}
					if ( $hits ) {
						$repl[]    = array( $at['vstart'], $at['vlen'], implode( ',', $parts ) );
						$replaced += $hits;
					}
					continue;
				}
				$decoded = self::decode_attr( trim( $at['value'] ), $json );
				if ( ! self::is_form( $decoded, $op['forms'] ) ) {
					continue;
				}
				if ( 'href' === $at['name'] && 'a' === $name ) {
					$href = true;
				}
				if ( $op['unlink'] || self::keeps( $decoded, $op ) ) {
					continue;
				}
				$repl[] = array( $at['vstart'], $at['vlen'], self::encode_attr( $op['to'], $at['value'], $json ) );
				++$replaced;
			}

			if ( $href && $op['unlink'] ) {
				// A Gutenberg button without its link is an invalid block.
				if ( preg_match( '/(^|\s)(wp-block-button__link|wp-element-button)(\s|$)/', $class ) ) {
					++$skip;
					continue;
				}
				// Its own closing tag: the next </a>, with no other <a> opening first.
				$after = $offset + strlen( $old );
				$close = $json ? '/<\\\\?\/a\s*>/i' : '/<\/a\s*>/i';
				if ( ! preg_match( $close, $text, $c, PREG_OFFSET_CAPTURE, $after ) || preg_match( '/<a[\s>]/i', substr( $text, $after, $c[0][1] - $after ) ) ) {
					++$skip;
					continue;
				}
				$edits[] = array( $offset, strlen( $old ), '', 1 );
				$edits[] = array( $c[0][1], strlen( $c[0][0] ), '', 0 );
				continue;
			}
			$rel_changed = false;
			if ( $href && '' !== $op['rel_strip'] && $rel && -1 !== $rel['vstart'] ) {
				$tokens = preg_split( '/\s+/', trim( $rel['value'] ), -1, PREG_SPLIT_NO_EMPTY );
				$keep   = array();
				foreach ( $tokens as $t ) {
					if ( strtolower( $t ) !== $op['rel_strip'] ) {
						$keep[] = $t;
					}
				}
				if ( count( $keep ) !== count( $tokens ) ) {
					$repl[]      = $keep ? array( $rel['vstart'], $rel['vlen'], implode( ' ', $keep ) ) : array( $rel['astart'], $rel['alen'], '' );
					$rel_changed = true;
				}
			}
			if ( ! $repl ) {
				continue;
			}
			// One edit per attribute, not one for the tag: a url() in its style
			// is an edit of its own and must not overlap.
			$counts = $replaced ? $replaced : ( $rel_changed ? 1 : 0 );
			foreach ( $repl as $r ) {
				$edits[] = array( $offset + $r[0], $r[1], $r[2], $counts );
				$counts  = 0;
			}
		}
	}

	/**
	 * Whether a matched URL stays as it is: it already is the new URL, or the
	 * change only strips rel (from and to are the same URL), in which case a
	 * relative link stays relative.
	 *
	 * @param string $decoded Matched URL.
	 * @param array  $op      Validated item.
	 * @return bool
	 */
	private static function keeps( $decoded, array $op ) {
		return $decoded === $op['to'] || ( isset( $op['from'] ) && $op['from'] === $op['to'] );
	}

	/**
	 * Rewrite CSS url(...) values (style attributes, style blocks, Elementor CSS).
	 *
	 * @param string $text  Stored value.
	 * @param array  $op    Validated item.
	 * @param array  $edits Edits collected so far (by reference): [ offset, length, replacement, matches it counts as ].
	 * @param int    $skip  Matches deliberately left alone (by reference).
	 */
	private static function rewrite_css_urls( $text, array $op, array &$edits, &$skip ) {
		if ( ! preg_match_all( '/url\(\s*(&quot;|\\\\"|"|\'|)([^"\'()\s]+?)\1\s*\)/i', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $m[2] as $u ) {
			$decoded = self::decode_attr( $u[0], true );
			if ( self::is_form( $decoded, $op['forms'] ) && ! self::keeps( $decoded, $op ) ) {
				// Brackets, semicolons or commas in a URL would end the CSS value
				// early and let the rest act as CSS, so such a URL is not written here.
				if ( preg_match( '/[();,]/', $op['to'] ) ) {
					++$skip;
					continue;
				}
				$edits[] = array( $u[1], strlen( $u[0] ), self::encode_attr( $op['to'], $u[0], true ), 1 );
			}
		}
	}

	/**
	 * Rewrite whole JSON string values that equal the URL, inside
	 * $text[$start, $start + $len). Keeps the source's escaping style.
	 *
	 * @param string $text   Stored value.
	 * @param int    $start  Span start.
	 * @param int    $len    Span length.
	 * @param bool   $block  Gutenberg block comment (escape "--", "<", ">", "&" as WordPress does).
	 * @param array  $op     Validated item.
	 * @param array  $edits  Edits collected so far (by reference).
	 */
	private static function rewrite_json_strings( $text, $start, $len, $block, array $op, array &$edits ) {
		$span = substr( $text, $start, $len );
		// Possessive ("++", "*+"): otherwise PCRE gives up on a text of about 10 KB, and every link on the page with it.
		$strings = isset( $op['rules'] ) && $op['rules'] < 2 ? '/"((?:[^"\\\\]|\\\\.)*)"/s' : '/"((?:[^"\\\\]++|\\\\.)*+)"/s';
		if ( ! preg_match_all( $strings, $span, $m, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $m[1] as $s ) {
			$raw = $s[0];
			if ( '' === $raw || strlen( $raw ) > self::MAX_URL_LEN * 6 ) {
				continue;
			}
			$decoded = json_decode( '"' . $raw . '"' );
			if ( ! is_string( $decoded ) || ! self::is_form( $decoded, $op['forms'] ) || self::keeps( $decoded, $op ) ) {
				continue;
			}
			$flags = JSON_UNESCAPED_UNICODE;
			if ( false === strpos( $raw, '\\/' ) ) {
				$flags |= JSON_UNESCAPED_SLASHES;
			}
			$enc = substr( (string) wp_json_encode( $op['to'], $flags ), 1, -1 );
			if ( $block || false !== strpos( $raw, '\\u0026' ) ) {
				$enc = str_replace( '&', '\\u0026', $enc );
			}
			if ( $block ) {
				$enc = str_replace( '--', '\\u002d\\u002d', $enc );
			}
			$edits[] = array( $start + $s[1], strlen( $raw ), $enc, 1 );
		}
	}

	/**
	 * Rewrite the links in HTML or shortcodes that a block keeps in its
	 * settings (Divi 5's text, ACF blocks). WordPress escapes quotes and
	 * brackets there, so each text is decoded, goes through the normal passes,
	 * and every edit is put back on the stored bytes it came from.
	 *
	 * @param string $span  The block's JSON.
	 * @param int    $start Where it starts in the stored value.
	 * @param array  $op    Validated item.
	 * @param array  $edits Edits collected so far (by reference).
	 * @param int    $skip  Matches deliberately left alone (by reference).
	 * @param array  $held  As for rewrite_shortcodes() (by reference).
	 */
	private static function rewrite_block_html( $span, $start, array $op, array &$edits, &$skip, array &$held ) {
		if ( ! preg_match_all( '/"((?:[^"\\\\]++|\\\\.)*+)"/s', $span, $m, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $m[1] as $s ) {
			$raw = $s[0];
			if ( false === stripos( $raw, '\\u003c' ) && false === strpbrk( $raw, '<[' ) && false === stripos( $raw, 'url(' ) ) {
				continue;
			}
			$html = json_decode( '"' . $raw . '"' );
			if ( ! is_string( $html ) ) {
				continue;
			}
			$found = array();
			self::rewrite_tags( $html, false, $op, $found, $skip );
			if ( ! $op['unlink'] ) {
				self::rewrite_css_urls( $html, $op, $found, $skip );
				self::rewrite_shortcodes( $html, false, $op, $found, $skip, $held );
			}
			if ( ! $found ) {
				continue;
			}
			sort( $found );
			$pos   = 0; // In the stored text: up to here every escape is counted.
			$shift = 0; // How much longer the stored text is so far.
			$end   = 0;
			$at    = function ( $offset ) use ( $raw, &$pos, &$shift ) {
				$escape = '/\\\\(?:u[dD][89abAB][0-9a-fA-F]{2}\\\\u[0-9a-fA-F]{4}|u[0-9a-fA-F]{4}|.)/';
				while ( preg_match( $escape, $raw, $m, PREG_OFFSET_CAPTURE, $pos ) && $m[0][1] - $shift < $offset ) {
					$pos    = $m[0][1] + strlen( $m[0][0] );
					$shift += strlen( $m[0][0] ) - strlen( json_decode( '"' . $m[0][0] . '"' ) );
				}
				return $offset + $shift;
			};
			foreach ( $found as $e ) {
				if ( $e[0] < $end ) {
					continue; // Never happens, but the offsets must be asked in order.
				}
				$end  = $e[0] + $e[1];
				$from = $at( $e[0] );
				// As serialize_block_attributes() writes it.
				$new     = strtr(
					substr( (string) wp_json_encode( $e[2], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 1, -1 ),
					array(
						'\\\\' => '\\u005c',
						'--'   => '\\u002d\\u002d',
						'<'    => '\\u003c',
						'>'    => '\\u003e',
						'&'    => '\\u0026',
						'\\"'  => '\\u0022',
					)
				);
				$edits[] = array( $start + $s[1] + $from, $at( $end ) - $from, $new, $e[3] );
			}
		}
	}

	/**
	 * An attribute value as the URL it holds: entities decoded, and in JSON
	 * the escaped slashes and \uXXXX characters undone.
	 *
	 * @param string $value Raw value.
	 * @param bool   $json  Inside a JSON string.
	 * @return string
	 */
	private static function decode_attr( $value, $json ) {
		if ( $json ) {
			$value = (string) preg_replace_callback(
				'/(?:\\\\u[0-9a-f]{4})+/i',
				function ( $m ) {
					$text = json_decode( '"' . $m[0] . '"' );
					return is_string( $text ) ? $text : $m[0];
				},
				str_replace( '\\/', '/', $value )
			);
		}
		return str_replace( array( '&amp;', '&#038;', '&#38;' ), '&', $value );
	}

	/**
	 * The new URL encoded like the value it replaces.
	 *
	 * @param string $url New URL (validated: no quotes, angle brackets or spaces).
	 * @param string $was Raw value being replaced.
	 * @param bool   $json Inside a JSON string.
	 * @return string
	 */
	private static function encode_attr( $url, $was, $json ) {
		if ( false !== strpos( $was, '&#038;' ) ) {
			$url = str_replace( '&', '&#038;', $url );
		} elseif ( false !== strpos( $was, '\\u0026' ) ) {
			$url = str_replace( '&', '\\u0026', $url );
		} elseif ( false === strpos( $was, '&' ) || false !== strpos( $was, '&amp;' ) ) {
			$url = str_replace( '&', '&amp;', $url );
		}
		if ( $json && false !== strpos( $was, '\\/' ) ) {
			$url = str_replace( '/', '\\/', $url );
		}
		return $url;
	}

	/**
	 * Apply non-overlapping edits and describe them as reversible splices.
	 *
	 * @param string $text    Original value.
	 * @param array  $edits   [ offset, length, replacement, matches it counts as ] on $text, any order.
	 * @param int    $skip    Matches left alone.
	 * @return array { text, count, skipped, splices }
	 */
	public static function splice( $text, array $edits, $skip ) {
		usort(
			$edits,
			function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);
		$out     = '';
		$count   = 0;
		$pos     = 0;
		$end     = 0;
		$splices = array();
		foreach ( $edits as $e ) {
			if ( $e[0] < $end ) {
				continue; // Overlaps an earlier edit; never happens with the passes above, but never corrupt.
			}
			$end = $e[0] + $e[1]; // Before the trimming below, which may leave $pos at its start.
			// Keep only the bytes that differ: a rewritten tag usually changes
			// one attribute, and the log stores each splice's original text,
			// so a long tag would otherwise be stored whole.
			$old     = substr( $text, $e[0], $e[1] );
			$old_len = strlen( $old );
			$new_len = strlen( $e[2] );
			$max     = min( $old_len, $new_len );
			$keep    = 0;
			while ( $keep < $max && $old[ $keep ] === $e[2][ $keep ] ) {
				++$keep;
			}
			$tail = 0;
			while ( $tail < $max - $keep && $old[ $old_len - 1 - $tail ] === $e[2][ $new_len - 1 - $tail ] ) {
				++$tail;
			}
			// Never cut inside a UTF-8 character ("ü" and "ö" share their first
			// byte): wpdb refuses to store half of one, and the log entry that
			// Undo needs would be lost.
			while ( $keep > 0 && ( self::is_mid_char( $old, $keep ) || self::is_mid_char( $e[2], $keep ) ) ) {
				--$keep;
			}
			while ( $tail > 0 && self::is_mid_char( $old, $old_len - $tail ) ) {
				--$tail;
			}
			$e         = array( $e[0] + $keep, $old_len - $keep - $tail, substr( $e[2], $keep, $new_len - $keep - $tail ), $e[3] );
			$out      .= substr( $text, $pos, $e[0] - $pos );
			$splices[] = array( strlen( $out ), strlen( $e[2] ), substr( $text, $e[0], $e[1] ) );
			$out      .= $e[2];
			$count    += $e[3];
			$pos       = $e[0] + $e[1];
		}
		$out .= substr( $text, $pos );
		return array(
			'text'    => $out,
			'count'   => (int) $count,
			'skipped' => (int) $skip,
			'splices' => $splices,
		);
	}

	/**
	 * Whether a byte offset falls inside a UTF-8 character.
	 *
	 * @param string $text   Text.
	 * @param int    $offset Byte offset, up to the text's length.
	 * @return bool
	 */
	private static function is_mid_char( $text, $offset ) {
		return isset( $text[ $offset ] ) && 0x80 === ( ord( $text[ $offset ] ) & 0xC0 );
	}

	/**
	 * Undo splices on the value they produced.
	 *
	 * @param string $text    Value as rewrite() left it.
	 * @param array  $splices From rewrite().
	 * @return string The original value.
	 */
	public static function unsplice( $text, array $splices ) {
		for ( $i = count( $splices ) - 1; $i >= 0; $i-- ) {
			$text = substr_replace( $text, (string) $splices[ $i ][2], (int) $splices[ $i ][0], (int) $splices[ $i ][1] );
		}
		return $text;
	}

	/**
	 * Run a batch: validate, find targets, rewrite (or preview on dry_run),
	 * log one change entry per item that changed anything.
	 *
	 * @param mixed  $changes Raw items.
	 * @param bool   $dry_run Preview only.
	 * @param string $source  Actor for the change log.
	 * @return array|WP_Error Per-item results.
	 */
	public static function run( $changes, $dry_run, $source ) {
		if ( ! is_array( $changes ) || ! $changes ) {
			return self::error( 'ccc_empty_batch', __( 'changes must be a non-empty array.', 'crawl-cove-connector' ) );
		}
		if ( count( $changes ) > CrawlCove_Service::MAX_BATCH ) {
			/* translators: %d: maximum number of changes allowed per request */
			return self::error( 'ccc_batch_too_big', sprintf( __( 'At most %d changes per request.', 'crawl-cove-connector' ), CrawlCove_Service::MAX_BATCH ) );
		}

		$results = array();
		foreach ( array_values( $changes ) as $i => $item ) {
			$op = self::validate( $item );
			if ( is_wp_error( $op ) ) {
				$results[] = array(
					'index'   => $i,
					'ok'      => false,
					'error'   => $op->get_error_code(),
					'message' => $op->get_error_message(),
				);
				continue;
			}
			self::$fields_checked = true;

			$left    = array();
			$targets = self::targets( $op, $left );
			if ( is_wp_error( $targets ) ) {
				$results[] = array(
					'index'   => $i,
					'ok'      => false,
					'error'   => $targets->get_error_code(),
					'message' => $targets->get_error_message(),
				);
				continue;
			}

			$done    = array();
			$skipped = 0;
			foreach ( $targets as $t ) {
				$value = self::read( $t );
				if ( null === $value ) {
					continue;
				}
				$r        = self::rewrite( $value, self::format( $t ), $op );
				$skipped += $r['skipped'];
				if ( $op['unlink'] ) {
					// Only an <a> tag can be unlinked. A menu item, an image or a
					// page builder's button setting keeps the address.
					$still  = self::found( $r['text'], $t, $op ) - $r['skipped'];
					$left[] = array( $t['where'], $still, 'cannot_unlink' );
				}
				foreach ( $r['held'] as $shortcode => $n ) {
					$left[] = array( $t['where'], $n, 'not_supported', $shortcode );
				}
				if ( ! $r['count'] ) {
					continue;
				}
				$done[] = $t + array(
					'count'     => $r['count'],
					'was'       => $value,
					'text'      => $r['text'],
					'splices'   => $r['splices'],
					// Links to the new URL already there before this change: a
					// forced revert could not tell them from ours.
					'to_before' => '' === $op['to'] ? 0 : self::rewrite( $value, self::format( $t ), self::reverse( $op ) )['count'],
				);
			}
			if ( 'site' === $op['scope'] && count( $done ) > self::MAX_SITE_TARGETS ) {
				$results[] = array(
					'index'   => $i,
					'ok'      => false,
					'error'   => 'ccc_too_many_targets',
					/* translators: 1: number of places the link was found, 2: the limit */
					'message' => sprintf( __( 'The link is in %1$d places, more than the %2$d one change may edit. Fix it page by page instead.', 'crawl-cove-connector' ), count( $done ), self::MAX_SITE_TARGETS ),
				);
				continue;
			}

			$result = array(
				'index'          => $i,
				'ok'             => true,
				'dry_run'        => (bool) $dry_run,
				'scope'          => $op['scope'],
				'from'           => $op['from'],
				'to'             => $op['to'],
				'unlink'         => $op['unlink'],
				'changed'        => (bool) $done,
				'count'          => array_sum( wp_list_pluck( $done, 'count' ) ),
				'skipped'        => $skipped,
				'locations'      => self::locations( $done ),
				'posts'          => self::posts( $done ),
				'left'           => self::left( $left ),

				'fields_checked' => self::$fields_checked,
			);
			if ( 'page' === $op['scope'] ) {
				$result['post_id'] = $op['post_id'];
			}

			if ( ! $dry_run && $done ) {
				$stored = array();
				foreach ( $done as $d ) {
					$row = array(
						'post_id'   => $d['post_id'],
						'where'     => $d['where'],
						'count'     => $d['count'],
						'hash'      => md5( $d['text'] ),
						'splices'   => $d['splices'],
						'to_before' => $d['to_before'],
					);
					if ( isset( $d['widget'] ) ) {
						$row['widget'] = $d['widget'];
					}
					$stored[] = $row;
				}
				// Logged before anything is written: no undo record, no change.
				$entry = CrawlCove_Change_Log::record_entry(
					array(
						'kind'      => 'replace_urls',
						'post_id'   => $op['post_id'],
						'field'     => 'links',
						'from'      => $op['from'],
						'to'        => $op['to'],
						'scope'     => $op['scope'],
						'unlink'    => $op['unlink'],
						'rel_strip' => $op['rel_strip'],
						'targets'   => $stored,

						'rules'     => self::RULES,
					),
					$source
				);
				if ( is_wp_error( $entry ) ) {
					$results[] = array(
						'index'   => $i,
						'ok'      => false,
						'error'   => $entry->get_error_code(),
						'message' => $entry->get_error_message(),
					);
					continue;
				}
				$failed = 0;
				foreach ( $done as $k => $d ) {
					if ( ! self::write( $d, $d['text'], $d['was'] ) ) {
						unset( $done[ $k ], $stored[ $k ] );
						++$failed;
					}
				}
				if ( ! $done ) {
					CrawlCove_Change_Log::amend( $entry['id'], null );
					$error     = CrawlCove_Change_Log::write_failed();
					$results[] = array(
						'index'   => $i,
						'ok'      => false,
						'error'   => $error->get_error_code(),
						'message' => $error->get_error_message(),
					);
					continue;
				}
				if ( $failed ) {
					CrawlCove_Change_Log::amend( $entry['id'], array( 'targets' => array_values( $stored ) ) );
					$result['failed']    = $failed;
					$result['count']     = array_sum( wp_list_pluck( $done, 'count' ) );
					$result['locations'] = self::locations( $done );
					$result['posts']     = self::posts( $done );
				}
				self::purge( $stored );
				$result['change_id'] = $entry['id'];
			}
			$results[] = $result;
		}
		return $results;
	}

	/**
	 * Per-location totals for a reply.
	 *
	 * @param array $done Rewritten targets.
	 * @return array[] [ { where, count } ]
	 */
	private static function locations( array $done ) {
		$by = array();
		foreach ( $done as $d ) {
			$by[ $d['where'] ] = ( isset( $by[ $d['where'] ] ) ? $by[ $d['where'] ] : 0 ) + $d['count'];
		}
		$out = array();
		foreach ( $by as $where => $n ) {
			$out[] = array(
				'where' => $where,
				'count' => $n,
			);
		}
		return $out;
	}

	/**
	 * Links that were found and stay, added up per location and reason.
	 *
	 * @param array[] $left Rows of [ where, count, reason, name? ].
	 * @return array[] [ { where, count, reason, names? } ]
	 */
	private static function left( array $left ) {
		$by = array();
		foreach ( $left as $l ) {
			if ( $l[1] <= 0 ) {
				continue;
			}
			$key   = $l[0] . '|' . $l[2];
			$names = isset( $by[ $key ]['names'] ) ? $by[ $key ]['names'] : array();

			$by[ $key ] = array(
				'where'  => $l[0],
				'count'  => $l[1] + ( isset( $by[ $key ] ) ? $by[ $key ]['count'] : 0 ),
				'reason' => $l[2],
			);
			if ( isset( $l[3] ) ) {
				$by[ $key ]['names'] = array_slice( array_values( array_unique( array_merge( $names, array( $l[3] ) ) ) ), 0, self::MAX_FIELD_NAMES );
			}
		}
		return array_values( $by );
	}

	/**
	 * How many links to the old URL a value holds, whether or not this change
	 * could edit them.
	 *
	 * @param string $value  Stored value.
	 * @param array  $target Location.
	 * @param array  $op     Validated item.
	 * @return int
	 */
	private static function found( $value, array $target, array $op ) {
		if ( $op['unlink'] ) {
			$op['unlink'] = false;
			$op['to']     = 'about:blank'; // Never written; only matches are counted.
		}
		$r = self::rewrite( $value, self::format( $target ), $op );
		return $r['count'] + $r['skipped'] + array_sum( $r['held'] );
	}

	/**
	 * Per-post breakdown for a reply.
	 *
	 * @param array $done Rewritten targets.
	 * @return array[] [ { post_id, locations: [ { where, count } ] } ]
	 */
	private static function posts( array $done ) {
		$by = array();
		foreach ( $done as $d ) {
			$by[ $d['post_id'] ][] = array(
				'where' => $d['where'],
				'count' => $d['count'],
			);
		}
		$out = array();
		foreach ( $by as $post_id => $locations ) {
			$out[] = array(
				'post_id'   => (int) $post_id,
				'locations' => $locations,
			);
		}
		return $out;
	}

	/**
	 * Every location this change may edit.
	 *
	 * @param array   $op   Validated item.
	 * @param array[] $left Filled with what was found where this user may not edit: [ where, count, reason ].
	 * @return array[]|WP_Error [ { post_id (minus the term id for a term, 0 for a widget), where, widget? } ]
	 */
	private static function targets( array $op, array &$left ) {
		if ( 'page' === $op['scope'] ) {
			self::fields( $op, array( get_post_type( $op['post_id'] ) ), $left );
			$out       = array(
				array(
					'post_id' => $op['post_id'],
					'where'   => 'content',
				),
			);
			$elementor = array(
				'post_id' => $op['post_id'],
				'where'   => 'elementor',
			);
			if ( null !== self::read( $elementor ) ) {
				$out[] = $elementor;
			}
			foreach ( $out as $t ) {
				if ( self::found( (string) self::read( $t ), $t, $op ) ) {
					return $out;
				}
			}
			// The page does not hold the link. Name the shared places that do
			// rather than change every other page that shows them.
			$patterns = self::patterns_in( $op['post_id'] );
			foreach ( self::shared( self::likes( $op['from'] ) ) as $t ) {
				if ( 'term' !== $t['where'] && self::is_public( $t ) && ( 'pattern' !== $t['where'] || in_array( $t['post_id'], $patterns, true ) ) ) {
					$left[] = array( $t['where'], self::found( (string) self::read( $t ), $t, $op ), 'shared' );
				}
			}
			self::settings( $op, $left );
			return $out;
		}

		global $wpdb;
		$types = array();
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) ) {
				$types[] = $type;
			}
		}
		$likes    = self::likes( $op['from'] );
		$in_post  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$in_meta  = implode( ' OR ', array_fill( 0, count( $likes ), 'm.meta_value LIKE %s' ) );
		$type_in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$state_in = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
		$args     = array_merge( $types, self::STATUSES );
		$out      = array();
		if ( $types ) {
			// Only %s placeholder lists are interpolated; every value goes through prepare().
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($type_in) AND post_status IN ($state_in) AND ($in_post) ORDER BY ID", array_merge( $args, $likes ) ) );
			foreach ( $ids as $id ) {
				$out[] = array(
					'post_id' => (int) $id,
					'where'   => 'content',
				);
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type IN ($type_in) AND p.post_status IN ($state_in) AND m.meta_key = %s AND ($in_meta) ORDER BY p.ID", array_merge( $args, array( self::ELEMENTOR_KEY ), $likes ) ) );
			// phpcs:enable
			foreach ( $ids as $id ) {
				$out[] = array(
					'post_id' => (int) $id,
					'where'   => 'elementor',
				);
			}
		}
		$out = array_merge( $out, self::shared( $likes ) );

		$keep   = array();
		$denied = array();
		foreach ( $out as $t ) {
			if ( self::can_edit( $t ) ) {
				$keep[] = $t;
				// The LIKE pre-filter is coarse; stop before reading thousands of rows.
				if ( count( $keep ) > self::MAX_SITE_TARGETS * 5 ) {
					/* translators: 1: number of places the link was found, 2: the limit */
					return self::error( 'ccc_too_many_targets', sprintf( __( 'The link is in %1$d places, more than the %2$d one change may edit. Fix it page by page instead.', 'crawl-cove-connector' ), count( $out ), self::MAX_SITE_TARGETS ) );
				}
			} else {
				$denied[] = $t;
				if ( $t['post_id'] > 0 ) {
					// The rights check loaded the whole post. An Author on a large
					// site is refused thousands of them in one request.
					wp_cache_delete( $t['post_id'], 'posts' );
				}
			}
		}
		// Menus, footers and widgets first, as those are on every page. The
		// search is coarse, so stop before reading thousands of rows.
		foreach ( array_slice( array_reverse( $denied ), 0, self::MAX_SITE_TARGETS * 5 ) as $t ) {
			if ( self::is_public( $t ) ) {
				$left[] = array( $t['where'], self::found( (string) self::read( $t ), $t, $op ), 'not_allowed' );
			}
		}
		if ( $types ) {
			self::fields( $op, $types, $left );
		}
		self::settings( $op, $left );
		return $keep;
	}

	/**
	 * Name the custom fields and page builder data (ACF, Beaver Builder,
	 * Bricks) that hold the link. This class does not write those, and
	 * without a word about them a change looks complete while the page still
	 * links to the old URL. Only posts this user may edit are named.
	 *
	 * @param array    $op    Validated item.
	 * @param string[] $types The post types to look in.
	 * @param array[]  $left  Filled: [ where, count, reason, field name ].
	 */
	private static function fields( array $op, array $types, array &$left ) {
		global $wpdb;
		$likes = self::likes( $op['from'] );
		if ( ! $likes ) {
			return;
		}
		if ( self::$field_seconds >= self::MAX_FIELD_SECONDS ) {
			self::$fields_checked = false;
			return;
		}
		$start    = microtime( true );
		$in_meta  = implode( ' OR ', array_fill( 0, count( $likes ), 'm.meta_value LIKE %s' ) );
		$not_key  = implode( ' AND ', array_fill( 0, count( self::NOT_A_LINK_FIELD ), 'm.meta_key NOT LIKE %s' ) );
		$states   = $op['post_id'] ? array( get_post( $op['post_id'] )->post_status ) : self::STATUSES;
		$type_in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$state_in = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$args     = array_merge( array( $op['post_id'], $op['post_id'] ), $types, $states, str_replace( '_', '\\_', self::NOT_A_LINK_FIELD ), $likes, array( self::MAX_FIELDS + 1 ) );
		// Values can be megabytes, so they are read one by one below. Only placeholder lists are interpolated.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_id, m.post_id, m.meta_key FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE ( %d = 0 OR p.ID = %d ) AND p.post_type IN ($type_in) AND p.post_status IN ($state_in) AND $not_key AND ($in_meta) LIMIT %d", $args ) );
		if ( count( $rows ) > self::MAX_FIELDS ) {
			self::$fields_checked = false;
			array_pop( $rows );
		}
		foreach ( $rows as $row ) {
			if ( ! current_user_can( 'edit_post', (int) $row->post_id ) ) {
				continue;
			}
			$value  = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $row->meta_id ) );
			$left[] = array( 'field', self::found_in_field( (string) $value, $op ), 'not_supported', $row->meta_key );
		}
		// phpcs:enable
		self::$field_seconds += microtime( true ) - $start;
	}

	/**
	 * What one post's other fields hold and keep, for a change that is not
	 * about links (image alt text).
	 *
	 * @param int      $post_id Post id.
	 * @param string   $url     The address to look for.
	 * @param callable $counter Given a string and whether it is JSON, how many it holds.
	 * @return array[] As the `left` of a reply.
	 */
	public static function left_in_fields( $post_id, $url, $counter ) {
		$left = array();
		$op   = array(
			'post_id' => (int) $post_id,
			'from'    => $url,
			'counter' => $counter,
		);
		self::fields( $op, array( get_post_type( $post_id ) ), $left );
		return self::left( $left );
	}

	/**
	 * The same for what every page shows: the theme's own settings (a header
	 * button) and ACF options pages. Only for a user who may change those.
	 *
	 * @param array   $op   Validated item.
	 * @param array[] $left Filled: [ where, count, reason, setting name ].
	 */
	private static function settings( array $op, array &$left ) {
		$likes = self::likes( $op['from'] );
		if ( ! $likes || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		$theme  = get_template();
		$option = isset( self::THEME_OPTIONS[ $theme ] ) ? get_option( self::THEME_OPTIONS[ $theme ] ) : array();
		foreach ( array( get_theme_mods(), $option ) as $settings ) {
			foreach ( is_array( $settings ) ? $settings : array() as $name => $value ) {
				$left[] = array( 'theme', self::found_in_field( $value, $op ), 'not_supported', (string) $name );
			}
		}

		global $wpdb;
		$in   = implode( ' OR ', array_fill( 0, count( $likes ), 'option_value LIKE %s' ) );
		$args = array_merge( array( $wpdb->esc_like( 'options_' ) . '%' ), $likes, array( self::MAX_FIELDS + 1 ) );
		// No core API searches options. Only %s placeholder lists are interpolated.
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND ($in) LIMIT %d", $args ) );
		if ( count( $rows ) > self::MAX_FIELDS ) {
			self::$fields_checked = false;
			array_pop( $rows );
		}
		foreach ( $rows as $row ) {
			$left[] = array( 'field', self::found_in_field( $row->option_value, $op ), 'not_supported', substr( $row->option_name, 8 ) );
		}
	}

	/**
	 * How many links to the old URL a field holds: a URL on its own, HTML, or
	 * a list of either, stored as PHP or JSON. Read only.
	 *
	 * @param mixed $value Stored value, or a setting WordPress already unserialized.
	 * @param array $op    Validated item, or { counter } as in left_in_fields().
	 * @return int
	 */
	public static function found_in_field( $value, array $op ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			// Another plugin's data: no class of it is ever loaded.
			$value = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		}
		$count = 0;
		$queue = array( $value );
		$next  = 0;
		$seen  = array();
		while ( $queue && $next < self::MAX_FIELD_ITEMS ) {
			$item = $queue[ $next ];
			unset( $queue[ $next++ ] );
			if ( is_object( $item ) ) {
				if ( isset( $seen[ spl_object_id( $item ) ] ) ) {
					continue; // Refers to itself.
				}
				$seen[ spl_object_id( $item ) ] = $item;
				$item                           = (array) $item;
			}
			if ( is_array( $item ) ) {
				foreach ( $item as $child ) {
					$queue[] = $child;
				}
			} elseif ( is_string( $item ) ) {
				// JSON is scanned as text: anybody who may write a draft can
				// store some, and decoding takes 70 times its size in memory.
				$json = 1 === preg_match( '/^\s*(\[\s*[\[{"]|\{\s*")/', $item );
				if ( $json ) {
					list( $item, $inner ) = self::json_in_json( $item );
					foreach ( $inner as $text ) {
						$queue[] = $text;
					}
				}
				if ( isset( $op['counter'] ) ) {
					$count += call_user_func( $op['counter'], $item, $json );
					continue;
				}
				$plain  = false === strpos( $item, '<' ) && ! preg_match( '/\[[a-zA-Z][\w-]*\s/', $item ) && false === stripos( $item, 'url(' );
				$where  = $plain ? 'menu' : 'field';
				$count += self::found( $item, array( 'where' => $json ? 'elementor' : $where ), $op );
			}
		}
		if ( $queue ) {
			self::$fields_checked = false;
		}
		return $count;
	}

	/**
	 * Take out the JSON strings that hold JSON themselves, which is how
	 * Breakdance keeps a page. Not with one pattern: PCRE gives up on a string
	 * of several MB.
	 *
	 * @param string $json JSON text.
	 * @return array { the text without them, what they held (decoded once) }
	 */
	private static function json_in_json( $json ) {
		$out   = '';
		$inner = array();
		$done  = 0;
		$pos   = 0;
		$size  = strlen( $json );
		while ( preg_match( '/"(?:\s|\\\\[nrt]|\[)*+\{(?:\s|\\\\[nrt])*+\\\\"/', $json, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			$start = $m[0][1] + 1;
			$pos   = $start;
			while ( $pos < $size && '"' !== $json[ $pos ] ) {
				$pos += '\\' === $json[ $pos ] ? 2 : strcspn( $json, '"\\', $pos );
			}
			$text = $pos < $size ? json_decode( substr( $json, $start - 1, $pos - $start + 2 ) ) : null;
			if ( is_string( $text ) ) {
				$inner[] = $text;
				$out    .= substr( $json, $done, $start - $done );
				$done    = $pos;
			} else {
				self::$fields_checked = false; // Broken, so what it holds is not known.
			}
			if ( $pos >= $size ) {
				break;
			}
		}
		return array( $out . substr( $json, $done ), $inner );
	}

	/**
	 * The LIKE patterns that find every stored spelling of a URL.
	 *
	 * @param string $from Absolute URL.
	 * @return string[]
	 */
	private static function likes( $from ) {
		global $wpdb;
		$likes = array();
		foreach ( self::needles( $from ) as $needle ) {
			// Tables from before WordPress 4.2 cannot hold an emoji, and wpdb
			// refuses a whole query that looks for one.
			if ( preg_match( '/[\xF0-\xF4]/', $needle ) && $needle !== $wpdb->strip_invalid_text_for_column( $wpdb->posts, 'post_content', $needle ) ) {
				continue;
			}
			$likes[] = '%' . $wpdb->esc_like( $needle ) . '%';
		}
		return $likes;
	}

	/**
	 * Every place that many pages show and that may hold the URL: patterns,
	 * templates, menus, term descriptions and widgets.
	 *
	 * @param string[] $likes From likes().
	 * @return array[] As targets().
	 */
	private static function shared( array $likes ) {
		global $wpdb;
		$out     = array();
		$in_post = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$in_term = implode( ' OR ', array_fill( 0, count( $likes ), 'description LIKE %s' ) );
		$in_meta = implode( ' OR ', array_fill( 0, count( $likes ), 'm.meta_value LIKE %s' ) );
		// No core API searches these with LIKE. Only %s placeholder lists are interpolated.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$parts = array_keys( self::PARTS );
		$in    = implode( ',', array_fill( 0, count( $parts ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status = 'publish' AND ($in_post) ORDER BY ID", array_merge( $parts, $likes ) ) );
		$menus = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'nav_menu_item' AND m.meta_key = %s AND ($in_meta) ORDER BY p.ID", array_merge( array( self::MENU_KEY ), $likes ) ) );
		$taxes = array_values( get_taxonomies( array( 'public' => true ) ) );
		$in    = implode( ',', array_fill( 0, count( $taxes ), '%s' ) );
		$terms = $taxes ? $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ($in) AND ($in_term) ORDER BY term_id", array_merge( $taxes, $likes ) ) ) : array();
		// phpcs:enable
		foreach ( $rows as $row ) {
			// A template saved for another theme is not on the site.
			if ( 'template' === self::PARTS[ $row->post_type ] && ! has_term( get_stylesheet(), 'wp_theme', (int) $row->ID ) ) {
				continue;
			}
			$out[] = array(
				'post_id' => (int) $row->ID,
				'where'   => self::PARTS[ $row->post_type ],
			);
		}
		foreach ( $menus as $id ) {
			$out[] = array(
				'post_id' => (int) $id,
				'where'   => 'menu',
			);
		}
		foreach ( $terms as $id ) {
			$out[] = array(
				'post_id' => - (int) $id,
				'where'   => 'term',
			);
		}
		return array_merge( $out, self::widgets() );
	}

	/**
	 * The synced patterns a post shows, patterns inside patterns included.
	 *
	 * @param int $post_id Post id.
	 * @return int[]
	 */
	public static function patterns_in( $post_id ) {
		$found = array();
		$queue = array( (int) $post_id );
		while ( $queue ) {
			$post = get_post( array_shift( $queue ) );
			if ( ! $post || ! preg_match_all( '/<!--\s+wp:block\s+\{[^>]*?"ref":\s*(\d+)/', (string) $post->post_content, $m ) ) {
				continue;
			}
			foreach ( array_map( 'intval', $m[1] ) as $id ) {
				if ( ! in_array( $id, $found, true ) && 'wp_block' === get_post_type( $id ) && 'publish' === get_post_status( $id ) ) {
					$found[] = $id;
					$queue[] = $id;
				}
			}
		}
		return $found;
	}

	/**
	 * Every core widget in the theme's sidebars that can hold a link. Widgets
	 * sit in one option per type, so they are read rather than searched for.
	 *
	 * @return array[] [ { post_id: 0, where, widget } ], widget being its id, such as "block-3".
	 */
	private static function widgets() {
		$out = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $ids ) {
			if ( ! is_registered_sidebar( $sidebar ) || ! is_array( $ids ) ) {
				continue;
			}
			foreach ( array_filter( $ids, 'is_string' ) as $id ) {
				$t = array(
					'post_id' => 0,
					'where'   => 'widget',
					'widget'  => $id,
				);
				if ( null !== self::read( $t ) ) {
					$out[] = $t;
				}
			}
		}
		return $out;
	}

	/**
	 * A widget id as its type and number.
	 *
	 * @param string $id Such as "block-3".
	 * @return array|null [ type, number ], or null when it is not one of WIDGETS.
	 */
	private static function widget_parts( $id ) {
		return preg_match( '/^(.+)-(\d+)$/', $id, $m ) && isset( self::WIDGETS[ $m[1] ] ) ? array( $m[1], (int) $m[2] ) : null;
	}

	/**
	 * How a location stores its links, for rewrite().
	 *
	 * @param array $target Location.
	 * @return string 'menu' when the whole value is one URL, else its where.
	 */
	private static function format( array $target ) {
		return isset( $target['widget'] ) && 0 === strpos( $target['widget'], 'media_image-' ) ? 'menu' : $target['where'];
	}

	/**
	 * Whether visitors can see a location, so that its links may be counted for
	 * a user who cannot edit it. The count must not tell an Author what
	 * somebody else's draft links to.
	 *
	 * @param array $target Location.
	 * @return bool
	 */
	private static function is_public( array $target ) {
		$id = (int) $target['post_id'];
		if ( $id <= 0 ) {
			return true; // Terms and widgets have no draft state.
		}
		if ( 'pattern' === $target['where'] && 'unsynced' === get_post_meta( $id, 'wp_pattern_sync_status', true ) ) {
			return false; // Copied into a page when used, never shown itself.
		}
		return 'publish' === get_post_status( $id ) && empty( get_post( $id )->post_password );
	}

	/**
	 * Whether the current user may edit a location.
	 *
	 * @param array $target Location.
	 * @return bool
	 */
	private static function can_edit( array $target ) {
		if ( 'menu' === $target['where'] || 'widget' === $target['where'] ) {
			return current_user_can( 'edit_theme_options' );
		}
		if ( 'term' === $target['where'] ) {
			return current_user_can( 'edit_term', - (int) $target['post_id'] );
		}
		return current_user_can( 'edit_post', (int) $target['post_id'] );
	}

	/**
	 * A literal piece of the URL that every stored form of it contains
	 * (escaped slashes and entities included), for a coarse LIKE pre-filter.
	 * It keeps the character before it, so "/london" does not match every post
	 * that mentions the word; "&" is left out, as it is stored in several ways.
	 *
	 * @param string $from Absolute URL.
	 * @return string
	 */
	public static function needle( $from ) {
		$best = '';
		$path = (string) wp_parse_url( $from, PHP_URL_PATH ) . '?' . (string) wp_parse_url( $from, PHP_URL_QUERY );
		preg_match_all( '#([/?&=]?)([^/?&=\#]+)#', $path, $pieces, PREG_SET_ORDER );
		$len = 0;
		foreach ( $pieces as $piece ) {
			if ( strlen( $piece[2] ) > $len ) {
				$len  = strlen( $piece[2] );
				$best = ( '&' === $piece[1] ? '' : $piece[1] ) . $piece[2];
			}
		}
		return '' !== $best ? $best : (string) wp_parse_url( $from, PHP_URL_HOST );
	}

	/**
	 * The needle in every spelling a stored URL may use: as sent, written out,
	 * encoded in either case, with JSON's \uXXXX escapes, and encoded whole.
	 *
	 * @param string $from Absolute URL.
	 * @return string[]
	 */
	public static function needles( $from ) {
		$needle = self::needle( $from );
		$upper  = self::spell( $needle );
		$plain  = self::written_out( $upper );
		$json   = substr( (string) wp_json_encode( $plain, JSON_UNESCAPED_SLASHES ), 1, -1 );
		// The last ones are how WPBakery stores a link, and a link in a group.
		$once = rawurlencode( $plain );
		return array_values( array_unique( array( $needle, $upper, strtolower( $upper ), $plain, $json, $once, rawurlencode( $upper ), rawurlencode( $once ) ) ) );
	}

	/**
	 * Read one stored location raw; null when it does not exist.
	 *
	 * @param array $target Location: post_id, where and, for a widget, widget.
	 * @return string|null
	 */
	public static function read( array $target ) {
		$id = (int) $target['post_id'];
		if ( 'widget' === $target['where'] ) {
			$parts = self::widget_parts( $target['widget'] );
			$all   = $parts ? get_option( 'widget_' . $parts[0] ) : null;
			if ( ! is_array( $all ) || ! isset( $all[ $parts[1] ] ) || ! is_array( $all[ $parts[1] ] ) ) {
				return null;
			}
			$key = self::WIDGETS[ $parts[0] ];
			return isset( $all[ $parts[1] ][ $key ] ) && is_string( $all[ $parts[1] ][ $key ] ) ? $all[ $parts[1] ][ $key ] : null;
		}
		if ( 'term' === $target['where'] ) {
			$term = get_term( -$id );
			return $term && ! is_wp_error( $term ) ? (string) $term->description : null;
		}
		if ( 'menu' !== $target['where'] && 'elementor' !== $target['where'] ) {
			$post = get_post( $id );
			return $post ? (string) $post->post_content : null;
		}
		$key = 'menu' === $target['where'] ? self::MENU_KEY : self::ELEMENTOR_KEY;
		if ( ! metadata_exists( 'post', $id, $key ) ) {
			return null;
		}
		$value = get_post_meta( $id, $key, true );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Write one location. post_content goes straight to the row: wp_update_post()
	 * would run the whole body through kses as this user and strip an admin's
	 * embeds (the 0.10.8 lesson), and the only bytes that change here are
	 * validated URLs and removed anchor tags. A term's description likewise.
	 *
	 * Only while the location still holds the text the new value was made from.
	 * A site-wide change reads up to 200 places before it writes the first, and
	 * somebody saving one of those pages in between would lose their edit.
	 *
	 * @param array  $target Location, as for read().
	 * @param string $text   New value.
	 * @param string $was    The value read() gave.
	 * @return bool Whether the location holds the new value.
	 */
	public static function write( array $target, $text, $was ) {
		global $wpdb;
		$post_id = (int) $target['post_id'];
		$where   = $target['where'];
		if ( 'widget' === $where ) {
			return self::write_widget( $target, $text, $was );
		}
		// The WHERE below compares as the column does, where MySQL takes "Cafe"
		// for "Café". Compare the stored bytes first, read past the caches.
		wp_cache_delete( abs( $post_id ), 'term' === $where ? 'terms' : 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		$now = self::read( $target );
		if ( $now !== $was ) {
			return $now === $text;
		}
		if ( 'term' === $where ) {
			$term = get_term( -$post_id );
			if ( ! $term || is_wp_error( $term ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- writes the description only; wp_update_term() would run it through kses.
			$done = $wpdb->update(
				$wpdb->term_taxonomy,
				array( 'description' => $text ),
				array(
					'term_taxonomy_id' => $term->term_taxonomy_id,
					'description'      => $was,
				)
			);
			clean_term_cache( $term->term_id, $term->taxonomy );
			return $done || ( 0 === $done && self::read( $target ) === $text );
		}
		if ( 'menu' !== $where && 'elementor' !== $where ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- writes post_content only; wp_update_post() would also rewrite the modified date and fire save hooks.
			$done = $wpdb->update(
				$wpdb->posts,
				array( 'post_content' => $text ),
				array(
					'ID'           => $post_id,
					'post_content' => $was,
				)
			);
			clean_post_cache( $post_id );
			// No row matched: either edited since, or it already reads this way.
			return $done || ( 0 === $done && self::read( $target ) === $text );
		}
		$done = update_post_meta( $post_id, 'menu' === $where ? self::MENU_KEY : self::ELEMENTOR_KEY, wp_slash( $text ), $was );
		if ( ! $done ) {
			wp_cache_delete( $post_id, 'post_meta' );
			$done = self::read( $target ) === $text; // As above.
		}
		if ( 'elementor' === $where ) {
			// Elementor renders from per-element and CSS caches; drop both so
			// the next view rebuilds them from the new data.
			delete_post_meta( $post_id, '_elementor_element_cache' );
			delete_post_meta( $post_id, '_elementor_css' );
		}
		return $done;
	}

	/**
	 * Write one widget. All widgets of a type share one option, so it is read
	 * afresh under the change log's lock and only this widget's setting is
	 * replaced in it.
	 *
	 * @param array  $target Location, as for read().
	 * @param string $text   New value.
	 * @param string $was    The value read() gave.
	 * @return bool Whether the widget holds the new value.
	 */
	private static function write_widget( array $target, $text, $was ) {
		$parts = self::widget_parts( $target['widget'] );
		if ( ! $parts ) {
			return false;
		}
		$option = 'widget_' . $parts[0];
		$lock   = CrawlCove_Change_Log::lock( array( $option ) );
		if ( self::read( $target ) === $was ) {
			$all = get_option( $option );
			$all[ $parts[1] ][ self::WIDGETS[ $parts[0] ] ] = $text;
			update_option( $option, $all );
		}
		CrawlCove_Change_Log::unlock( $lock );
		return self::read( $target ) === $text;
	}

	/**
	 * Purge page caches for what was written: each post, and the whole site
	 * when something shown on many pages (a menu, a footer) changed.
	 *
	 * @param array $targets Written targets.
	 */
	private static function purge( array $targets ) {
		$full = false;
		$seen = array();
		foreach ( $targets as $t ) {
			if ( 'content' !== $t['where'] && 'elementor' !== $t['where'] ) {
				$full = true;
				continue;
			}
			if ( ! isset( $seen[ $t['post_id'] ] ) ) {
				$seen[ $t['post_id'] ] = true;
				CrawlCove_Service::invalidate_caches_for( (int) $t['post_id'] );
			}
		}
		if ( $full ) {
			CrawlCove_Service::invalidate_caches_for( CrawlCove_Service::HOME_ID );
		}
	}

	/**
	 * Whether the current user may edit every location a logged replace touched.
	 *
	 * @param array $entry Change log entry (kind replace_urls).
	 * @return bool
	 */
	public static function can_edit_entry( array $entry ) {
		$targets = isset( $entry['targets'] ) && is_array( $entry['targets'] ) ? $entry['targets'] : array();
		$any     = false;
		foreach ( $targets as $t ) {
			if ( self::can_edit( $t ) ) {
				$any = true;
			} elseif ( null !== self::read( $t ) ) {
				return false;
			}
			// A place that is gone must not block the Undo of the others.
		}
		return $any;
	}

	/**
	 * Whether a forced revert of this entry could succeed, for the Tools page
	 * notice: false when a location was edited since and the entry is an
	 * unlink or nofollow strip, or that location has other links to the new
	 * URL before the change (revert() refuses those even with $force).
	 *
	 * @param array $entry Change log entry.
	 * @return bool
	 */
	public static function can_force( array $entry ) {
		$targets = isset( $entry['targets'] ) && is_array( $entry['targets'] ) ? $entry['targets'] : array();
		foreach ( $targets as $t ) {
			$value = self::read( $t );
			if ( null === $value || md5( $value ) === $t['hash'] ) {
				continue;
			}
			if ( ! empty( $entry['unlink'] ) || ! empty( $entry['rel_strip'] ) || null === self::back( $entry, $t, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Revert a logged replace: every location goes back to its exact original
	 * bytes, or nothing is written. A location edited since (its hash no
	 * longer matches) refuses with ccc_value_changed; with $force a plain URL
	 * replace is reversed there by rewriting the new URL back to the old one.
	 * An unlink or nofollow strip cannot be re-derived once the text moved,
	 * so those refuse even with $force.
	 *
	 * @param array $entry Change log entry.
	 * @param bool  $force Revert drifted locations anyway.
	 * @return true|WP_Error
	 */
	public static function revert( array $entry, $force ) {
		$plan    = array();
		$drifted = array();
		foreach ( $entry['targets'] as $t ) {
			$value = self::read( $t );
			if ( null !== $value && md5( $value ) === $t['hash'] ) {
				$plan[] = array( $t, self::unsplice( $value, $t['splices'] ), $value );
				continue;
			}
			$drifted[] = (int) $t['post_id'];
			if ( ! $force || null === $value ) {
				continue;
			}
			if ( ! empty( $entry['unlink'] ) || ! empty( $entry['rel_strip'] ) ) {
				return self::error( 'ccc_content_changed', __( 'The content has been edited since this change, and a removed link or nofollow cannot be put back safely. Nothing was written.', 'crawl-cove-connector' ), 409 );
			}
			$back = self::back( $entry, $t, $value );
			if ( null === $back ) {
				return self::error( 'ccc_content_changed', __( 'The content has been edited since this change, and it has other links to the new URL, which cannot be told apart from the changed ones. Nothing was written.', 'crawl-cove-connector' ), 409 );
			}
			$plan[] = array( $t, $back, $value );
		}
		if ( $drifted && ! $force ) {
			return new WP_Error(
				'ccc_value_changed',
				__( 'The content has changed since this change was made, so reverting it would overwrite the newer edits. Nothing was written.', 'crawl-cove-connector' ),
				array(
					'status'   => 409,
					'post_ids' => array_values( array_unique( $drifted ) ),
				)
			);
		}
		$written = array();
		$failed  = array();
		foreach ( $plan as $p ) {
			if ( self::write( $p[0], $p[1], $p[2] ) ) {
				$written[] = $p[0];
			} else {
				$failed[] = $p[0];
			}
		}
		self::purge( $written );
		if ( $failed ) {
			// Only these still hold the change, so a second try is exact.
			CrawlCove_Change_Log::amend( $entry['id'], array( 'targets' => $failed ) );
			return CrawlCove_Change_Log::write_failed();
		}
		return true;
	}

	/**
	 * An edited location with the new URL written back to the old one, or null
	 * when it holds links to the new URL that the change did not make: ones
	 * from before it, or more now than it wrote.
	 *
	 * @param array  $entry Log entry.
	 * @param array  $t     Its target.
	 * @param string $value What the location holds now.
	 * @return string|null
	 */
	private static function back( array $entry, array $t, $value ) {
		if ( ! empty( $t['to_before'] ) ) {
			return null;
		}
		// Version 1.0.8 wrote shortcodes: true, older ones nothing.
		$rules = isset( $entry['rules'] ) ? (int) $entry['rules'] : (int) ! empty( $entry['shortcodes'] );
		$back  = self::rewrite( $value, self::format( $t ), self::reverse( $entry, $rules ) );
		if ( $back['skipped'] ) {
			return null;
		}
		return $back['count'] > $t['count'] ? null : $back['text'];
	}

	/**
	 * The op that turns a change's new URL back into its old one.
	 *
	 * @param array $op    Has from and to.
	 * @param int   $rules As RULES.
	 * @return array Op for rewrite().
	 */
	private static function reverse( array $op, $rules = self::RULES ) {
		return array(
			'rules'     => $rules,
			'forms'     => self::forms( $op['to'], false ),
			'from'      => $op['to'],
			'to'        => $op['from'],
			'unlink'    => false,
			'rel_strip' => '',
		);
	}

	/**
	 * A 400-ish WP_Error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
