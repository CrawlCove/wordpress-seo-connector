<?php

use PHPUnit\Framework\TestCase;

class ImageAltTest extends TestCase {

	const IMG = 'https://example.com/wp-content/uploads/2026/10/photo-300x200.jpg';

	protected function setUp(): void {
		cc_reset_wp();
		cc_add_post( 7, 'https://example.com/hello/' );
		cc_add_post( 40, 'https://example.com/?attachment_id=40', 'Photo', 'attachment' );
		$GLOBALS['cc_attachments']['https://example.com/wp-content/uploads/2026/10/photo.jpg'] = 40;
	}

	private function item( $alt, $url = 'https://example.com/hello/' ) {
		return array( 'url' => $url, 'src' => self::IMG, 'alt' => $alt );
	}

	public function test_a_resized_copy_finds_its_attachment() {
		$this->assertSame( 40, CrawlCove_Image_Alt::attachment_for( self::IMG ) );
		$this->assertSame( 0, CrawlCove_Image_Alt::attachment_for( 'https://example.com/other.jpg' ) );
	}

	public function test_rewrite_sets_replaces_or_adds_alt_on_matching_images_only() {
		$html = '<img src="' . self::IMG . '" alt="old"><img class="x" src="/wp-content/uploads/2026/10/photo-300x200.jpg"><img src="https://example.com/other.jpg" alt="keep">';
		$r    = CrawlCove_Image_Alt::rewrite( $html, CrawlCove_Url_Replacer::forms( self::IMG ), 'A "red" door' );
		$this->assertSame( 2, $r['count'] );
		$this->assertStringContainsString( '<img src="' . self::IMG . '" alt="A &quot;red&quot; door">', $r['text'] );
		$this->assertStringContainsString( '<img alt="A &quot;red&quot; door" class="x"', $r['text'] );
		$this->assertStringContainsString( 'alt="keep"', $r['text'] );
		$this->assertSame( $html, CrawlCove_Url_Replacer::unsplice( $r['text'], $r['splices'] ) );
	}

	public function test_an_alt_inside_another_attribute_is_not_the_alt() {
		// Review 22 Oct: the alt text's words must never become attributes.
		$html = '<img title=" alt=\'x\'" src="' . self::IMG . '">';
		$r    = CrawlCove_Image_Alt::rewrite( $html, array( self::IMG ), 'hello data-ccc-marker=1' );
		$this->assertSame( '<img alt="hello data-ccc-marker=1" title=" alt=\'x\'" src="' . self::IMG . '">', $r['text'] );
		$attrs = CrawlCove_Url_Replacer::attributes( $r['text'] );
		$this->assertSame( array( 'alt', 'title', 'src' ), array_column( $attrs, 'name' ) );
	}

	public function test_an_img_inside_a_shortcode_attribute_is_left_alone() {
		// Review #354: an Editor's alt pushed into [caption caption="<img>"]
		// closed the admin's attribute and dropped the whole figure.
		$GLOBALS['shortcode_tags'] = array( 'caption' => '__return_empty_string', 'column' => '__return_empty_string' );
		$cap  = '[caption id="c1" width="300" caption="Logo <img src=' . self::IMG . '>"]';
		$html = '[column]' . $cap . '<img src="' . self::IMG . '">[/caption][/column]';
		$r    = CrawlCove_Image_Alt::rewrite( $html, array( self::IMG ), 'A door' );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( '[column]' . $cap . '<img alt="A door" src="' . self::IMG . '">[/caption][/column]', $r['text'] );
	}

	public function test_a_bracket_that_is_not_a_registered_shortcode_changes_nothing() {
		$html = '[note text="<img src=' . self::IMG . '>"]';
		$r    = CrawlCove_Image_Alt::rewrite( $html, array( self::IMG ), 'A door' );
		$this->assertSame( 1, $r['count'] );
	}

