<?php
/**
 * Random test of CrawlCove_Url_Replacer::rewrite(), for changes to its passes.
 *
 * Mixes tags, half tags, shortcodes, brackets, scripts and JSON at random and
 * checks rules rather than outputs: undo gives back every byte, Elementor's
 * JSON still decodes, nothing but the address changes, a second run finds
 * nothing, and the reverse rewrite of a forced undo leaves no new address.
 *
 * Why: the shortcode pass (1.0.8) passed every example test and still wrote a
 * link's new address twice when two passes met.
 *
 * Usage: php tests/fuzz-url-replacer.php [seed] [seconds]
 */

require __DIR__ . '/bootstrap.php';
cc_reset_wp();
$seed    = (int) ( $argv[1] ?? 1 );
$seconds = (int) ( $argv[2] ?? 20 );
mt_srand( $seed );

$old  = 'https://example.com/old/';
$tos  = array( 'https://example.com/new/', 'https://new.example.org/old/', 'https://example.com/n?a=1&b=2', 'https://example.com/new', 'https://example.com/%D1%91lka/' );
$bits = array( "[b url=\"$old\"]", "[b url='$old' x=1]", "[b x=2 url=$old size=2]", "[b url=$old]", "[et_pb_button button_url=\"$old\" t=\"a b\"]", '[v link="url:' . rawurlencode( $old ) . '|title:x"]', "[av_button link='manually,$old' t='x']", "[av_button link=manually,$old]", "[x l='custom;$old;_blank']", "[x l=\"a|$old\"]", '<a href="http://example.com/old/">', '[b url="http://example.com/old/"]', "<a href=\"$old\">", "<a href='$old' rel=nofollow>", "<img src=\"$old\">", '</a>', '[', ']', '[[', ']]', '"', "'", '<', '>', ' ', "\n", '[/b]', 'text', '<script>', '</script>', '<style>', '/style', "url($old)", 'x="', '=', $old, "url=$old", '\\', '/', '|', 'é', '<div data-x="', '<!-- wp:p {"u":"' . $old . '"} -->', '&amp;' );
$ops  = array();
foreach ( $tos as $to ) {
	$ops[] = array(
		CrawlCove_Url_Replacer::validate( array( 'from' => $old, 'to' => $to, 'scope' => 'site' ) ),
		CrawlCove_Url_Replacer::validate( array( 'from' => $to, 'to' => $old, 'scope' => 'site' ) ),
		$to,
	);
}
// Every way the new address may be written, back to the old one, and what a bare value may gain.
$plain = function ( $text, $to ) use ( $old ) {
	$ways = array( 'http://example.com/old/' => $old, rawurlencode( $to ) => rawurlencode( $old ), str_replace( '&', '&amp;', $to ) => $old, str_replace( '&', '\\u0026', $to ) => $old, rawurldecode( $to ) => $old, $to => $old );
	foreach ( $ways as $way => $was ) {
		$text = str_replace( $way, $was, $text );
	}
	return str_replace( array( "$old/", "$old " ), $old, $text );
};

// As WordPress writes a block's settings.
$block = function ( $text ) {
	return '<!-- wp:x ' . strtr( json_encode( array( 'a' => $text ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), array( '\\\\' => '\\u005c', '--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022' ) ) . ' /-->';
};

$cases = 0;
$bad   = 0;
$until = microtime( true ) + $seconds;
while ( $bad < 5 && microtime( true ) < $until ) {
	$text = '';
	for ( $i = mt_rand( 1, 12 ); $i; $i-- ) {
		$text .= $bits[ mt_rand( 0, count( $bits ) - 1 ) ];
	}
	list( $op, $reverse, $to ) = $ops[ mt_rand( 0, count( $ops ) - 1 ) ];
	foreach ( array( 'content', 'elementor', 'block' ) as $kind ) {
		$where = 'block' === $kind ? 'content' : $kind;
		$in  = 'block' === $kind ? $block( $text ) : ( 'content' === $where ? $text : json_encode( array( 'a' => $text, 'l' => array( 'x y', $old ) ), mt_rand( 0, 1 ) ? JSON_UNESCAPED_SLASHES : 0 ) );
		$r   = CrawlCove_Url_Replacer::rewrite( $in, $where, $op );
		$out = 'block' === $kind ? ( json_decode( substr( $r['text'], 10, -4 ), true )['a'] ?? null ) : ( 'content' === $where ? $r['text'] : ( json_decode( $r['text'], true )['a'] ?? null ) );
		$why = '';
		++$cases;
		if ( CrawlCove_Url_Replacer::unsplice( $r['text'], $r['splices'] ) !== $in ) {
			$why = 'undo is not exact';
		} elseif ( null === $out ) {
			$why = 'the JSON is broken';
		} elseif ( $plain( $out, $to ) !== $plain( $text, $to ) ) {
			$why = 'more than the address changed';
		} elseif ( CrawlCove_Url_Replacer::rewrite( $r['text'], $where, $op )['count'] ) {
			$why = 'a second run still finds the old address';
		} elseif ( CrawlCove_Url_Replacer::rewrite( $r['text'], $where, $op )['held'] !== $r['held'] ) {
			$why = 'a second run names other links as left';
		} elseif ( CrawlCove_Url_Replacer::rewrite( $r['text'], $where, $reverse )['count'] < $r['count'] ) {
			$why = 'a forced undo misses a link';
		}
		if ( $why ) {
			++$bad;
			echo "$why ($kind, to $to)\n  in:  $in\n  out: {$r['text']}\n";
		}
	}
}
echo "seed $seed: $cases cases, $bad bad\n";
exit( $bad ? 1 : 0 );
