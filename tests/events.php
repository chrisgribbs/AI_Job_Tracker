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
function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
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
if ( ! class_exists( 'AIWW_App' ) ) {
	class AIWW_App { public static function url( $v = 'overview', $a = array() ) { return '/' . $v . '/?' . http_build_query( $a ); } }
}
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

// A card marked as counted must name the total it is in, and that total must name the event
// (Chris, 24 December 2026: Qantas said "Counted" but could not be found in the counter).
$cut = static function ( array $x ) use ( $base ) { return array_merge( $base, array( 'au_jobs_min' => 850, 'au_jobs_max' => 850, 'number_precision' => 'exact' ), $x ); };
$set = array(
	$cut( array( 'event_key' => 'feed-plan-1', 'organisation' => 'Planned Co', 'change_status' => 'planned', 'effective_date' => null, 'announcement_date' => '2026-11-10' ) ),
	$cut( array( 'event_key' => 'feed-done-1', 'organisation' => 'Done Co', 'au_jobs_min' => 8, 'au_jobs_max' => 8 ) ),
	$cut( array( 'event_key' => 'feed-back-1', 'organisation' => 'Reversed Co', 'change_status' => 'planned', 'followup_outcome' => 'reversed' ) ),
	$cut( array( 'event_key' => 'feed-other-1', 'organisation' => 'Inferred Co', 'attribution' => 'reported_inference' ) ),
);
ok( array( 'planned', 'occurred', '', '' ) === array_map( array( 'AIWW_Events', 'bucket' ), $set ), 'each event is in one counted total or none' );
ok( array( true, true, false, false ) === array_column( array_map( array( 'AIWW_Public', 'export_row' ), $set ), 'counted' ), 'the open data flags a reversed cut as not counted, like the counter' );
$mirror = true;
foreach ( $reg['events'] as $r ) {
	$c      = array_merge( AIWW_Events::sanitize( $r ), array( 'review_status' => 'verified' ) );
	$mirror = $mirror && AIWW_Events::bucket( $c ) === ( counted_occurred( $c ) ? 'occurred' : ( counted_planned( $c ) ? 'planned' : '' ) );
}
ok( $mirror, 'bucket() follows the counter rule for every event' );
$GLOBALS['wpdb']->rows = $set;
$list = AIWW_Public::events( array( 'wrap' => 0 ) );
ok( 1 === substr_count( $list, '>Counted as announced<' ) && 1 === substr_count( $list, '>Counted as already cut<' ) && 2 === substr_count( $list, '#aiww-formal' ), 'a counted card says which total it is in and links to it' );
$m = new ReflectionMethod( 'AIWW_Public', 'formal' );
$m->setAccessible( true );
$zero = array( 'reductions_today' => 0, 'reductions_month' => 0, 'reductions_year' => 8, 'reductions_total' => 8, 'planned_month' => 0, 'planned_year' => 850, 'planned_total' => 850, 'created_total' => 0, 'today' => '2026-12-24', 'reductions_months' => array( '2026-04' => 8 ), 'planned_months' => array( '2026-11' => 850 ) );
$f = $m->invoke( null, $zero );
list( $done, $plan ) = explode( 'Announced, not yet carried out', $f, 2 );
ok( false !== strpos( $done, 'Done Co' ) && false === strpos( $done, 'Planned Co' ) && false !== strpos( $plan, 'Planned Co' ) && false === strpos( $plan, 'Done Co' ) && false === strpos( $f, 'Reversed Co' ) && false === strpos( $f, 'Inferred Co' ), 'each total names its own events and no others' );
ok( false !== strpos( $plan, '<dt>This year</dt><dd>850</dd>' ) && false !== strpos( $done, '<dt>This year</dt><dd>8</dd>' ) && false === strpos( $f, '858' ), 'both totals have the same periods and are never added together' );
ok( false === stripos( $f, 'today' ) && false !== strpos( $plan, '<dt>Last month</dt><dd>850</dd>' ) && false !== strpos( $plan, 'Nov 2026: 850 jobs' ) && 24 === substr_count( $f, '<li' ) - 2, 'the counter shows twelve months for each total and never a single day' );
ok( array( '2025-12', '2026-01' ) === AIWW_Public::last_months( '2026-01-05', 2 ) && 12 === count( AIWW_Public::last_months( '2026-12-24' ) ), 'months run across a new year' );
ok( false !== strpos( $f, '#ev-plan-1"' ) && false !== strpos( $list, 'id="ev-plan-1"' ), 'the link from a total lands on the event' );

