<?php
/**
 * Feed data must survive a database whose character set cannot hold
 * characters such as "−" (U+2212) or "→". On the live site the research plan
 * and the job creation evidence read back as empty for this reason, while the
 * sync reported no error. Run: php tests/storage.php
 */
define( 'ABSPATH', '/' );
$OPT     = array();
$FILTERS = array();
function add_filter( $h, $cb ) { global $FILTERS; $FILTERS[ $h ][] = $cb; }
function apply_filters( $h, $v ) { global $FILTERS; foreach ( $FILTERS[ $h ] ?? array() as $cb ) { $v = call_user_func( $cb, $v ); } return $v; }
function wp_json_encode( $x ) { return json_encode( $x ); }
// A latin1 table: anything it cannot hold is stored as "?", as MySQL does.
function update_option( $k, $v ) {
	global $OPT;
	$s         = is_array( $v ) ? serialize( $v ) : (string) $v;
	$OPT[ $k ] = preg_replace( '/[^\x00-\xFF]/u', '?', $s );
	return true;
}
function get_option( $k, $d = false ) {
	global $OPT;
	if ( ! isset( $OPT[ $k ] ) ) {
		return $d;
	}
	$raw = $OPT[ $k ];
	$v   = preg_match( '/^(a|s|i|b|d):/', $raw ) ? @unserialize( $raw ) : $raw;
	return apply_filters( 'option_' . $k, $v );
}

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-feed.php';
AIWW_Feed::init();

$plan = json_decode( file_get_contents( __DIR__ . '/../data/hypotheses.json' ), true );
ok( false !== strpos( json_encode( $plan, JSON_UNESCAPED_UNICODE ), '−' ), 'the research plan contains "−", which a latin1 table cannot hold' );

update_option( 'aiww_hypotheses', $plan );
ok( false === get_option( 'aiww_hypotheses' ), 'the old way (serialized array) reads back as false: the live fault' );

AIWW_Feed::save( 'aiww_hypotheses', $plan );
$back = get_option( 'aiww_hypotheses' );
ok( is_array( $back ) && count( $back['hypotheses'] ) === count( $plan['hypotheses'] ), 'saved as JSON, the plan reads back whole (' . count( $back['hypotheses'] ?? array() ) . ' hypotheses)' );
ok( $back['hypotheses'][0]['result']['estimate'] === $plan['hypotheses'][0]['result']['estimate'] && false !== strpos( $back['hypotheses'][0]['result']['estimate'], '−' ), 'every character survives, "−" included' );

$creation = json_decode( file_get_contents( __DIR__ . '/../data/creation.json' ), true );
AIWW_Feed::save( 'aiww_creation', $creation );
ok( get_option( 'aiww_creation' ) === $creation, 'job creation evidence with "→" and "≈" survives' );

foreach ( AIWW_Feed::STORED as $name ) {
	AIWW_Feed::save( $name, array( 'x' => "a − b → c ≈ d" ) );
	ok( get_option( $name ) === array( 'x' => "a − b → c ≈ d" ), "$name round-trips" );
}

$OPT['aiww_briefings'] = serialize( array( array( 'title' => 'plain' ) ) );
ok( get_option( 'aiww_briefings' ) === array( array( 'title' => 'plain' ) ), 'an older serialized value still reads until the next sync replaces it' );

echo $f ? "\n$f FAILED\n" : "\nAll passed\n";
exit( $f ? 1 : 0 );
