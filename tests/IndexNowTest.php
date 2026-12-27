<?php

use PHPUnit\Framework\TestCase;

class IndexNowTest extends TestCase {

	protected function setUp(): void {
		cc_reset_wp();
	}

	public function test_no_key_until_one_is_set() {
		$this->assertSame( '', CrawlCove_IndexNow::get_key() );
		$this->assertSame( 'ccc_no_indexnow_key', CrawlCove_IndexNow::read()->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), CrawlCove_IndexNow::read()->get_error_data() );
	}

	public function test_store_returns_the_key_and_where_it_is_served() {
		$got = CrawlCove_IndexNow::store( 'a1b2c3d4-e5f6' );
		$this->assertSame(
			array(
				'key'         => 'a1b2c3d4-e5f6',
				'keyLocation' => 'https://example.com/a1b2c3d4-e5f6.txt',
			),
			$got
		);
		$this->assertSame( $got, CrawlCove_IndexNow::read() );
	}

	public function test_keys_outside_the_indexnow_format_are_refused() {
		foreach ( array( 'short12', str_repeat( 'a', 129 ), 'has_underscore1', 'dot.ted.key', '../../etc/x', 'key with space', "abcdef123\n", "abcdef123\r\n", 12345678, null ) as $bad ) {
			$got = CrawlCove_IndexNow::store( $bad );
			$this->assertSame( 'ccc_bad_indexnow_key', $got->get_error_code(), var_export( $bad, true ) );
		}
		$this->assertSame( '', CrawlCove_IndexNow::get_key() );
		$this->assertSame( 'abcdefgh', CrawlCove_IndexNow::store( 'abcdefgh' )['key'] );
		$this->assertSame( str_repeat( 'Z', 128 ), CrawlCove_IndexNow::store( str_repeat( 'Z', 128 ) )['key'] );
	}

	public function test_only_an_administrator_may_set_or_remove_the_key() {
		CrawlCove_IndexNow::store( 'abcdefgh1' );
		$GLOBALS['cc_deny_manage_options'] = true;
		$this->assertSame( 'ccc_forbidden', CrawlCove_IndexNow::store( 'other-key-9' )->get_error_code() );
		$this->assertSame( 'ccc_forbidden', CrawlCove_IndexNow::remove()->get_error_code() );
		$this->assertSame( 'abcdefgh1', CrawlCove_IndexNow::get_key() );
		// Reading is open to any connected user: the key is public at its URL anyway.
		$this->assertSame( 'abcdefgh1', CrawlCove_IndexNow::read()['key'] );
	}

	public function test_a_new_key_replaces_the_old_one() {
		CrawlCove_IndexNow::store( 'first-key-1' );
		CrawlCove_IndexNow::store( 'second-key-2' );
		$this->assertSame( 'second-key-2', CrawlCove_IndexNow::get_key() );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/first-key-1.txt', CrawlCove_IndexNow::get_key() ) );
	}

	public function test_remove_reports_whether_there_was_a_key() {
		$this->assertSame( array( 'deleted' => false ), CrawlCove_IndexNow::remove() );
		CrawlCove_IndexNow::store( 'abcdefgh1' );
		$this->assertSame( array( 'deleted' => true ), CrawlCove_IndexNow::remove() );
		$this->assertSame( '', CrawlCove_IndexNow::get_key() );
	}

	public function test_a_key_the_database_refuses_is_reported() {
		CrawlCove_IndexNow::store( 'first-key-1' );
		$GLOBALS['cc_refused_option'] = CrawlCove_IndexNow::OPTION;
		$this->assertSame( 'ccc_write_failed', CrawlCove_IndexNow::store( 'second-key-2' )->get_error_code() );
		$this->assertSame( 'ccc_write_failed', CrawlCove_IndexNow::remove()->get_error_code() );
		$this->assertSame( 'first-key-1', CrawlCove_IndexNow::get_key() );
	}

	public function test_storing_the_same_key_again_is_fine() {
		CrawlCove_IndexNow::store( 'first-key-1' );
		$this->assertSame( 'first-key-1', CrawlCove_IndexNow::store( 'first-key-1' )['key'] );
	}

	public function test_a_tampered_option_is_treated_as_no_key() {
		update_option( CrawlCove_IndexNow::OPTION, '<script>' );
		$this->assertSame( '', CrawlCove_IndexNow::get_key() );
		update_option( CrawlCove_IndexNow::OPTION, array( 'abcdefgh' ) );
		$this->assertSame( '', CrawlCove_IndexNow::get_key() );
	}

	public function test_the_key_file_is_hooked_only_once_a_key_is_set() {
		CrawlCove_IndexNow::enforce();
		$this->assertArrayNotHasKey( 'init', $GLOBALS['cc_hooks'] );
		CrawlCove_IndexNow::store( 'abcdefgh1' );
		CrawlCove_IndexNow::enforce();
		$this->assertSame( array( array( 'CrawlCove_IndexNow', 'maybe_serve' ) ), $GLOBALS['cc_hooks']['init'] );
	}

	public function test_key_path_matches_exactly_and_ignores_the_query_string() {
		$this->assertTrue( CrawlCove_IndexNow::is_key_path( '/abcdefgh1.txt', 'abcdefgh1' ) );
		$this->assertTrue( CrawlCove_IndexNow::is_key_path( '/abcdefgh1.txt?x=1', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/abcdefgh1.txt/', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/blog/abcdefgh1.txt', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/abcdefgh1', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/?abcdefgh1.txt', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '', 'abcdefgh1' ) );
	}

	public function test_a_site_in_a_subdirectory_serves_the_key_under_its_home_path() {
		$GLOBALS['cc_home'] = 'https://example.com/blog';
		$this->assertSame( 'https://example.com/blog/abcdefgh1.txt', CrawlCove_IndexNow::store( 'abcdefgh1' )['keyLocation'] );
		$this->assertTrue( CrawlCove_IndexNow::is_key_path( '/blog/abcdefgh1.txt', 'abcdefgh1' ) );
		$this->assertFalse( CrawlCove_IndexNow::is_key_path( '/abcdefgh1.txt', 'abcdefgh1' ) );
	}
}