	public function test_a_greater_than_sign_inside_an_attribute_value_does_not_hide_the_image() {
		// Review #354 minor: alt="Home > Shop" ended the regex's tag early.
		$html = '<img alt="Home > Shop" src="' . self::IMG . '"><img title=\'a>b\' src="' . self::IMG . '">';
		$r    = CrawlCove_Image_Alt::rewrite( $html, array( self::IMG ), 'A door' );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( '<img alt="A door" src="' . self::IMG . '"><img alt="A door" title=\'a>b\' src="' . self::IMG . '">', $r['text'] );

		// A quote opens a value only after '=': an apostrophe in an unquoted
		// value must not swallow the next tag.
		$r = CrawlCove_Image_Alt::rewrite( '<img alt=Bob\'s src=b.jpg><p>x</p><img src=\'' . self::IMG . '\'>', array( self::IMG ), 'A door' );
		$this->assertSame( '<img alt=Bob\'s src=b.jpg><p>x</p><img alt="A door" src=\'' . self::IMG . '\'>', $r['text'] );

		$GLOBALS['cc_posts'][7]['content'] = '<img alt="Home > Shop" src="https://example.com/x.jpg">';
		$got = CrawlCove_Image_Alt::run( array( array( 'url' => 'https://example.com/hello/', 'src' => 'https://example.com/x.jpg', 'alt' => 'x' ) ), false, 'bloo' );
		$this->assertTrue( $got[0]['ok'] );
		$this->assertSame( 1, $got[0]['inline'] );
	}

	public function test_an_unclosed_quote_does_not_stall_the_scan() {
		$html = '<img ' . str_repeat( '"\'= =\'', 5000 ) . ' src="' . self::IMG . '"';
		$r    = CrawlCove_Image_Alt::rewrite( $html, array( self::IMG ), 'A door' );
		$this->assertSame( 0, $r['count'] );
		$this->assertSame( PREG_NO_ERROR, preg_last_error() );
	}

	public function test_empty_alt_is_written_as_an_empty_attribute() {
		$r = CrawlCove_Image_Alt::rewrite( '<img src="' . self::IMG . '">', array( self::IMG ), '' );
		$this->assertSame( '<img alt="" src="' . self::IMG . '">', $r['text'] );
	}

	public function test_validate_refuses_bad_input() {
		$this->assertSame( 'ccc_bad_url', CrawlCove_Image_Alt::validate( array( 'url' => 'https://example.com/hello/', 'src' => 'data:image/png;base64,xx', 'alt' => 'x' ) )->get_error_code() );
		$this->assertSame( 'ccc_bad_value', CrawlCove_Image_Alt::validate( array( 'url' => 'https://example.com/hello/', 'src' => self::IMG ) )->get_error_code() );
		$this->assertSame( 'ccc_too_long', CrawlCove_Image_Alt::validate( $this->item( str_repeat( 'é', 251 ) ) )->get_error_code() );
		$this->assertSame( 'A door', CrawlCove_Image_Alt::validate( $this->item( '<b>A door</b>' ) )['alt'] );
	}

