<?php
/**
 * Strength of the AI link (CODEBOOK.md 3a) and the AI-washing check (3b).
 * The weaker layer must never reach the counter, and data/signals.json must
 * use known codes and real events. Run: php tests/signals.php
 */
define( 'ABSPATH', '/' );
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return sanitize_text_field( $s ); }
function esc_url_raw( $u ) { return (string) $u; }
function __( $s ) { return $s; }
function _n( $s, $p, $n ) { return 1 === (int) $n ? $s : $p; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function number_format_i18n( $n ) { return number_format( (float) $n ); }
$OPT = array();
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; }
class AIWW_App { public static function url( $v, $a = array() ) { return '/' . $v . '/?' . http_build_query( $a ); } }
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-events.php';
require $dir . 'class-aiww-signals.php';
$fails = 0;
function ok( $c, $m ) { global $fails; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $fails += $c ? 0 : 1; }

$feed = json_decode( file_get_contents( __DIR__ . '/../data/events.json' ), true )['events'];
$file = json_decode( file_get_contents( __DIR__ . '/../data/signals.json' ), true );
$ev   = array_column( $feed, null, 'event_key' );
$OPT['aiww_signals'] = AIWW_Signals::clean( $file );

// The shipped file.
$bad = array();
foreach ( $file['signals'] as $k => $s ) {
	$e = $ev[ $k ] ?? null;
	if ( ! $e ) {
		$bad[] = "$k: no such event";
		continue;
	}
	$employer = in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true );
	$c        = $OPT['aiww_signals']['signals'][ $k ];
	if ( '' === ( $s['note'] ?? '' ) ) {
		$bad[] = "$k: no note";
	}
	if ( $employer ? ( isset( $s['signal'] ) || $c['washing_signs'] !== array_values( array_intersect( AIWW_Signals::WASHING_SIGNS, $s['washing_signs'] ?? array( 'missing' ) ) ) || count( $c['washing_signs'] ) !== count( $s['washing_signs'] ) )
		: ( '' === $c['signal'] || count( $c['linked_by'] ) !== count( $s['linked_by'] ) || '' === $c['technology'] || '' === $c['employer_response'] ) ) {
		$bad[] = "$k: unknown or misplaced code";
	}
	if ( ( 'denied' === $c['employer_response'] ) !== ( 'disputed' === $c['signal'] ) ) {
		$bad[] = "$k: disputed and denied go together";
	}
}
ok( ! $bad, 'signals.json: every entry names a real event and uses known codes' . ( $bad ? ': ' . implode( '; ', $bad ) : '' ) );

// Grades.
$b = array( 'event_key' => 'feed-x', 'category' => 'reductions_announced', 'attribution' => 'reported_inference', 'ai_role' => 'contributing', 'change_status' => 'planned', 'au_jobs_min' => 100, 'au_jobs_max' => 100, 'other_reasons' => '', 'followup_outcome' => '' );
$g = static function ( array $x ) use ( $b ) { return AIWW_Signals::of( array_merge( $b, $x ) )['grade']; };
ok( 'reported' === $g( array() ) && 'possible' === $g( array( 'ai_role' => 'unconfirmed' ) ), 'an uncoded link by others takes the weaker grade unless AI has a stated role' );
ok( 'stated' === $g( array( 'attribution' => 'employer_mentioned' ) ) && 'none' === $g( array( 'attribution' => 'unconfirmed', 'ai_role' => 'unconfirmed' ) ), 'employer attribution is stated; no link is none' );
ok( 'none' === $g( array( 'category' => 'recruitment_expansion', 'attribution' => 'employer_stated' ) ), 'hiring is not graded' );
$save = $OPT['aiww_signals'];
$OPT['aiww_signals'] = AIWW_Signals::clean( array( 'signals' => array( 'x' => array( 'signal' => 'stated' ) ) ) );
ok( 'reported' === $g( array() ), 'the file cannot promote an event to stated' );
$OPT['aiww_signals'] = AIWW_Signals::clean( array( 'signals' => array( 'x' => array( 'signal' => 'disputed', 'employer_response' => 'denied' ) ) ) );
ok( 'disputed' === $g( array() ) && 'stated' === $g( array( 'attribution' => 'employer_stated' ) ), 'a coded grade applies until the employer itself gives AI as a reason' );
ok( null === AIWW_Signals::of( array_merge( $b, array( 'attribution' => 'employer_stated' ) ) )['washing'], 'a stated round without a washing check is "not checked", not "no signs"' );
$OPT['aiww_signals'] = $save;

