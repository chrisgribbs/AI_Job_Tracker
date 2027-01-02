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
function _n( $s, $p, $n ) { return 1 === (int) $n ? $s : $p; }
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
class WPDB { public $q = 0; function prepare( $q, ...$a ) { return $q; } function get_results() { return array(); } function get_var() { return null; } function query( $s ) { $this->q++; return true; } }
$wpdb = new WPDB();
class AIWW_DB { static function t( $n ) { return 'wp_aiww_' . $n; } }
class AIWW_Settings { const OPTION = 'aiww_settings'; static $s = array( 'panel_providers' => 'deepseek, anthropic, openai, qwen, mistralai', 'panel_models' => "anthropic/claude-pinned", 'panel_max_price' => 30 ); static function get( $k ) { return self::$s[ $k ] ?? ''; } static function defaults() { return array( 'panel_run_cap' => 1.5 ); } }
class AIWW_Feed { public static function save( $k, array $v ) { update_option( $k, $v ); } public static function fetch_json( $p ) { return json_decode( file_get_contents( __DIR__ . '/../' . $p ), true ); } public static function fetch_raw( $p ) { return file_get_contents( __DIR__ . '/../' . $p ); } }
class AIWW_Router {
	static function provider( $id ) { return strtok( (string) $id, '/' ); }
	static function suitable( $m ) { return false === strpos( $m['id'], ':' ); }
	static function tier( $id ) { return preg_match( '/\b(pro|large|max|plus)\b/', $id ) ? 1.0 : ( preg_match( '/\b(mini|small)\b/', $id ) ? 0.5 : 0.85 ); }
}
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-trends.php';
require $dir . 'class-aiww-panel.php';
require $dir . 'class-aiww-reliability.php';
require $dir . 'class-aiww-modelcheck.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }
function near( $a, $b, $tol = 1e-6 ) { return null !== $a && abs( $a - $b ) < $tol; }

// Data file.
$r = AIWW_Panel::sync( array( 'errors' => array() ) );
$q = AIWW_Panel::questions();
ok( 8 === count( $q['hypotheses'] ) && 2 === count( $q['forecasts'] ) && ! $r['errors'], 'hypotheses.json loads 8 hypotheses (H1 to H8) and 2 forecasts' );
ok( isset( $r['history']['employment'], $r['history']['hours'], $r['history']['ads'] ) && $r['history']['employment'] > 20000 && $r['history']['ads'] > 80000 && $wpdb->q < 400, 'the committed ABS history loads with the feed, in batches' );
$n = $wpdb->q; $r2 = AIWW_Panel::sync( array( 'errors' => array() ) );
ok( $n === $wpdb->q && empty( $r2['history'] ), 'unchanged history files are not imported again' );
ok( 'H1' === $q['hypotheses'][0]['id'] && 'inconclusive' === $q['hypotheses'][0]['result']['verdict'] && false !== strpos( $q['hypotheses'][0]['result']['estimate'], '357 occupations' ), 'the published test results are carried, with a plain-English estimate' );
ok( '2026-12-20' === $q['fixed']['date'] && 'c6655ca' === $q['fixed']['commit'] && 0 === strpos( $q['fixed']['url'], 'https://github.com/' ), 'the date the hypotheses were fixed, and the public commit, are carried' );
ok( null === AIWW_Panel::clean( array( 'fixed' => array( 'date' => 'soon' ) ) )['fixed'] && '' === AIWW_Panel::clean( array( 'fixed' => array( 'date' => '2026-12-20', 'url' => 'javascript:alert(1)' ) ) )['fixed']['url'], 'a malformed date-stamp or link is dropped' );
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
ok( near( AIWW_Panel::brier( 0.7, 'inconclusive' ), 0.49 ) && null === AIWW_Panel::brier( 0.7, 'pending' ), 'inconclusive counts as not Supported, so every verdict is scored' );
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

