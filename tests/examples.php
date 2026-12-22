<?php
/**
 * Examples tab: every organisation is complete, read-only, consistent with the
 * planner's samples, and its cross-check is labelled and passes the code check.
 * WordPress stubbed. Run: php tests/examples.php
 */
define( 'ABSPATH', '/' );
define( 'AIWW_DIR', __DIR__ . '/../plugin/ai-workwatch/' );
define( 'AIWW_URL', '/wp-content/plugins/ai-workwatch/' );
define( 'AIWW_VERSION', 'test' );
define( 'AIWW_METHOD_VERSION', '2.5' );
define( 'DAY_IN_SECONDS', 86400 );
$OPT = array( 'permalink_structure' => '/%postname%/', 'aiww_app_page' => 7 );
$SET = array( 'brand_name' => 'AI WorkWatch Australia', 'accent_color' => '', 'employer_access' => 'free', 'employer_show_pricing' => 0, 'employer_plans' => '', 'employer_brand' => '', 'employer_contact_url' => '', 'employer_contact_text' => '' );
$QV  = '';
function __( $s ) { return $s; } function esc_html__( $s ) { return htmlspecialchars( $s ); } function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); } function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); } function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); } function sanitize_hex_color( $c ) { return preg_match( '/^#[0-9a-f]{3,6}$/i', $c ) ? $c : ''; }
function _n( $a, $b, $n ) { return 1 == $n ? $a : $b; } function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); } function date_i18n( $f, $t ) { return date( $f, $t ); } function get_gmt_from_date( $d ) { return $d; }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; } function update_option( $k, $v ) { global $OPT; $OPT[ $k ] = $v; } function apply_filters( $h, $v ) { return $v; } function add_action() {}
function current_user_can() { return false; } function is_user_logged_in() { return false; } function get_current_user_id() { return 0; } function get_user_meta() { return ''; } function wp_login_url( $r ) { return '/wp-login.php'; } function wp_salt() { return 'salt'; }
function get_transient( $k ) { return false; } function set_transient() {} function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function add_query_arg( $a, $b = null ) { if ( ! is_array( $a ) ) { $a = array( $a => $b ); $b = func_get_args()[2] ?? ''; } return $b . ( strpos( $b, '?' ) === false ? '?' : '&' ) . http_build_query( $a ); }
function shortcode_atts( $d, $a ) { return array_merge( $d, (array) $a ); } function wp_enqueue_style() {} function wp_enqueue_script() {} function get_the_ID() { return 7; } function is_page() { return true; }
function get_query_var( $k ) { global $QV; return $QV; } function home_url( $p = '' ) { return 'https://ex.com' . $p; } function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_permalink() { return 'https://ex.com/ai-jobs-tracker/'; } function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; } function rest_url( $p ) { return 'https://ex.com/wp-json/' . $p; }
class AIWW_Settings { static function get( $k ) { global $SET; return $SET[ $k ] ?? null; } }
class AIWW_Public { static function period( $p ) { return (string) $p; } static function briefing() { return '<p>briefings</p>'; } static function methodology() { return '<p>method</p>'; } }
require AIWW_DIR . 'includes/class-aiww-icons.php';
require AIWW_DIR . 'includes/class-aiww-app.php';
require AIWW_DIR . 'includes/class-aiww-evidence.php';
require AIWW_DIR . 'includes/class-aiww-employer.php';
$OPT['aiww_occupations'] = json_decode( file_get_contents( __DIR__ . '/../data/occupations.json' ), true );

function wp_generate_password() { return 'x'; } function wp_strip_all_tags( $s ) { return strip_tags( $s ); } function is_wp_error( $x ) { return false; }
class AIWW_OpenRouter {
	static function connected() { return true; } static function budget_ok() { return true; }
	static function ask_model() { throw new Exception( 'an example must never call a model' ); }
}
foreach ( array( 'planner', 'planner-chat', 'crosscheck', 'examples' ) as $c ) {
	require AIWW_DIR . "includes/class-aiww-$c.php";
}
// The strictest settings: the examples stay open even when the tools are for paying members.
$SET['employer_access']   = 'split';
$SET['crosscheck_access'] = 'members';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$js   = file_get_contents( AIWW_DIR . 'assets/aiww-planner.js' );
$js   = substr( $js, strpos( $js, 'var SAMPLES = {' ) );
$js   = substr( $js, 0, strpos( $js, 'function sample(' ) );
$data = AIWW_Examples::data();
$orgs = array_keys( AIWW_Examples::orgs() );
preg_match_all( '/^\t\t(\w+): \{$/m', $js, $m );
ok( $m[1] === $orgs && array_keys( $data ) === $orgs, 'the same organisations are in the planner, the tab and the data file' );