// Arithmetic: reversed cuts, ceilings and blanks add no jobs.
$OPT['aiww_signals'] = array();
$t = AIWW_Signals::tally( array( $b, array_merge( $b, array( 'followup_outcome' => 'reversed' ) ), array_merge( $b, array( 'au_jobs_min' => null, 'au_jobs_max' => 2500 ) ), array_merge( $b, array( 'au_jobs_min' => null, 'au_jobs_max' => null ) ), array_merge( $b, array( 'change_status' => 'occurred', 'au_jobs_min' => '7' ) ) ) )['grades']['reported'];
ok( array( 'rounds' => 5, 'occurred' => 7, 'planned' => 100, 'no_number' => 1, 'ceilings' => 1, 'reversed' => 1 ) === $t, 'reversed cuts, ceilings and unknown numbers are rounds but add no jobs' );
$OPT['aiww_signals'] = $save;

// On the whole feed, "stated" equals the counting rule exactly.
$rows  = array_map( static function ( $e ) { return array_merge( AIWW_Events::sanitize( $e ), array( 'event_key' => 'feed-' . $e['event_key'] ) ); }, $feed );
$rule  = 0;
foreach ( $rows as $e ) {
	if ( in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true ) && in_array( $e['ai_role'], array( 'primary', 'contributing' ), true ) && in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true ) && 'reversed' !== $e['followup_outcome'] ) {
		$rule += (int) $e['au_jobs_min'];
	}
}
$all = AIWW_Signals::tally( $rows );
$c   = $all['grades']['stated'];
ok( $rule > 0 && $rule === $c['occurred'] + $c['planned'], "employer-stated jobs equal the counter's rule ($rule)" );

// The panel.
$warn = array();
set_error_handler( static function ( $no, $msg ) use ( &$warn ) { $warn[] = $msg; return true; } );
$h = AIWW_Signals::panel( $all );
restore_error_handler();
ok( ! $warn && false !== strpos( $h, 'AI washing, for job cuts, means' ) && false !== strpos( $h, 'Unstated AI means' ) && false !== strpos( $h, 'does not show that an employer misled anyone' ), 'the panel covers both directions of error and its limit, without warnings' . implode( '; ', $warn ) );
$h = AIWW_Signals::levels( $all );
$shown = array();
foreach ( AIWW_Signals::GRADES as $k ) {
	$x       = $all['grades'][ $k ];
	$shown[] = preg_match( '/is-' . $k . '" role="listitem">.*?aiww-num">' . number_format( $x['occurred'] + $x['planned'] ) . '<.*?<strong>' . $x['rounds'] . ' round/', $h ) && false !== strpos( $h, esc_html( AIWW_Signals::why( $k ) ) );
}
ok( array( true, true, true, true ) === $shown, 'the counter opens with each level\'s own jobs, rounds and reason' );
$sum = array_sum( array_column( $all['grades'], 'planned' ) ) + array_sum( array_column( $all['grades'], 'occurred' ) );
ok( false === strpos( $h, number_format( $sum ) ), 'the levels are never added together' );
ok( $all['washing']['flagged_jobs'] <= $c['occurred'] + $c['planned'], 'jobs with a warning sign are a part of the employer-stated jobs' );
ok( '' === AIWW_Signals::panel( AIWW_Signals::tally( array() ) ) && '' === AIWW_Signals::levels( AIWW_Signals::tally( array() ) ), 'no levels or panel before any round is verified' );

// The counter's own SQL does not know about this layer.
ok( false === strpos( strstr( strstr( file_get_contents( $dir . 'class-aiww-events.php' ), 'public static function stats()' ), 'public static function ai_share', true ), 'AIWW_Signals' ), 'the counter does not read the weaker layer' );

echo $fails ? "$fails failed\n" : "All passed\n";
exit( $fails ? 1 : 0 );
