<?php

use PHPUnit\Framework\TestCase;

class HeadTest extends TestCase {

	private const T = '<title>New &amp; &quot;T&quot;</title>';
	private const D = '<meta name="description" content="New &quot;D&quot; $1 \\1" />';

	private function page( $head, $body = '<p>x</p>' ) {
		return "<!doctype html>\n<html><head>" . $head . "</head><body>$body</body></html>";
	}

	private function both( $html ) {
		return CrawlCove_Head::rewrite( $html, CrawlCove_Head::tags( 'New & "T"', 'New "D" $1 \\1' ) );
	}

	public function test_replaces_the_title_and_adds_the_description() {
		$this->assertSame( $this->page( self::T . '<link rel="x">' . self::D . "\n" ), $this->both( $this->page( '<title>Old</title><link rel="x">' ) ) );
	}

	public function test_adds_both_when_the_theme_prints_neither() {
		$this->assertSame( $this->page( self::T . "\n" . self::D . "\n" ), $this->both( $this->page( '' ) ) );
	}

	/** @dataProvider descriptions */
	#[PHPUnit\Framework\Attributes\DataProvider( 'descriptions' )]
	public function test_the_themes_own_description_is_replaced( $tag ) {
		$this->assertSame( $this->page( self::T . self::D ), $this->both( $this->page( "<title>Old</title>$tag" ) ) );
	}

	public static function descriptions() {
		return array(
			array( '<meta name="description" content="Old">' ),
			array( "<META content='a > b' NAME='Description'/>" ),
			array( '<meta name=description content=Old>' ),
			array( "<meta\n\tname=\"description\"\n\tcontent=\"\">" ),
			array( '<meta name="description" content="The "best" shop">' ),
			array( '<meta name="description"content="Old">' ),
			array( "<meta name=description content=Bob's>" ),
			array( '<meta name="description" content="12" pizza oven">' ),
			array( '<meta name="description" content="a"><meta name="description" content="b">' ),
		);
	}

	public function test_lookalikes_are_left_alone() {
		$head = '<!-- <title>c</title></head> --><script>var a="<title>s</title></head><meta name=\"description\">";</script><style>/*</head>*/</style>'
			. '<meta property="og:description" content="o"><meta name="twitter:description" content="name=description"><svg><title>icon</title></svg><svg/><meta name="x" content="a "name=description-x" b">';
		$this->assertSame( $this->page( $head . self::T . "\n" . self::D . "\n" ), $this->both( $this->page( $head ) ) );
	}

	public function test_the_body_is_never_touched() {
		$body = '<svg><title>icon</title></svg><title>t</title><meta name="description" content="x"></head>';
		$this->assertStringEndsWith( "<body>$body</body></html>", $this->both( $this->page( '<title>Old</title>', $body ) ) );
	}

	public function test_an_unset_value_leaves_the_themes_tag() {
		$html = $this->page( '<title>Old</title><meta name="description" content="Old">' );
		$this->assertSame( str_replace( '<title>Old</title>', '<title>N</title>', $html ), CrawlCove_Head::rewrite( $html, CrawlCove_Head::tags( 'N', '' ) ) );
		$this->assertSame( str_replace( 'content="Old">', 'content="N" />', $html ), CrawlCove_Head::rewrite( $html, CrawlCove_Head::tags( '', 'N' ) ) );
	}

	public function test_a_theme_that_never_closes_its_head() {
		$this->assertSame( '<head>' . self::T . self::D . "\n<body class=\"a\"><header></header>", $this->both( '<head><title>Old</title><body class="a"><header></header>' ) );
	}

	public function test_an_odd_quote_does_not_swallow_the_next_tags() {
		$this->assertSame( $this->page( "<meta name=x content=Bob's>" . self::T . self::D . "<link title='a'>" ), $this->both( $this->page( "<meta name=x content=Bob's><title>Old's</title><meta name=\"description\" content=\"Old\"><link title='a'>" ) ) );
	}

	public function test_no_complete_head_means_no_change() {
		$this->assertNull( $this->both( '{"a":"<title>x</title>"}' ) );
		$this->assertNull( $this->both( '<html><head><title>Old</title>' ) );
		$this->assertNull( $this->both( '' ) );
	}

	public function test_long_inline_code_and_long_values() {
		$head = '<script>' . str_repeat( 'a="b<c\\"";', 200000 ) . '</script><style>' . str_repeat( "x{}\n", 200000 ) . '</style><meta name="x" content="' . str_repeat( "it's ", 50000 ) . '">';
		$time = microtime( true );
		$body = str_repeat( '<meta x="', 50000 );
		$this->assertTrue( $this->page( $head . self::T . "\n" . self::D . "\n", $body ) === $this->both( $this->page( $head, $body ) ) );
		$this->assertLessThan( 2, microtime( true ) - $time );
	}

	public function test_unclosed_tags_do_not_stall() {
		$time = microtime( true );
		foreach ( array( '<script>', '<!--', '<title>', '<meta a="', '<svg ' ) as $open ) {
			$this->both( '<head>' . str_repeat( $open, 20000 ) );
		}
		$this->assertLessThan( 5, microtime( true ) - $time );
	}
}
