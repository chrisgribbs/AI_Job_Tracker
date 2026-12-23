<?php
/**
 * Event-register regression fixtures from the outside methodology review
 * (PREREGISTRATION.md section 13, 21 December 2026): planned, reversed,
 * global-only, ceiling-only and unknown figures must never reach a counted
 * Australian total. Needs neither WordPress nor a database.
 * Run: php tests/events.php
 */
define( 'ABSPATH', '/' );
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function __( $s ) { return $s; }
function _n( $s, $p, $n ) { return 1 === (int) $n ? $s : $p; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function number_format_i18n( $n ) { return number_format( (float) $n ); }
$OPT = array();
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; }
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-events.php';
require $dir . 'class-aiww-signals.php';
require $dir . 'class-aiww-public.php';

$fails = 0;
function ok( $c, $m ) { global $fails; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $fails += $c ? 0 : 1; }

/** Would this cleaned event add to the counted total of cuts that happened? Mirrors AIWW_Events::stats(). */
function counted_occurred( array $e ) {
	return 'verified' === ( $e['review_status'] ?? 'verified' )
		&& in_array( $e['ai_role'], array( 'primary', 'contributing' ), true )
		&& in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true )
		&& in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true )
		&& 'occurred' === $e['change_status'] && null !== $e['au_jobs_min'];
}
/** Would it add to the planned total? */
function counted_planned( array $e ) {
	return in_array( $e['ai_role'], array( 'primary', 'contributing' ), true )
		&& in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true )
		&& in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true )
		&& 'planned' === $e['change_status'] && 'reversed' !== $e['followup_outcome'] && null !== $e['au_jobs_min'];
}
$base = array( 'title' => 't', 'organisation' => 'o', 'category' => 'reductions_announced', 'announcement_date' => '2026-01-01', 'ai_role' => 'contributing', 'attribution' => 'employer_mentioned', 'source_url' => 'https://example.com' );
$ev   = static function ( array $x ) use ( $base ) { return AIWW_Events::sanitize( array_merge( $base, $x ) ); };

// The stats() SQL still has the guards these mirrors assume.
$src = file_get_contents( $dir . 'class-aiww-events.php' );
ok( false !== strpos( $src, "change_status = 'occurred' AND \$num" ) && false !== strpos( $src, "followup_outcome <> 'reversed' AND \$num" ) && false !== strpos( $src, "\$num   = 'au_jobs_min IS NOT NULL'" ), 'the counter SQL counts occurred and planned separately, drops reversed cuts and needs an Australian figure' );

// Qantas: about 850 roles announced, with redeployment possible. Planned, never in the occurred total.
$q = $ev( array( 'au_jobs_min' => 850, 'au_jobs_max' => 850, 'number_precision' => 'exact', 'change_status' => 'planned', 'scope' => 'national' ) );
ok( ! counted_occurred( $q ) && counted_planned( $q ), 'Qantas 850: an announced cut is planned, not counted as jobs lost' );

// WiseTech: about 2,000 globally, Australian share unknown.
$w = $ev( array( 'global_jobs' => 2000, 'au_jobs_min' => 2000, 'number_precision' => 'approximate', 'change_status' => 'planned', 'scope' => 'global' ) );
ok( null === $w['au_jobs_min'] && null === $w['au_jobs_max'] && 2000 === $w['global_jobs'] && 'unknown' === $w['number_precision'], 'WiseTech 2,000: a global figure can never sit in the Australian fields' );
ok( ! counted_planned( $w ) && ! counted_occurred( $w ), 'WiseTech 2,000: a global-only cut is not counted' );

// CBA: 45 roles, then reversed.
$c = $ev( array( 'au_jobs_min' => 45, 'au_jobs_max' => 45, 'number_precision' => 'exact', 'change_status' => 'planned', 'followup_outcome' => 'reversed' ) );
ok( ! counted_planned( $c ) && ! counted_occurred( $c ), 'CBA 45: a reversed cut leaves both totals' );

// Finder: 54 global, 8 in Australia, occurred, employer stated AI.
$f = $ev( array( 'au_jobs_min' => 8, 'au_jobs_max' => 8, 'global_jobs' => 54, 'number_precision' => 'exact', 'change_status' => 'occurred', 'category' => 'jobs_eliminated', 'attribution' => 'employer_stated', 'ai_role' => 'primary', 'scope' => 'NSW' ) );
ok( counted_occurred( $f ) && 8 === $f['au_jobs_min'], 'Finder: the 8 Australian roles count, the 54 global do not' );

// "Up to 400": a ceiling, not a realised total.
$u = $ev( array( 'au_jobs_min' => 400, 'au_jobs_max' => 400, 'number_precision' => 'upper_bound', 'change_status' => 'occurred' ) );
ok( null === $u['au_jobs_min'] && 400 === $u['au_jobs_max'] && ! counted_occurred( $u ), 'up to 400: kept as a ceiling of 400 and not counted' );
$u2 = $ev( array( 'au_jobs_min' => 400, 'number_precision' => 'upper_bound' ) );
ok( null === $u2['au_jobs_min'] && 400 === $u2['au_jobs_max'], 'up to 400 entered as a minimum is moved to the ceiling' );
ok( 'Up to 400 Australian jobs' === AIWW_Public::jobs_label( $u ), 'a ceiling is shown as "up to"' );