// Cost cap: cheapest first, a model is skipped only when its expected cost no longer fits.
$prices = array(
	array( 'id' => 'deepseek/d', 'in' => 0.5, 'out' => 2 ),
	array( 'id' => 'anthropic/c', 'in' => 5, 'out' => 25 ),
	array( 'id' => 'openai/g', 'in' => 5, 'out' => 20 ),
	array( 'id' => 'qwen/q', 'in' => 1.2, 'out' => 6 ),
);
$est = AIWW_Panel::estimate_cost( 'anthropic/c', 132000, $prices );
ok( near( $est, 44000 * 5 / 1e6 + 4000 * 25 / 1e6 ) && null === AIWW_Panel::estimate_cost( 'x/unknown', 132000, $prices ), 'expected cost: prompt in plus a full answer out at listed prices; unknown model gives none' );
$set = array( 'deepseek' => 'deepseek/d', 'anthropic' => 'anthropic/c', 'openai' => 'openai/g', 'qwen' => 'qwen/q', 'mistralai' => 'mistralai/unpriced' );
$e   = array();
foreach ( $set as $p => $m ) { $e[ $p ] = AIWW_Panel::estimate_cost( $m, 132000, $prices ); }
ok( array( 'deepseek', 'qwen', 'openai', 'anthropic', 'mistralai' ) === array_keys( AIWW_Panel::ask_order( $set, $e ) ), 'models are asked cheapest first, unpriced last' );
ok( '' === AIWW_Panel::cap_skip( 0, 9, 1 ), 'a cap of 0 means no cap' );
ok( '' === AIWW_Panel::cap_skip( 1.5, 0.58, 0.32 ), 'the run that skipped Qwen and Mistral at $0.58 now asks them' );
ok( false !== strpos( AIWW_Panel::cap_skip( 0.5, 0.3, 0.32 ), 'needs about $0.32' ) && '' === AIWW_Panel::cap_skip( 0.5, 0.3, 0.05 ), 'an expensive model that no longer fits is skipped, a cheaper one after it is still asked' );
ok( false !== strpos( AIWW_Panel::cap_skip( 0.5, 0.5, null ), 'whole $0.50' ), 'a used-up cap skips even an unpriced model, and says what the cap is' );
// Simulate the run loop with the old $0.50 cap: the cheap ones answer, the expensive one is skipped, then stop.
$spent = 0; $asked = array();
foreach ( AIWW_Panel::ask_order( $set, $e ) as $p => $m ) {
	if ( '' === AIWW_Panel::cap_skip( 0.5, $spent, $e[ $p ] ) ) { $asked[] = $p; $spent += $e[ $p ] ?? 0.1; }
}
ok( array( 'deepseek', 'qwen', 'openai', 'mistralai' ) === $asked && $spent <= 0.5 + 0.1, 'with a low cap, Claude no longer fits and is skipped, but the model after it is still asked' );
// The old $0.50 default is raised once; a cap the admin chose is kept.
$OPT['aiww_settings'] = array( 'panel_run_cap' => '0.5', 'brand_name' => 'x' );
AIWW_Panel::raise_old_cap();
ok( 1.5 === $OPT['aiww_settings']['panel_run_cap'] && 'x' === $OPT['aiww_settings']['brand_name'], 'a cap still at the old $0.50 default becomes $1.50' );
$OPT['aiww_settings']['panel_run_cap'] = '0.5';
AIWW_Panel::raise_old_cap();
ok( '0.5' === $OPT['aiww_settings']['panel_run_cap'], 'the raise happens once: a later choice of $0.50 is kept' );
unset( $OPT['aiww_panel_cap_raised'] );
$OPT['aiww_settings']['panel_run_cap'] = '3';
AIWW_Panel::raise_old_cap();
ok( '3' === $OPT['aiww_settings']['panel_run_cap'], 'a cap the admin set is kept' );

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
// Overview lines: most against least exposed fifth, indexed to the base month.
$l = AIWW_Trends::lines( $series, $exp );
ok( '2022-11' === $l['base'] && '2026-11' === $l['latest'] && 8 === count( $l['periods'] ) && '2019-11' === $l['periods'][0], 'overview lines run from 2019 with base Nov 2022' );
ok( 12 === $l['most']['occupations'] && 12 === $l['least']['occupations'] && $l['most']['exposure_min'] > $l['least']['exposure_max'], 'lines split the most and least exposed fifths' );
$bi = array_search( '2022-11', $l['periods'], true );
ok( 100.0 == $l['most']['index'][ $bi ] && 100.0 == $l['least']['index'][ $bi ], 'both lines are 100 in the base month' );
ok( end( $l['most']['index'] ) < end( $l['least']['index'] ), 'the most exposed line ends below the least exposed one' );
ok( isset( $l['change']['2059'] ) && $l['change']['2059'] < $l['change']['2000'] && ! isset( $l['change']['9999'] ), 'each scored occupation has its change since the base month' );
$gap = $series;
unset( $gap['2000']['2020-11'] );
ok( 59 === AIWW_Trends::lines( $gap, $exp )['occupations'] && 60 === $l['occupations'], 'an occupation with a missing period is left out of the lines' );
// One definition of the fifths: the overview lines and the research bands put each occupation in the same fifth.
$w21 = array();
foreach ( $series as $code => $sv ) { $w21[ (string) $code ] = 1000 + 50 * ( ( (int) $code ) % 11 ); }
$aw = AIWW_Trends::analyse( $series, $exp, array(), $w21 );
$lw = AIWW_Trends::lines( $series, $exp, array(), $w21 );
ok( $aw['quintiles'][0]['occupations'] === $lw['least']['occupations'] && $aw['quintiles'][4]['occupations'] === $lw['most']['occupations'] && '2021_employment' === $lw['weights'] && '2021_employment' === $aw['weights'], 'overview lines and research bands use the same 2021-employment fifths' );
$fw = AIWW_Trends::fifths( array( array( 'code' => 'a', 'exposure' => 0.1, 'size' => 50 ), array( 'code' => 'b', 'exposure' => 0.9, 'size' => 50 ) ) );
ok( 2 === $fw['a'] && 4 === $fw['b'], 'each occupation sits in the fifth that holds the midpoint of its weight' );
ok( array( '1101' => 15.0 ) === AIWW_Trends::weights_2021( array( '1101' => array( '2020-11' => 99, '2021-02' => 10, '2021-11' => 20 ) ) ), '2021 weights are the mean of the 2021 observations' );
ok( 'starts 9 months before it' === AIWW_Trends::base_note( '2022-02' ) && false !== strpos( AIWW_Trends::base_note( '2022-11' ), 'mostly before it' ) && 'starts after it' === AIWW_Trends::base_note( '2023-02' ), 'the base month is placed against ChatGPT\'s release, not labelled as it' );
ok( null === AIWW_Trends::lines( array( '1' => array( '2026-11' => 5 ) ), array( '1' => 0.5 ) ), 'no lines from too little data' );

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
$OPT['aiww_trends'] = array( 'time' => '2026-12-20', 'schema' => AIWW_Trends::SCHEMA, 'datasets' => array( 'employment' => $a ) );
$html = AIWW_Trends::render();
ok( false !== strpos( $html, 'descriptive, not proof of cause' ) && false !== strpos( $html, 'Most exposed' ), 'trends view renders with its caveat' );
ok( 6 === count( $a['quintiles'][0]['examples'] ), 'each band lists its largest occupations' );
ok( false !== strpos( $html, 'Who is in each band' ) && abs( array_sum( $a['quintiles'][2]['groups'] ) - 1 ) < 1e-9, 'band membership renders, group shares sum to one' );
$qs = AIWW_Trends::quintiles( array(
	array( 'code' => '2544', 'exposure' => 0.2, 'size' => 60, 'deviation' => 0, 'change' => 0 ),
	array( 'code' => '2411', 'exposure' => 0.3, 'size' => 30, 'deviation' => 0, 'change' => 0 ),
	array( 'code' => '211101', 'exposure' => 0.4, 'size' => 10, 'deviation' => 0, 'change' => 0 ),
) );
ok( array( '25' => 1 ) == $qs[0]['subgroups'] && array( '24' => 1 ) == $qs[1]['subgroups'] && empty( $qs[ count( $qs ) - 1 ]['subgroups'] ), 'bands carry ANZSCO sub-major shares, not for OSCA codes' );
$sub = $a;
$sub['quintiles'][1]['groups']    = array( '2' => 0.27, '4' => 0.26 );
$sub['quintiles'][1]['subgroups'] = array( '25' => 0.19, '43' => 0.1, '22' => 0.02, '20' => 0.06 );
$OPT['aiww_trends']['datasets']['employment'] = $sub;
$sh = AIWW_Trends::render();
ok( false !== strpos( $sh, 'Professionals 27% <span class="aiww-band-sub">(mainly health 19%)</span>' ) && false !== strpos( $sh, '(mainly hospitality workers 10%)' ) && false === strpos( $sh, 'business' ), 'a major group in the bands says which part of it is there' );
$OPT['aiww_trends']['datasets']['employment'] = $a;
ok( false !== strpos( $html, 'Change, Nov 2022 to Nov 2026' ) && false === strpos( $html, '2022-11' ), 'trends table names months in words' );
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
$p2 = strpos( $html, '>H2</span>. ' );
$p3 = strpos( $html, '>H3</span>. ' );
ok( false !== $p2 && false !== $p3, 'hypothesis headings carry the hover label' );
$h2 = substr( $html, $p2, $p3 - $p2 );
ok( false === strpos( $h2, '<table' ), 'no empty tables for hypotheses nobody answered' );
ok( false !== strpos( $html, 'Synthesis across models (computed in code)' ), 'the synthesis is shown once two models answer' );
$legacy = $OPT[ AIWW_Panel::RUNS_OPT ];
$OPT[ AIWW_Panel::RUNS_OPT ] = json_encode( $legacy );
ok( 1 === count( AIWW_Panel::runs() ) && 'r1' === AIWW_Panel::runs()[0]['id'] && 'deepseek/deepseek-v4' === AIWW_Panel::runs()[0]['answers']['deepseek']['model'], 'runs saved as JSON read back' );
$OPT[ AIWW_Panel::RUNS_OPT ] = false;
ok( array() === AIWW_Panel::runs(), 'an unreadable saved run (stored value false) is dropped, not shown as a broken row' );
$OPT[ AIWW_Panel::RUNS_OPT ] = array( false, 'x', $legacy[0] );
ok( 1 === count( AIWW_Panel::runs() ), 'only complete runs are listed' );
$OPT[ AIWW_Panel::RUNS_OPT ] = $legacy;
$plan = AIWW_Panel::plan();
ok( false !== strpos( $plan, 'Hindsight check since 2022' ) && false !== strpos( $plan, 'Rules added for every test from now on:' ) && 3 === substr_count( $plan, '<li>Job ads:' ) + substr_count( $plan, '<li>Shuffle test:' ) + substr_count( $plan, '<li>Two-year minimum:' ) && false !== strpos( $plan, 'docs/BACKTEST.md' ), 'the research plan shows the hindsight check, its findings and the three added rules' );
ok( null === AIWW_Panel::clean( array( 'backtest' => array( 'date' => '2026-12-21' ) ) )['backtest'] && '' === AIWW_Panel::clean( array( 'backtest' => array( 'date' => '2026-12-21', 'summary' => 'x', 'url' => 'javascript:alert(1)', 'rules' => array( array( 'bad' ), '<b>r</b>' ) ) ) )['backtest']['url'] && array( 'r' ) === AIWW_Panel::clean( array( 'backtest' => array( 'date' => '2026-12-21', 'summary' => 'x', 'rules' => array( array( 'bad' ), '<b>r</b>' ) ) ) )['backtest']['rules'], 'a back-test without a summary, a bad link or a non-text rule is dropped' );
ok( false !== strpos( AIWW_Panel::hlabel( array( 'id' => 'H1', 'statement' => 'Old stored copy' ) ), 'data-tip="Old stored copy"' ), 'a hypothesis saved before plain-English text existed falls back to its statement, without warnings' );
ok( false !== strpos( $plan, 'class="aiww-hlabel"' ) && false !== strpos( $plan, 'data-tip="Are jobs that AI could do more of growing more slowly' ) && false !== strpos( $plan, 'Hypothesis as fixed: Employment in more automation-exposed occupations' ), 'each hypothesis label explains itself in plain words on hover' );
// Main report, built from the computed trends.
$g = static function ( $s, $se ) { return array( 'slope' => $s, 'se' => $se, 'lo95' => $s - 1.96 * $se, 'hi95' => $s + 1.96 * $se, 'n' => 300 ); };
$tr = array( 'time' => '2026-12-20 10:00:00', 'datasets' => array(
	'employment' => array( 'latest' => '2026-02', 'base' => '2022-02', 'occupations' => 355, 'gradient' => array( 'deviation_weighted' => $g( -0.0044, 0.021 ), 'deviation_unweighted' => $g( 0.001, 0.02 ) ), 'quintiles' => array() ),
	'ads'        => array( 'latest' => '2026-11', 'base' => '2022-11', 'occupations' => 349, 'gradient' => array( 'deviation_weighted' => $g( -0.1035, 0.0525 ), 'deviation_unweighted' => $g( -0.1557, 0.045 ) ), 'quintiles' => array( array( 'quintile' => 1, 'change' => log( 0.725 ) ), array( 'quintile' => 5, 'change' => log( 0.573 ) ) ) ),
) );
$tr['lines'] = array( 'ads' => array( 'base' => '2022-11', 'latest' => '2026-11', 'most' => array( 'index' => array( 100, 57.3 ) ), 'least' => array( 'index' => array( 100, 72.5 ) ) ) );
$rep = AIWW_Panel::report( $tr );
ok( false !== strpos( $rep, 'No clear AI effect on Australian jobs yet. Job ads have fallen most in the jobs most open to AI, but we cannot yet say AI is the cause.' ), 'with every formal test inconclusive, the headline says no clear effect, whatever the descriptive interval' );
ok( false !== strpos( $rep, 'From November 2022 to November 2026, online job ads fell 42.7% in the fifth of jobs most open to AI. In the fifth least open to it, they fell 27.5%.' ) && false !== strpos( $rep, 'no measurable AI effect on employment yet' ), 'the summary gives the overview\'s own fifths figures in plain words' );
ok( false !== strpos( $rep, 'as if AI had arrived at the end of each year from 2012 to 2016' ) && false === strpos( $rep, 'fake date' ) && false === strpos( $rep, 'without weighting' ), 'job ads are read against the placebo dates in plain words, and the unweighted run never drives the wording' );
ok( false !== strpos( $rep, 'But most of that slip came between 2019 and 2022, before ChatGPT was released' ) && false !== strpos( $rep, 'https://openai.com/index/chatgpt/' ), 'the comparison against the year before ChatGPT leads the findings, with the exact release date and its source' );
ok( false !== strpos( $rep, 'fixed on 20 December 2026, before the tests were run' ) && false !== strpos( $rep, '0 supported, 0 rejected (no effect of a size that matters) and 7 inconclusive' ) && false !== strpos( $rep, 'Limits of the study' ) && false !== strpos( $rep, 'not proof of cause' ), 'the summary says when the tests were fixed, what they found, and the limits' );
ok( false !== strpos( $rep, 'none of H1 to H5 can yet be treated as credible' ) && false !== strpos( $rep, 'is not the same as' ), 'an unclean placebo and all-inconclusive results are explained in plain words' );
ok( false !== strpos( $rep, 'Redundancies: a shift towards some jobs open to AI, but we cannot say AI is the cause' ) && false !== strpos( $rep, 'We cannot put this down to AI.' ), 'the redundancy finding is shown, and says in plain words that AI is not shown to be the cause' );
$parts = explode( '<details', $rep );
$open  = array_shift( $parts );
foreach ( $parts as $x ) { $open .= substr( $x, strpos( $x, '</details>' ) ); }
ok( ! preg_match( '/95%|standard deviation|per step|for each step|placebo|synthetic|bootstrap|per SD/', substr( $open, 0, strpos( $open, 'Limits of the study' ) ) ), 'the findings a visitor sees first use no test jargon; it stays in the folded panels' );
ok( false !== strpos( $rep, '−0.3% in employment for each step up' ) && false !== strpos( $rep, '95% range −14.9% to +0.7%' ) && false !== strpos( $rep, 'One standard deviation' ), 'the technical figures and what their terms mean are still on the page' );
$saved = $OPT[ AIWW_Panel::OPT ];
$old   = $saved;
unset( $old['findings'] );
$OPT[ AIWW_Panel::OPT ] = $old;
ok( false !== strpos( AIWW_Panel::report( $tr ), 'Most of the employment gap opened before ChatGPT was released publicly on 30 November 2022' ), 'a feed saved before the plain findings still shows its findings' );
$OPT[ AIWW_Panel::OPT ] = $saved;
$draft = $saved;
$draft['fixed'] = null;
foreach ( $draft['hypotheses'] as $i => $hh ) { $draft['hypotheses'][ $i ]['result'] = null; }
$OPT[ AIWW_Panel::OPT ] = $draft;
ok( false !== strpos( AIWW_Panel::report( $tr ), 'have not been run yet' ) && false !== strpos( AIWW_Panel::plan(), 'Not yet tested' ), 'before any result, the report and plan say the tests have not been run' );
ok( false !== strpos( AIWW_Panel::report( $tr ), 'Early warning sign' ), 'before any formal test, the descriptive headline is used' );
$OPT[ AIWW_Panel::OPT ] = $saved;
$tr['datasets']['ads']['gradient']['deviation_unweighted'] = $g( -0.01, 0.05 );
$tr['datasets']['ads']['gradient']['deviation_weighted']   = $g( -0.01, 0.05 );
ok( false !== strpos( AIWW_Panel::report( $tr ), 'No clear AI effect on Australian jobs yet: the formal tests are inconclusive.' ), 'with no signal the headline says so' );
ok( false !== strpos( AIWW_Panel::report( array( 'datasets' => array() ) ), 'no findings yet' ), 'with no data the report says so' );
ok( false !== strpos( $plan, '<strong>Inconclusive</strong>' ) && false !== strpos( $plan, 'Identify trends.' ) && false !== strpos( $plan, 'Hypotheses fixed on 20 December 2026.' ) && false !== strpos( $plan, 'commit/c6655ca' ), 'research plan lists the hypotheses with results, the steps and the date-stamp link' );