	public function test_apply_sets_both_places_logs_once_and_reverts_both() {
		$GLOBALS['cc_posts'][7]['content'] = '<p><img src="' . self::IMG . '"></p>';
		update_post_meta( 40, '_wp_attachment_image_alt', 'Old alt' );

		$dry = CrawlCove_Image_Alt::run( array( $this->item( 'A red door' ) ), true, 'bloo' );
		$this->assertSame( array( 'id' => 40, 'from' => 'Old alt', 'to' => 'A red door', 'changed' => true ), $dry[0]['attachment'] );
		$this->assertSame( 1, $dry[0]['inline'] );
		$this->assertSame( 'Old alt', get_post_meta( 40, '_wp_attachment_image_alt', true ) );

		$res = CrawlCove_Image_Alt::run( array( $this->item( 'A red door' ) ), false, 'bloo' );
		$this->assertSame( 'A red door', get_post_meta( 40, '_wp_attachment_image_alt', true ) );
		$this->assertStringContainsString( 'alt="A red door"', $GLOBALS['cc_posts'][7]['content'] );
		$this->assertSame( array(), $GLOBALS['cc_resaved'] );

		$this->assertTrue( CrawlCove_Change_Log::revert( $res[0]['change_id'], null ) );
		$this->assertSame( 'Old alt', get_post_meta( 40, '_wp_attachment_image_alt', true ) );
		$this->assertSame( '<p><img src="' . self::IMG . '"></p>', $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_revert_refuses_after_an_edit() {
		$GLOBALS['cc_posts'][7]['content'] = '<img src="' . self::IMG . '">';
		$res = CrawlCove_Image_Alt::run( array( $this->item( 'Door' ) ), false, 'bloo' );
		update_post_meta( 40, '_wp_attachment_image_alt', 'Typed in the media library' );
		$err = CrawlCove_Change_Log::revert( $res[0]['change_id'], null );
		$this->assertSame( 'ccc_value_changed', $err->get_error_code() );
		$this->assertSame( 'Typed in the media library', get_post_meta( 40, '_wp_attachment_image_alt', true ) );

		$GLOBALS['cc_posts'][7]['content'] .= '<p>new</p>';
		$this->assertSame( 'ccc_content_changed', CrawlCove_Change_Log::revert( $res[0]['change_id'], null, true )->get_error_code() );
	}

	public function test_conflict_says_whether_the_alt_or_the_page_changed() {
		$GLOBALS['cc_posts'][7]['content'] = '<img src="' . self::IMG . '">';
		$res   = CrawlCove_Image_Alt::run( array( $this->item( 'Door' ) ), false, 'bloo' );
		$entry = CrawlCove_Change_Log::find( $res[0]['change_id'] );
		$this->assertSame( '', CrawlCove_Image_Alt::conflict( $entry ) );

		update_post_meta( 40, '_wp_attachment_image_alt', 'Typed in the media library' );
		$this->assertSame( 'alt', CrawlCove_Image_Alt::conflict( $entry ) );

		$GLOBALS['cc_posts'][7]['content'] .= '<p>new</p>';
		$this->assertSame( 'page', CrawlCove_Image_Alt::conflict( $entry ) );
	}

	public function test_an_image_found_nowhere_is_refused_and_an_uneditable_page_is_forbidden() {
		$GLOBALS['cc_posts'][7]['content'] = '<p>No images.</p>';
		$got = CrawlCove_Image_Alt::run( array( array( 'url' => 'https://example.com/hello/', 'src' => 'https://example.com/x.jpg', 'alt' => 'x' ) ), false, 'bloo' );
		$this->assertSame( 'ccc_image_not_found', $got[0]['error'] );

		$GLOBALS['cc_deny'] = array( 7 );
		$got = CrawlCove_Image_Alt::run( array( $this->item( 'x' ) ), false, 'bloo' );
		$this->assertSame( 'ccc_forbidden', $got[0]['error'] );
		$GLOBALS['cc_deny'] = array();

		// Review #354 minor: found only where it cannot be safely edited.
		$GLOBALS['shortcode_tags']         = array( 'caption' => '__return_empty_string' );
		$GLOBALS['cc_posts'][7]['content'] = '[caption caption="Logo <img src=\'https://example.com/x.jpg\'>"]Logo[/caption]';
		$got = CrawlCove_Image_Alt::run( array( array( 'url' => 'https://example.com/hello/', 'src' => 'https://example.com/x.jpg', 'alt' => 'x' ) ), false, 'bloo' );
		$this->assertSame( 'ccc_image_not_editable', $got[0]['error'] );
		$this->assertSame( array(), $GLOBALS['cc_db_writes'] );

		// Already carrying the alt is still a plain ok, not a refusal.
		$GLOBALS['cc_posts'][7]['content'] = '<img src="https://example.com/x.jpg" alt="x">';
		$got = CrawlCove_Image_Alt::run( array( array( 'url' => 'https://example.com/hello/', 'src' => 'https://example.com/x.jpg', 'alt' => 'x' ) ), false, 'bloo' );
		$this->assertTrue( $got[0]['ok'] );
		$this->assertSame( 0, $got[0]['inline'] );

		$GLOBALS['cc_deny'] = array( 7 );
		$got = CrawlCove_Image_Alt::run( array( $this->item( 'x' ) ), false, 'bloo' );
		$this->assertSame( 'ccc_forbidden', $got[0]['error'] );
		$this->assertSame( '', get_post_meta( 40, '_wp_attachment_image_alt', true ) );
	}

	public function test_an_image_with_a_non_latin_file_name_is_found() {
		$GLOBALS['cc_attachments']['https://example.com/wp-content/uploads/2026/10/кот.jpg'] = 40;
		foreach ( array( '%D0%BA%D0%BE%D1%82', '%d0%ba%d0%be%d1%82', 'кот' ) as $name ) {
			$src = 'https://example.com/wp-content/uploads/2026/10/' . $name . '-300x200.jpg';
			$this->assertSame( 40, CrawlCove_Image_Alt::attachment_for( $src ), $name );
			$r = CrawlCove_Image_Alt::rewrite( '<img src="/wp-content/uploads/2026/10/кот-300x200.jpg">', CrawlCove_Url_Replacer::forms( $src ), 'Кот' );
			$this->assertSame( 1, $r['count'], $name );
		}
	}

	public function test_an_address_with_a_plain_space_still_matches_exactly() {
		$src = 'https://example.com/my photo.jpg';
		$this->assertSame( 1, CrawlCove_Image_Alt::rewrite( '<img src="' . $src . '">', CrawlCove_Url_Replacer::forms( $src ), 'A door' )['count'] );
	}

	public function test_an_image_on_an_accented_domain_is_found() {
		$GLOBALS['cc_home'] = 'https://müller.de';
		$GLOBALS['cc_attachments']['https://müller.de/a.jpg'] = 40;
		$this->assertSame( 40, CrawlCove_Image_Alt::attachment_for( 'https://xn--mller-kva.de/a.jpg' ) );
		$this->assertSame( 0, CrawlCove_Image_Alt::attachment_for( 'https://cdn.example.org/a.jpg' ) );
	}

	public function test_an_image_in_a_synced_pattern_is_reported_not_called_done() {
		cc_add_post( 7, 'https://example.com/hello/' );
		cc_add_post( 20, '', 'P', 'wp_block' );
		$GLOBALS['cc_posts'][7]['content']  = '<!-- wp:block {"ref":20} /-->';
		$GLOBALS['cc_posts'][20]['content'] = '<img src="https://example.com/a.jpg" alt="">';
		$item = array( 'url' => 'https://example.com/hello/', 'src' => 'https://example.com/a.jpg', 'alt' => 'A door' );
		$res  = CrawlCove_Image_Alt::run( array( $item ), false, 'bloo' );
		$this->assertSame( 'ccc_image_not_editable', $res[0]['error'] );

		$GLOBALS['cc_attachments']['https://example.com/a.jpg'] = 40;
		cc_add_post( 40, '', 'a', 'attachment' );
		$res = CrawlCove_Image_Alt::run( array( $item ), false, 'bloo' );
		$this->assertTrue( $res[0]['ok'] );
		$this->assertSame( array( array( 'where' => 'pattern', 'count' => 1, 'reason' => 'shared' ) ), $res[0]['left'] );
		$this->assertStringContainsString( 'alt=""', $GLOBALS['cc_posts'][20]['content'], 'other pages show it too' );
	}

	private function elementor( $html, $flags = 0 ) {
		return json_encode( array( array( 'id' => 'a1', 'settings' => array( 'title' => 'Ünïcode', 'editor' => $html ) ) ), $flags );
	}

	public function test_an_image_in_an_elementor_text_widget_is_changed_where_elementor_keeps_it() {
		$html = '<p>Tür / "x"</p><img src="' . self::IMG . '" alt="old">';
		foreach ( array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_HEX_TAG ) as $flags ) {
			$json = $this->elementor( $html, $flags );
			$r    = CrawlCove_Image_Alt::rewrite_elementor( $json, array( self::IMG ), 'A "red" \\ dóor' );
			$this->assertSame( 1, $r['count'] );
			$got = json_decode( $r['text'], true );
			$this->assertSame( '<p>Tür / "x"</p><img src="' . self::IMG . '" alt="A &quot;red&quot; \\ dóor">', $got[0]['settings']['editor'] );
			$this->assertSame( 'Ünïcode', $got[0]['settings']['title'] );
			$this->assertSame( $json, CrawlCove_Url_Replacer::unsplice( $r['text'], $r['splices'] ) );
		}
	}

	public function test_the_undo_record_of_an_elementor_widget_holds_only_the_alt() {
		$json = $this->elementor( str_repeat( '<p>Long text.</p>', 50 ) . '<img src="' . self::IMG . '" alt="old">' );
		$r    = CrawlCove_Image_Alt::rewrite_elementor( $json, array( self::IMG ), 'new' );
		$this->assertSame( 'old', $r['splices'][0][2] );
	}

	public function test_an_elementor_page_is_changed_and_reverted_with_its_plain_copy() {
		defined( 'ELEMENTOR_VERSION' ) || define( 'ELEMENTOR_VERSION', '4.4.6' );
		$html = '<img src="' . self::IMG . '" alt="old">';
		$GLOBALS['cc_posts'][7]['content']         = $html . $html; // The second from a widget's own setting.
		$GLOBALS['cc_meta'][7]['_elementor_edit_mode'] = 'builder';
		$GLOBALS['cc_meta'][7]['_elementor_data'] = $this->elementor( $html );
		$before = $GLOBALS['cc_meta'][7]['_elementor_data'];

		$got = CrawlCove_Image_Alt::run( array( $this->item( 'new' ) ), false, 'x' );

		$this->assertSame( 1, $got[0]['inline'] );
		$this->assertStringContainsString( 'alt=\"new\"', $GLOBALS['cc_meta'][7]['_elementor_data'] );
		$this->assertStringContainsString( 'alt="new"', get_post( 7 )->post_content );
		$this->assertTrue( CrawlCove_Change_Log::revert( $got[0]['change_id'], null ) );
		$this->assertSame( $before, $GLOBALS['cc_meta'][7]['_elementor_data'] );
		$this->assertSame( $html . $html, get_post( 7 )->post_content );
	}

	public function test_elementor_data_a_page_no_longer_uses_is_left_alone() {
		$html = '<img src="' . self::IMG . '" alt="old">';
		$GLOBALS['cc_posts'][7]['content']         = $html;
		$GLOBALS['cc_meta'][7]['_elementor_data'] = $this->elementor( $html );
		$before = $GLOBALS['cc_meta'][7]['_elementor_data'];
		$got    = CrawlCove_Image_Alt::run( array( $this->item( 'new' ) ), false, 'x' );
		$this->assertSame( 1, $got[0]['inline'] );
		$this->assertStringContainsString( 'alt="new"', get_post( 7 )->post_content );
		$this->assertSame( $before, $GLOBALS['cc_meta'][7]['_elementor_data'] );
	}

	public function test_a_widget_too_large_to_read_is_not_reported_as_a_missing_image() {
		$json = $this->elementor( str_repeat( 'x\\"', 3000000 ) . '<img src="' . self::IMG . '">' );
		$r    = CrawlCove_Image_Alt::rewrite_elementor( $json, array( self::IMG ), 'new' );
		$this->assertSame( array( 0, true ), array( $r['count'], $r['held'] > 0 ) );
	}

	public function test_an_image_only_in_a_blocks_settings_is_found_but_not_set() {
		$block = function ( $value ) {
			$json = json_encode( array( 'x' => array( 'value' => $value ), 'alt' => '' ), JSON_UNESCAPED_SLASHES );
			return '<!-- wp:divi/x ' . strtr( $json, array( '<' => '\\u003c', '>' => '\\u003e', '\\"' => '\\u0022' ) ) . ' /-->';
		};
		$forms = CrawlCove_Url_Replacer::forms( self::IMG );
		foreach ( array( self::IMG => 1, '<p>é <img src="' . self::IMG . '" alt=""></p>' => 1, 'See ' . self::IMG => 0 ) as $value => $n ) {
			$r = CrawlCove_Image_Alt::rewrite( $block( $value ), $forms, 'A door' );
			$this->assertSame( array( 0, $n, $n, $block( $value ) ), array( $r['count'], $r['held'], $r['found'], $r['text'] ), $value );
		}
		// Next to the real image (a cover block's url) it is not a second one.
		$r = CrawlCove_Image_Alt::rewrite( $block( self::IMG ) . '<img src="' . self::IMG . '">', $forms, 'A door' );
		$this->assertSame( array( 1, 0, 1 ), array( $r['count'], $r['held'], $r['found'] ) );
	}
}
