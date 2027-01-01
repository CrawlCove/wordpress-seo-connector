<?php

use PHPUnit\Framework\TestCase;

class UrlReplacerTest extends TestCase {

	const OLD = 'https://example.com/old-page/';
	const NEW = 'https://example.com/new-page/';

	protected function setUp(): void {
		cc_reset_wp();
	}

	private function op( array $extra = array() ) {
		$item = array_merge(
			array(
				'from'  => self::OLD,
				'to'    => self::NEW,
				'scope' => 'site',
			),
			$extra
		);
		$op = CrawlCove_Url_Replacer::validate( $item );
		$this->assertIsArray( $op, is_wp_error( $op ) ? $op->get_error_code() : '' );
		return $op;
	}

	private function roundtrip( $text, $where, array $op ) {
		$r = CrawlCove_Url_Replacer::rewrite( $text, $where, $op );
		$this->assertSame( $text, CrawlCove_Url_Replacer::unsplice( $r['text'], $r['splices'] ), 'unsplice must give back the original bytes' );
		return $r;
	}

	public function test_found_in_field_reads_every_way_a_field_stores_a_link() {
		$link   = '<a href="' . self::OLD . '">a</a>';
		$module = (object) array( 'settings' => (object) array( 'link' => self::OLD, 'text' => "<p>$link and $link</p>" ) );
		$cases  = array(
			'a URL field'          => array( self::OLD, 1 ),
			'relative'             => array( '/old-page/', 1 ),
			'a text editor field'  => array( "<p>$link</p>", 1 ),
			'an ACF link field'    => array( serialize( array( 'title' => 'x', 'url' => self::OLD, 'target' => '' ) ), 1 ),
			'builder objects'      => array( serialize( array( 'node' => $module ) ), 3 ),
			'after an empty value' => array( serialize( array( null, '', array(), self::OLD ) ), 1 ),
			'JSON'                 => array( json_encode( array( array( 'url' => self::OLD, 'html' => $link ) ) ), 2 ),
			'another page'         => array( 'https://example.com/old-page/two/', 0 ),
			'plain text'           => array( 'See ' . self::OLD . ' for more', 0 ),
			'broken serialization' => array( 'a:1:{i:0;s:99:"' . self::OLD . '";}', 0 ),
			'CSS'                  => array( '.a{background:url(' . self::OLD . ')}', 1 ),
			'a URL with brackets'  => array( 'https://example.com/old-page/?f[]=1', 1, 'https://example.com/old-page/?f[]=1' ),
			'a big JSON list'      => array( '[' . str_repeat( '[0],', 500000 ) . '"/old-page/"]', 1 ),
			'a shortcode'          => array( '[button url="/old-page/" x="1"]', 1 ),
		);
		foreach ( $cases as $label => $case ) {
			$this->assertSame( $case[1], CrawlCove_Url_Replacer::found_in_field( $case[0], $this->op( array( 'from' => $case[2] ?? self::OLD ) ) ), $label );
			$this->assertSame( $case[1], CrawlCove_Url_Replacer::found_in_field( $case[0], $this->op( array( 'from' => $case[2] ?? self::OLD, 'to' => null, 'unlink' => true ) ) ), "$label, unlink" );
		}
	}

	public function test_links_in_shortcode_attributes_are_repointed() {
		$new   = 'https://example.com/new-page/?a=1&b=2';
		$wpb   = rawurlencode( self::OLD );
		$cases = array(
			'Divi button'       => array( '[et_pb_button button_url="' . self::OLD . '" button_text="Go"][/et_pb_button]', '[et_pb_button button_url="' . $new . '" button_text="Go"][/et_pb_button]' ),
			'single, relative'  => array( "[button url='/old-page/']Go[/button]", "[button url='$new']Go[/button]" ),
			'bare, self-closed' => array( '[button url=/old-page/ size=2]', "[button url=$new size=2]" ),
			'bare, last'        => array( '[button url=/old-page/] mid [button url="/b/"]B[/button]', "[button url=$new/] mid [button url=\"/b/\"]B[/button]" ),
			'WPBakery'          => array( "[vc_btn title=\"Go\" link=\"url:$wpb|title:Go|target:_blank\"]", '[vc_btn title="Go" link="url:' . rawurlencode( $new ) . '|title:Go|target:_blank"]' ),
			'encoded &'         => array( '[b x="https://example.com/old-page/?q=1&amp;r=2"]', '[b x="https://example.com/new-page/?a=1&amp;b=2"]', 'https://example.com/old-page/?q=1&r=2' ),
		);
		foreach ( $cases as $label => $case ) {
			$op = $this->op( array( 'to' => $new, 'from' => $case[2] ?? self::OLD ) );
			$r  = $this->roundtrip( $case[0], 'content', $op );
			$this->assertSame( array( $case[1], 1 ), array( $r['text'], $r['count'] ), $label );
			$r = CrawlCove_Url_Replacer::rewrite( $case[0], 'content', $this->op( array( 'from' => $case[2] ?? self::OLD, 'to' => null, 'unlink' => true ) ) );
			$this->assertSame( array( $case[0], 0 ), array( $r['text'], $r['count'] ), "$label, unlink" );
		}
		foreach ( array(
			'longer address'   => '[button url="' . self::OLD . 'two/"]',
			'part of a value'  => '[button title="see ' . self::OLD . ' now"]',
			'in another value' => '[button title="x url=\'' . self::OLD . '\'"]',
			'shown as text'    => '[[button url="' . self::OLD . '"]]',
			'in a bare value'  => '[button "see url=' . self::OLD . ' here"]',
			'in a script'      => '<script>var a="/scripts/x.js"; var f=[function (){ var u="' . self::OLD . '"; }];</script>',
			'a CSS selector'   => 'a[href="' . self::OLD . '"]',
		) as $label => $text ) {
			$this->assertSame( $text, CrawlCove_Url_Replacer::rewrite( $text, 'content', $this->op() )['text'], $label );
		}
		$html = '[x <a href="' . self::OLD . '">a</a>]';
		$this->assertSame( 1, CrawlCove_Url_Replacer::rewrite( $html, 'content', $this->op() )['count'], 'a real tag inside brackets counts once' );
	}

	public function test_shortcodes_in_elementor_data_are_repointed() {
		$text = '[button url="' . self::OLD . '"] [b x=/old-page/] <a href="' . self::OLD . '">a</a>';
		$want = '[button url="' . self::NEW . '"] [b x=' . self::NEW . '] <a href="' . self::NEW . '">a</a>';
		foreach ( array( 0, JSON_UNESCAPED_SLASHES ) as $flags ) {
			$data = array( array( 'elType' => 'widget', 'settings' => array( 'shortcode' => $text, 'list' => array( 'a b', 'c' ) ) ) );
			$r    = $this->roundtrip( json_encode( $data, $flags ), 'elementor', $this->op() );

			$data[0]['settings']['shortcode'] = $want;
			$this->assertSame( array( json_encode( $data, $flags ), 3 ), array( $r['text'], $r['count'] ) );
		}
	}

	public function test_a_bare_shortcode_value_keeps_the_shortcode_open_or_closed_as_it_was() {
		$op = $this->op( array( 'from' => 'https://example.com/old' ) );
		$this->assertSame( '[b url=' . self::NEW . ' ]Go[/b]', $this->roundtrip( '[b url=/old]Go[/b]', 'content', $op )['text'] );

		$block = '<!-- wp:acf/cta {"data":{"text":"[b url=/old size=2]"}} /-->';
		$this->assertSame( str_replace( '/old', self::NEW, $block ), $this->roundtrip( $block, 'content', $op )['text'] );
	}

