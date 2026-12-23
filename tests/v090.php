<?php
/**
 * v0.9.0 tests that need neither WordPress nor a database: the alpha
 * bootstrap interval, the public reporting thresholds, the AI share of
 * redundancy rounds, the CSV export and the recall audit cleaner.
 * Run: php tests/v090.php
 */
define( 'ABSPATH', '/' );
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function shortcode_atts( $d, $a ) { return array_merge( $d, (array) $a ); }
$OPT = array();
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; }
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-reliability.php';
require $dir . 'class-aiww-events.php';
require $dir . 'class-aiww-signals.php';
require $dir . 'class-aiww-public.php';
require $dir . 'class-aiww-feed.php';

$fails = 0;
function ok( $c, $m ) { global $fails; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $fails += $c ? 0 : 1; }

// Bootstrap interval for alpha.
$pairs = array();
for ( $i = 0; $i < 40; $i++ ) { $pairs[] = array( $i % 3, $i % 3 ); }
for ( $i = 0; $i < 6; $i++ ) { $pairs[] = array( 'a', 'b' ); }
$alpha = AIWW_Reliability::alpha_nominal( $pairs );
$ci    = AIWW_Reliability::alpha_bootstrap( $pairs );
ok( is_array( $ci ) && $ci[0] <= $alpha && $alpha <= $ci[1], 'bootstrap interval contains the point estimate' );
ok( $ci[1] - $ci[0] > 0.02 && $ci[1] - $ci[0] < 0.5, 'bootstrap interval has a sensible width' );
ok( $ci === AIWW_Reliability::alpha_bootstrap( $pairs ), 'bootstrap interval is reproducible (fixed seed)' );
ok( null === AIWW_Reliability::alpha_bootstrap( array( array( 'a', 'a' ) ) ), 'no interval from one unit' );
ok( ! AIWW_Reliability::reportable( 19 ) && AIWW_Reliability::reportable( 20 ), 'alpha published only from 20 double-coded events' );

// AI share of redundancy rounds.
ok( null === AIWW_Events::ai_share( array( 'rounds_total' => 19, 'rounds_ai_employer' => 5 ) ), 'share hidden below 20 rounds' );
$sh = AIWW_Events::ai_share( array( 'rounds_total' => 40, 'rounds_ai_employer' => 10, 'rounds_ai_reported' => 3 ) );
ok( 40 === $sh['n'] && 10 === $sh['k'] && 3 === $sh['reported'] && abs( $sh['ci'][0] - 0.25 ) < 1e-9, 'share is employer-linked rounds over all rounds' );
ok( $sh['ci'][1] < 0.25 && $sh['ci'][2] > 0.25, 'share carries a Wilson interval' );
ok( in_array( 'reductions_not_ai', AIWW_Events::ROUND_CATEGORIES, true ) && isset( AIWW_Events::CATEGORIES['reductions_not_ai'] ), 'non-AI rounds are a category and part of the denominator' );

// Export rows and CSV.
$row = AIWW_Public::export_row( array( 'event_key' => 'feed-x-1', 'organisation' => 'Ex', 'category' => 'reductions_announced', 'attribution' => 'employer_stated', 'ai_role' => 'primary', 'au_jobs_min' => '120', 'summary' => '=HYPERLINK("x")', 'evidence' => 'He said "AI", then left' ) );
ok( 'x-1' === $row['event_key'] && 120 === $row['au_jobs_min'] && true === $row['counted'], 'export row: key, integer jobs and counted flag' );
$row2 = AIWW_Public::export_row( array( 'category' => 'reductions_not_ai', 'attribution' => 'unconfirmed', 'ai_role' => 'unconfirmed', 'au_jobs_min' => 500 ) );
ok( false === $row2['counted'], 'comparison rounds are never counted' );
$csv = AIWW_Public::to_csv( array( $row ) );
$lines = explode( "\r\n", trim( $csv ) );
ok( 2 === count( $lines ) && 0 === strpos( $lines[0], 'event_key,organisation' ), 'CSV has a header and one row' );
ok( false !== strpos( $csv, "\"'=HYPERLINK(\"\"x\"\")\"" ), 'CSV neutralises spreadsheet formulas and escapes quotes' );
ok( false !== strpos( $csv, '"He said ""AI"", then left"' ), 'CSV quotes cells with commas and quotes' );
ok( 0 === strpos( AIWW_Public::to_csv( array() ), 'event_key,' ), 'empty export still has a header' );