// Synthesis (computed in code).
$mk = static function ( $v, $p, $tags, $lo, $hi, $reason = 'r' ) {
	return array( 'ok' => true, 'model' => 'm/' . $v . $p, 'hypotheses' => array( 'H1' => array( 'verdict' => $v, 'p_supported' => $p, 'reason' => $reason, 'tags' => $tags ) ), 'forecasts' => array( 'F1' => array( 'lo80' => $lo, 'hi80' => $hi, 'reason' => $reason, 'tags' => array() ) ), 'trends' => array( 'F1' => array( 'direction' => 'rising', 'description' => '' ) ), 'method_review' => array( 'tags' => array( 'exposure_measure' ) ) );
};
$five = array(
	'deepseek'  => $mk( 'inconclusive', 0.35, array( 'short_post_period' ), 9.6, 12.5 ),
	'anthropic' => $mk( 'inconclusive', 0.30, array( 'short_post_period', 'exposure_not_adoption' ), 9.8, 12.6 ),
	'openai'    => $mk( 'inconclusive', 0.40, array( 'short_post_period' ), 9.9, 12.9 ),
	'qwen'      => $mk( 'supported', 0.75, array( 'overseas_evidence' ), 13.5, 15.0, 'Stanford finds 19% drops for young workers.' ),
	'mistralai' => $mk( 'inconclusive', 0.32, array( 'data_limitations' ), 9.5, 12.0 ),
);
$sy = AIWW_Panel::synthesis( $five, $q );
$x  = $sy['hypotheses']['H1'];
ok( near( $x['median_p'], 0.35 ) && 'inconclusive' === $x['majority'] && 'lean' === $x['agreement'], 'consensus is the median; four of five lean inconclusive' );
ok( true === $x['robust'] && $x['leave_one_out'][1] < 0.5, 'robust: leaving out any one model keeps the consensus below 50%' );
ok( 1 === count( $x['outliers'] ) && 'qwen' === $x['outliers'][0]['provider'], 'the outlying model is named with its reason' );
ok( array( 'overseas_evidence' ) === $x['distinct_tags']['supported'] && in_array( 'short_post_period', $x['distinct_tags']['inconclusive'], true ), 'differences are explained by the reasons each side gives' );
$fx = $sy['forecasts']['F1'];
ok( near( $fx['lo80'], 9.8 ) && near( $fx['hi80'], 12.6 ) && ! $fx['all_overlap'], 'consensus range is the median low to the median high' );
ok( 1 === count( $fx['outside'] ) && 'qwen' === $fx['outside'][0]['provider'] && false === $fx['robust'], 'a range that misses the consensus is flagged and the forecast is not robust' );
ok( 5 === $sy['weaknesses']['exposure_measure'] && 5 === $sy['trends']['F1']['rising'], 'shared method concerns and trend directions are counted' );
$two = AIWW_Panel::synthesis( array( 'a' => $mk( 'supported', 0.9, array(), 1, 2 ), 'b' => $mk( 'rejected', 0.1, array(), 1, 2 ) ), $q );
ok( 'split' === $two['hypotheses']['H1']['agreement'] && false === $two['hypotheses']['H1']['robust'], 'two models that disagree are a split, never robust' );
$html = AIWW_Panel::render_synthesis( $sy, $q );
ok( false !== strpos( $html, 'Synthesis across models (computed in code)' ) && false !== strpos( $html, 'Qwen is an outlier at 75%' ) && false !== strpos( $html, 'citing evidence from overseas studies' ), 'synthesis renders with the differences explained' );
list( $v2 ) = AIWW_Panel::validate( array( 'hypotheses' => array( array( 'id' => 'H1', 'verdict' => 'supported', 'p_supported' => 0.5, 'reason' => 'x', 'reason_tags' => array( 'overseas_evidence', 'bogus', 'overseas_evidence', 'business_cycle', 'other', 'data_limitations' ) ) ), 'method_review' => array( 'weakness_tags' => array( 'confounding', 'nope' ) ) ), $q );
ok( array( 'overseas_evidence', 'business_cycle', 'other' ) === $v2['hypotheses']['H1']['tags'] && array( 'confounding' ) === $v2['method_review']['tags'], 'tags are checked against the fixed lists, at most three' );

