<?php
/**
 * Multi-model comparison and trend identification, with WordPress stubbed:
 * the data file cleans up, model answers are validated and scored in code,
 * statistics match reference values, trends are found in synthetic data,
 * and the public views render with the "model judgements" label.
 * Run: php tests/panel.php [out-dir]  (out-dir saves the HTML for a look)
 */
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'AIWW_VERSION', 'test' );
define( 'ARRAY_A', 'ARRAY_A' );
$OPT = array();
function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function wp_list_pluck( $l, $k ) { return array_map( static function ( $r ) use ( $k ) { return is_array( $r ) ? $r[ $k ] : $r->$k; }, array_values( $l ) ); }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; }
function update_option( $k, $v ) { global $OPT; $OPT[ $k ] = $v; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function add_shortcode() {}
function add_action() {}
function rest_url( $p ) { return '/wp-json/' . $p; }
function get_date_from_gmt( $t, $f = '' ) { return $t; }
function current_time() { return '2026-12-20 00:00:00'; }
function wp_json_encode( $x ) { return json_encode( $x ); }
class WP_Error { public $m; function __construct( $c, $m = '' ) { $this->m = $m; } function get_error_message() { return $this->m; } }
class WPDB { function prepare( $q, ...$a ) { return $q; } function get_results() { return array(); } function get_var() { return null; } }
$wpdb = new WPDB();
class AIWW_DB { static function t( $n ) { return 'wp_aiww_' . $n; } }
class AIWW_Settings { static $s = array( 'panel_providers' => 'deepseek, anthropic, openai, qwen, mistralai', 'panel_models' => "anthropic/claude-pinned", 'panel_max_price' => 30 ); static function get( $k ) { return self::$s[ $k ] ?? ''; } }
class AIWW_Feed { public static function fetch_json( $p ) { return json_decode( file_get_contents( __DIR__ . '/../' . $p ), true ); } }
class AIWW_Router {
	static function provider( $id ) { return strtok( (string) $id, '/' ); }
	static function suitable( $m ) { return false === strpos( $m['id'], ':' ); }
	static function tier( $id ) { return preg_match( '/\b(pro|large|max|plus)\b/', $id ) ? 1.0 : ( preg_match( '/\b(mini|small)\b/', $id ) ? 0.5 : 0.85 ); }
}
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-trends.php';
require $dir . 'class-aiww-panel.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }
function near( $a, $b, $tol = 1e-6 ) { return null !== $a && abs( $a - $b ) < $tol; }

// Data file.
$r = AIWW_Panel::sync( array( 'errors' => array() ) );
$q = AIWW_Panel::questions();
ok( 6 === count( $q['hypotheses'] ) && 2 === count( $q['forecasts'] ) && ! $r['errors'], 'hypotheses.json loads 6 hypotheses and 2 forecasts' );
ok( 'H1' === $q['hypotheses'][0]['id'] && null === $q['hypotheses'][0]['result'], 'no result until one is published' );
ok( '' !== $q['method'] && '' !== $q['verdict_rules'], 'method and verdict rules are carried' );
$bad = AIWW_Panel::clean( array( 'forecasts' => array( array( 'id' => 'F9', 'target_period' => '2027-11', 'baseline' => array( 'lo80' => 5, 'hi80' => 4 ) ), array( 'id' => 'F8', 'target_period' => '2027', 'baseline' => array( 'lo80' => 1, 'hi80' => 2 ) ) ), 'hypotheses' => array( array( 'id' => 'H1', 'statement' => 'x', 'result' => array( 'verdict' => 'maybe' ) ) ) ) );
ok( ! $bad['forecasts'], 'forecasts with an inverted range or bad period are dropped' );
ok( null === $bad['hypotheses'][0]['result'], 'an unknown verdict is not accepted as a result' );

// Validation of a model answer.
$ans = array(
	'hypotheses'     => array(
		array( 'id' => 'h1', 'verdict' => 'inconclusive', 'p_supported' => 0.3, 'reason' => 'Short post period.' ),
		array( 'id' => 'H2', 'verdict' => 'supported', 'p_supported' => 1.4, 'reason' => 'x' ),
		array( 'id' => 'H99', 'verdict' => 'supported', 'p_supported' => 0.5, 'reason' => 'x' ),
		array( 'id' => 'H1', 'verdict' => 'rejected', 'p_supported' => 0.1, 'reason' => 'duplicate' ),
	),
	'forecasts'      => array(
		array( 'id' => 'F1', 'lo80' => 9.8, 'hi80' => 12.4, 'reason' => 'r' ),
		array( 'id' => 'F2', 'lo80' => 5.5, 'hi80' => 4.5, 'reason' => 'inverted' ),
	),
	'trends'         => array( array( 'id' => 'F1', 'direction' => 'rising', 'description' => str_repeat( 'word ', 90 ) ), array( 'id' => 'F2', 'direction' => 'up', 'description' => 'x' ) ),
	'method_review'  => array( 'strengths' => 'Placebo test.', 'weaknesses' => 'Exposure is not use.', 'suggestion' => 'Add adoption data.' ),
	'outcome_review' => 'No results yet.',
);
list( $clean, $dropped ) = AIWW_Panel::validate( $ans, $q );
ok( array( 'H1' ) === array_keys( $clean['hypotheses'] ) && 'inconclusive' === $clean['hypotheses']['H1']['verdict'], 'ids are matched case-insensitively and the first answer wins' );
ok( array( 'F1' ) === array_keys( $clean['forecasts'] ), 'an inverted range is dropped' );
ok( 5 === $dropped, 'every dropped item is counted (5)' );
ok( 60 === count( explode( ' ', $clean['trends']['F1']['description'] ) ) && '…' === mb_substr( $clean['trends']['F1']['description'], -1 ), 'trend descriptions are cut to 60 words' );
ok( 'Add adoption data.' === $clean['method_review']['suggestion'] && 'No results yet.' === $clean['outcome_review'], 'method and outcome reviews are kept' );

// Scoring.
ok( near( AIWW_Panel::brier( 0.7, 'supported' ), 0.09 ) && near( AIWW_Panel::brier( 0.7, 'rejected' ), 0.49 ), 'Brier score' );
ok( null === AIWW_Panel::brier( 0.7, 'inconclusive' ), 'inconclusive results are not scored' );
ok( near( AIWW_Panel::interval_score( 4, 6, 5 ), 2 ), 'interval score: a hit costs only the width' );
ok( near( AIWW_Panel::interval_score( 4, 6, 7 ), 12 ), 'interval score: a miss by 1 adds 2/alpha = 10' );

// Spread across models.
$a2 = array( 'x' => $clean, 'y' => array( 'hypotheses' => array( 'H1' => array( 'verdict' => 'supported', 'p_supported' => 0.8 ) ), 'forecasts' => array( 'F1' => array( 'lo80' => 10.5, 'hi80' => 11.0 ) ) ) );
$s  = AIWW_Panel::spread( $a2, 'h', 'H1' );
ok( 2 === $s['n'] && near( $s['p_min'], 0.3 ) && near( $s['p_max'], 0.8 ) && 1 === $s['verdicts']['supported'] && 1 === $s['verdicts']['inconclusive'], 'hypothesis spread' );
$s = AIWW_Panel::spread( $a2, 'f', 'F1' );
ok( near( $s['lowest'], 9.8 ) && near( $s['highest'], 12.4 ) && near( $s['narrowest'], 0.5 ) && near( $s['widest'], 2.6 ), 'forecast spread' );

// Model choice: one per provider, pins respected, price ceiling applied.
$models = array(
	array( 'id' => 'deepseek/deepseek-v4', 'in' => 0.3, 'out' => 1.0, 'created' => 200 ),
	array( 'id' => 'deepseek/deepseek-v3', 'in' => 0.3, 'out' => 1.0, 'created' => 100 ),
	array( 'id' => 'openai/gpt-6-mini', 'in' => 0.3, 'out' => 1.0, 'created' => 300 ),
	array( 'id' => 'openai/gpt-6-pro', 'in' => 15, 'out' => 60, 'created' => 300 ),
	array( 'id' => 'openai/gpt-6', 'in' => 2, 'out' => 10, 'created' => 250 ),
	array( 'id' => 'qwen/qwen4-max:free', 'in' => 0, 'out' => 0, 'created' => 300 ),
	array( 'id' => 'mistralai/mistral-large-3', 'in' => 2, 'out' => 6, 'created' => 100 ),
);
$pick = AIWW_Panel::pick_models( $models );
ok( 'deepseek/deepseek-v4' === $pick['deepseek'], 'newest model of the same tier wins' );
ok( 'anthropic/claude-pinned' === $pick['anthropic'], 'a pinned model is used' );
ok( 'openai/gpt-6' === $pick['openai'], 'flagship over mini, within the price ceiling' );
ok( '' === $pick['qwen'] && 'mistralai/mistral-large-3' === $pick['mistralai'], 'free variants are skipped; a provider with no model is left blank' );

// Schema and prompt.
$sc = AIWW_Panel::schema();
ok( array( 'hypotheses', 'forecasts', 'trends', 'method_review', 'outcome_review' ) === $sc['required'], 'schema asks for verdicts, ranges, trends and reviews' );
ok( false !== strpos( AIWW_Panel::system_prompt(), 'never a single number' ), 'prompt forbids single-number forecasts' );

// Trends: parsing.
ok( '2022-11' === AIWW_Trends::period( '2022-Q4' ) && '2022-11' === AIWW_Trends::period( '2022-11-01' ) && '2022-11' === AIWW_Trends::period( 'Nov-2022' ), 'periods normalise, quarters to mid-quarter month' );
$p = AIWW_Trends::parse( "\xEF\xBB\xBFCode,Period,Value,Age\n2211,2022-Q4,\"12,345\",15-24\n,2022-11,1\n2212,2022-11,abc\n" );
ok( 1 === count( $p['rows'] ) && 2 === $p['skipped'] && 12345.0 === $p['rows'][0]['value'] && '15-24' === $p['rows'][0]['age'], 'CSV parse: BOM, thousands separators, age, bad rows skipped' );
ok( is_wp_error( AIWW_Trends::parse( "occ,when,n\n1,2,3\n" ) ), 'missing columns are refused' );
$c = AIWW_Trends::parse_corr( "osca,anzsco\n221111,221111\n221111,2212\n999,12\n" );
ok( array( '221111' => array( '2211', '2212' ) ) === $c, 'correspondence keeps 4-digit ANZSCO parts' );

// Trends: statistics against reference values (statsmodels WLS, HC1).
$x = array( -1.2, -0.5, 0.1, 0.4, 0.9, 1.6, -0.3, 0.7 );
$y = array( 0.05, 0.02, 0.01, -0.01, -0.03, -0.06, 0.03, -0.02 );
$w = array( 3, 1, 2, 5, 1, 2, 4, 1 );
$g = AIWW_Trends::wls( $x, $y, $w );
ok( near( $g['slope'], -0.04036086537619339, 1e-9 ) && near( $g['se'], 0.003155581487967994, 1e-9 ), 'weighted slope and HC1 standard error match statsmodels' );
$l = AIWW_Trends::line( array( 1, 2, 3 ), array( 2, 4, 6 ) );
ok( near( $l[0], 0 ) && near( $l[1], 2 ), 'straight-line fit' );

// Trends: synthetic data where exposed occupations fall behind their path after 2022.
$exp    = array();
$series = array();
mt_srand( 7 );
for ( $i = 0; $i < 60; $i++ ) {
	$code         = (string) ( 2000 + $i );
	$e            = 0.1 + 0.7 * $i / 59;
	$exp[ $code ] = $e;
	$size         = 5000 + 300 * ( $i % 7 );
	for ( $yr = 2014; $yr <= 2026; $yr++ ) {
		$v = log( $size ) + 0.02 * ( $yr - 2014 );
		if ( $yr >= 2023 ) {
			$v -= 0.05 * ( $e - 0.45 ) / 0.2 * ( $yr - 2022 ) / 4; // About -5% per SD by 2026.
		}
		$series[ $code ][ "$yr-11" ] = exp( $v + ( mt_rand( -100, 100 ) / 100000 ) );
	}
}
$series['9999'] = array( '2014-11' => 1, '2026-11' => 1 ); // No exposure score.
$a = AIWW_Trends::analyse( $series, $exp );
ok( 60 === $a['occupations'] && 1 === $a['skipped']['no_exposure'] && '2026-11' === $a['latest'], 'analysis covers scored occupations, like month November' );
$gd = $a['gradient']['deviation_weighted'];
ok( $gd['hi95'] < 0 && $gd['slope'] < -0.03 && $gd['slope'] > -0.07, 'negative exposure gradient is found with a 95% interval below zero' );
ok( 5 === count( $a['quintiles'] ) && $a['quintiles'][4]['deviation'] < $a['quintiles'][0]['deviation'], 'most exposed quintile is furthest below its path' );
$flat = $series;
foreach ( $flat as $k => $s ) {
	foreach ( $s as $per => $v ) {
		$yr = (int) substr( $per, 0, 4 );
		$flat[ $k ][ $per ] = isset( $exp[ $k ] ) ? exp( log( 5000 ) + 0.02 * ( $yr - 2014 ) + ( mt_rand( -100, 100 ) / 100000 ) ) : $v;
	}
}
$gf = AIWW_Trends::analyse( $flat, $exp )['gradient']['deviation_weighted'];
ok( $gf['lo95'] < 0.005 && $gf['hi95'] > -0.005 && abs( $gf['slope'] ) < 0.002, 'no gradient is found when there is none' );

// Public views.
$OPT['aiww_trends'] = array( 'time' => '2026-12-20', 'datasets' => array( 'employment' => $a ) );
$html = AIWW_Trends::render();
ok( false !== strpos( $html, 'descriptive, not proof of cause' ) && false !== strpos( $html, '(most)' ), 'trends view renders with its caveat' );
$OPT[ AIWW_Panel::RUNS_OPT ] = array( array(
	'id' => 'r1', 'time' => '2026-12-20 00:00:00', 'trigger' => 'manual', 'prompt_version' => 'panel-v1', 'packet_sha1' => sha1( 'x' ), 'cost_usd' => 0.01,
	'answers' => array(
		'deepseek' => array_merge( $clean, array( 'ok' => true, 'model' => 'deepseek/deepseek-v4', 'provider' => 'deepseek', 'error' => '' ) ),
		'openai'   => array( 'ok' => true, 'model' => 'openai/gpt-6', 'provider' => 'openai', 'error' => '', 'hypotheses' => array( 'H1' => array( 'verdict' => 'supported', 'p_supported' => 0.62, 'reason' => 'Overseas evidence for young workers.' ) ), 'forecasts' => array( 'F1' => array( 'lo80' => 10.1, 'hi80' => 12.0, 'reason' => 'Cycle turning.' ) ), 'trends' => array( 'F1' => array( 'direction' => 'rising', 'description' => 'Up from 7.8% in late 2022.' ) ), 'method_review' => array( 'strengths' => 'Pre-registration.', 'weaknesses' => 'Short post period.', 'suggestion' => 'Add firm data.' ), 'outcome_review' => 'Too early.' ),
		'qwen'     => array( 'ok' => false, 'model' => '', 'provider' => 'qwen', 'error' => 'No suitable model' ),
	),
) );
$html = AIWW_Panel::render();
ok( false !== strpos( $html, 'Model judgements, not statistical results.' ), 'panel is labelled as model judgements' );
ok( false !== strpos( $html, 'Statistical baseline (computed in code)' ) && false !== strpos( $html, '9.5–12.9%' ) && false === strpos( $html, 'Spread across 1 models' ), 'code-computed baseline row is shown separately' );
ok( false !== strpos( $html, 'deepseek/deepseek-v4' ) && false !== strpos( $html, 'Exposure is not use.' ), 'each model is named, with its method review' );
ok( false !== strpos( $html, 'Qwen did not answer' ), 'a model that did not answer is reported' );
ok( false !== strpos( $html, 'Spread across 2 models: chance supported 30% to 62%' ), 'spread is shown once two models answer' );
ok( 1 === substr_count( $html, '<table' ) - 2, 'no empty tables for hypotheses nobody answered' );
$plan = AIWW_Panel::plan();
ok( false !== strpos( $plan, 'Not yet tested' ) && false !== strpos( $plan, 'Identify trends.' ), 'research plan lists the hypotheses and the steps' );

if ( ! empty( $argv[1] ) ) {
	$css = file_get_contents( __DIR__ . '/../plugin/ai-workwatch/assets/aiww.css' );
	file_put_contents( $argv[1] . '/research.html', '<!doctype html><meta charset="utf-8"><style>' . $css . '</style><div class="aiww aiww-app"><div class="aiww-panel">' . $plan . '</div><div class="aiww-panel">' . AIWW_Trends::render() . '</div><div class="aiww-panel">' . $html . '</div></div>' );
}
exit( $f ? 1 : 0 );
