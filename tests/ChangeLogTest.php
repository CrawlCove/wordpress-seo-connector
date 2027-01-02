<?php

use PHPUnit\Framework\TestCase;

class ChangeLogTest extends TestCase {

	private CrawlCove_Adapter $adapter;

	protected function setUp(): void {
		cc_reset_wp();
		$this->adapter = new CrawlCove_Adapter( 'yoast', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
		cc_add_post( 7, 'https://example.com/hello' );
	}

	public function test_a_push_through_another_seo_plugin_does_not_supersede() {
		cc_reset_wp();
		foreach ( array( '', 'yoast', 'builtin', 'yoast', 'builtin' ) as $seo ) { // Ids 1 to 5.
			CrawlCove_Change_Log::record( 7, 'title', 'a', 'b', 'x', '', null, $seo );
		}
		$this->assertEquals( array( 1 => 2, 2 => 4, 3 => 5 ), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );
	}

	public function test_record_assigns_incrementing_ids_newest_first() {
		$a = CrawlCove_Change_Log::record( 7, 'title', 'Old', 'New', 'bloo' );
		$b = CrawlCove_Change_Log::record( 7, 'description', '', 'Desc', 'bloo' );
		$this->assertSame( 1, $a['id'] );
		$this->assertSame( 2, $b['id'] );
		$log = CrawlCove_Change_Log::all();
		$this->assertCount( 2, $log );
		$this->assertSame( 2, $log[0]['id'] );
	}

	public function test_visible_hides_other_users_targets_from_a_non_admin() {
		cc_add_post( 8, 'https://example.com/theirs' );
		CrawlCove_Change_Log::record( 7, 'title', 'Old', 'Mine', 'author' );
		CrawlCove_Change_Log::record( 8, 'title', 'Secret', 'Theirs', 'editor' );
		CrawlCove_Change_Log::record( CrawlCove_Service::HOME_ID, 'title', 'Home', 'New home', 'admin' );
		$GLOBALS['cc_deny_manage_options'] = true;
		$GLOBALS['cc_deny']                = array( 8 );

		$visible = CrawlCove_Change_Log::visible();
		$this->assertCount( 1, $visible );
		$this->assertSame( 7, $visible[0]['post_id'] );
		$this->assertCount( 3, CrawlCove_Change_Log::all() );
	}

	public function test_visible_is_the_full_log_for_an_admin() {
		CrawlCove_Change_Log::record( 7, 'title', 'Old', 'New', 'bloo' );
		CrawlCove_Change_Log::record( 999, 'title', 'Gone', 'Post', 'bloo' ); // deleted post: admin still sees it.
		$GLOBALS['cc_deny'] = array( 999 );
		$this->assertCount( 2, CrawlCove_Change_Log::visible() );
	}

	public function test_log_is_capped_and_drops_oldest() {
		for ( $i = 1; $i <= CrawlCove_Change_Log::MAX_ENTRIES + 5; $i++ ) {
			CrawlCove_Change_Log::record( 7, 'title', "old$i", "new$i", 'bloo' );
		}
		$log = CrawlCove_Change_Log::all();
		$this->assertCount( CrawlCove_Change_Log::MAX_ENTRIES, $log );
		$this->assertSame( CrawlCove_Change_Log::MAX_ENTRIES + 5, $log[0]['id'] );
		$this->assertNull( CrawlCove_Change_Log::find( 1 ) );
	}

	public function test_cap_evicts_reverted_entries_before_live_ones() {
		// Fill to the cap, revert two of the NEWER entries, then push one more:
		// the oldest live entry must survive and a reverted newer one must go.
		for ( $i = 1; $i <= CrawlCove_Change_Log::MAX_ENTRIES; $i++ ) {
			CrawlCove_Change_Log::record( 7, 'title', "old$i", "new$i", 'bloo' );
		}
		// force: these entries never touched the stored value; the test is
		// about eviction order, not the value-changed guard.
		CrawlCove_Change_Log::revert( CrawlCove_Change_Log::MAX_ENTRIES - 3, $this->adapter, true );
		CrawlCove_Change_Log::revert( CrawlCove_Change_Log::MAX_ENTRIES - 8, $this->adapter, true );

		CrawlCove_Change_Log::record( 7, 'title', 'oldX', 'newX', 'bloo' );

		$log = CrawlCove_Change_Log::all();
		$this->assertCount( CrawlCove_Change_Log::MAX_ENTRIES, $log );
		$this->assertNotNull( CrawlCove_Change_Log::find( 1 ), 'oldest live entry kept' );
		$this->assertNotNull( CrawlCove_Change_Log::find( CrawlCove_Change_Log::MAX_ENTRIES - 3 ), 'the newer reverted entry stays until needed' );
		$this->assertNull( CrawlCove_Change_Log::find( CrawlCove_Change_Log::MAX_ENTRIES - 8 ), 'the OLDEST reverted entry is the one evicted' );
		$this->assertSame( CrawlCove_Change_Log::MAX_ENTRIES + 1, $log[0]['id'], 'newest first is preserved' );
		$ids = array_column( $log, 'id' );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
		$sorted = $ids;
		rsort( $sorted );
		$this->assertSame( $sorted, $ids, 'still strictly newest-first after eviction' );
	}

	public function test_evict_falls_back_to_oldest_live_when_no_reverted_entries_suffice() {
		$log = array();
		for ( $i = CrawlCove_Change_Log::MAX_ENTRIES + 3; $i >= 1; $i-- ) {
			$log[] = array( 'id' => $i, 'reverted' => ( 2 === $i ) );
		}
		$out = CrawlCove_Change_Log::evict( $log );
		$this->assertCount( CrawlCove_Change_Log::MAX_ENTRIES, $out );
		$ids = array_column( $out, 'id' );
		$this->assertNotContains( 2, $ids, 'the one reverted entry goes first' );
		$this->assertNotContains( 1, $ids, 'then the oldest live ones' );
		$this->assertNotContains( 3, $ids );
		$this->assertContains( 4, $ids );
		$this->assertSame( CrawlCove_Change_Log::MAX_ENTRIES + 3, $ids[0] );
	}

	public function test_one_user_filling_the_log_evicts_only_their_own_entries() {
		// Security sweep, 9 Nov: any edit_posts user could push 1,000 changes
		// and evict an administrator's live entries, so they could no longer
		// be reverted. Over the cap, the user holding the most entries pays.
		for ( $i = 1; $i <= 10; $i++ ) {
			CrawlCove_Change_Log::record( CrawlCove_Service::HOME_ID, 'title', "old$i", "new$i", 'admin' );
		}
		for ( $i = 1; $i <= CrawlCove_Change_Log::MAX_ENTRIES; $i++ ) {
			CrawlCove_Change_Log::record( 7, 'title', "old$i", "new$i", 'author' );
		}
		$log = CrawlCove_Change_Log::all();
		$this->assertCount( CrawlCove_Change_Log::MAX_ENTRIES, $log );
		for ( $id = 1; $id <= 10; $id++ ) {
			$this->assertNotNull( CrawlCove_Change_Log::find( $id ), "admin entry $id survives the flood" );
		}
		$this->assertNull( CrawlCove_Change_Log::find( 11 ), "the author's oldest entry is the one evicted" );
		$this->assertSame( CrawlCove_Change_Log::MAX_ENTRIES + 10, $log[0]['id'] );
	}

	public function test_evict_takes_the_oldest_entry_when_users_hold_equal_shares() {
		$log = array();
		for ( $i = CrawlCove_Change_Log::MAX_ENTRIES + 2; $i >= 1; $i-- ) {
			$log[] = array( 'id' => $i, 'source' => ( $i % 2 ) ? 'a' : 'b' );
		}
		$ids = array_column( CrawlCove_Change_Log::evict( $log ), 'id' );
		$this->assertNotContains( 1, $ids );
		$this->assertNotContains( 2, $ids );
		$this->assertContains( 3, $ids );
		$sorted = $ids;
		rsort( $sorted );
		$this->assertSame( $sorted, $ids, 'still newest-first' );
	}

	public function test_revert_restores_previous_value_and_marks_entry() {
		$this->adapter->set_title( 7, 'Original' );
		$entry = CrawlCove_Change_Log::record( 7, 'title', 'Original', 'Pushed', 'bloo' );
		$this->adapter->set_title( 7, 'Pushed' );

		$this->assertTrue( CrawlCove_Change_Log::revert( $entry['id'], $this->adapter ) );
		$this->assertSame( 'Original', $this->adapter->get_title( 7 ) );
		$this->assertTrue( CrawlCove_Change_Log::find( $entry['id'] )['reverted'] );
	}

	public function test_revert_of_unset_previous_value_deletes_override() {
		$entry = CrawlCove_Change_Log::record( 7, 'description', '', 'Pushed desc', 'bloo' );
		$this->adapter->set_description( 7, 'Pushed desc' );

		CrawlCove_Change_Log::revert( $entry['id'], $this->adapter );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $GLOBALS['cc_meta'][7] ?? array() );
	}