// Historical data status and prompts.
$man = array( 'datasets' => array( array( 'dataset' => 'employment', 'title' => 'EQ08', 'frequency' => 'quarterly', 'status' => 'final' ) ), 'expected' => array( array( 'dataset' => 'ads', 'title' => 'IVI', 'frequency' => 'monthly', 'source_url' => 'https://example.org' ) ) );
$st  = AIWW_Trends::status( $man, array( 'employment' => '2026-02' ), '2026-12-20' );
ok( 'final' === $st['employment']['state'] && 'missing' === $st['ads']['state'], 'final and missing datasets are recognised' );
$st = AIWW_Trends::status( $man, array( 'employment' => '2026-02', 'ads' => '2026-08' ), '2026-12-20' );
ok( 'due' === $st['ads']['state'], 'monthly data more than three months old is due an update' );
$st = AIWW_Trends::status( $man, array( 'employment' => '2026-02', 'ads' => '2026-10' ), '2026-12-20' );
ok( 'current' === $st['ads']['state'], 'recent monthly data is current' );

ok( AIWW_Panel::due_this_month( '', '2027-01' ) && AIWW_Panel::due_this_month( '2026-12', '2027-01' ) && ! AIWW_Panel::due_this_month( '2027-01', '2027-01' ), 'the scheduled model run fires once in each new calendar month' );