// Recall audit cleaner, on the real file.
$raw   = json_decode( file_get_contents( __DIR__ . '/../data/recall_audit.json' ), true );
$clean = AIWW_Feed::clean_recall( $raw );
ok( count( $clean['items'] ) === count( $raw['items'] ) && $raw['audit_date'] === $clean['audit_date'] && '' !== $clean['audit_date'], 'recall audit file loads whole' );
$bad = AIWW_Feed::clean_recall( array( 'audit_date' => 'soon', 'items' => array( array( 'organisation' => 'X', 'status' => 'maybe' ) ), 'compared_with' => array( array( 'name' => 'Y', 'url' => 'javascript:alert(1)' ) ) ) );
ok( '' === $bad['audit_date'] && ! $bad['items'] && ! $bad['compared_with'], 'recall cleaner drops bad dates, statuses and links' );

// Feed data checks: every event obeys the codebook's hard rules.
$events = json_decode( file_get_contents( __DIR__ . '/../data/events.json' ), true )['events'];
$keys = array();
foreach ( $events as $e ) {
	$k = $e['event_key'];
	ok( ! isset( $keys[ $k ] ), "$k: unique key" );
	$keys[ $k ] = 1;
	ok( ! empty( $e['source_url'] ) && ! empty( $e['evidence'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $e['announcement_date'] ), "$k: source, evidence and date" );
	ok( isset( AIWW_Events::CATEGORIES[ $e['category'] ] ) && isset( AIWW_Events::ATTRIBUTION[ $e['attribution'] ] ), "$k: known category and attribution" );
	if ( 'unconfirmed' === $e['attribution'] ) {
		ok( 'unconfirmed' === $e['ai_role'], "$k: unconfirmed attribution forces unconfirmed AI role" );
	}
	if ( 'reductions_not_ai' === $e['category'] ) {
		ok( 'unconfirmed' === $e['attribution'], "$k: comparison round has no AI attribution" );
	}
	if ( null !== $e['au_jobs_min'] ) {
		ok( 'unknown' !== $e['number_precision'] && ( null === $e['au_jobs_max'] || $e['au_jobs_max'] >= $e['au_jobs_min'] ), "$k: numbers consistent (an open-ended \"more than\" figure has no maximum)" );
	}
	if ( in_array( $e['attribution'], array( 'employer_stated', 'employer_mentioned' ), true ) && in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true ) ) {
		ok( 1 === preg_match( '/\b(AI|artificial intelligence|automation)\b/i', $e['evidence'] ), "$k: employer attribution quote names AI" );
	}
}

// Research panel: every study says how it compares with the tracker's data.
$res   = json_decode( file_get_contents( __DIR__ . '/../data/research.json' ), true );
$clean = ( new ReflectionMethod( 'AIWW_Feed', 'clean_research' ) )->invoke( null, $res );
ok( count( $clean['studies'] ) === count( $res['studies'] ), 'every study in research.json is kept' );
foreach ( $clean['studies'] as $s ) {
	ok( '' !== $s['compare'], $s['title'] . ': has a "how this compares" line' );
}
$fs = array_values( array_filter( $clean['studies'], static function ( $s ) { return 'foresight' === $s['type']; } ) );
ok( 2 === count( $fs ) && false !== strpos( $fs[0]['title'], 'Skills Horizon' ), 'Skills Horizon reports kept as leader foresight' );
$OPT['aiww_research'] = $clean;
$html = AIWW_Public::research( array( 'wrap' => 0, 'limit' => 100 ) );
ok( substr_count( $html, 'How this compares with our data:' ) === count( $clean['studies'] ), 'every study shows its comparison' );
ok( 2 === substr_count( $html, 'Leader interviews and foresight' ), 'foresight studies are labelled' );
ok( isset( AIWW_Events::CATEGORIES['work_redesign'] ) && ! in_array( 'work_redesign', AIWW_Events::ROUND_CATEGORIES, true ), 'work redesign is its own kind and never a redundancy round' );

echo $fails ? "$fails failed\n" : "All passed\n";
exit( $fails ? 1 : 0 );