// The real counter SQL, run on a small table where the clock is fixed at 24 December 2026.
if ( extension_loaded( 'pdo_sqlite' ) ) {
	function get_transient( $k ) { return 'aiww_stats' === $k ? $GLOBALS['OLD'] : false; }
	function set_transient( $k, $v, $t ) { return true; }
	function wp_date( $f ) { return date( $f, strtotime( '2026-12-24' ) ); }
	function current_time( $f ) { return '2026-12-24 10:00:00'; }
	class AIWW_Settings { public static function get( $k ) { return 'tracking_start' === $k ? '2024-01-01' : ''; } }
	if ( ! defined( 'AIWW_METHOD_VERSION' ) ) { define( 'AIWW_METHOD_VERSION', 'test' ); }
	$OLD = array( 'reductions_total' => 999 ); // A cache saved by an earlier version, without the announced periods.
	$pdo = new PDO( 'sqlite::memory:' );
	$col = array( 'review_status', 'category', 'attribution', 'ai_role', 'change_status', 'followup_outcome', 'other_reasons', 'announcement_date', 'effective_date', 'au_jobs_min', 'au_jobs_max' );
	$pdo->exec( 'CREATE TABLE wp_aiww_events (' . implode( ',', array_map( static function ( $c ) { return $c . ( 0 === strpos( $c, 'au_jobs' ) ? ' INTEGER' : ' TEXT' ); }, $col ) ) . ')' );
	$plan = array( 'change_status' => 'planned', 'effective_date' => null );
	$q    = $pdo->prepare( 'INSERT INTO wp_aiww_events VALUES (' . implode( ',', array_fill( 0, count( $col ), '?' ) ) . ')' );
	foreach ( array(
		$cut( $plan + array( 'au_jobs_min' => 1, 'announcement_date' => '2026-12-24' ) ),
		$cut( $plan + array( 'au_jobs_min' => 20, 'announcement_date' => '2026-12-02' ) ),
		$cut( array( 'change_status' => 'planned', 'effective_date' => '2027-06-30', 'au_jobs_min' => 300, 'announcement_date' => '2026-11-10' ) ),
		$cut( $plan + array( 'au_jobs_min' => 4000, 'announcement_date' => '2025-07-01' ) ),
		$cut( $plan + array( 'au_jobs_min' => 50000, 'announcement_date' => '2026-12-24', 'followup_outcome' => 'reversed' ) ),
		$cut( array( 'au_jobs_min' => 8, 'effective_date' => null, 'announcement_date' => '2026-04-22' ) ),
	) as $r ) {
		$q->execute( array_map( static function ( $c ) use ( $r ) { return $r[ $c ]; }, $col ) );
	}
	$GLOBALS['wpdb'] = new class( $pdo ) {
		public function __construct( public PDO $db ) {}
		public function prepare( $sql, ...$v ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), $v ); }
		public function get_results( $sql, $mode = null ) { return $this->db->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
		public function get_var( $sql ) { return $this->db->query( $sql )->fetchColumn(); }
	};
	$st = AIWW_Events::stats();
	ok( array( 21, 321, 4321 ) === array( $st['planned_month'], $st['planned_year'], $st['planned_total'] ), 'announced cuts are totalled by announcement date, without reversed ones' );
	ok( array( '2025-07' => 4000, '2026-11' => 300, '2026-12' => 21 ) === $st['planned_months'] && array( '2026-04' => 8 ) === $st['reductions_months'], 'jobs are totalled by calendar month, with announced cuts apart' );
	ok( array( 0, 0, 8, 8 ) === array( $st['reductions_today'], $st['reductions_month'], $st['reductions_year'], $st['reductions_total'] ), 'announced cuts never reach the already cut totals' );
}

echo $fails ? "$fails failed\n" : "All passed\n";
exit( $fails ? 1 : 0 );