// Background run: the button only schedules it.
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $t, $h, $a = array() ) { global $SCHED; $SCHED[] = array( $h, $a ); return true; }
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $h, $a = array() ) { return 0; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { global $OPT; unset( $OPT[ $k ] ); return true; }
}
$SCHED = array();
unset( $OPT[ AIWW_Panel::RUNNING_OPT ] );
ok( true === AIWW_Panel::start_background( 'manual' ) && array( array( AIWW_Panel::BG_HOOK, array( 'manual' ) ) ) === $SCHED && AIWW_Panel::status()['running'], 'the run is scheduled in the background and marked as running' );
ok( is_wp_error( AIWW_Panel::start_background( 'manual' ) ) && 1 === count( $SCHED ), 'a second click while running does not start another run' );
$OPT[ AIWW_Panel::RUNNING_OPT ] = array( 'since' => time() - 3600, 'trigger' => 'manual' );
ok( ! AIWW_Panel::status()['running'] && true === AIWW_Panel::start_background( 'manual' ), 'a run stuck for over 30 minutes no longer blocks a new one' );
unset( $OPT[ AIWW_Panel::RUNNING_OPT ] );
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
}
if ( ! function_exists( 'human_time_diff' ) ) {
	function human_time_diff( $a, $b = 0 ) { return max( 0, ( $b ?: time() ) - $a ) . ' secs'; }
}
// Progress of a run, as the admin progress bar shows it.
AIWW_Panel::progress( array( 'reset' => true ) );
AIWW_Panel::progress( array( 'total' => 7, 'now' => 'Loading the latest ABS figures' ) );
AIWW_Panel::progress( array(), array( 'label' => 'ABS figures loaded and data packet built', 'ok' => true, 'detail' => '2 forecast series' ) );
AIWW_Panel::progress( array( 'now' => 'Asking Claude (Anthropic) (anthropic/claude-opus-5.5)' ) );
AIWW_Panel::progress( array(), array( 'label' => 'DeepSeek (deepseek/deepseek-v4-pro)', 'ok' => false, 'detail' => 'The answer was cut off at the token limit' ) );
$pg = AIWW_Panel::progress();
$ph = AIWW_Panel::progress_html( $pg );
ok( 2 === $pg['done'] && 7 === $pg['total'] && 'running' === $pg['state'], 'progress counts finished steps out of the total' );
ok( false !== strpos( $ph, 'Step 3 of 7' ) && false !== strpos( $ph, 'width:29%' ) && false !== strpos( $ph, 'Asking Claude (Anthropic) (anthropic/claude-opus-5.5)' ), 'the bar shows the step, its share and which model is being asked' );
ok( false !== strpos( $ph, '✗</span> DeepSeek (deepseek/deepseek-v4-pro): The answer was cut off at the token limit' ), 'a failed model shows its error in the progress list' );
$OPT[ AIWW_Panel::RUNNING_OPT ] = array( 'since' => time() - 3600 );
$st = AIWW_Panel::status();
ok( 'failed' === $st['progress']['state'] && false !== strpos( $st['progress']['summary'], 'stopped without finishing' ), 'a run that died part-way is reported as failed, not left spinning' );
unset( $OPT[ AIWW_Panel::RUNNING_OPT ] );
$OPT[ AIWW_Panel::RUNNING_OPT ] = array( 'since' => time() - 600 );
AIWW_Panel::progress( array( 'state' => 'running', 'now' => 'Asking DeepSeek' ) );
$pg = json_decode( $OPT[ AIWW_Panel::PROGRESS_OPT ], true ); $pg['now_since'] = time() - 500; $OPT[ AIWW_Panel::PROGRESS_OPT ] = json_encode( $pg );
$st = AIWW_Panel::status();
ok( ! $st['running'] && 'failed' === $st['progress']['state'] && false !== strpos( $st['progress']['summary'], 'while "Asking DeepSeek"' ) && ! isset( $OPT[ AIWW_Panel::RUNNING_OPT ] ), 'a run with no progress for 7 minutes is reported as stopped, naming the step, and the button comes back' );
AIWW_Panel::progress( array( 'state' => 'done', 'summary' => 'Model comparison run: 5 of 5 models answered, cost $0.2214.' ) );
$ph = AIWW_Panel::progress_html( AIWW_Panel::progress() );
ok( false !== strpos( $ph, 'Model comparison finished' ) && false !== strpos( $ph, 'width:100%' ) && false !== strpos( $ph, '5 of 5 models answered' ), 'a finished run shows a full bar and its result' );
ok( 'Model comparison run: 1 of 2 models answered, cost $0.2000.' === AIWW_Panel::summary( array( 'answers' => array( 'a' => array( 'ok' => true ), 'b' => array( 'ok' => false ) ), 'cost_usd' => 0.2 ) ), 'the finished run is summarised for the admin page' );