// "More than 1,000": a floor; the counter may use it.
$m = $ev( array( 'au_jobs_min' => 1000, 'au_jobs_max' => 1500, 'number_precision' => 'lower_bound', 'change_status' => 'occurred' ) );
ok( 1000 === $m['au_jobs_min'] && null === $m['au_jobs_max'] && 'At least 1,000 Australian jobs' === AIWW_Public::jobs_label( $m ), 'more than 1,000: kept as a floor and shown as "at least"' );

// Unknown numbers never count.
$n = $ev( array( 'au_jobs_min' => 300, 'number_precision' => 'unknown', 'change_status' => 'occurred' ) );
ok( null === $n['au_jobs_min'] && ! counted_occurred( $n ) && 'Number not reported' === AIWW_Public::jobs_label( $n ), 'unknown precision drops the number' );

// Links made only by journalists are never counted, whatever the number.
$j = $ev( array( 'au_jobs_min' => 283, 'au_jobs_max' => 283, 'number_precision' => 'exact', 'change_status' => 'occurred', 'attribution' => 'reported_inference' ) );
ok( ! counted_occurred( $j ), 'a link made only by journalists or a union is not counted' );

// A follow-up article with the same event key updates the record rather than adding one.
ok( AIWW_Events::hash( $q ) === AIWW_Events::hash( $ev( array( 'au_jobs_min' => 850, 'au_jobs_max' => 850, 'number_precision' => 'exact', 'change_status' => 'planned', 'scope' => 'national' ) ) ), 'a repeat of the same report hashes the same, so it is not a new event' );

// The shipped register follows the same rules.
$reg = json_decode( file_get_contents( __DIR__ . '/../data/events.json' ), true );
$bad = array();
foreach ( $reg['events'] as $r ) {
	$cl = AIWW_Events::sanitize( $r );
	if ( null !== ( $r['global_jobs'] ?? null ) && null === $r['au_jobs_min'] && null === ( $r['au_jobs_max'] ?? null ) && 'global' !== $r['scope'] ) {
		$bad[] = $r['event_key'] . ' (global figure without global scope)';
	}
	if ( preg_match( '/\bup to\b/i', $r['title'] ) && null !== $cl['au_jobs_min'] ) {
		$bad[] = $r['event_key'] . ' ("up to" counted as a figure)';
	}
}
ok( ! $bad, 'events.json: global-only and "up to" figures are coded as such' . ( $bad ? ': ' . implode( ', ', $bad ) : '' ) );

// Rendering the events list must not raise PHP warnings (live site, 21 December 2026:
// "Undefined variable $known" on every event row).
if ( ! class_exists( 'AIWW_DB' ) ) {
	class AIWW_DB { public static function t( $n ) { return 'wp_aiww_' . $n; } }
}
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
function wp_parse_args( $a, $d ) { return array_merge( $d, (array) $a ); }
function shortcode_atts( $d, $a ) { return array_merge( $d, array_intersect_key( (array) $a, $d ) ); }
function date_i18n( $f, $t ) { return date( $f, $t ); }
$base = array( 'review_status' => 'verified', 'category' => 'jobs_eliminated', 'scope' => 'NSW', 'title' => 'T', 'organisation' => 'O',
	'change_status' => 'occurred', 'attribution' => array_values( AIWW_Events::COUNTED_ATTRIBUTION )[0], 'ai_role' => 'primary',
	'effective_date' => '2026-01-01', 'announcement_date' => '2026-01-01', 'other_reasons' => '', 'followup_outcome' => '',
	'source_url' => '', 'source_name' => '', 'event_key' => 'k', 'global_jobs' => null );
$GLOBALS['wpdb'] = new class( array(
	array_merge( $base, array( 'au_jobs_min' => 120, 'au_jobs_max' => 120, 'number_precision' => 'exact' ) ),
	array_merge( $base, array( 'au_jobs_min' => null, 'au_jobs_max' => null, 'number_precision' => 'unknown' ) ),
) ) {
	public $prefix = 'wp_';
	public function __construct( public array $rows ) {}
	public function prepare( $sql, $vals ) { return $sql; }
	public function get_results( $sql, $mode = null ) { return $this->rows; }
	public function esc_like( $s ) { return $s; }
};
$warn = array();
set_error_handler( static function ( $no, $msg ) use ( &$warn ) { $warn[] = $msg; return true; } );
$html = AIWW_Public::events( array( 'wrap' => 0 ) );
restore_error_handler();
ok( ! $warn, 'events list renders without PHP warnings' . ( $warn ? ': ' . implode( '; ', array_unique( $warn ) ) : '' ) );
ok( 1 === substr_count( $html, 'aiww-ev-num is-unknown' ) && 1 === substr_count( $html, 'aiww-ev-num"' ), 'events list marks only the unreported number as unknown' );

echo $fails ? "$fails failed\n" : "All passed\n";
exit( $fails ? 1 : 0 );