	public function test_double_revert_is_refused() {
		$entry = CrawlCove_Change_Log::record( 7, 'title', 'A', 'B', 'bloo' );
		$this->adapter->set_title( 7, 'B' );
		$this->assertTrue( CrawlCove_Change_Log::revert( $entry['id'], $this->adapter ) );
		$err = CrawlCove_Change_Log::revert( $entry['id'], $this->adapter );
		$this->assertTrue( is_wp_error( $err ) );
		$this->assertSame( 'ccc_already_reverted', $err->get_error_code() );
	}

	public function test_revert_unknown_id_and_deleted_post() {
		$err = CrawlCove_Change_Log::revert( 999, $this->adapter );
		$this->assertSame( 'ccc_not_found', $err->get_error_code() );

		$entry = CrawlCove_Change_Log::record( 42, 'title', 'A', 'B', 'bloo' ); // post 42 never registered
		$err   = CrawlCove_Change_Log::revert( $entry['id'], $this->adapter );
		$this->assertSame( 'ccc_post_gone', $err->get_error_code() );
	}

	public function test_revert_of_a_homepage_change_is_not_blocked_as_post_gone() {
		// post_id 0 (the homepage) has no post row — must not be treated
		// as "the post this change belongs to no longer exists".
		$this->adapter->set_title( 0, 'Pushed home title' );
		$entry = CrawlCove_Change_Log::record( CrawlCove_Service::HOME_ID, 'title', 'Original home title', 'Pushed home title', 'bloo' );

		$this->assertTrue( CrawlCove_Change_Log::revert( $entry['id'], $this->adapter ) );
		$this->assertSame( 'Original home title', $this->adapter->get_title( 0 ) );
	}