// Model reliability.
ok( null === AIWW_ModelCheck::alpha_multi( array( array( 'a', 'a' ), array( 'a', 'a' ) ) ), 'alpha is undefined when every verdict is the same' );
ok( abs( AIWW_ModelCheck::alpha_multi( array( array( 'a', 'a' ), array( 'b', 'b' ), array( 'a', 'a' ), array( 'b', 'b' ) ) ) - 1 ) < 1e-9, 'perfect agreement with variation gives alpha 1' );
// Matches the two-rater formula already used for second coding.
$pp = array( array( 'a', 'a' ), array( 'a', 'b' ), array( 'b', 'b' ), array( 'c', 'c' ), array( 'b', 'c' ), array( 'a', 'a' ) );
ok( abs( AIWW_ModelCheck::alpha_multi( $pp ) - AIWW_Reliability::alpha_nominal( $pp ) ) < 1e-9, 'multi-rater alpha equals the two-rater alpha for two raters' );
// Krippendorff (2011) worked example, nominal, 4 coders with missing values: alpha = 0.743.
$kx = array( array( 1, 1, 1 ), array( 2, 2, 3, 2 ), array( 3, 3, 3, 3 ), array( 3, 3, 3, 3 ), array( 2, 2, 2, 2 ), array( 1, 2, 3, 4 ), array( 4, 4, 4, 4 ), array( 1, 1, 2, 1 ), array( 2, 2, 2, 2 ), array( 5, 5, 5 ), array( 1, 1 ), array( 3 ) );
ok( abs( AIWW_ModelCheck::alpha_multi( $kx ) - 0.743 ) < 0.001, 'alpha matches Krippendorff\'s published worked example (0.743)' );
$mkr = static function ( $id, $v ) {
	$ans = array();
	foreach ( $v as $p => $hs ) {
		$hy = array();
		foreach ( $hs as $i => $x ) {
			$hy[ 'H' . ( $i + 1 ) ] = array( 'verdict' => $x[0], 'p_supported' => $x[1], 'reason' => '' );
		}
		$ans[ $p ] = array( 'ok' => true, 'model' => $p . '/m1', 'hypotheses' => $hy, 'forecasts' => array( 'F1' => array( 'lo80' => 9 + ( 'qwen' === $p ? 4 : 0 ), 'hi80' => 12 + ( 'qwen' === $p ? 4 : 0 ) ) ), 'cost_usd' => 0.05, 'dropped' => 0 );
	}
	return array( 'id' => $id, 'time' => '2026-12-' . $id . ' 10:00:00', 'answers' => $ans );
};
$S = array( 'supported', 0.7 ); $R = array( 'rejected', 0.2 ); $I = array( 'inconclusive', 0.4 );
$runA = $mkr( '20', array( 'deepseek' => array( $S, $I, $I, $R, $I, $R ), 'openai' => array( $S, $I, $I, $R, $I, $R ), 'anthropic' => array( $S, $I, $R, $R, $I, $R ), 'qwen' => array( $R, $S, $S, $S, $R, $S ) ) );
$runB = $mkr( '21', array( 'deepseek' => array( $S, $I, $I, $R, $I, $R ), 'openai' => array( $S, $I, $I, $R, $R, $R ), 'anthropic' => array( $S, $I, $R, $R, $I, $R ), 'qwen' => array( $S, $R, $S, $I, $R, $S ) ) );
$runs2 = array( $runB, $runA ); // Newest first, as stored.
$ag = AIWW_ModelCheck::agreement( $runA );
ok( 4 === $ag['models'] && 6 === $ag['units'] && 1 == $ag['pairs']['deepseek|openai'] && 0 == $ag['pairs']['deepseek|qwen'], 'pairwise verdict agreement is computed per model pair' );
ok( abs( $ag['range_overlap'] - 0.5 ) < 1e-9, 'forecast range overlap counts pairs whose 80% ranges overlap' );
$ev = AIWW_ModelCheck::evaluate( $runs2, $q );
ok( 12 === $ev['units'] && $ev['enough'] && null !== $ev['alpha'] && $ev['ci'][0] <= $ev['alpha'] && $ev['ci'][1] >= $ev['alpha'], 'pooled alpha across runs comes with a bootstrap interval around it' );
ok( 'qwen' === array_key_first( $ev['influence'] ) && $ev['influence']['qwen'] > 0.05, 'the model that departs most is found by leaving each out' );
ok( 6 === $ev['retest']['deepseek']['n'] && 1 == $ev['retest']['deepseek']['same'] && $ev['retest']['qwen']['same'] <= 0.5 && $ev['retest']['qwen']['lo'] < $ev['retest']['qwen']['same'], 'test-retest agreement per model, with a Wilson interval' );
ok( false !== strpos( $ev['rating'], 'Across all runs the models show' ), 'an overall rating is given in plain words' );
$few = AIWW_ModelCheck::evaluate( array( $mkr( '20', array( 'a' => array( $S ), 'b' => array( $S ) ) ) ), $q );
ok( false !== strpos( $few['rating'], 'Too early to rate' ), 'too few judgements are not rated' );
$acc = AIWW_ModelCheck::accuracy( $runs2, array( 'H1' => 'supported' ), array( 'F1' => 10.5 ) );
ok( abs( $acc['deepseek']['brier'] - 0.09 ) < 1e-9 && 1 == $acc['deepseek']['hit'] && 0 == $acc['qwen']['hit'], 'accuracy: Brier score on results and hits on forecast ranges' );
$ev2 = AIWW_ModelCheck::evaluate( $runs2, $q, array( 'H1' => 'supported', 'H2' => 'inconclusive' ), array( 'F1' => 10.5 ) );
$acc2 = AIWW_ModelCheck::accuracy( $runs2, array( 'H1' => 'supported', 'H2' => 'inconclusive' ), array() );
ok( 4 === $acc2['deepseek']['scored'] && abs( $ev2['skill']['deepseek']['brier_skill'] - ( 1 - $acc2['deepseek']['brier'] / 0.25 ) ) < 1e-9 && null !== $ev2['skill']['deepseek']['range_skill'], 'skill is scored against the base rate of Supported verdicts (half here) and the statistical baseline' );
$ev3 = AIWW_ModelCheck::evaluate( $runs2, $q, array( 'H1' => 'inconclusive' ), array() );
ok( null === $ev3['skill']['deepseek']['brier_skill'], 'no Brier skill while every verdict is Inconclusive: the base rate is never wrong' );
$mh = AIWW_ModelCheck::render( $runs2, $q, array(), array() );
ok( false !== strpos( $mh, 'How reliable are the AI models?' ) && false !== strpos( $mh, 'Most different from the rest: Qwen' ) && false !== strpos( $mh, 'Not yet: accuracy can only be scored' ), 'the reliability tab renders the evaluation in plain words' );

