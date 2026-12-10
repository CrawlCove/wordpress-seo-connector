<?php

use PHPUnit\Framework\TestCase;

/**
 * Pins facts the two readmes state about the plugin and the desktop app, so
 * the listing text cannot drift from the code or go quiet about cost.
 */
class ReadmeTest extends TestCase {

	private function file( $name ) {
		return (string) file_get_contents( dirname( __DIR__ ) . '/' . $name );
	}

	public function test_stable_tag_matches_plugin_version() {
		$main = $this->file( 'crawl-cove-connector.php' );
		preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main, $header );
		preg_match( "/define\(\s*'CRAWLCOVE_VERSION',\s*'([^']+)'/", $main, $constant );
		preg_match( '/^Stable tag:\s*(\S+)/m', $this->file( 'readme.txt' ), $stable );

		$this->assertNotEmpty( $header );
		$this->assertSame( $header[1], $constant[1] );
		$this->assertSame( $header[1], $stable[1] );
	}

	/**
	 * Since wordpress.org approved the crawl-cove-connector slug for us, the
	 * plugin carries no Update URI on either copy (review inbox #392). Core
	 * leaves a plugin whose Update URI host is not wordpress.org/w.org out of
	 * the api.wordpress.org update check, so the header that guarded GitHub
	 * installs against a stranger owning the slug (review ticket #212) would
	 * now stop them ever seeing a directory release.
	 */
	public function test_plugin_header_has_no_update_uri() {
		$main = (string) file_get_contents( dirname( __DIR__ ) . '/crawl-cove-connector.php' );

		$this->assertDoesNotMatchRegularExpression( '/^\s*\*\s*Update URI:/mi', $main );
	}

	/**
	 * The GitHub zip tells people to download the zip; the wordpress.org copy
	 * (bin/build-zip.sh --wporg) must tell them to search the directory
	 * instead, so the listing never sends a directory user off to GitHub.
	 * Runs the real script on both copies, so a reworded step 1 that the
	 * script no longer recognises fails here, not at SVN time.
	 */
	public function test_wporg_copy_rewrites_install_step_one_to_the_directory() {
		$root = dirname( __DIR__ );
		$dir  = sys_get_temp_dir() . '/ccc-readme-' . uniqid();
		$copy = array();
		foreach ( array( 'github' => '', 'wporg' => ' --wporg' ) as $name => $flag ) {
			exec( 'bash ' . escapeshellarg( $root . '/bin/build-zip.sh' ) . ' --stage-to ' . escapeshellarg( "$dir/$name" ) . $flag . ' 2>&1', $out, $code );
			$this->assertSame( 0, $code, implode( "\n", $out ) );
			$copy[ $name ] = (string) file_get_contents( "$dir/$name/readme.txt" );
		}
		exec( 'rm -rf ' . escapeshellarg( $dir ) );

		$this->assertStringContainsString( "\n1. Download `crawl-cove-connector.zip` from the latest GitHub release", $copy['github'] );
		$this->assertStringContainsString( "\n1. In your WordPress admin go to Plugins → Add Plugin, search for \"Crawl Cove Connector\", then install and activate it.\n", $copy['wporg'] );
		$this->assertStringNotContainsString( 'releases/latest', $copy['wporg'] );
		$this->assertStringNotContainsString( 'Upload Plugin', $copy['wporg'] );
		$this->assertSame( $copy['github'], (string) file_get_contents( $root . '/readme.txt' ) );
	}

	public function test_readmes_say_pushes_need_a_paid_plan_or_the_trial() {
		// App v1.3.15 (6 Nov 2026) has a permanent Free plan that crawls but
		// blocks every push to WordPress, so "paid crawler" is false and the
		// fact a plugin user needs is which plan can push (inbox #325).
		foreach ( array( 'readme.txt', 'README.md' ) as $name ) {
			$text = $this->file( $name );
			$this->assertStringNotContainsString( 'paid crawler', $text, $name );
			$this->assertStringNotContainsString( 'paid after its free trial', $text, $name );
			$this->assertStringContainsString( 'has a Free plan', $text, $name );
			$this->assertMatchesRegularExpression( '/[Pp]ushing fixes to WordPress needs a paid Crawl Cove plan or the free trial/', $text, $name );
			$this->assertStringContainsString( 'https://crawlcove.com/pricing?utm_source=wordpress-plugin', $text, $name );
		}
		$faq = $this->file( 'readme.txt' );
		$faq = substr( $faq, (int) strpos( $faq, '= Is the plugin free? =' ), 400 );
		$this->assertStringContainsString( 'paid Crawl Cove plan or the free trial', $faq );
	}

	public function test_readme_faqs_say_deleting_the_plugin_removes_the_change_log() {
		foreach ( array( 'readme.txt', 'README.md' ) as $name ) {
			$this->assertStringContainsString( 'What happens to the change log if I delete the plugin?', $this->file( $name ), $name );
		}

		// The FAQ is only true while uninstall.php really deletes the log, on
		// every site of a network too (multisite-checks.sh runs it for real).
		$uninstall = $this->file( 'uninstall.php' );
		$this->assertStringContainsString( "'crawlcove_change_log'", $uninstall );
		$this->assertStringContainsString( 'delete_option( $crawlcove_option );', $uninstall );
		$this->assertStringContainsString( 'switch_to_blog( $crawlcove_site_id );', $uninstall );
	}

	/**
	 * The IndexNow bullet names the first desktop release with the switch
	 * (CA-36 shipped in v1.3.16, app ticket #365) and keeps the plugin's own
	 * no-external-requests promise next to it.
	 */
	public function test_readme_ties_indexnow_to_the_app_release_that_uses_it() {
		$readme = $this->file( 'readme.txt' );
		$this->assertMatchesRegularExpression( '/^\* \*\*[^*]*IndexNow[^*]*\*\*.*Crawl Cove desktop v1\.3\.16 or newer.*The plugin itself contacts no one\./m', $readme );
	}

	public function test_readme_never_says_pushed_posts_are_re_saved() {
		// Since 0.10.8 a push writes meta only and purges caches; the post is
		// never re-saved (that ran the body through kses and could strip embeds).
		$this->assertDoesNotMatchRegularExpression( '/re-?sav/i', $this->file( 'readme.txt' ) );
		$this->assertStringContainsString( 'the post body and its modified date are left exactly as they were.', $this->file( 'readme.txt' ) );
	}

	public function test_public_docs_carry_no_em_dashes_outside_code_blocks() {
		// CHANGELOG.md is linked from the wordpress.org changelog, SECURITY-NOTES.md from README.md.
		foreach ( array( 'readme.txt', 'README.md', 'CHANGELOG.md', 'SECURITY-NOTES.md', 'SECURITY.md', 'CONTRIBUTING.md', 'wordpress-org/README.md' ) as $name ) {
			$prose = preg_replace( '/^```.*?^```/ms', '', $this->file( $name ) );
			$this->assertStringNotContainsString( "\u{2014}", $prose, $name );
		}
	}

	public function test_wordpress_org_changelog_stays_short() {
		$text = $this->file( 'readme.txt' );
		$this->assertNotFalse( strpos( $text, '== Changelog ==' ) );
		$changelog = substr( $text, strpos( $text, '== Changelog ==' ) );

		$this->assertLessThan( 250, str_word_count( $changelog ) );
		$this->assertStringContainsString( 'CHANGELOG.md', $changelog );
	}

	public function test_readme_route_list_matches_the_registered_routes() {
		// The readme names every route and their count; both go stale silently
		// when a route is added (0.11.3 added indexnow-key by hand).
		preg_match_all( "/register_rest_route\\(\\s*self::NS,\\s*'\\/([a-z-]+)'/", file_get_contents( __DIR__ . '/../includes/class-ccc-rest.php' ), $m );
		$routes = $m[1];
		$this->assertGreaterThanOrEqual( 9, count( $routes ) );
		// Since 1.0.4 readme.txt gives the count only (names are developer
		// detail, readme audit 9 Dec 2026); README.md keeps the full API.
		preg_match( '/It adds (\\w+) REST routes under `crawlcove\\/v1`/', $this->file( 'readme.txt' ), $claim );
		$this->assertNotEmpty( $claim, 'readme.txt route sentence not found' );
		$words = array( 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12 );
		$this->assertSame( count( $routes ), $words[ $claim[1] ] ?? -1, 'route count in readme.txt' );
		$readme_md = $this->file( 'README.md' );
		foreach ( $routes as $route ) {
			$this->assertStringContainsString( '/' . $route, $readme_md, "route $route documented in README.md" );
		}
	}
}