	// ── value changed since (review #248) ──────────────────────────

	private function push_title( $title ) {
		$res = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => $title ) ), false, $this->adapter, 'bloo' );
		return $res[0]['applied']['title']['change_id'];
	}

	public function test_reverting_an_older_push_does_not_wipe_a_newer_one() {
		$this->adapter->set_title( 7, 'Original' );
		$first  = $this->push_title( 'First push' );
		$second = $this->push_title( 'Second push' );

		$err = CrawlCove_Change_Log::revert( $first, $this->adapter );
		$this->assertTrue( is_wp_error( $err ) );
		$this->assertSame( 'ccc_value_changed', $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( 'Second push', $data['current'] );
		$this->assertSame( 'First push', $data['expected'] );
		$this->assertSame( 'Second push', $this->adapter->get_title( 7 ), 'nothing written' );
		$this->assertFalse( CrawlCove_Change_Log::find( $first )['reverted'] );

		// Undo newest first and each step is allowed, ending at the original.
		$this->assertTrue( CrawlCove_Change_Log::revert( $second, $this->adapter ) );
		$this->assertSame( 'First push', $this->adapter->get_title( 7 ) );
		$this->assertTrue( CrawlCove_Change_Log::revert( $first, $this->adapter ) );
		$this->assertSame( 'Original', $this->adapter->get_title( 7 ) );
	}

	public function test_reverting_after_a_hand_edit_is_refused_unless_forced() {
		$this->adapter->set_title( 7, 'Original' );
		$push = $this->push_title( 'Third push' );
		$this->adapter->set_title( 7, 'Typed in Yoast' );

		$err = CrawlCove_Change_Log::revert( $push, $this->adapter );
		$this->assertSame( 'ccc_value_changed', $err->get_error_code() );
		$this->assertSame( 'Typed in Yoast', $err->get_error_data()['current'] );
		$this->assertSame( 'Typed in Yoast', $this->adapter->get_title( 7 ) );

		$this->assertTrue( CrawlCove_Change_Log::revert( $push, $this->adapter, true ) );
		$this->assertSame( 'Original', $this->adapter->get_title( 7 ) );
		$this->assertTrue( CrawlCove_Change_Log::find( $push )['reverted'] );
	}

	public function test_a_cleared_description_reverts_while_it_is_still_cleared() {
		$this->adapter->set_description( 7, 'Old desc' );
		$res = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'description' => '' ) ), false, $this->adapter, 'bloo' );
		$this->assertTrue( CrawlCove_Change_Log::revert( $res[0]['applied']['description']['change_id'], $this->adapter ) );
		$this->assertSame( 'Old desc', $this->adapter->get_description( 7 ) );
	}

	public function test_a_cleared_value_that_reads_back_as_a_fallback_still_reverts() {
		// An empty Polylang homepage title reads back as the default
		// language's title, so the field never "holds" ''. Revert compares
		// against what the SEO plugin served right after the push.
		$adapter = new CC_Test_Fallback_Adapter( 'yoast', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
		$adapter->set_title( 7, 'Old title' );
		$res = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => '' ) ), false, $adapter, 'bloo' );
		$id  = $res[0]['applied']['title']['change_id'];
		$this->assertSame( 'Fallback title', CrawlCove_Change_Log::find( $id )['after'] );

		$this->assertTrue( CrawlCove_Change_Log::revert( $id, $adapter ) );
		$this->assertSame( 'Old title', $adapter->get_title( 7 ) );
	}

	public function test_a_fallback_entry_still_refuses_after_a_hand_edit() {
		$adapter = new CC_Test_Fallback_Adapter( 'yoast', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
		$adapter->set_title( 7, 'Old title' );
		$res = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => '' ) ), false, $adapter, 'bloo' );
		$adapter->set_title( 7, 'Typed by hand' );

		$err = CrawlCove_Change_Log::revert( $res[0]['applied']['title']['change_id'], $adapter );
		$this->assertSame( 'ccc_value_changed', $err->get_error_code() );
		$this->assertSame( 'Fallback title', $err->get_error_data()['expected'] );
		$this->assertSame( 'Typed by hand', $adapter->get_title( 7 ) );
	}

	public function test_an_entry_that_reads_back_as_written_stores_no_after() {
		$res = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => 'New' ) ), false, $this->adapter, 'bloo' );
		$this->assertArrayNotHasKey( 'after', CrawlCove_Change_Log::find( $res[0]['applied']['title']['change_id'] ) );
	}

	public function test_superseded_maps_overwritten_live_entries_to_their_successor() {
		CrawlCove_Change_Log::record( 7, 'title', 'a', 'b', 'bloo' );              // 1, superseded by 3
		CrawlCove_Change_Log::record( 7, 'description', 'a', 'b', 'bloo' );        // 2, other field
		CrawlCove_Change_Log::record( 7, 'title', 'b', 'c', 'bloo' );              // 3, superseded by 5
		CrawlCove_Change_Log::record( CrawlCove_Service::HOME_ID, 'title', 'a', 'b', 'bloo', 'fr' ); // 4
		CrawlCove_Change_Log::record( 7, 'title', 'c', 'd', 'bloo' );              // 5, latest
		CrawlCove_Change_Log::record( CrawlCove_Service::HOME_ID, 'title', 'x', 'y', 'bloo' );       // 6, other lang than 4

		$this->assertSame( array( 3 => 5, 1 => 3 ), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );
	}

	public function test_a_site_switch_flipped_again_supersedes_the_earlier_flip() {
		$on  = CrawlCove_Change_Log::record_entry( array( 'kind' => 'site_setting', 'post_id' => CrawlCove_Service::HOME_ID, 'field' => 'hide_generator', 'from' => 'off', 'to' => 'on' ), 'bloo' );
		CrawlCove_Change_Log::record_entry( array( 'kind' => 'site_setting', 'post_id' => CrawlCove_Service::HOME_ID, 'field' => 'security_headers', 'from' => 'off', 'to' => 'on' ), 'bloo' );
		$off = CrawlCove_Change_Log::record_entry( array( 'kind' => 'site_setting', 'post_id' => CrawlCove_Service::HOME_ID, 'field' => 'hide_generator', 'from' => 'on', 'to' => 'off' ), 'bloo' );

		$this->assertSame( array( $on['id'] => $off['id'] ), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );
	}

	public function test_a_later_alt_push_to_the_same_image_and_page_supersedes_the_earlier_one() {
		$alt = function ( $post_id, $attachment, $to, $src = 'https://example.com/a.jpg' ) {
			return CrawlCove_Change_Log::record_entry( array( 'kind' => 'image_alt', 'post_id' => $post_id, 'field' => 'alt', 'src' => $src, 'from' => '', 'to' => $to, 'attachment' => $attachment ), 'bloo' );
		};
		$first  = $alt( 7, 40, 'a' );
		$alt( 8, 40, 'other page' );
		$alt( 7, 41, 'other image' );
		$inline = $alt( 7, 0, 'inline only', 'https://example.com/b.jpg' );
		$second = $alt( 7, 40, 'b' );
		$again  = $alt( 7, 0, 'inline again', 'https://example.com/b.jpg' );
		CrawlCove_Change_Log::record_entry( array( 'kind' => 'replace_urls', 'post_id' => 7, 'field' => 'links', 'from' => 'x', 'to' => 'y' ), 'bloo' );
		CrawlCove_Change_Log::record_entry( array( 'kind' => 'replace_urls', 'post_id' => 7, 'field' => 'links', 'from' => 'y', 'to' => 'z' ), 'bloo' );

		$this->assertSame( array( $inline['id'] => $again['id'], $first['id'] => $second['id'] ), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );
	}

	public function test_a_reverted_change_does_not_supersede_the_one_before_it() {
		$this->adapter->set_title( 7, 'Original' );
		$first  = $this->push_title( 'First push' );
		$second = $this->push_title( 'Second push' );
		$this->assertSame( array( $first => $second ), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );

		CrawlCove_Change_Log::revert( $second, $this->adapter );
		$this->assertSame( array(), CrawlCove_Change_Log::superseded( CrawlCove_Change_Log::all() ) );
	}

	public function test_the_log_never_outgrows_what_a_database_takes_in_one_write() {
		// A site-wide link change is up to 200 places in one entry; 1,000 of
		// those were 54 MB, past MySQL's max_allowed_packet.
		CrawlCove_Change_Log::record( 7, 'title', 'old', 'new', 'editor' );
		$big = str_repeat( 'x', 100000 );
		for ( $i = 1; $i <= 40; $i++ ) {
			CrawlCove_Change_Log::record_entry( array( 'kind' => 'replace_urls', 'post_id' => 0, 'field' => 'links', 'from' => 'a', 'to' => 'b', 'targets' => array( $big ) ), 'admin' );
		}
		$log = CrawlCove_Change_Log::all();
		$this->assertLessThanOrEqual( CrawlCove_Change_Log::MAX_BYTES, strlen( serialize( $log ) ) );
		$this->assertGreaterThan( 25, count( $log ), 'no more is dropped than needed' );
		$this->assertSame( 41, $log[0]['id'], 'the change just made is kept' );
		$this->assertNotNull( CrawlCove_Change_Log::find( 1 ), "the user holding little keeps their Undo" );
		$this->assertNull( CrawlCove_Change_Log::find( 2 ), "the user holding most loses their oldest" );
	}

	public function test_a_reverted_entry_goes_first_when_the_log_is_too_big() {
		$big = str_repeat( 'x', (int) ( CrawlCove_Change_Log::MAX_BYTES / 3 ) );
		$log = array();
		foreach ( array( 4, 3, 2, 1 ) as $id ) {
			$log[] = array( 'id' => $id, 'source' => 'a', 'reverted' => 3 === $id, 'targets' => $big );
		}
		$this->assertSame( array( 4, 2 ), array_column( CrawlCove_Change_Log::evict( $log ), 'id' ) );
	}

	public function test_a_failed_database_write_is_not_reported_as_a_fix() {
		$html = '<a href="https://example.com/old/">x</a><img src="https://example.com/a.jpg" alt="old">';
		$GLOBALS['cc_posts'][7]['content'] = $html;
		$GLOBALS['cc_failed_writes']       = array( 7 );
		$r = CrawlCove_Url_Replacer::run( array( array( 'from' => 'https://example.com/old/', 'to' => 'https://example.com/new/', 'post_id' => 7 ) ), false, 'bloo' );
		$this->assertSame( array( false, 'ccc_write_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );

		cc_add_post( 40, 'https://example.com/?attachment_id=40', 'Photo', 'attachment' );
		$GLOBALS['cc_attachments']['https://example.com/a.jpg'] = 40;
		$r = CrawlCove_Image_Alt::run( array( array( 'url' => get_permalink( 7 ), 'src' => 'https://example.com/a.jpg', 'alt' => 'new' ) ), false, 'bloo' );
		$this->assertSame( array( false, 'ccc_write_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );
		$this->assertSame( '', get_post_meta( 40, '_wp_attachment_image_alt', true ), 'neither place is changed' );
		$this->assertSame( array(), CrawlCove_Change_Log::all(), 'no Undo is offered for a change that was not made' );
	}

	public function test_places_that_were_not_written_are_left_out_of_the_reply_and_the_undo() {
		// Elementor data (meta) saves, post_content does not.
		$json = '[{"url":"https://example.com/old/"}]';
		$GLOBALS['cc_posts'][7]['content'] = '<a href="https://example.com/old/">x</a>';
		update_post_meta( 7, '_elementor_data', wp_slash( $json ) );
		$GLOBALS['cc_failed_writes'] = array( 7 );
		$r = CrawlCove_Url_Replacer::run( array( array( 'from' => 'https://example.com/old/', 'to' => 'https://example.com/new/', 'post_id' => 7 ) ), false, 'bloo' );
		$this->assertSame( array( true, 1, 1 ), array( $r[0]['ok'], $r[0]['count'], $r[0]['failed'] ) );
		$this->assertSame( array( 'elementor' ), array_column( $r[0]['locations'], 'where' ) );
		$this->assertTrue( CrawlCove_Change_Log::revert( $r[0]['change_id'], null ) );
		$this->assertSame( $json, get_post_meta( 7, '_elementor_data', true ) );
	}

	public function test_a_revert_that_could_not_be_saved_can_be_tried_again() {
		$html = '<a href="https://example.com/old/">x</a>';
		$GLOBALS['cc_posts'][7]['content'] = $html;
		$r  = CrawlCove_Url_Replacer::run( array( array( 'from' => 'https://example.com/old/', 'to' => 'https://example.com/new/', 'post_id' => 7 ) ), false, 'bloo' );
		$id = $r[0]['change_id'];
		$GLOBALS['cc_failed_writes'] = array( 7 );
		$this->assertSame( 'ccc_write_failed', CrawlCove_Change_Log::revert( $id, null )->get_error_code() );
		$GLOBALS['cc_failed_writes'] = array();
		$this->assertTrue( CrawlCove_Change_Log::revert( $id, null ) );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_refused_seo_push_or_revert_is_reported_and_can_be_tried_again() {
		$id     = $this->push_title( 'First' );
		$before = CrawlCove_Change_Log::all();

		$GLOBALS['cc_refused_meta'] = true;
		foreach ( array( 'Second', '' ) as $to ) {
			$r    = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => $to ) ), false, $this->adapter, 'bloo' );
			$step = $r[0]['applied']['title'];
			$this->assertSame( array( false, 'ccc_write_failed' ), array( $step['changed'], $step['error'] ) );
			$this->assertArrayNotHasKey( 'change_id', $step );
		}
		$this->assertSame( 'ccc_write_failed', CrawlCove_Change_Log::revert( $id, $this->adapter )->get_error_code() );
		$this->assertSame( 'ccc_write_failed', CrawlCove_Change_Log::revert( $id, $this->adapter, true )->get_error_code() );
		$this->assertSame( $before, CrawlCove_Change_Log::all(), 'no new undo record, and the old one is not marked reverted' );

		$GLOBALS['cc_refused_meta'] = false;
		$this->assertTrue( CrawlCove_Change_Log::revert( $id, $this->adapter ) );
	}

	public function test_a_refused_social_image_keeps_the_image_id_it_had() {
		update_post_meta( 7, '_yoast_wpseo_opengraph-image', 'https://example.com/old.jpg' );
		$before = $GLOBALS['cc_meta'][7];
		$GLOBALS['cc_attachments']['https://example.com/new.jpg'] = 40;
		$GLOBALS['cc_refused_meta'] = true;
		CrawlCove_Service::apply( array( array( 'post_id' => 7, 'og_image' => 'https://example.com/new.jpg' ) ), false, $this->adapter, 'bloo' );
		$this->assertSame( $before, $GLOBALS['cc_meta'][7] );
	}

	public function test_a_push_that_already_reads_that_way_is_no_change_and_no_error() {
		$seopress = new CrawlCove_Adapter( 'seopress', '_seopress_titles_title', '_seopress_titles_desc' );
		$r        = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'robots_index' => true ) ), false, $seopress, 'bloo' );
		$this->assertSame( array( 'from' => '', 'to' => 'index', 'changed' => false ), $r[0]['applied']['robots_index'] );
		$this->assertSame( array(), CrawlCove_Change_Log::all() );
	}

	public function test_a_backslash_in_a_title_survives_a_push_and_a_revert() {
		$this->push_title( 'AC\\DC live' );
		$this->assertSame( 'AC\\DC live', $this->adapter->get_title( 7 ) );
		$id = $this->push_title( 'Other' );
		$this->assertTrue( CrawlCove_Change_Log::revert( $id, $this->adapter ) );
		$this->assertSame( 'AC\\DC live', $this->adapter->get_title( 7 ) );
	}

	public function test_an_alt_the_media_library_refuses_is_reported() {
		$html = '<img src="https://example.com/a.jpg" alt="old">';
		$GLOBALS['cc_posts'][7]['content'] = $html;
		cc_add_post( 40, 'https://example.com/?attachment_id=40', 'Photo', 'attachment' );
		$GLOBALS['cc_attachments']['https://example.com/a.jpg'] = 40;
		$change = array( array( 'url' => get_permalink( 7 ), 'src' => 'https://example.com/a.jpg', 'alt' => 'new' ) );

		// The page saves, the media library does not: the Undo covers the page only.
		$GLOBALS['cc_refused_meta'] = true;
		$r = CrawlCove_Image_Alt::run( $change, false, 'bloo' );
		$this->assertSame( array( true, 1, 'ccc_write_failed' ), array( $r[0]['ok'], $r[0]['inline'], $r[0]['attachment']['error'] ) );
		$this->assertTrue( CrawlCove_Change_Log::revert( $r[0]['change_id'], null ) );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );

		// Only the media library to change: nothing is logged.
		$log = CrawlCove_Change_Log::all();
		$GLOBALS['cc_posts'][7]['content'] = '';
		$r = CrawlCove_Image_Alt::run( $change, false, 'bloo' );
		$this->assertSame( array( false, 'ccc_write_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );
		$this->assertSame( $log, CrawlCove_Change_Log::all() );
	}

	public function test_an_alt_revert_puts_back_both_places_or_neither() {
		$html = '<img src="https://example.com/a.jpg" alt="old">';
		$GLOBALS['cc_posts'][7]['content'] = $html;
		cc_add_post( 40, 'https://example.com/?attachment_id=40', 'Photo', 'attachment' );
		$GLOBALS['cc_attachments']['https://example.com/a.jpg'] = 40;
		$r   = CrawlCove_Image_Alt::run( array( array( 'url' => get_permalink( 7 ), 'src' => 'https://example.com/a.jpg', 'alt' => 'new' ) ), false, 'bloo' );
		$id  = $r[0]['change_id'];
		$new = $GLOBALS['cc_posts'][7]['content'];

		$GLOBALS['cc_refused_meta'] = true;
		$this->assertSame( 'ccc_write_failed', CrawlCove_Change_Log::revert( $id, null )->get_error_code() );
		$this->assertSame( $new, $GLOBALS['cc_posts'][7]['content'] );
		$GLOBALS['cc_refused_meta']  = false;
		$GLOBALS['cc_failed_writes'] = array( 7 );
		$this->assertSame( 'ccc_write_failed', CrawlCove_Change_Log::revert( $id, null )->get_error_code() );
		$this->assertSame( 'new', get_post_meta( 40, '_wp_attachment_image_alt', true ) );
		$GLOBALS['cc_failed_writes'] = array();
		$this->assertTrue( CrawlCove_Change_Log::revert( $id, null ) );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );
	}

	public function test_a_site_setting_the_database_refuses_is_reported() {
		$GLOBALS['cc_refused_option'] = CrawlCove_Site_Settings::OPTION;
		$r = CrawlCove_Site_Settings::run( array( 'hide_generator' => true ), false, 'bloo' );
		$this->assertSame( 'ccc_write_failed', $r['settings']['hide_generator']['error'] );
		$this->assertSame( array(), CrawlCove_Change_Log::all() );
	}

	public function test_the_user_making_the_change_pays_for_it() {
		$entry = function ( $id, $who, $kb = 0 ) {
			return array( 'id' => $id, 'source' => $who, 'reverted' => false, 'targets' => str_repeat( 'x', $kb * 1024 ) );
		};
		// By count: 500 each, then one more from alice.
		$log = array( $entry( 1001, 'alice' ) );
		for ( $i = 1000; $i >= 1; $i-- ) {
			$log[] = $entry( $i, $i % 2 ? 'bob' : 'alice' );
		}
		$this->assertSame( array( 'alice' => 500, 'bob' => 500 ), array_count_values( array_column( CrawlCove_Change_Log::evict( $log ), 'source' ) ) );

		// By size: alice's new change is what makes the log too big.
		$log = array( $entry( 39, 'alice', 1350 ) );
		for ( $i = 38; $i >= 1; $i-- ) {
			$log[] = $entry( $i, $i <= 20 ? 'bob' : 'alice', 50 );
		}
		$left = array_count_values( array_column( CrawlCove_Change_Log::evict( $log ), 'source' ) );
		$this->assertSame( 20, $left['bob'] );
		$this->assertLessThan( 19, $left['alice'] );
	}

	public function test_one_change_too_big_for_the_log_is_refused_and_wipes_nothing() {
		CrawlCove_Change_Log::record( 7, 'title', 'old', 'new', 'bloo' );
		$r = CrawlCove_Change_Log::record_entry( array( 'kind' => 'replace_urls', 'post_id' => 0, 'field' => 'links', 'from' => 'a', 'to' => 'b', 'targets' => str_repeat( 'x', CrawlCove_Change_Log::MAX_BYTES ) ), 'bloo' );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertCount( 1, CrawlCove_Change_Log::all() );
	}

	public function test_a_refused_push_leaves_rank_maths_side_settings_alone() {
		$rm = new CrawlCove_Adapter( 'rankmath', 'rank_math_title', 'rank_math_description' );
		update_post_meta( 7, 'rank_math_twitter_title', 'Old' );
		update_post_meta( 7, 'rank_math_twitter_use_facebook', 'on' );
		$before = $GLOBALS['cc_meta'][7];
		$GLOBALS['cc_refused_option'] = CrawlCove_Change_Log::OPTION;
		$r = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'twitter_title' => 'New' ) ), false, $rm, 'bloo' );
		$this->assertSame( 'ccc_log_failed', $r[0]['applied']['twitter_title']['error'] );
		$this->assertSame( $before, $GLOBALS['cc_meta'][7] );
	}

	public function test_a_change_whose_undo_record_cannot_be_saved_is_not_made() {
		$GLOBALS['cc_refused_option'] = CrawlCove_Change_Log::OPTION;
		$html = '<a href="https://example.com/old/">x</a><img src="https://example.com/a.jpg" alt="old">';
		$GLOBALS['cc_posts'][7]['content'] = $html;

		$r = CrawlCove_Url_Replacer::run( array( array( 'from' => 'https://example.com/old/', 'to' => 'https://example.com/new/', 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$this->assertSame( array( false, 'ccc_log_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );

		cc_add_post( 40, 'https://example.com/?attachment_id=40', 'Photo', 'attachment' );
		$GLOBALS['cc_attachments']['https://example.com/a.jpg'] = 40;
		$r = CrawlCove_Image_Alt::run( array( array( 'url' => get_permalink( 7 ), 'src' => 'https://example.com/a.jpg', 'alt' => 'new' ) ), false, 'bloo' );
		$this->assertSame( array( false, 'ccc_log_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );
		$this->assertSame( '', get_post_meta( 40, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $html, $GLOBALS['cc_posts'][7]['content'] );

		$before = $this->adapter->get_title( 7 );
		$r      = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => 'Pushed' ) ), false, $this->adapter, 'bloo' );
		$step   = $r[0]['applied']['title'];
		$this->assertSame( array( false, 'ccc_log_failed' ), array( $step['changed'], $step['error'] ) );
		$this->assertArrayNotHasKey( 'change_id', $step );
		$this->assertSame( $before, $this->adapter->get_title( 7 ) );

		$r = CrawlCove_Site_Settings::run( array( 'hide_generator' => true ), false, 'bloo' );
		$this->assertSame( 'ccc_log_failed', $r['settings']['hide_generator']['error'] );
		$this->assertFalse( CrawlCove_Site_Settings::get()['hide_generator'] );
	}

	public function test_a_second_request_waits_and_keeps_both_undo_records() {
		// Another request holds the lock and saves its own entry before it lets go.
		update_option( CrawlCove_Change_Log::LOCK_OPTION, 'theirs' );
		$GLOBALS['cc_lock_holder_finishes'] = function () {
			update_option( CrawlCove_Change_Log::SEQ_OPTION, 1 );
			update_option( CrawlCove_Change_Log::OPTION, array( array( 'id' => 1, 'post_id' => 7, 'field' => 'title', 'from' => 'a', 'to' => 'b', 'source' => 'theirs', 'reverted' => false ) ) );
		};
		$mine = CrawlCove_Change_Log::record( 7, 'description', '', 'Desc', 'bloo' );
		$this->assertSame( 2, $mine['id'] );
		$this->assertSame( array( 2, 1 ), array_column( CrawlCove_Change_Log::all(), 'id' ) );
	}

	public function test_a_page_edited_while_a_link_change_waited_keeps_the_edit() {
		$GLOBALS['cc_posts'][7]['content'] = '<a href="https://example.com/old/">x</a>';
		update_option( CrawlCove_Change_Log::LOCK_OPTION, 'theirs' );
		$GLOBALS['cc_lock_holder_finishes'] = function () {
			$GLOBALS['cc_posts'][7]['content'] = 'Rewritten by its author.';
		};
		$r = CrawlCove_Url_Replacer::run( array( array( 'from' => 'https://example.com/old/', 'to' => 'https://example.com/new/', 'scope' => 'page', 'post_id' => 7 ) ), false, 'bloo' );
		$this->assertSame( array( false, 'ccc_write_failed' ), array( $r[0]['ok'], $r[0]['error'] ) );
		$this->assertSame( 'Rewritten by its author.', $GLOBALS['cc_posts'][7]['content'] );
		$this->assertCount( 0, CrawlCove_Change_Log::all() );
	}

	public function test_the_lock_is_free_after_every_kind_of_log_write() {
		$entry = CrawlCove_Change_Log::record( 7, 'title', 'Old', 'New', 'bloo' );
		$this->assertSame( '', $GLOBALS['cc_options'][ CrawlCove_Change_Log::LOCK_OPTION ] );
		CrawlCove_Change_Log::amend( $entry['id'], array( 'after' => 'x' ) );
		$this->assertSame( '', $GLOBALS['cc_options'][ CrawlCove_Change_Log::LOCK_OPTION ] );
		$this->assertTrue( CrawlCove_Change_Log::revert( $entry['id'], $this->adapter, true ) );
		$this->assertTrue( CrawlCove_Change_Log::find( $entry['id'] )['reverted'] );
		$this->assertSame( '', $GLOBALS['cc_options'][ CrawlCove_Change_Log::LOCK_OPTION ] );
		$GLOBALS['cc_refused_option'] = CrawlCove_Change_Log::OPTION;
		$this->assertInstanceOf( WP_Error::class, CrawlCove_Change_Log::record( 7, 'title', 'Old', 'New', 'bloo' ) );
		$this->assertSame( '', $GLOBALS['cc_options'][ CrawlCove_Change_Log::LOCK_OPTION ] );
	}

	public function test_a_deadlock_on_the_lock_is_tried_again() {
		$GLOBALS['cc_deadlocks'] = 3;
		$entry = CrawlCove_Change_Log::record( 7, 'title', 'Old', 'New', 'bloo' );
		$this->assertSame( 1, $entry['id'] );
	}

	public function test_a_change_is_not_made_when_the_database_refuses_the_lock() {
		$GLOBALS['cc_refused_option'] = CrawlCove_Change_Log::LOCK_OPTION;
		$before = $this->adapter->get_title( 7 );
		$r      = CrawlCove_Service::apply( array( array( 'post_id' => 7, 'title' => 'Pushed' ) ), false, $this->adapter, 'bloo' );
		$this->assertSame( 'ccc_log_failed', $r[0]['applied']['title']['error'] );
		$this->assertSame( $before, $this->adapter->get_title( 7 ) );
	}
}

/**
 * An SEO plugin whose empty title reads back as a fallback (Polylang's
 * per-language homepage with Yoast does this).
 */
class CC_Test_Fallback_Adapter extends CrawlCove_Adapter {
	public function get_title( $post_id, $lang = '' ) {
		$value = parent::get_title( $post_id, $lang );
		return '' === $value ? 'Fallback title' : $value;
	}
}