// JSA job ads workbook (a tiny one built here in the same layout as the official file).
$tmp = tempnam( sys_get_temp_dir(), 'ivi' ) . '.xlsx';
$z   = new ZipArchive();
$z->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$z->addFromString( 'xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Notes</t></si><si><t>ANZSCO_CODE</t></si><si><t>Title</t></si><si><t>State</t></si><si><t>Software and Applications Programmers</t></si><si><t>AUST</t></si><si><t>NSW</t></si></sst>' );
$z->addFromString( 'xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>' );
$z->addFromString( 'xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>1</v></c><c r="B1" t="s"><v>2</v></c><c r="C1" t="s"><v>3</v></c><c r="D1"><v>46327</v></c><c r="E1"><v>46357</v></c></row><row r="2"><c r="A2"><v>2613</v></c><c r="B2" t="s"><v>4</v></c><c r="C2" t="s"><v>5</v></c><c r="D2"><v>5123.456</v></c><c r="E2"><v>4987</v></c></row><row r="3"><c r="A3"><v>2613</v></c><c r="B3" t="s"><v>4</v></c><c r="C3" t="s"><v>6</v></c><c r="D3"><v>2000</v></c><c r="E3"><v>1900</v></c></row><row r="4"><c r="A4"><v>261</v></c><c r="B4" t="s"><v>4</v></c><c r="C4" t="s"><v>5</v></c><c r="D4"><v>9</v></c></row></sheetData></worksheet>' );
$z->close();
$iv = AIWW_Trends::parse_ivi_xlsx( $tmp );
ok( ! is_wp_error( $iv ) && 2 === count( $iv['rows'] ) && '2613' === $iv['rows'][0]['code'] && '2026-11' === $iv['rows'][0]['period'] && '2026-12' === $iv['rows'][1]['period'] && 5123.46 === $iv['rows'][0]['value'], 'the JSA job ads workbook is read: national 4-digit rows, Excel dates converted' );
unlink( $tmp );
ok( is_wp_error( AIWW_Trends::parse_ivi_xlsx( __FILE__ ) ), 'a file that is not a workbook is refused' );

if ( ! empty( $argv[1] ) ) {
	$css = file_get_contents( __DIR__ . '/../plugin/ai-workwatch/assets/aiww.css' );
	file_put_contents( $argv[1] . '/research.html', '<!doctype html><meta charset="utf-8"><style>' . $css . '</style><div class="aiww aiww-app"><div class="aiww-panel">' . $rep . '</div><div class="aiww-panel">' . $plan . '</div><div class="aiww-panel">' . AIWW_Trends::render() . '</div><div class="aiww-panel">' . AIWW_Panel::render_synthesis( $sy, $q ) . '</div></div>' );
}
exit( $f ? 1 : 0 );
