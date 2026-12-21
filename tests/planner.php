<?php
/**
 * Workforce planner: the capacity engine against the planner brief's
 * fixtures (PHP and the JavaScript copy), the JSA task data, and the page.
 * Run: php tests/planner.php
 */
define( 'ABSPATH', '/' );
define( 'AIWW_DIR', __DIR__ . '/../plugin/ai-workwatch/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'AIWW_URL', '/wp-content/plugins/ai-workwatch/' );
define( 'AIWW_VERSION', 'test' );
$OPT = array( 'permalink_structure' => '/%postname%/' );
$SET = array( 'employer_access' => 'free', 'employer_show_pricing' => 0, 'employer_plans' => "Quick | Free | x\nDiagnostic | A\$490–990 | y", 'employer_brand' => '', 'employer_checkout_url' => '', 'employer_contact_url' => '', 'employer_contact_text' => '' );
$CAN = false; $LOGGED = false; $TRANS = array();
function __( $s ) { return $s; } function esc_html__( $s ) { return htmlspecialchars( $s ); } function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); } function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); } function wp_unslash( $s ) { return $s; }
function _n( $a, $b, $n ) { return 1 == $n ? $a : $b; } function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; } function apply_filters( $h, $v ) { return $v; } function add_action() {}
function current_user_can() { global $CAN; return $CAN; } function is_user_logged_in() { global $LOGGED; return $LOGGED; } function get_current_user_id() { return 0; } function get_user_meta() { return ''; }
function wp_login_url( $r ) { return '/wp-login.php?redirect_to=' . rawurlencode( $r ); } function wp_salt() { return 'salt'; }
function get_transient( $k ) { global $TRANS; return $TRANS[ $k ] ?? false; } function set_transient( $k, $v ) { global $TRANS; $TRANS[ $k ] = $v; }
function add_query_arg( $a, $b = null ) { if ( ! is_array( $a ) ) { $a = array( $a => $b ); $b = func_get_args()[2] ?? ''; } return $b . ( strpos( $b, '?' ) === false ? '?' : '&' ) . http_build_query( $a ); }
class AIWW_Settings { static function get( $k ) { global $SET; return $SET[ $k ] ?? null; } }
class AIWW_App { const QUERY_VAR = 'aiww_view'; static function url( $v = 'overview', $args = array() ) { return '/ai-jobs-tracker/' . $v . '/'; } }
class AIWW_Public { static function period( $p ) { return (string) $p; } }
$ENQ = array();
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_enqueue_script( $h ) { global $ENQ; $ENQ[] = $h; }
function rest_url( $p ) { return '/wp-json/' . $p; } function home_url() { return 'https://example.org'; } function wp_parse_url( $u, $c ) { return parse_url( $u, $c ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
require AIWW_DIR . 'includes/class-aiww-icons.php';
require AIWW_DIR . 'includes/class-aiww-employer.php';
require AIWW_DIR . 'includes/class-aiww-planner.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }
function near( $a, $b ) { return abs( $a - $b ) < 1e-9; }

// The brief's fixtures. Rates are proportions.
$fx = array(
	'base'       => array( 20, 0.10, 0.30, 0.50, 0.60 ),
	'no_adopt'   => array( 20, 0.10, 0.30, 0.0, 0.60 ),
	'fractional' => array( 12.5, 0, 0.40, 0.50, 0.50 ),
	'decline'    => array( 20, -0.10, 0.30, 0.50, 0.0 ),
	'extreme'    => array( 10, 0, 1, 1, 1 ),
	'zero'       => array( 0, 0.10, 0.30, 0.50, 0.60 ),
	'missing'    => array( 20, 0.10, null, 0.50, 0.60 ),
	'neg_fte'    => array( -1, 0, 0.3, 0.5, 0.6 ),
	'neg_growth' => array( 10, -1.01, 0.3, 0.5, 0.6 ),
	'over_pct'   => array( 10, 0, 1.2, 0.5, 0.6 ),
	'nan'        => array( 10, 0, NAN, 0.5, 0.6 ),
);
$P = array();
foreach ( $fx as $k => $v ) { $P[ $k ] = AIWW_Planner::capacity( ...$v ); }
ok( near( $P['base']['demand'], 22 ) && near( $P['base']['released'], 1.98 ) && near( $P['base']['post'], 20.02 ), 'baseline fixture: D 22, C 1.98, P 20.02' );
ok( near( $P['no_adopt']['demand'], 22 ) && near( $P['no_adopt']['released'], 0 ) && near( $P['no_adopt']['post'], 22 ), 'zero adoption: P equals D' );
ok( near( $P['fractional']['demand'], 12.5 ) && near( $P['fractional']['released'], 1.25 ) && near( $P['fractional']['post'], 11.25 ), 'fractional FTE: D 12.5, C 1.25, P 11.25' );
ok( near( $P['decline']['demand'], 18 ) && near( $P['decline']['post'], 18 ), 'workload decline with no saving: D = P = 18' );
ok( near( $P['extreme']['post'], 0 ) && near( $P['extreme']['rate'], 1 ), 'all factors 100%: P 0 (extreme case flagged in the UI)' );
ok( near( $P['zero']['demand'], 0 ) && near( $P['zero']['post'], 0 ), 'zero FTE gives zero' );
ok( null === $P['missing'], 'a missing input leaves the row unmodelled, not zero' );
ok( isset( $P['neg_fte']['error'], $P['neg_growth']['error'], $P['over_pct']['error'], $P['nan']['error'] ), 'rejects negative FTE, growth below -100%, percentages over 100 and non-numbers' );
$t = AIWW_Planner::totals( array(
	array( 'fte' => 20, 'growth' => 0.10, 'eligible' => 0.30, 'adoption' => 0.50, 'saving' => 0.60 ),
	array( 'fte' => 10, 'growth' => 0, 'eligible' => 0, 'adoption' => 0.5, 'saving' => 0.6 ),
) );
ok( near( $t['demand'], 32 ) && near( $t['released'], 1.98 ) && near( $t['post'], 30.02 ), 'two-role aggregation sums rows: D 32, C 1.98, P 30.02' );
$t = AIWW_Planner::totals( array(
	array( 'fte' => 20, 'growth' => 0.10, 'eligible' => 0.30, 'adoption' => 0.50, 'saving' => 0.60 ),
	array( 'fte' => 7, 'growth' => 0, 'eligible' => null, 'adoption' => 0.5, 'saving' => 0.6 ),
) );
ok( near( $t['baseline'], 27 ) && near( $t['modelled_fte'], 20 ) && near( $t['unmodelled_fte'], 7 ) && near( $t['post'], 20.02 ), 'partial coverage keeps unmodelled FTE out of the totals and reports it' );
ok( near( AIWW_Planner::cumulative( 0.05, 3 ), 1.05 ** 3 - 1 ), 'annual growth compounds over the horizon' );

// Readiness: index, level only when complete, and a linear realisation range.
$R = AIWW_Planner::readiness( array( 'policy' => 1, 'use' => 1, 'literacy' => 1, 'commit' => 2, 'data' => 2, 'risk' => 2, 'people' => 2 ) );
ok( 7 === $R['answered'] && near( $R['index'], 1100 / 28 ) && 'developing' === $R['level']['id'], 'readiness index 39 sets the Developing level' );
$R2 = AIWW_Planner::readiness( array( 'policy' => 4, 'use' => 4 ) );
ok( 2 === $R2['answered'] && null === $R2['level'], 'an incomplete assessment sets no level' );
ok( 'early' === AIWW_Planner::readiness( array_fill( 0, 7, 0 ) )['level']['id'] && 'advanced' === AIWW_Planner::readiness( array_fill( 0, 7, 3 ) )['level']['id'], 'level boundaries: all 0 is Early, all 3 (75) is Advanced' );
$adj = AIWW_Planner::adjust( 1.98, 35, 65 );
ok( near( $adj['low'], 0.693 ) && near( $adj['high'], 1.287 ) && null === AIWW_Planner::adjust( 1, 60, 40 ) && null === AIWW_Planner::adjust( 1, -1, 40 ), 'realisation range scales released capacity and rejects bad ranges' );
$c1 = AIWW_Planner::capacity( 20, 0.1, 0.3, 0.5 * 0.35, 0.6 );
ok( near( $c1['released'], $adj['low'] ), 'applying the range equals scaling adoption (no hidden multiplier)' );

// The JavaScript engine must give the same answers.
$node = trim( (string) shell_exec( 'command -v node' ) );
if ( $node ) {
	$js  = escapeshellarg( realpath( AIWW_DIR . 'assets/aiww-planner.js' ) );
	$in  = json_encode( array_map( static function ( $v ) { return array_map( static function ( $x ) { return is_float( $x ) && is_nan( $x ) ? 'NaN' : $x; }, $v ); }, $fx ) );
	$out = shell_exec( $node . ' -e ' . escapeshellarg( 'const e=require(' . $js . ');const fx=' . $in . ';const o={};for(const k in fx){o[k]=e.calc(...fx[k].map(x=>x==="NaN"?NaN:x));}o._tot=e.totals([{fte:20,growth:.1,eligible:.3,adoption:.5,saving:.6},{fte:10,growth:0,eligible:0,adoption:.5,saving:.6},{fte:7,growth:0,eligible:null,adoption:.5,saving:.6}]);o._cum=e.cumulative(.05,3);o._rd=e.readiness({policy:1,use:1,literacy:1,commit:2,data:2,risk:2,people:2});o._rd2=e.readiness({a:4,b:4});o._adj=e.adjust(1.98,35,65);o._lv=e.LEVELS;console.log(JSON.stringify(o));' ) );
	$J   = json_decode( (string) $out, true );
	$bad = array();
	foreach ( $fx as $k => $v ) {
		$p = $P[ $k ];
		$j = is_array( $J ) && array_key_exists( $k, $J ) ? $J[ $k ] : 'absent';
		if ( null === $p ? null !== $j : ( isset( $p['error'] ) ? ! isset( $j['error'] ) : ( ! is_array( $j ) || ! near( $p['demand'], $j['demand'] ) || ! near( $p['released'], $j['released'] ) || ! near( $p['post'], $j['post'] ) ) ) ) { $bad[] = $k; }
	}
	ok( is_array( $J ) && ! $bad, 'JavaScript engine matches PHP on every fixture ' . implode( ', ', $bad ) );
	ok( is_array( $J ) && near( $J['_rd']['index'], $R['index'] ) && 'developing' === $J['_rd']['level']['id'] && null === $J['_rd2']['level'] && near( $J['_adj']['low'], $adj['low'] ) && near( $J['_adj']['high'], $adj['high'] ) && $J['_lv'] == AIWW_Planner::levels(), 'JavaScript readiness, levels and range match PHP' );
	ok( is_array( $J ) && near( $J['_tot']['post'], 30.02 ) && near( $J['_tot']['unmodelled_fte'], 7 ) && near( $J['_cum'], 1.05 ** 3 - 1 ), 'JavaScript totals and compounding match' );
} else {
	echo "SKIP node not installed: JavaScript parity not checked\n";
}

// Task data: JSA's occupation scores are the mean of its task scores.
$src = json_decode( file_get_contents( __DIR__ . '/../data/occupations.json' ), true );
$OPT['aiww_occupations'] = $src;
$occ = AIWW_Employer::occupations();
$n = 0; $off = array(); $none = array();
foreach ( $occ as $c => $o ) {
	$t = AIWW_Planner::tasks_for( (string) $c );
	if ( ! $t ) { $none[] = $c; continue; }
	$n++;
	if ( abs( round( AIWW_Planner::task_mean( $t, 'auto' ), 2 ) - $o['auto'] ) > 0.011 || abs( round( AIWW_Planner::task_mean( $t, 'aug' ), 2 ) - $o['aug'] ) > 0.011 ) { $off[] = $c; }
}
ok( $n >= 350 && ! $off, "task means reproduce JSA's occupation scores for $n occupations " . implode( ',', $off ) );
ok( count( $none ) <= 2, 'occupations without published tasks: ' . ( $none ? implode( ', ', $none ) : 'none' ) );
$t = AIWW_Planner::tasks_for( '2613' );
ok( $t && $t[0]['task'] && $t[0]['why_auto'] && $t[0]['why_aug'] && is_float( $t[0]['auto'] ), 'tasks carry text, both scores and JSA\'s reasons' );
ok( null === AIWW_Planner::tasks_for( '0000' ), 'unknown code has no tasks' );

// Page.
$_GET = array( 'aiww_tab' => 'planner' );
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'id="aiww-planner"' ) && in_array( 'aiww-planner', $ENQ, true ), 'planner tab renders its mount point and script' );
ok( false !== strpos( $html, 'Experimental workforce scenario tool: indicative results only.' ) && false !== strpos( $html, 'Fair Work obligations apply' ) && false !== strpos( $html, 'stays in this browser' ), 'planner shows the brief\'s notice, the Fair Work note and the privacy note' );
ok( 1 === substr_count( $html, 'aria-current="page">Workforce planner' ), 'planner tab is marked current' );
preg_match( '#<script type="application/json" id="aiww-planner-data">(.*?)</script>#s', $html, $m );
$boot = json_decode( $m[1] ?? '', true );
ok( $boot && 'capacity-v1' === $boot['model'] && count( $boot['occ'] ) === count( $occ ) && isset( $boot['titles']['software developer'] ) && $boot['vintages'], 'boot data: model version, every occupation, titles and vintages' );
ok( false === strpos( $m[1] ?? '', '</' ), 'boot JSON cannot close its script tag' );
$_GET = array( 'aiww_tab' => 'workforce' ); $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array( 'aiww_roster_go' => 1, 'aiww_roster' => "role,headcount,team\nSoftware developer,10,Tech\nZorblax wrangler,2,Ops" );
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'Model scenarios in the planner' ) && false !== strpos( $html, 'aiww_tab=planner' ) && false !== strpos( $html, 'Zorblax wrangler' ), 'workforce report hands its roles to the planner, unmatched ones included' );
exit( $f ? 1 : 0 );