	public function test_a_forced_undo_finds_a_bare_value_that_closes_its_shortcode() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '[b url=/old-page/] text';
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => 'https://example.com/new', 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$GLOBALS['cc_posts'][7]['content'] .= ' edited';
		$this->assertTrue( CrawlCove_Url_Replacer::revert( CrawlCove_Change_Log::all()[0], true ) );
		$this->assertSame( '[b url=' . self::OLD . '] text edited', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_link_in_brackets_is_changed_once() {
		foreach ( array( 'https://new.example.org/old-page/', 'https://example.com/blog/old-page/' ) as $to ) {
			$op = $this->op( array( 'to' => $to ) );
			foreach ( array( '[see <a href="/old-page/">here</a>]', '[see <a href="/old-page/" rel="x">here</a>]' ) as $text ) {
				$r = $this->roundtrip( $text, 'content', $op );
				$this->assertSame( array( str_replace( '/old-page/', $to, $text ), 1 ), array( $r['text'], $r['count'] ) );
				$r = $this->roundtrip( json_encode( array( $text ) ), 'elementor', $op );
				$this->assertSame( array( array( str_replace( '/old-page/', $to, $text ) ), 1 ), array( json_decode( $r['text'] ), $r['count'] ) );
			}
		}
		$op['to'] = 'https://example.com/?a[]=1';
		$r        = CrawlCove_Url_Replacer::rewrite( '[see <a href="/old-page/">here</a>]', 'content', $op );
		$this->assertSame( array( 1, 0 ), array( $r['count'], $r['skipped'] ) );
	}

	public function test_a_long_shortcode_attribute_in_json_does_not_hide_the_link() {
		$text = '[x data="' . str_repeat( 'a', 190000 ) . '" url="/old-page/"]';
		$this->assertSame( 1, CrawlCove_Url_Replacer::rewrite( json_encode( array( $text ) ), 'elementor', $this->op() )['count'] );
		$text = '[x data=' . str_repeat( 'a', 100000 ) . ' url=/old-page/ y=1]';
		$this->assertSame( 1, CrawlCove_Url_Replacer::rewrite( json_encode( array( $text ) ), 'elementor', $this->op() )['count'] );
	}

	public function test_brackets_in_the_new_url_never_end_a_shortcode() {
		$op = $this->op( array( 'to' => 'https://example.com/new/' ) );

		$op['to'] = 'https://example.com/?a[]=1'; // As a forced revert may write.
		$r        = CrawlCove_Url_Replacer::rewrite( '[b url="' . self::OLD . '"][vc_btn link="url:' . rawurlencode( self::OLD ) . '"]', 'content', $op );
		$this->assertSame( array( '[b url="' . self::OLD . '"][vc_btn link="url:' . rawurlencode( $op['to'] ) . '"]', 1, 1 ), array( $r['text'], $r['count'], $r['skipped'] ) );
	}

	public function test_a_divi_address_keeps_no_code_that_divi_turns_into_a_bracket() {
		$old = '[et_pb_button button_url="' . self::OLD . '"]';
		$r   = CrawlCove_Url_Replacer::rewrite( $old, 'content', $this->op( array( 'to' => 'https://example.com/%D1%91lka/' ) ) );
		$this->assertSame( '[et_pb_button button_url="https://example.com/ёlka/"]', $r['text'] );
		$r = CrawlCove_Url_Replacer::rewrite( $old, 'content', $this->op( array( 'to' => 'https://example.com/a%22b/' ) ) );
		$this->assertSame( array( $old, 1 ), array( $r['text'], $r['skipped'] ) );
	}

	public function test_the_sites_own_address_matches_on_the_other_scheme() {
		$http = 'http://example.com/old-page/';
		$this->assertContains( $http, CrawlCove_Url_Replacer::forms( self::OLD ) );
		$this->assertContains( self::OLD, CrawlCove_Url_Replacer::forms( $http ) );
		$this->assertNotContains( 'http://example.com:8080/old-page/', CrawlCove_Url_Replacer::forms( 'https://example.com:8080/old-page/' ) );

		$text = '<a href="' . $http . '">a</a><a href="http://other.example/old-page/">b</a><!-- wp:x {"u":"' . $http . '"} /-->[b url="' . $http . '"]';
		$r    = $this->roundtrip( $text, 'content', $this->op() );
		$this->assertSame( array( str_replace( $http, self::NEW, $text ), 3 ), array( $r['text'], $r['count'] ) );

		// Another origin when the site itself is on a port.
		$GLOBALS['cc_home'] = 'https://example.com:8443';
		$this->assertSame( array( $http ), array_diff( CrawlCove_Url_Replacer::forms( $http ), array( '/old-page/' ) ) );
		$GLOBALS['cc_home'] = 'https://example.com';

		// Only the scheme changes: what is right already stays and is not counted.
		$op = CrawlCove_Url_Replacer::validate( array( 'from' => $http, 'to' => self::OLD, 'scope' => 'site' ) );
		$r  = $this->roundtrip( '<a href="' . $http . '">a</a><a href="' . self::OLD . '">b</a>', 'content', $op );
		$this->assertSame( array( '<a href="' . self::OLD . '">a</a><a href="' . self::OLD . '">b</a>', 1 ), array( $r['text'], $r['count'] ) );
	}

	public function test_an_enfold_link_is_repointed_after_its_manually_prefix() {
		$text = "[av_button label='Go' link='manually," . self::OLD . "' link_target='' ][av_image src='x' link=\"manually,/old-page/\"][av_button link='page,12'][av_button link=manually," . self::OLD . ' size=2]';
		$want = str_replace( array( 'manually,' . self::OLD, 'manually,/old-page/' ), 'manually,' . self::NEW, $text );
		$r    = $this->roundtrip( $text, 'content', $this->op() );
		$this->assertSame( array( $want, 3, array() ), array( $r['text'], $r['count'], $r['held'] ) );
	}

	public function test_an_address_in_a_shortcode_form_it_cannot_write_is_named() {
		$held = array(
			"[x_btn link='custom;" . self::OLD . "']"                                  => 1,
			"[x_btn link='custom;http://example.com/old-page/;_blank']"                => 1,
			'[x_btn link="to:' . rawurlencode( self::OLD ) . '|t:x"]'                  => 1,
			"[x_btn o='{\"id\":2,\"url\":\"" . str_replace( '/', '\\/', self::OLD ) . "\"}']" => 1,
			'[x_btn o="{&quot;url&quot;:&quot;' . self::OLD . '&quot;}"]'              => 1,
			"[x_btn a='1," . self::OLD . "' b='2," . self::OLD . "']"                  => 2,
			'[x_btn rows="' . rawurlencode( json_encode( array( array( 'link' => 'url:' . rawurlencode( self::OLD ) . '|title:x' ), array( 'u' => self::OLD ) ) ) ) . '"]' => 2,
			"[x_btn list='" . self::OLD . ',' . self::OLD . ';https://example.com/a/,' . self::OLD . "']" => 3,
			"[x_btn o='type=custom&amp;url=" . self::OLD . "']"                        => 1,
			"[x_btn go='/go/" . self::OLD . "']"                                       => 0,
			'[x_btn text="(' . self::OLD . ')"]'                                       => 0,
			'[x_btn go="/login/?redirect_to=' . rawurlencode( self::OLD ) . '"]'       => 0,
			"[x_btn css='.a{background:url(" . self::OLD . ")}']"                      => 0,
			'[x_btn text="See ' . self::OLD . ' for more"]'                            => 0,
			"[x_btn link='custom;" . self::OLD . "two/']"                              => 0,
			'[x_btn share="https://social.example/?u=' . self::OLD . '"]'              => 0,
			'[x_btn share="https://social.example/?u=' . rawurlencode( self::OLD ) . '"]' => 0,
			"[x_btn text='<a href=\"" . self::OLD . "\">a</a>']"                       => 0,
			"[[x_btn link='custom;" . self::OLD . "']]"                                => 0,
		);
		foreach ( $held as $text => $n ) {
			if ( false !== strpos( $text, 'url(' ) ) {
				$r = CrawlCove_Url_Replacer::rewrite( $text, 'content', $this->op( array( 'to' => 'https://example.com/a,b/' ) ) );
				$this->assertSame( array( 1, array() ), array( $r['skipped'], $r['held'] ) );
				continue;
			}
			foreach ( array( 'content', 'elementor' ) as $where ) {
				$in = 'content' === $where ? $text : json_encode( array( $text ) );
				$r  = CrawlCove_Url_Replacer::rewrite( $in, $where, $this->op() );
				$this->assertSame( $n ? array( 'x_btn' => $n ) : array(), $r['held'], "$where $text" );
			}
			$this->assertSame( $n, CrawlCove_Url_Replacer::found_in_field( $text, $this->op() ) - ( false === strpos( $text, '<a' ) ? 0 : 1 ), $text );
		}
	}

	public function test_an_address_with_a_comma_or_an_escaped_character_is_named_too() {
		$cases = array(
			array( 'https://example.com/a,b/', "[x_btn link='custom;https://example.com/a,b/;_blank']", 1 ),
			array( 'https://example.com/k%C3%B6ln/', "[x_btn link='custom;https://example.com/köln/']", 1 ),
			array( 'https://example.com/old/?a=1&b=2', "[x_btn link='custom;https://example.com/old/?a=1&b=2']", 1 ),
			array( 'https://example.com/old/?a=1', "[x_btn link='custom;https://example.com/old/?a=1&b=2']", 0 ),
			array( self::OLD, "[x_btn text='See\n" . self::OLD . "\nnow']", 0 ),
		);
		foreach ( $cases as $c ) {
			$op = $this->op( array( 'from' => $c[0] ) );
			foreach ( array( 0, JSON_HEX_AMP ) as $flags ) {
				$this->assertSame( $c[2], array_sum( CrawlCove_Url_Replacer::rewrite( json_encode( array( $c[1] ), $flags ), 'elementor', $op )['held'] ), $c[1] );
			}
			$this->assertSame( $c[2], array_sum( CrawlCove_Url_Replacer::rewrite( $c[1], 'content', $op )['held'] ), $c[1] );
		}
	}

	public function test_an_undo_leaves_links_to_the_new_address_on_the_other_scheme() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$theirs = '<a href="http://example.com/new-page/">theirs</a>';
		$GLOBALS['cc_posts'][7]['content'] = '<a href="' . self::OLD . '">a</a>' . $theirs;
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$GLOBALS['cc_posts'][7]['content'] .= 'edited';
		$this->assertTrue( CrawlCove_Url_Replacer::revert( CrawlCove_Change_Log::all()[0], true ) );
		$this->assertSame( '<a href="' . self::OLD . '">a</a>' . $theirs . 'edited', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_long_text_does_not_hide_the_links_around_it() {
		foreach ( array( str_repeat( 'word ', 60000 ), str_repeat( 'жук "a" ', 20000 ) ) as $long ) {
			$data = array( array( 'editor' => "<p>$long</p>" ), array( 'link' => array( 'url' => self::OLD ) ), array( 'html' => '<a title="' . str_replace( '"', '', $long ) . '" href="' . self::OLD . '">x</a>' ) );
			$this->assertSame( 2, $this->roundtrip( json_encode( $data ), 'elementor', $this->op() )['count'] );
			$this->assertSame( 2, CrawlCove_Url_Replacer::found_in_field( json_encode( $data ), $this->op() ) );
			$block = '<!-- wp:acf/x ' . json_encode( array( 'text' => $long, 'url' => self::OLD ), JSON_HEX_QUOT ) . ' /-->';
			$this->assertSame( 1, $this->roundtrip( $block, 'content', $this->op() )['count'] );
		}
	}

	/** A block as WordPress core writes it (serialize_block_attributes()). */
	private function block( array $attributes ) {
		$json = json_encode( $attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return '<!-- wp:divi/text ' . strtr( $json, array( '\\\\' => '\\u005c', '--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022' ) ) . ' /-->';
	}

	public function test_links_in_the_html_a_block_keeps_in_its_settings_are_changed() {
		$old  = 'https://example.com/old/?a=1&b=2';
		$html = 'Жук 🪲 "x" \\ -- <p>See <a class="c" rel="nofollow" href="https://example.com/old/?a=1&amp;b=2">é</a>, <a href="/old/?a=1&amp;b=2">2</a> and https://example.com/old/</p>[b url="' . $old . '"]<i style="background:url(\'' . $old . '\')"></i>';
		$op   = $this->op( array( 'from' => $old, 'to' => 'https://example.com/new--x/?c=3&d=4' ) );
		$want = str_replace( array( 'https://example.com/old/?a=1&amp;b=2', '/old/?a=1&amp;b=2', "url('" . $old, '[b url="' . $old ), array( 'https://example.com/new--x/?c=3&amp;d=4', 'https://example.com/new--x/?c=3&amp;d=4', "url('https://example.com/new--x/?c=3&d=4", '[b url="https://example.com/new--x/?c=3&d=4' ), $html );
		$r    = $this->roundtrip( $this->block( array( 'content' => array( 'desktop' => array( 'value' => $html ), 'n' => 1 ) ) ), 'content', $op );
		$this->assertSame( array( $this->block( array( 'content' => array( 'desktop' => array( 'value' => $want ), 'n' => 1 ) ) ), 4, 0, array() ), array( $r['text'], $r['count'], $r['skipped'], $r['held'] ) );
	}

	public function test_a_link_in_block_settings_can_be_unlinked_and_lose_its_nofollow() {
		$a  = '<p>é <a rel="nofollow" href="' . self::OLD . '">x</a> y</p>';
		$op = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'unlink' => true, 'scope' => 'site' ) );
		$this->assertSame( $this->block( array( 't' => '<p>é x y</p>' ) ), $this->roundtrip( $this->block( array( 't' => $a ) ), 'content', $op )['text'] );
		$op = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'to' => self::OLD, 'rel_strip' => 'nofollow', 'scope' => 'site' ) );
		$this->assertSame( $this->block( array( 't' => '<p>é <a href="' . self::OLD . '">x</a> y</p>' ) ), $this->roundtrip( $this->block( array( 't' => $a ) ), 'content', $op )['text'] );
	}

	public function test_a_link_in_block_settings_is_counted_or_named_once() {
		$op  = array( 'to' => 'https://example.com/a,[1]/' ) + $this->op(); // As a forced revert may write.
		$see = array(
			'<i style="background:url(' . self::OLD . ')"></i>'  => array( 0, 1, array() ),
			"[b url='" . self::OLD . "']"                         => array( 0, 1, array() ),
			'[b url="' . self::OLD . '"]'                         => array( 0, 1, array() ),
			'[x_btn link="custom;My page;' . self::OLD . '"]'     => array( 0, 0, array( 'x_btn' => 1 ) ),
			'[x_btn text="<b>' . self::OLD . '</b>"]'             => array( 0, 0, array() ),
		);
		foreach ( $see as $text => $want ) {
			$r = CrawlCove_Url_Replacer::rewrite( $this->block( array( 't' => $text ) ), 'content', $op );
			$this->assertSame( $want, array( $r['count'], $r['skipped'], $r['held'] ), $text );
		}
		// A serializer that does not escape as WordPress does.
		$raw = '<!-- wp:x ' . json_encode( array( 't' => '<a href="' . self::OLD . '">x</a>' ), JSON_UNESCAPED_SLASHES ) . ' /-->';
		$this->assertSame( 1, $this->roundtrip( $raw, 'content', $this->op() )['count'] );
	}

	public function test_a_block_of_several_mb_does_not_hide_the_others() {
		if ( ! ini_get( 'pcre.jit' ) ) {
			$this->markTestSkipped( 'Without JIT, PCRE stops after pcre.backtrack_limit steps.' );
		}
		$memory = memory_get_peak_usage();
		$text   = $this->block( array( 't' => '<p>' . str_repeat( "line }\n", 300000 ) . '</p><a href="' . self::OLD . '">x</a>' ) ) . $this->block( array( 'url' => self::OLD ) );
		$this->assertSame( 2, $this->roundtrip( $text, 'content', $this->op() )['count'] );
		$this->assertLessThan( 60e6, memory_get_peak_usage() - $memory );
	}

	public function test_an_undo_of_a_1_0_9_change_leaves_links_in_block_settings() {
		$op = array( 'rules' => 2 ) + $this->op();
		$this->assertSame( 0, CrawlCove_Url_Replacer::rewrite( $this->block( array( 't' => '<a href="' . self::OLD . '">x</a>' ) ), 'content', $op )['count'] );
	}

	public function test_a_reply_names_the_shortcode_that_keeps_the_link() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="' . self::OLD . '">a</a>[x_btn link="custom;' . self::OLD . '"]';
		$change = array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 );
		$left   = array( array( 'where' => 'content', 'count' => 1, 'reason' => 'not_supported', 'names' => array( 'x_btn' ) ) );

		$r = CrawlCove_Url_Replacer::run( array( $change ), false, 'bloo' )[0];
		$this->assertSame( array( 1, 0, $left ), array( $r['count'], $r['skipped'], $r['left'] ) );
		$r = CrawlCove_Url_Replacer::run( array( $change ), false, 'bloo' )[0];
		$this->assertSame( array( false, $left ), array( $r['changed'], $r['left'] ) );

		unset( $change['to'] );
		$r = CrawlCove_Url_Replacer::run( array( $change + array( 'unlink' => true ) ), true, 'bloo' )[0];
		$this->assertSame( array( array( 'where' => 'content', 'count' => 1, 'reason' => 'cannot_unlink' ) ), $r['left'] );

		// Only rel changes: the address is meant to stay.
		$r = CrawlCove_Url_Replacer::run( array( $change + array( 'to' => self::OLD, 'rel_strip' => 'nofollow' ) ), true, 'bloo' )[0];
		$this->assertSame( array(), $r['left'] );
	}

	public function test_a_page_builder_tree_kept_as_json_inside_json_is_counted() {
		// The shape Breakdance 3.0.7 saves in _breakdance_data.
		$tree = json_encode( array( 'root' => array( 'link' => array( 'type' => 'url', 'url' => self::OLD ), 'text' => 'See ' . self::OLD, 'html' => '<a href="' . self::OLD . '">a</a>' ) ) );
		$this->assertSame( 2, CrawlCove_Url_Replacer::found_in_field( json_encode( array( 'tree_json_string' => $tree ) ), $this->op() ) );
		$this->assertSame( 2, CrawlCove_Url_Replacer::found_in_field( json_encode( array( 'a' => json_encode( array( 'tree_json_string' => $tree ) ) ) ), $this->op() ) );

		$seen = array();
		$op   = array(
			'counter' => function ( $text, $json ) use ( &$seen ) {
				$seen[] = array( $text, $json );
				return 1;
			},
		);
		$this->assertSame( 2, CrawlCove_Url_Replacer::found_in_field( json_encode( array( 'tree_json_string' => $tree ) ), $op ) );
		$this->assertSame( array( array( '{"tree_json_string":""}', true ), array( $tree, true ) ), $seen );

		foreach ( array( json_encode( json_decode( $tree ), JSON_PRETTY_PRINT ), ' [[' . $tree . ']]' ) as $spaced ) {
			$this->assertSame( 2, CrawlCove_Url_Replacer::found_in_field( json_encode( array( 'x' => $spaced ) ), $this->op() ) );
		}

		// Right already, or only rel changes: not left behind.
		$http = CrawlCove_Url_Replacer::validate( array( 'from' => 'http://example.com/old-page/', 'to' => self::OLD, 'scope' => 'site' ) );
		$this->assertSame( 0, CrawlCove_Url_Replacer::found_in_field( json_encode( array( 'tree_json_string' => $tree ) ), $http ) );
	}

	public function test_a_change_logged_by_1_0_8_is_undone_by_its_own_rules() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$keep = "<a href=\"http://example.com/new-page/\">b</a>[av_button link='manually," . self::NEW . "']";
		$GLOBALS['cc_posts'][7]['content'] = '<a href="' . self::OLD . '">a</a>' . $keep;
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$entry = CrawlCove_Change_Log::all()[0];
		$this->assertSame( 1, $entry['targets'][0]['to_before'] );
		unset( $entry['rules'] );
		$entry['targets'][0]['to_before'] = 0; // What 1.0.8 stored.

		$GLOBALS['cc_posts'][7]['content'] .= '<p>Edited.</p>';
		$this->assertTrue( CrawlCove_Url_Replacer::revert( $entry, true ) );
		$this->assertSame( '<a href="' . self::OLD . '">a</a>' . $keep . '<p>Edited.</p>', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_an_undo_of_an_older_change_leaves_a_button_that_version_could_not_see() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$page = function ( $text ) {
			return '<!-- wp:acf/x ' . json_encode( array( 'text' => str_repeat( 'word ', 60000 ), 'url' => self::NEW ) ) . ' /-->' . $text;
		};
		$GLOBALS['cc_posts'][7]['content'] = $page( '<a href="' . self::OLD . '">a</a>' );
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$entry = CrawlCove_Change_Log::all()[0];
		$this->assertSame( 1, $entry['targets'][0]['to_before'] );
		unset( $entry['rules'] );
		$entry['shortcodes']              = true;
		$entry['targets'][0]['to_before'] = 0; // What 1.0.8 stored.

		$GLOBALS['cc_posts'][7]['content'] = $page( 'The link is gone.' );
		CrawlCove_Url_Replacer::revert( $entry, true );
		$this->assertSame( $page( 'The link is gone.' ), $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_change_logged_before_shortcodes_were_read_leaves_them_alone() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="' . self::OLD . '">a</a>[b url="' . self::NEW . '"]';
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$entry = CrawlCove_Change_Log::all()[0];
		$this->assertSame( 1, $entry['targets'][0]['to_before'] );
		unset( $entry['shortcodes'], $entry['rules'] );
		$entry['targets'][0]['to_before'] = 0; // What 1.0.7 stored.

		$GLOBALS['cc_posts'][7]['content'] .= '<p>Edited.</p>';
		$this->assertTrue( CrawlCove_Url_Replacer::revert( $entry, true ) );
		$this->assertSame( '<a href="' . self::OLD . '">a</a>[b url="' . self::NEW . '"]<p>Edited.</p>', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_forced_revert_never_touches_more_links_than_the_change_made() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="' . self::OLD . '">a</a>';
		CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$entry = CrawlCove_Change_Log::all()[0];

		$GLOBALS['cc_posts'][7]['content'] .= '<p>Edited.</p>';
		$this->assertTrue( CrawlCove_Url_Replacer::can_force( $entry ) );

		$GLOBALS['cc_posts'][7]['content'] .= '[b url="' . self::NEW . '"]';
		$was = $GLOBALS['cc_posts'][7]['content'];
		$this->assertFalse( CrawlCove_Url_Replacer::can_force( $entry ) );
		$this->assertSame( 'ccc_content_changed', CrawlCove_Url_Replacer::revert( $entry, true )->get_error_code() );
		$this->assertSame( $was, $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_shortcode_link_cannot_be_unlinked_and_is_reported() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '[et_pb_button button_url="' . self::OLD . '"][/et_pb_button]';
		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'unlink' => true, 'scope' => 'page', 'post_id' => 7 ) ), true, 'bloo' );
		$this->assertSame( array( array( 'where' => 'content', 'count' => 1, 'reason' => 'cannot_unlink' ) ), $res[0]['left'] );
	}

	public function test_theme_settings_that_hold_the_link_are_named() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<p>x</p>';
		update_option( 'theme_mods_test-theme', array( 0 => false, 'header_button_url' => self::OLD, 'footer_html' => '<a href="/old-page/">x</a>' ) );
		update_option( 'astra-settings', array( 'header-button1-link-option' => array( 'url' => self::OLD, 'new_tab' => false ) ) );
		$item = array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 );
		$left = CrawlCove_Url_Replacer::run( array( $item ), true, 'bloo' )[0]['left'];
		$this->assertSame( array( array( 'where' => 'theme', 'count' => 2, 'reason' => 'not_supported', 'names' => array( 'header_button_url', 'footer_html' ) ) ), $left );

		update_option( 'template', 'astra' );
		$left = CrawlCove_Url_Replacer::run( array( $item ), true, 'bloo' )[0]['left'];
		$this->assertSame( array( 'header_button_url', 'footer_html', 'header-button1-link-option' ), $left[0]['names'] );
	}

	public function test_found_in_field_ends_on_data_that_refers_to_itself() {
		$loop       = new stdClass();
		$loop->url  = self::OLD;
		$loop->self = $loop;
		$this->assertSame( 1, CrawlCove_Url_Replacer::found_in_field( serialize( $loop ), $this->op() ) );
	}

	public function test_validate_rejects_unsafe_or_pointless_items() {
		$cases = array(
			'from not http'      => array( array( 'from' => 'javascript:alert(1)' ), 'ccc_bad_url' ),
			'to not http'        => array( array( 'to' => 'javascript:alert(1)' ), 'ccc_bad_url' ),
			'to breaks the attr' => array( array( 'to' => 'https://example.com/a"onmouseover="x' ), 'ccc_bad_url' ),
			'to single quote'    => array( array( 'to' => "https://example.com/it's" ), 'ccc_bad_url' ),
			'to relative'        => array( array( 'to' => '/new-page/' ), 'ccc_bad_url' ),
			'same url'           => array( array( 'to' => self::OLD ), 'ccc_nothing_to_do' ),
			'bad rel_strip'      => array( array( 'rel_strip' => 'sponsored' ), 'ccc_bad_value' ),
			'bad scope'          => array( array( 'scope' => 'network' ), 'ccc_bad_value' ),
			'page without url'   => array( array( 'scope' => 'page' ), 'ccc_no_target' ),
			'page is home'       => array( array( 'scope' => 'page', 'url' => 'https://example.com/' ), 'ccc_no_content_target' ),
		);
		foreach ( $cases as $label => $case ) {
			$item = array_merge(
				array(
					'from'  => self::OLD,
					'to'    => self::NEW,
					'scope' => 'site',
				),
				$case[0]
			);
			$got  = CrawlCove_Url_Replacer::validate( $item );
			$this->assertInstanceOf( WP_Error::class, $got, $label );
			$this->assertSame( $case[1], $got->get_error_code(), $label );
		}
	}

	public function test_validate_page_scope_needs_edit_rights_and_allows_same_url_for_rel_strip() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_deny'] = array( 7 );
		$got = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'url' => 'https://example.com/hello/' ) );
		$this->assertSame( 'ccc_forbidden', $got->get_error_code() );

		$GLOBALS['cc_deny'] = array();
		$got = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'to' => self::OLD, 'rel_strip' => 'nofollow', 'scope' => 'page', 'url' => 'https://example.com/hello/' ) );
		$this->assertSame( 7, $got['post_id'] );
		$this->assertSame( array( self::OLD, '/old-page/', 'http://example.com/old-page/' ), $got['forms'] );
	}

	public function test_off_site_from_has_no_relative_form() {
		$this->assertSame( array( 'https://other.example/x' ), CrawlCove_Url_Replacer::forms( 'https://other.example/x' ) );
	}

	public function test_rewrites_exact_urls_in_attributes_and_nothing_else() {
		$html = '<p>See <a href="https://example.com/old-page/">old</a>, <a href=\'/old-page/\'>rel</a>, '
			. '<a href="https://example.com/old-page/two">longer</a>, <a href="/old-page/?x=1">query</a>. '
			. 'Plain text https://example.com/old-page/ stays.</p>'
			. '<img src="https://example.com/old-page/" srcset="https://example.com/old-page/ 1x, https://example.com/other.png 2x">'
			. '<div style="background:url(\'https://example.com/old-page/\')"></div>';
		$r    = $this->roundtrip( $html, 'content', $this->op() );

		$this->assertSame( 5, $r['count'] );
		$this->assertStringContainsString( '<a href="https://example.com/new-page/">old</a>', $r['text'] );
		$this->assertStringContainsString( "<a href='https://example.com/new-page/'>rel</a>", $r['text'] );
		$this->assertStringContainsString( 'href="https://example.com/old-page/two"', $r['text'] );
		$this->assertStringContainsString( 'href="/old-page/?x=1"', $r['text'] );
		$this->assertStringContainsString( 'Plain text https://example.com/old-page/ stays.', $r['text'] );
		$this->assertStringContainsString( 'srcset="https://example.com/new-page/ 1x, https://example.com/other.png 2x"', $r['text'] );
		$this->assertStringContainsString( "url('https://example.com/new-page/')", $r['text'] );
	}

	public function test_a_url_that_could_end_a_css_value_is_not_written_into_css() {
		$op = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'to' => 'https://example.com/x);color:red;', 'scope' => 'site' ) );
		$r  = $this->roundtrip( '<div style="background:url(https://example.com/old-page/)"></div><a href="https://example.com/old-page/">a</a>', 'content', $op );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( 1, $r['skipped'] );
		$this->assertStringContainsString( 'url(https://example.com/old-page/)', $r['text'] );
	}

	public function test_revert_data_keeps_only_the_bytes_that_changed() {
		$html = '<a class="' . str_repeat( 'x', 5000 ) . '" href="https://example.com/old-page/">t</a>';
		$r    = $this->roundtrip( $html, 'content', $this->op() );
		$this->assertSame( 'old', $r['splices'][0][2] );
		$this->assertLessThan( 100, strlen( serialize( $r['splices'] ) ) );
	}

	public function test_from_gets_the_same_character_rules_as_to() {
		// Review 22 Oct: a forced revert writes from back into the content.
		foreach ( array( 'https://example.com/a"><svg onload=x>', "https://example.com/a'b", 'https://example.com/a b', 'https://example.com/a\\b' ) as $from ) {
			$got = CrawlCove_Url_Replacer::validate( array( 'from' => $from, 'to' => self::NEW, 'scope' => 'site' ) );
			$this->assertSame( 'ccc_bad_url', $got->get_error_code(), $from );
		}
	}

	public function test_an_attribute_name_inside_another_value_is_not_an_attribute() {
		$html = '<a title="see href=\'https://example.com/old-page/\'" href="https://example.com/keep/">k</a>'
			. '<a title=" rel=\'nofollow\'" href="/old-page/">x</a>';
		$r    = $this->roundtrip( $html, 'content', $this->op() );
		$this->assertSame( 1, $r['count'] );
		$this->assertStringContainsString( 'title="see href=\'https://example.com/old-page/\'" href="https://example.com/keep/"', $r['text'] );
		$s = $this->roundtrip( $html, 'content', $this->op( array( 'to' => self::OLD, 'rel_strip' => 'nofollow' ) ) );
		$this->assertSame( 0, $s['count'], 'a rel= inside a title is not the rel attribute' );
		$u = $this->roundtrip( $html, 'content', $this->op( array( 'unlink' => true ) ) );
		$this->assertStringContainsString( 'href="https://example.com/keep/">k</a>', $u['text'], 'unlink never takes a title for the href' );
	}

	public function test_a_greater_than_sign_inside_a_quoted_value_does_not_hide_the_tag() {
		// Review #354 minor, same scan as image alt: title="a > b" ended the tag early.
		$html = '<a title="Home > Shop" href="https://example.com/old-page/" rel="nofollow">x</a>';
		$r    = $this->roundtrip( $html, 'content', $this->op() );
		$this->assertSame( '<a title="Home > Shop" href="https://example.com/new-page/" rel="nofollow">x</a>', $r['text'] );
		$s = $this->roundtrip( $html, 'content', $this->op( array( 'to' => self::OLD, 'rel_strip' => 'nofollow' ) ) );
		$this->assertSame( '<a title="Home > Shop" href="https://example.com/old-page/">x</a>', $s['text'] );
		$u = $this->roundtrip( $html, 'content', $this->op( array( 'unlink' => true, 'to' => null ) ) );
		$this->assertSame( 'x', $u['text'] );
		$q = $this->roundtrip( '<a title=Bob\'s href=/a/>a</a> <a href=\'/old-page/\'>b</a>', 'content', $this->op() );
		$this->assertSame( 1, $q['count'], 'an apostrophe in an unquoted value does not open a quote' );
	}

	public function test_an_unclosed_quote_does_not_stall_the_tag_scan() {
		$html = '<a ' . str_repeat( '"\'= =\'', 5000 ) . ' href="https://example.com/old-page/"';
		$r    = $this->roundtrip( $html, 'content', $this->op() );
		$this->assertSame( 0, $r['count'] );
		$this->assertSame( PREG_NO_ERROR, preg_last_error() );
	}

	public function test_unlink_skips_an_anchor_whose_closing_tag_is_not_its_own() {
		$html = '<a href="https://example.com/old-page/">no close <a href="/other/">other</a>';
		$r    = $this->roundtrip( $html, 'content', $this->op( array( 'unlink' => true ) ) );
		$this->assertSame( 0, $r['count'] );
		$this->assertSame( 1, $r['skipped'] );
		$this->assertSame( $html, $r['text'] );
	}

	public function test_the_homepage_has_no_bare_slash_form() {
		$this->assertSame( array( 'https://example.com/', 'http://example.com/' ), CrawlCove_Url_Replacer::forms( 'https://example.com/' ) );
		$r = CrawlCove_Url_Replacer::rewrite( '<!-- wp:separator {"sep":"/"} /-->', 'content', CrawlCove_Url_Replacer::validate( array( 'from' => 'https://example.com/', 'to' => self::NEW, 'scope' => 'site' ) ) );
		$this->assertSame( 0, $r['count'] );
	}

	public function test_forced_revert_refuses_where_the_new_url_was_already_linked() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="https://example.com/new-page/">already</a><a href="https://example.com/old-page/">x</a>';
		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$GLOBALS['cc_posts'][7]['content'] .= '<p>edit</p>';
		$this->assertFalse( CrawlCove_Url_Replacer::can_force( CrawlCove_Change_Log::find( $res[0]['change_id'] ) ) );
		$err = CrawlCove_Change_Log::revert( $res[0]['change_id'], null, true );
		$this->assertSame( 'ccc_content_changed', $err->get_error_code() );
		$this->assertStringContainsString( 'href="https://example.com/new-page/">already', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_entity_encoded_ampersands_match_and_stay_encoded() {
		$op = CrawlCove_Url_Replacer::validate( array( 'from' => 'https://example.com/?a=1&b=2', 'to' => 'https://example.com/n/?a=1&b=2', 'scope' => 'site' ) );
		$r  = $this->roundtrip( '<a href="https://example.com/?a=1&amp;b=2">x</a>', 'content', $op );
		$this->assertSame( '<a href="https://example.com/n/?a=1&amp;b=2">x</a>', $r['text'] );
	}

	public function test_block_comment_attributes_are_rewritten_with_wordpress_escaping() {
		$op   = CrawlCove_Url_Replacer::validate( array( 'from' => self::OLD, 'to' => 'https://example.com/new--page/?a=1&b=2', 'scope' => 'site' ) );
		$html = '<!-- wp:navigation-link {"label":"Old","url":"/old-page/","kind":"custom"} /-->'
			. '<!-- wp:embed {"url":"https://example.com/old-page/"} --><figure></figure><!-- /wp:embed -->';
		$r    = $this->roundtrip( $html, 'content', $op );
		$this->assertSame( 2, $r['count'] );
		$this->assertStringContainsString( '"url":"https://example.com/new\u002d\u002dpage/?a=1\u0026b=2","kind"', $r['text'] );
		preg_match( '/wp:embed (\{.*?\}) -->/', $r['text'], $m );
		$this->assertSame( 'https://example.com/new--page/?a=1&b=2', json_decode( $m[1], true )['url'] );
	}

	public function test_unlink_keeps_the_text_and_leaves_buttons_alone() {
		$html = '<p>Go <a href="https://example.com/old-page/" rel="nofollow">here</a> now.</p>'
			. '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/old-page/">Buy</a></div>'
			. '<img src="https://example.com/old-page/">';
		$r    = $this->roundtrip( $html, 'content', $this->op( array( 'unlink' => true, 'to' => null ) ) );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( 1, $r['skipped'] );
		$this->assertStringContainsString( '<p>Go here now.</p>', $r['text'] );
		$this->assertStringContainsString( 'href="https://example.com/old-page/">Buy</a>', $r['text'] );
		$this->assertStringContainsString( '<img src="https://example.com/old-page/">', $r['text'] );
	}

	public function test_rel_strip_removes_only_nofollow_on_matching_anchors() {
		$html = '<a href="/old-page/" rel="nofollow noopener">a</a><a href="/old-page/" rel="nofollow">b</a>'
			. '<a href="/elsewhere/" rel="nofollow">c</a><a href="/old-page/">d</a>';
		$r    = $this->roundtrip( $html, 'content', $this->op( array( 'to' => self::OLD, 'rel_strip' => 'nofollow' ) ) );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( '<a href="/old-page/" rel="noopener">a</a><a href="/old-page/">b</a><a href="/elsewhere/" rel="nofollow">c</a><a href="/old-page/">d</a>', $r['text'] );
	}

	public function test_elementor_json_keeps_its_escaping_and_stays_valid_json() {
		$data = wp_json_encode(
			array(
				array(
					'settings' => array(
						'link'   => array(
							'url'      => self::OLD,
							'nofollow' => '',
						),
						'editor' => '<p><a href="https://example.com/old-page/">x</a> https://example.com/old-page/</p>',
						'image'  => array( 'url' => 'https://example.com/old-page/two' ),
					),
				),
			)
		);
		$this->assertStringContainsString( 'https:\/\/example.com\/old-page\/', $data );
		$r       = $this->roundtrip( $data, 'elementor', $this->op() );
		$decoded = json_decode( $r['text'], true );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( self::NEW, $decoded[0]['settings']['link']['url'] );
		$this->assertSame( '<p><a href="https://example.com/new-page/">x</a> https://example.com/old-page/</p>', $decoded[0]['settings']['editor'] );
		$this->assertSame( 'https://example.com/old-page/two', $decoded[0]['settings']['image']['url'] );
		$this->assertStringContainsString( 'https:\/\/example.com\/new-page\/', $r['text'] );
	}

	public function test_menu_url_is_replaced_only_on_an_exact_match() {
		$this->assertSame( self::NEW, CrawlCove_Url_Replacer::rewrite( '/old-page/', 'menu', $this->op() )['text'] );
		$this->assertSame( 0, CrawlCove_Url_Replacer::rewrite( '/old-page/x', 'menu', $this->op() )['count'] );
		$this->assertSame( 0, CrawlCove_Url_Replacer::rewrite( self::OLD, 'menu', $this->op( array( 'unlink' => true ) ) )['count'] );
	}

	public function test_page_scope_writes_the_row_logs_one_entry_and_reverts_byte_for_byte() {
		$html = '<p><iframe src="https://www.youtube.com/embed/x"></iframe><a href="https://example.com/old-page/">x</a></p>';
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = $html;
		$item = array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'url' => 'https://example.com/hello/' );

		$dry = CrawlCove_Url_Replacer::run( array( $item ), true, 'bloo' );
		$this->assertSame( 1, $dry[0]['count'] );
		$this->assertSame( array( array( 'where' => 'content', 'count' => 1 ) ), $dry[0]['locations'] );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );
		$this->assertArrayNotHasKey( 'change_id', $dry[0] );

		$res = CrawlCove_Url_Replacer::run( array( $item ), false, 'bloo' );
		$this->assertTrue( $res[0]['ok'] );
		$this->assertSame( 7, $res[0]['post_id'] );
		$this->assertSame( array( 7 ), $GLOBALS['cc_db_writes'] );
		$this->assertSame( array(), $GLOBALS['cc_resaved'], 'never wp_update_post (kses strips embeds)' );
		$this->assertStringContainsString( '<iframe src="https://www.youtube.com/embed/x">', $GLOBALS['cc_posts'][7]['content'] );
		$this->assertStringContainsString( self::NEW, $GLOBALS['cc_posts'][7]['content'] );

		$entry = CrawlCove_Change_Log::find( $res[0]['change_id'] );
		$this->assertSame( 'replace_urls', $entry['kind'] );
		$this->assertSame( array(), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );

		$this->assertTrue( CrawlCove_Change_Log::revert( $res[0]['change_id'], null ) );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );
		$this->assertSame( 'ccc_already_reverted', CrawlCove_Change_Log::revert( $res[0]['change_id'], null )->get_error_code() );
	}

	public function test_revert_refuses_after_an_edit_and_force_reverses_the_url() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="https://example.com/old-page/">x</a>';
		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$id  = $res[0]['change_id'];

		$GLOBALS['cc_posts'][7]['content'] = 'Intro. ' . $GLOBALS['cc_posts'][7]['content'];
		$err = CrawlCove_Change_Log::revert( $id, null );
		$this->assertSame( 'ccc_value_changed', $err->get_error_code() );
		$this->assertSame( array( 7 ), $err->get_error_data()['post_ids'] );
		$this->assertSame( 'Intro. <a href="https://example.com/new-page/">x</a>', $GLOBALS['cc_posts'][7]['content'] );

		$this->assertTrue( CrawlCove_Url_Replacer::can_force( CrawlCove_Change_Log::find( $id ) ) );
		$this->assertTrue( CrawlCove_Change_Log::revert( $id, null, true ) );
		$this->assertSame( 'Intro. <a href="https://example.com/old-page/">x</a>', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_forced_revert_of_an_edited_unlink_refuses() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a href="https://example.com/old-page/">x</a>';
		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'unlink' => true, 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$this->assertSame( 'x', $GLOBALS['cc_posts'][7]['content'] );
		$this->assertTrue( CrawlCove_Url_Replacer::can_force( CrawlCove_Change_Log::find( $res[0]['change_id'] ) ) );
		$GLOBALS['cc_posts'][7]['content'] = 'x!';
		$this->assertFalse( CrawlCove_Url_Replacer::can_force( CrawlCove_Change_Log::find( $res[0]['change_id'] ) ) );
		$this->assertSame( 'ccc_content_changed', CrawlCove_Change_Log::revert( $res[0]['change_id'], null, true )->get_error_code() );
		$this->assertSame( 'x!', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_replace_entry_is_hidden_from_a_user_who_cannot_edit_every_target() {
		cc_add_post( 7, 'https://example.com/a/' );
		cc_add_post( 8, 'https://example.com/b/' );
		CrawlCove_Change_Log::record_entry(
			array(
				'kind'    => 'replace_urls',
				'post_id' => 0,
				'field'   => 'links',
				'from'    => self::OLD,
				'to'      => self::NEW,
				'targets' => array(
					array( 'post_id' => 7, 'where' => 'content' ),
					array( 'post_id' => 8, 'where' => 'content' ),
				),
			),
			'editor'
		);
		$GLOBALS['cc_deny_manage_options'] = true;
		$this->assertCount( 1, CrawlCove_Change_Log::visible() );
		$GLOBALS['cc_deny'] = array( 8 );
		$this->assertCount( 0, CrawlCove_Change_Log::visible() );
	}

	public function test_needle_is_a_literal_piece_every_stored_form_contains() {
		$this->assertSame( '/old-page', CrawlCove_Url_Replacer::needle( self::OLD ) );
		$this->assertSame( 'example.com', CrawlCove_Url_Replacer::needle( 'https://example.com/' ) );
		$this->assertSame( '=campaign', CrawlCove_Url_Replacer::needle( 'https://example.com/a/?utm=campaign&b=1' ) );
	}

	public function test_an_accented_address_matches_however_it_was_typed() {
		// Ticket #545: the app sends what a browser sends (/k%C3%B6ln/).
		$html = '<a href="/köln/">a</a> <a href="https://example.com/köln/">b</a> <a href="/k%c3%b6ln/">c</a> <a href="/k%C3%B6ln/">d</a>'
			. ' <a href="/koln/">e</a> <a href="/köln/süd/">f</a>'
			. '<!-- wp:navigation-link {"url":"/köln/"} /--><!-- wp:navigation-link {"url":"/k\u00f6ln/"} /-->';
		$want = '<a href="' . self::NEW . '">a</a> <a href="' . self::NEW . '">b</a> <a href="' . self::NEW . '">c</a> <a href="' . self::NEW . '">d</a>'
			. ' <a href="/koln/">e</a> <a href="/köln/süd/">f</a>'
			. '<!-- wp:navigation-link {"url":"' . self::NEW . '"} /--><!-- wp:navigation-link {"url":"' . self::NEW . '"} /-->';
		foreach ( array( 'https://example.com/k%C3%B6ln/', 'https://example.com/k%c3%b6ln/', 'https://example.com/köln/' ) as $from ) {
			$r = $this->roundtrip( $html, 'content', $this->op( array( 'from' => $from ) ) );
			$this->assertSame( $want, $r['text'], $from );
			$this->assertSame( 6, $r['count'], $from );
		}
	}

	public function test_an_accented_address_matches_in_elementor_json_and_menus() {
		$op   = $this->op( array( 'from' => 'https://example.com/%D0%BA%D0%BE%D1%82/' ) );
		$data = array(
			'link' => array( 'url' => 'https://example.com/кот/' ),
			'html' => '<a href="/кот/">x</a>',
		);
		foreach ( array( 0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES ) as $flags ) {
			$r = $this->roundtrip( wp_json_encode( $data, $flags ), 'elementor', $op );
			$this->assertSame(
				array(
					'link' => array( 'url' => self::NEW ),
					'html' => '<a href="' . self::NEW . '">x</a>',
				),
				json_decode( $r['text'], true )
			);
		}
		foreach ( array( '/кот/', 'https://example.com/%d0%ba%d0%be%d1%82/' ) as $url ) {
			$this->assertSame( self::NEW, CrawlCove_Url_Replacer::rewrite( $url, 'menu', $op )['text'] );
		}
	}

	public function test_an_encoded_ascii_character_is_never_decoded() {
		// %2F is not a slash, %26 not a separator, %25 not a percent sign.
		foreach ( array( 'a%2Fb' => 'a/b', 'a%26b' => 'a&amp;b', 'a%25C3%25B6' => 'a%C3%B6' ) as $from => $other ) {
			$op = $this->op( array( 'from' => 'https://example.com/' . $from ) );
			$this->assertSame( 0, CrawlCove_Url_Replacer::rewrite( '<a href="/' . $other . '">x</a>', 'content', $op )['count'], $from );
		}
	}

	public function test_the_undo_record_never_holds_half_a_character() {
		// "ü" and "ö" share their first byte, "ж" and "ö" their last. wpdb
		// refuses a value with half a character in it, so the log entry (and
		// with it the Undo) would be lost.
		foreach ( array( array( 'Tür', 'Tör' ), array( 'Дом', 'Кот' ), array( 'ж', 'ö' ), array( '日本', '日木' ), array( 'a', 'aö' ), array( 'öö', 'ö' ), array( '😀', '😁' ) ) as $pair ) {
			$text = 'x' . $pair[0] . 'y';
			$r    = CrawlCove_Url_Replacer::splice( $text, array( array( 1, strlen( $pair[0] ), $pair[1], 1 ) ), 0 );
			$this->assertSame( 'x' . $pair[1] . 'y', $r['text'] );
			$this->assertSame( $text, CrawlCove_Url_Replacer::unsplice( $r['text'], $r['splices'] ) );
			$this->assertTrue( mb_check_encoding( $r['splices'][0][2], 'UTF-8' ), $pair[0] . ' > ' . $pair[1] );
		}
	}

	public function test_needles_cover_every_stored_spelling() {
		$this->assertSame( array( '/old-page', '%2Fold-page', '%252Fold-page' ), CrawlCove_Url_Replacer::needles( self::OLD ) );
		$got = CrawlCove_Url_Replacer::needles( 'https://example.com/a/k%C3%B6ln/' );
		sort( $got );
		$this->assertSame( array( '%252Fk%25C3%25B6ln', '%2Fk%25C3%25B6ln', '%2Fk%C3%B6ln', '/k%C3%B6ln', '/k%c3%b6ln', '/k\u00f6ln', '/köln' ), $got );
	}

	public function test_a_needle_does_not_match_the_word_in_ordinary_text() {
		// A coarse match on every post that says "Köln" hit the 1,000 limit
		// and refused the whole site-wide fix.
		foreach ( CrawlCove_Url_Replacer::needles( 'https://example.com/k%C3%B6ln/' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, 'Ein Tag in köln mit k\u00f6ln' );
		}
		// "&" may be stored as "&amp;" or "\u0026", so it is not part of one.
		$this->assertSame( 'longkey', CrawlCove_Url_Replacer::needle( 'https://example.com/?a=b&longkey=1' ) );
	}

	public function test_a_relative_link_matches_on_a_unicode_domain() {
		$GLOBALS['cc_home'] = 'https://müller.de';
		$op = $this->op( array( 'from' => 'https://müller.de/alt/', 'to' => 'https://müller.de/neu/' ) );
		$this->assertSame( 1, CrawlCove_Url_Replacer::rewrite( '<a href="/alt/">x</a>', 'content', $op )['count'] );
	}

	public function test_long_non_latin_text_is_not_spelled_out_as_a_url() {
		$text  = str_repeat( 'Привет мир ', 9000 );
		$forms = CrawlCove_Url_Replacer::forms( self::OLD );
		$start = microtime( true );
		for ( $i = 0; $i < 200; $i++ ) {
			CrawlCove_Url_Replacer::is_form( $text, $forms );
		}
		// 3 s or more when every byte goes through the callback.
		$this->assertLessThan( 0.5, microtime( true ) - $start );
	}

	public function test_an_accented_domain_matches_in_either_spelling() {
		$html = '<a href="/alt/">a</a><a href="https://müller.de/alt/">b</a><a href="https://xn--mller-kva.de/alt/">c</a><a href="https://muller.de/alt/">d</a>';
		foreach ( array( 'https://müller.de', 'https://xn--mller-kva.de' ) as $home ) {
			$GLOBALS['cc_home'] = $home;
			foreach ( array( 'https://müller.de/alt/', 'https://MÜLLER.de/alt/', 'https://xn--mller-kva.de/alt/' ) as $from ) {
				$op = $this->op( array( 'from' => $from ) );
				$this->assertSame( 3, CrawlCove_Url_Replacer::rewrite( $html, 'content', $op )['count'], "$home $from" );
			}
		}
	}

	public function test_an_unlink_reports_the_links_it_cannot_remove() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<p><a href="https://example.com/old-page/">x</a></p>';
		update_post_meta( 7, '_elementor_data', wp_slash( '[{"settings":{"link":{"url":"https:\/\/example.com\/old-page\/"}}}]' ) );
		$item = array( 'from' => self::OLD, 'unlink' => true, 'scope' => 'page', 'post_id' => 7 );
		$res  = CrawlCove_Url_Replacer::run( array( $item ), true, 'bloo' );
		$this->assertSame( 1, $res[0]['count'] );
		$this->assertSame( array( array( 'where' => 'elementor', 'count' => 1, 'reason' => 'cannot_unlink' ) ), $res[0]['left'] );

		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 ) ), true, 'bloo' );
		$this->assertSame( array(), $res[0]['left'] );
	}

	public function test_a_skipped_button_is_not_also_reported_as_left() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<a class="wp-block-button__link" href="https://example.com/old-page/">Buy</a>';
		$res = CrawlCove_Url_Replacer::run( array( array( 'from' => self::OLD, 'unlink' => true, 'scope' => 'page', 'post_id' => 7 ) ), true, 'bloo' );
		$this->assertSame( array( 0, 1, array() ), array( $res[0]['count'], $res[0]['skipped'], $res[0]['left'] ) );
	}

	public function test_a_widget_write_keeps_what_another_request_saved_meanwhile() {
		$t = array( 'post_id' => 0, 'where' => 'widget', 'widget' => 'block-3' );
		update_option( 'widget_block', array( 3 => array( 'content' => 'old' ), 4 => array( 'content' => 'a' ) ) );
		$this->assertSame( 'old', CrawlCove_Url_Replacer::read( $t ) );
		update_option( 'widget_block', array( 3 => array( 'content' => 'old' ), 4 => array( 'content' => 'b' ) ) );
		$this->assertTrue( CrawlCove_Url_Replacer::write( $t, 'new', 'old' ) );
		$this->assertSame( array( 3 => array( 'content' => 'new' ), 4 => array( 'content' => 'b' ) ), get_option( 'widget_block' ) );
		$this->assertFalse( CrawlCove_Url_Replacer::write( $t, 'newer', 'old' ), 'edited since it was read' );
		$this->assertNull( CrawlCove_Url_Replacer::read( array( 'post_id' => 0, 'where' => 'widget', 'widget' => 'rss-3' ) ) );
	}

	public function test_a_link_the_page_shows_but_does_not_hold_is_reported() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = '<p>x</p>';
		update_option( 'sidebars_widgets', array( 'footer' => array( 'block-3' ) ) );
		update_option( 'widget_block', array( 3 => array( 'content' => '<a href="/old-page/">x</a>' ) ) );
		$item = array( 'from' => self::OLD, 'to' => self::NEW, 'scope' => 'page', 'post_id' => 7 );
		$res  = CrawlCove_Url_Replacer::run( array( $item ), false, 'bloo' );
		$this->assertSame( array( 0, array( array( 'where' => 'widget', 'count' => 1, 'reason' => 'shared' ) ) ), array( $res[0]['count'], $res[0]['left'] ) );

		$GLOBALS['cc_posts'][7]['content'] = '<a href="/old-page/">x</a>';
		$res = CrawlCove_Url_Replacer::run( array( $item ), true, 'bloo' );
		$this->assertSame( array( 1, array() ), array( $res[0]['count'], $res[0]['left'] ) );
	}

	public function test_patterns_in_follows_nesting_and_survives_a_loop() {
		cc_add_post( 7, 'https://example.com/hello/' );
		foreach ( array( 20, 21 ) as $id ) {
			cc_add_post( $id, '', 'P', 'wp_block' );
		}
		cc_add_post( 22, 'https://example.com/x/' );
		$GLOBALS['cc_posts'][7]['content']  = '<!-- wp:block {"ref":20} /--><!-- wp:block {"ref":22} /-->';
		$GLOBALS['cc_posts'][20]['content'] = '<!-- wp:block {"className":"a","ref":21} /-->';
		$GLOBALS['cc_posts'][21]['content'] = '<!-- wp:block {"ref":20} /-->';
		$this->assertSame( array( 20, 21 ), CrawlCove_Url_Replacer::patterns_in( 7 ) );
	}

	public function test_an_edit_the_database_calls_equal_is_not_overwritten() {
		cc_add_post( 7, 'https://example.com/hello/' );
		$GLOBALS['cc_posts'][7]['content'] = 'CAFE';
		$t = array( 'post_id' => 7, 'where' => 'content' );
		$this->assertFalse( CrawlCove_Url_Replacer::write( $t, 'new', 'cafe' ) );
		$this->assertSame( 'CAFE', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_deleted_place_does_not_block_the_undo_of_the_others() {
		cc_add_post( 7, 'https://example.com/a/' );
		$entry = array( 'targets' => array( array( 'post_id' => 7, 'where' => 'content' ), array( 'post_id' => 8, 'where' => 'content' ) ) );
		$GLOBALS['cc_deny'] = array( 8 ); // Core refuses edit_post on a post that is gone.
		$this->assertTrue( CrawlCove_Url_Replacer::can_edit_entry( $entry ) );
		$GLOBALS['cc_deny'] = array( 7, 8 );
		$this->assertFalse( CrawlCove_Url_Replacer::can_edit_entry( $entry ) );
		$this->assertFalse( CrawlCove_Url_Replacer::can_edit_entry( array( 'targets' => array( $entry['targets'][1] ) ) ), 'nothing is left to revert' );
	}

	public function test_a_css_url_in_a_tag_whose_rel_changes_is_repointed_too() {
		$op = $this->op( array( 'rel_strip' => 'nofollow' ) );
		$r  = $this->roundtrip( '<a href="/old-page/" style="background:url(/old-page/)" rel="nofollow">x</a>', 'content', $op );
		$this->assertSame( '<a href="' . self::NEW . '" style="background:url(' . self::NEW . ')">x</a>', $r['text'] );
		$this->assertSame( 2, $r['count'] );
	}

	public function test_a_widget_stored_as_an_object_is_skipped() {
		update_option( 'widget_block', array( 3 => (object) array( 'content' => 'x' ) ) );
		$this->assertNull( CrawlCove_Url_Replacer::read( array( 'post_id' => 0, 'where' => 'widget', 'widget' => 'block-3' ) ) );
	}
}