$QV = 'employers';
foreach ( $orgs as $k ) {
	$part = substr( $js, strpos( $js, "\t\t$k: {" ) );
	preg_match( '/roles: \[(.*)\],$/m', $part, $m );
	preg_match_all( "/\\['([^']+)', '([^']+)', '(\\d+)', [\\d.]+, (\\d+), \\d+\\]/", $m[1], $r, PREG_SET_ORDER );
	$want = array_map( static function ( $x ) { return array( $x[1], $x[2], $x[3], (int) $x[4] ); }, $r );
	ok( $want && $want === $data[ $k ]['roster'], "$k: role list matches the planner's sample" );
	ok( (string) array_sum( array_column( $want, 3 ) ) === $data[ $k ]['facts'][0]['value'], "$k: the cross-check is about the same number of people" );

	$run = AIWW_Examples::run( $k );
	ok( null === AIWW_CrossCheck::next_stage( $run ) && 0.0 === (float) $run['final']['cost'], "$k: all four passes are there, at no cost" );
	ok( count( $run['final']['claims'] ) >= 7 && $run['final']['caveat'] && $run['final']['issues'] > 0, "$k: final commentary has its caveat and shows issues being found" );
	ok( count( $run['final']['blocked'] ) === ( 'community' === $k ? 1 : 0 ), "$k: the code check passes the final claims (one is meant to be blocked, in community)" );

	$_GET = array( 'aiww_tab' => 'examples', 'aiww_example' => $k );
	$h    = AIWW_App::render( array() );
	ok( false !== strpos( $h, 'data-org="' . $k . '"' ) && false !== strpos( $h, 'data-ex="summary"' ) && false !== strpos( $h, 'data-ex="report"' ) && false !== strpos( $h, 'data-ex-do="pdf"' ), "$k: summary, full report and PDF are on the page" );
	ok( false !== strpos( $h, 'id="aiww-emp-results"' ) && false !== strpos( $h, 'data-example="' ) && false !== strpos( $h, 'Illustrative example.' ), "$k: quick analysis and a labelled cross-check are on the page" );
	ok( ! preg_match( '/aiww-cc-signup|aiww-cc-go|data-sig=|aiww-emp-toplan|<form/', $h ), "$k: no sign-up, no run button and nothing to fill in" );
}
// The training organisation: ASQA's limits shape the task lists, and the page says where they stop.
$rto = substr( $js, strpos( $js, "\t\trto: {" ) );
ok( 1 === preg_match( "/'Trainer and assessor': \{\s+set: \{([^}]*)\}/", $rto, $m ) && false !== strpos( $m[1], "5: 'human'" ), 'rto: marking and grading is kept for people' );
foreach ( array( "own work, and question", 'Take part in assessment validation', 'Settle validation outcomes', 'Decide on support and reasonable adjustments', 'Advise each applicant', 'Handle complaints', 'Assess recognition of prior learning', 'Take complex, upset or sensitive calls' ) as $x ) {
	ok( 1 === preg_match( "/\['human', '[^\]]*" . preg_quote( $x, '/' ) . '/', $rto ), "rto: kept for people: $x" );
}
preg_match_all( '/^\t{4}\'([^\']+)\': \{\n(.*?)^\t{4}\}/ms', $rto, $roles, PREG_SET_ORDER );
ok( 9 === count( $roles ), 'rto: all nine roles have task times' );
foreach ( $roles as $r ) {
	preg_match( '/time: \{([^}]*)\}/', $r[2], $m );
	preg_match_all( '/\d+: (\d+)/', $m[1], $a );
	preg_match_all( "/', (\d+)(?:, '\w+')?\]/", $r[2], $b );
	ok( 100 === array_sum( $a[1] ) + array_sum( $b[1] ), "rto: {$r[1]}: task times add to 100%" );
}
foreach ( array( "'aug', 'Write and update policies", "'aug', 'Write and update website pages", "'soft', 'Update student details that arrive through online forms", "'auto', 'Turn emailed or scanned student details", "'auto', 'Add student cohorts in bulk", "'soft', 'Produce certificates in bulk by mail merge", "'aug', 'Set up campaigns", "'auto', 'Answer routine calls", "'human', 'Check an assessor has signed off every unit" ) as $x ) {
	ok( false !== strpos( $rto, $x ), "rto: counted: $x" );
}
ok( false !== strpos( $rto, 'does not ban AI' ) && false !== strpos( $rto, 'asqa.gov.au' ) && false !== strpos( $rto, 'legislation.gov.au' ), 'rto: requirements and guidance have their sources' );
// The NDIS provider: care, support decisions and incident decisions stay with people, and every role is timed.
$ndis = substr( $js, strpos( $js, "\t\tndis: {" ) );
ok( 1 === preg_match( "/'Disability support worker': \{\s+set: \{([^}]*)\}/", $ndis, $m ) && 9 === substr_count( $m[1], "'human'" ), 'ndis: all direct support is kept for people' );
foreach ( array( 'Decide whether an incident is reportable', 'Look into incidents and complaints', 'Decide on risks and changes to supports', 'Decide with the operations manager whether', 'Help participants compare and choose providers', 'Confirm supports were delivered', 'Match workers with participants', 'Take complex, upset or urgent calls', 'Check worker screening' ) as $x ) {
	ok( 1 === preg_match( "/\['human', '[^\]]*" . preg_quote( $x, '/' ) . '/', $ndis ), "ndis: kept for people: $x" );
}
foreach ( array( "'soft', 'Create NDIS claims in bulk", "'soft', 'Build repeating rosters", "'soft', 'Run payroll", "'aug', 'Write shift progress notes", "'aug', 'Write and update policies", "'auto', 'Turn emailed or scanned referrals", "'auto', 'Answer routine calls", "'aug', 'Draft incident and complaint paperwork", "'aug', 'Draft newsletters" ) as $x ) {
	ok( false !== strpos( $ndis, $x ), "ndis: counted: $x" );
}
$lists = substr( $ndis, 0, strpos( $ndis, "\t\t\trules: {" ) );
preg_match( '/roles: \[(.*)\],$/m', $ndis, $m );
preg_match_all( "/\['([^']+)', '[^']+', '(\d+)'/", $m[1], $want, PREG_SET_ORDER );
preg_match_all( '/^\t{4}\'([^\']+)\': \{\n(.*?)^\t{4}\}/ms', $lists, $roles, PREG_SET_ORDER );
ok( 11 === count( $roles ) && array_column( $roles, 1 ) === array_column( $want, 1 ), 'ndis: all eleven roles have task times' );
$codes = array_column( $want, 2, 1 );
foreach ( $roles as $r ) {
	preg_match( '/time: \{([^}]*)\}/', $r[2], $m );
	preg_match_all( '/(\d+): (\d+)/', $m[1], $a );
	preg_match( '/set: \{([^}]*)\}/', $r[2], $m );
	preg_match_all( "/(\d+): 'off'/", $m[1], $off );
	preg_match_all( "/', (\d+)(?:, '\w+')?\]/", $r[2], $b );
	ok( 100 === array_sum( $a[2] ) + array_sum( $b[1] ), "ndis: {$r[1]}: task times add to 100%" );
	$on = array_values( array_diff( array_keys( AIWW_Planner::tasks_for( $codes[ $r[1] ] ) ), array_map( 'intval', $off[1] ) ) );
	ok( $on === array_map( 'intval', $a[1] ), "ndis: {$r[1]}: every official task it keeps has a time" );
}
preg_match( '/^\t{4}kinds: \{(.*)\},$/m', $ndis, $m );
preg_match_all( '/(\w+): \[/', $m[1], $kinds );
preg_match_all( "/(?:\d+, |\d: )'(\w+)'(?=\]|,| \})/", preg_replace( '/set: \{[^}]*\}/', '', $lists ), $tags );
$tags = array_unique( $tags[1] );
sort( $tags );
sort( $kinds[1] );
ok( $tags && $tags === $kinds[1], 'ndis: every kind of everyday admin is linked to tasks, and no tag is left over' );
preg_match( '/^\t{4}sources: \{\n(.*?)^\t{4}\}/ms', $ndis, $m );
preg_match_all( '/^\t{5}(\w+): \[/m', $m[1], $src );
preg_match_all( "/\[((?:'\w+'(?:, )?)+)\]\],?$/m", $ndis, $used );
preg_match_all( "/'(\w+)'/", implode( ' ', $used[1] ), $used );
ok( ! array_diff( $used[1], $src[1] ) && ! array_diff( $src[1], $used[1] ), 'ndis: every rule links to a listed source, and every source is used' );
foreach ( $orgs as $k ) {
	$_GET = array( 'aiww_tab' => 'examples', 'aiww_example' => $k );
	$h    = AIWW_App::render( array() );
	ok( ( 'rto' === $k ) === ( false !== strpos( $h, 'do not know ASQA' ) ) && ( 'ndis' === $k ) === ( false !== strpos( $h, 'do not know the NDIS rules' ) ), "$k: the warning about its sector's rules shows only where it applies" );
}
$_GET = array( 'aiww_tab' => 'examples', 'aiww_example' => '../x' );
ok( 'ngo' === AIWW_Examples::current(), 'an unknown example falls back to the first' );
$SET['crosscheck_access'] = 'off';
$h = AIWW_App::render( array() );
ok( false === strpos( $h, 'AI cross-check</a>' ) && false === strpos( $h, 'data-example=' ) && false !== strpos( $h, 'id="aiww-emp-results"' ), 'no example cross-check when the site has it switched off' );
ok( false === strpos( file_get_contents( AIWW_DIR . 'assets/aiww-planner.js' ) . file_get_contents( AIWW_DIR . 'assets/aiww-interview.js' ), 'sample-kind' ), 'the planner no longer loads examples over someone\'s plan' );
echo $f ? "\n$f failed\n" : "\nAll passed\n";
exit( $f ? 1 : 0 );
