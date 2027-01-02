<?php
/**
 * Employer tools: title matching, roster parsing, the workforce reading,
 * the research links and the rendered pages, with WordPress stubbed.
 * Run: php tests/employer.php
 */
define( 'ABSPATH', '/' );
define( 'AIWW_DIR', __DIR__ . '/../plugin/ai-workwatch/' );
define( 'DAY_IN_SECONDS', 86400 );
$OPT = array( 'permalink_structure' => '/%postname%/' );
$SET = array( 'employer_access' => 'free', 'employer_show_pricing' => 0, 'employer_plans' => "Quick | Free | x\nDiagnostic | A\$490–990 | y", 'employer_brand' => '', 'employer_checkout_url' => '', 'employer_contact_url' => '', 'employer_contact_text' => '' );
$CAN = false; $LOGGED = false; $UID = 0; $META = ''; $TRANS = array();
function __( $s ) { return $s; } function esc_html__( $s ) { return htmlspecialchars( $s ); } function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); } function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); } function wp_unslash( $s ) { return $s; }
function _n( $a, $b, $n ) { return 1 == $n ? $a : $b; } function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; } function apply_filters( $h, $v ) { return $v; } function add_action() {}
function current_user_can() { global $CAN; return $CAN; } function is_user_logged_in() { global $LOGGED; return $LOGGED; } function get_current_user_id() { global $UID; return $UID; } function get_user_meta() { global $META; return $META; }
function wp_login_url( $r ) { return '/wp-login.php?redirect_to=' . rawurlencode( $r ); } function wp_salt() { return 'salt'; }
function get_transient( $k ) { global $TRANS; return $TRANS[ $k ] ?? false; } function set_transient( $k, $v ) { global $TRANS; $TRANS[ $k ] = $v; }
function add_query_arg( $a, $b = null ) { if ( ! is_array( $a ) ) { $a = array( $a => $b ); $b = func_get_args()[2] ?? ''; } return $b . ( strpos( $b, '?' ) === false ? '?' : '&' ) . http_build_query( $a ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
class AIWW_Settings { static function get( $k ) { global $SET; return $SET[ $k ] ?? null; } }
class AIWW_App { const QUERY_VAR = 'aiww_view'; static function url( $v = 'overview', $args = array() ) { return '/ai-jobs-tracker/' . $v . '/'; } }
class AIWW_Public { static function period( $p ) { return (string) $p; } }
require AIWW_DIR . 'includes/class-aiww-icons.php';
require AIWW_DIR . 'includes/class-aiww-evidence.php';
require AIWW_DIR . 'includes/class-aiww-titles.php'; require AIWW_DIR . 'includes/class-aiww-employer.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$src = json_decode( file_get_contents( __DIR__ . '/../data/occupations.json' ), true );
$OPT['aiww_occupations'] = $src;
$occ = AIWW_Employer::occupations();
ok( count( $occ ) === count( $src['occupations'] ), 'parses every JSA occupation (' . count( $occ ) . ')' );
ok( 0.26 === $occ['1111']['auto'] && 'Low' === $occ['1111']['auto_band'] && 5.0 === $occ['1111']['skills'] && 13.0 === $occ['1111']['entry'], 'reads scores, skill change and entry-level share' );
ok( array( 0.72, 'High' ) === AIWW_Employer::score( '0.72' ), 'derives the JSA band when the label is missing' );

// Data files: every study points at a real occupation code. Titles are checked in tests/titles.php.
$ev = AIWW_Employer::evidence();
$badev = array();
foreach ( $ev as $s ) {
	foreach ( array( 'id', 'title', 'authors', 'year', 'venue', 'evidence', 'design', 'url', 'finding', 'limits', 'applies' ) as $k ) { if ( empty( $s[ $k ] ) ) { $badev[] = $s['id'] . ':' . $k; } }
	if ( ! in_array( $s['evidence'], array( 'peer_reviewed', 'working_paper', 'report' ), true ) ) { $badev[] = $s['id'] . ': evidence'; }
	foreach ( $s['applies'] as $p ) { if ( '*' !== $p && ! array_filter( array_keys( $occ ), static function ( $c ) use ( $p ) { return 0 === strpos( (string) $c, $p ); } ) ) { $badev[] = $s['id'] . ': ' . $p; } }
	if ( preg_match( '/news|fortune|hcamag/i', $s['url'] ) ) { $badev[] = $s['id'] . ': news source'; }
}
ok( count( $ev ) >= 15 && ! $badev, 'role-evidence.json: ' . count( $ev ) . ' studies, complete, no news sources ' . implode( '; ', $badev ) );

// Matching.
$cases = array(
	'Software Developer' => '2613', 'Senior Software Engineer' => '2613', 'Payroll Officer - Casual (Brisbane)' => '5513', 'Accounts Payable Officer' => '5511',
	'Customer Service Representative' => '5411', 'Registered Nurse' => '2544', 'Solicitor' => '2713', 'Electrician' => '3411', 'HR Business Partner' => '2231',
	'Executive Assistant to the CEO' => '5211', 'Graduate Accountant' => '2211', 'Disability Support Worker' => '4231', 'Primary School Teachers' => '2412',
	'Marketing Coordinator' => '2251', 'Truck Driver' => '7331', 'Platform engineer 2613' => '2613', 'Chefs' => '3513', 'Data Analyst' => '2241',
);
$miss = array();
foreach ( $cases as $t => $c ) { $m = AIWW_Employer::match( $t ); if ( $m['code'] !== $c ) { $miss[] = "$t => {$m['code']}"; } }
ok( ! $miss, 'matches common titles: ' . ( $miss ? implode( '; ', $miss ) : count( $cases ) . ' of ' . count( $cases ) ) );
$m = AIWW_Employer::match( 'Payroll officer', '2211' ); ok( '2211' === $m['code'] && 'code' === $m['how'], 'an ANZSCO code overrides the title' );
$m = AIWW_Employer::match( 'Zorblax wrangler' ); ok( '' === $m['code'] && 'none' === $m['confidence'], 'nonsense is not matched' );
$m = AIWW_Employer::match( 'Hydrogeology specialist' ); ok( '' === $m['code'], 'a shared word is not a match' );
$m = AIWW_Employer::match( 'Case manager' ); $card = AIWW_Employer::role_card( 'Case manager', $m, null, static function ( $t, $c ) { return '?c=' . $c; } );
ok( '' === $m['code'] && false !== strpos( $card, 'used for different jobs' ) && false !== strpos( $card, '?c=2725' ) && false === strpos( $card, 'General Managers' ), 'a case manager is not matched to a manager: the card offers the jobs it could be' );

// Reading.
ok( 'redesign' === AIWW_Employer::pattern( array( 'auto' => 0.55, 'aug' => 0.7 ) ) && 'augment' === AIWW_Employer::pattern( array( 'auto' => 0.3, 'aug' => 0.6 ) ) && 'human' === AIWW_Employer::pattern( array( 'auto' => 0.2, 'aug' => 0.4 ) ), 'patterns follow the 0.5 cut-offs' );
$imp = implode( ' ', AIWW_Employer::implications( $occ['5511'], array( 'base' => '2022-11', 'latest' => '2026-10', 'change' => array( '5511' => -0.3 ) ) ) );
ok( false !== strpos( $imp, '-30%' ) && false !== strpos( $imp, 'not only AI' ), 'job-ads change is shown with its caveat' );
foreach ( $occ as $o ) { foreach ( AIWW_Employer::implications( $o ) as $i ) { if ( preg_match( '/will (lose|be replaced)|job loss probability|% chance/i', $i ) ) { $bad = true; } } }
ok( empty( $bad ), 'no implication predicts job losses' );
$st = AIWW_Employer::studies_for( '2613' );
ok( count( $st['role'] ) >= 4 && 'peer_reviewed' === $st['role'][0]['evidence'] && $st['wide'], 'software developers get role studies, peer-reviewed first, plus economy-wide' );
ok( ! AIWW_Employer::studies_for( '8213' )['role'] && AIWW_Employer::studies_for( '8213' )['wide'], 'occupations without a role study still get economy-wide evidence' );

// Roster parsing.
$p = AIWW_Employer::parse_roster( "\xEF\xBB\xBFName,Job Title,Department,FTE,Email\nJane Smith,Software developer,Tech,1,j@x.au\nBob,Software developer,Tech,1,b@x.au\nAl,Payroll officer,Finance,0.6,a@x.au\n,,,," );
ok( 2 === count( $p['rows'] ) && 2.0 === $p['rows'][0]['count'] && 'Tech' === $p['rows'][0]['team'] && 0.6 === $p['rows'][1]['count'], 'reads role, FTE and team columns and adds up repeats' );
ok( in_array( 'name', $p['ignored'], true ) && in_array( 'email', $p['ignored'], true ) && false === strpos( json_encode( $p['rows'] ), 'Jane' ), 'name and email columns are dropped' );
$p = AIWW_Employer::parse_roster( "Software developer\t12\tTech\nCustomer service officer\t40\tService" );
ok( 2 === count( $p['rows'] ) && 40.0 === $p['rows'][1]['count'], 'reads tab-separated rows with no header' );
$p = AIWW_Employer::parse_roster( "Software developer, 3\nNurse" );
ok( 3.0 === $p['rows'][0]['count'] && 1.0 === $p['rows'][1]['count'], 'headcount defaults to 1' );
$p = AIWW_Employer::parse_roster( str_repeat( "Role x\n", 10 ) . implode( "\n", array_map( static function ( $i ) { return "Role $i"; }, range( 1, 2100 ) ) ) );
ok( AIWW_Employer::ROSTER_MAX === count( $p['rows'] ) && $p['truncated'], 'stops at the row limit and says so' );

// Analysis.
$rows = AIWW_Employer::parse_roster( "role,headcount,team\nSoftware developer,10,Tech\nAccounts payable officer,5,Finance\nCustomer service officer,20,Service\nElectrician,5,Facilities\nZorblax wrangler,3,Tech\nPayroll officer,2,Finance 5513" )['rows'];
$a    = AIWW_Employer::analyse( $rows, array( 'base' => '2022-11', 'latest' => '2026-10', 'change' => array( '5411' => -0.25 ) ) );
ok( 45.0 === $a['headcount'] && 42.0 === $a['matched'] && 1 === count( $a['unmatched'] ), 'counts matched and unmatched headcount' );
$sum = array_sum( $a['patterns'] );
ok( abs( $sum - $a['matched'] ) < 1e-9 && $a['auto'] > 0 && $a['auto'] < 1, 'pattern headcounts add up to matched headcount' );
ok( $a['range'][0] <= $a['patterns']['redesign'] / $a['matched'] && $a['range'][1] >= $a['patterns']['redesign'] / $a['matched'], 'sensitivity range brackets the Redesign share' );
ok( $a['cooling'] && '5411' === $a['cooling'][0]['code'], 'flags roles where job ads cooled' );
ok( isset( $a['occupations']['5411'] ) && 20.0 === $a['occupations']['5411'], 'headcount by occupation' );
$csv = AIWW_Employer::csv( $a );
ok( 7 === count( array_filter( explode( "\n", $csv ) ) ) && false !== strpos( $csv, 'not matched' ), 'CSV has a header, every role and the unmatched ones' );
ok( "'=1+1" === AIWW_Employer::csv_cell( '=1+1' ) && '-0.5' === AIWW_Employer::csv_cell( '-0.5' ), 'CSV cells cannot run as formulas' );
ok( AIWW_Employer::workforce_studies( $a['occupations'] ), 'finds research covering the workforce' );

// Access.
ok( AIWW_Employer::access( 'workforce' ), 'everything is free by default' );
ok( AIWW_Employer::access( 'report' ) && AIWW_Employer::access( 'crosscheck' ), 'the report and cross-check are free while the split is off' );
$SET['employer_access'] = 'members'; ok( AIWW_Employer::access( 'report' ) && AIWW_Employer::access( 'crosscheck' ) && ! AIWW_Employer::split(), 'a site saved as Members before v0.35 stays free after updating' );
$SET['employer_access'] = 'split'; ok( ! AIWW_Employer::access( 'report' ) && ! AIWW_Employer::access( 'crosscheck' ) && AIWW_Employer::access( 'quick' ) && AIWW_Employer::access( 'workforce' ) && AIWW_Employer::access( 'planner' ), 'the split holds back only the report and the cross-check' );
$UID = 5; $META = date( 'Y-m-d' ); ok( AIWW_Employer::access( 'report' ) && AIWW_Employer::offer()['report'] && '' === AIWW_Employer::offer()['ended'], 'a plan works up to and including its last day' );
$META = date( 'Y-m-d', time() - 86400 ); ok( ! AIWW_Employer::access( 'report' ) && '' !== AIWW_Employer::offer()['ended'], 'and stops the day after, saying when it ended' ); $UID = 0; $META = '';
$CAN = true; ok( AIWW_Employer::access( 'report' ), 'admins always have access' ); $CAN = false; $SET['employer_access'] = 'free';
ok( 2 === count( AIWW_Employer::plans() ) && 'A$490–990' === AIWW_Employer::plans()[1]['price'], 'reads plans from settings' );

// Pages.
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'id="aiww-roles"' ) && false !== strpos( $html, 'WorkWatch Pro' ) && false !== strpos( $html, 'Preview' ), 'quick check page renders with the product band' );
$_GET = array( 'aiww_roles' => "Software developer\nPayroll officer, Zorblax wrangler" );
$html = AIWW_Employer::view();
ok( 2 === substr_count( $html, 'Fair Work obligations apply' ), 'each matched role card carries the Fair Work notice' );
ok( 3 === substr_count( $html, 'aiww-emp-card' ) && false !== strpos( $html, 'Effects of Generative AI on High-Skilled Work' ) && false !== strpos( $html, 'We could not tell which occupation' ), 'quick check shows a card per role with its research' );
$_GET = array( 'aiww_roles' => 'a,b,c,d,e,f,g' ); $html = AIWW_Employer::view(); ok( false !== strpos( $html, 'Only the first 5' ), 'quick check stops at five roles' );
$_GET = array( 'aiww_roles' => '<script>alert(1)</script>Nurse' ); $html = AIWW_Employer::view(); ok( false === strpos( $html, '<script>alert' ), 'escapes what visitors type' );
$TRANS = array(); for ( $i = 0; $i < AIWW_Employer::QUICK_PER_DAY; $i++ ) { AIWW_Employer::limited( 'quick', AIWW_Employer::QUICK_PER_DAY ); }
$_GET = array( 'aiww_roles' => 'Nurse' ); ok( false !== strpos( AIWW_Employer::view(), 'limit of free checks' ), 'daily limit per visitor' ); $TRANS = array();
$_GET = array( 'aiww_tab' => 'workforce' ); $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array( 'aiww_roster_go' => 1, 'aiww_roster' => "role,headcount,team,name\nSoftware developer,10,Tech,Ann\nCustomer service officer,20,Service,Bo\nElectrician,4,Facilities,Cy" );
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'Your workforce at a glance' ) && false !== strpos( $html, 'data:text/csv' ) && false !== strpos( $html, 'Print or save as PDF' ) && 2 === substr_count( $html, 'class="aiww-emp-meter ' ) && false !== strpos( $html, 'Every role' ), 'workforce report renders the automation and augmentation split, every role, CSV and print' );
ok( ! preg_match( '/By team|Roles to redesign first|Protect the junior pipeline|Training priorities|Research that applies|Role by role/', $html ) && false !== strpos( $html, 'Open these roles in the Detailed workplace planner' ), 'workforce report stays basic and points to the planner for detail' );
ok( false !== strpos( $html, 'Fair Work obligations apply' ), 'workforce report carries the Fair Work notice' );
ok( false === strpos( $html, 'Ann' ) && false !== strpos( $html, 'Columns ignored and not read: name' ), 'names never reach the page' );
// Printed report (PDF): cover, chart, page furniture and tables.
$gen = strpos( $html, '@page{' ); $cov = strpos( $html, '@page cover' );
ok( false !== $gen && $cov > $gen, 'print rules: the cover page rule follows the general one, or Chrome ignores it' );
ok( 1 === substr_count( $html, 'class="r-hero"' ) && false !== strpos( $html, '<h1>Quick workforce analysis</h1>' ) && false !== strpos( $html, 'r-split' ), 'workforce PDF has one cover, named after the tool' );
$_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = array( 'aiww_roles' => 'Software developer, <b>x</b>' ); $q = AIWW_Employer::view();
ok( 1 === substr_count( $q, 'class="r-hero"' ) && false !== strpos( $q, 'Role exposure check' ) && false === strpos( $q, '<b>x</b>' ), 'role check PDF has one cover and stays escaped' );
$_GET = array(); ok( false === strpos( AIWW_Employer::view(), 'class="r-hero"' ), 'no cover before anything has been checked' );
$_GET = array( 'aiww_tab' => 'workforce' ); $_SERVER['REQUEST_METHOD'] = 'POST';
$SET['employer_access'] = 'split'; $SET['employer_checkout_url'] = 'https://buy.example/x';
$html = AIWW_Employer::view(); ok( false !== strpos( $html, 'Your workforce at a glance' ) && false !== strpos( $html, 'data:text/csv' ), 'with the split on, the quick workforce analysis is still free' );
ok( strpos( $html, 'come with the Diagnostic (A$490–990)' ) < strpos( $html, 'id="aiww-pro-tool"' ) && false !== strpos( $html, 'come with the Diagnostic' ), 'the price is stated above the tool, before anyone starts' );
ok( false !== strpos( $html, 'aiww-emp-incl' ) && false !== strpos( $html, 'href="https://buy.example/x">Get the Diagnostic' ) && false !== strpos( $html, 'See a finished example' ), 'the free and paid list, checkout and example are on the page without ticking Show plans' );
$SET['employer_checkout_url'] = ''; ok( false !== strpos( AIWW_Employer::view(), 'It is not on sale yet.' ), 'with no checkout or contact link it says it is not on sale yet' );
$SET['employer_access'] = 'free'; $SET['employer_show_pricing'] = 1; $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = $_GET = array();
ok( false !== strpos( AIWW_Employer::view(), 'free while the employer tools are in preview' ), 'pricing can be shown while still free' );

// The occupation picker: partial coverage is said first, and the list never has to be entered again.
if ( ! defined( 'AIWW_URL' ) ) { define( 'AIWW_URL', '/p/' ); define( 'AIWW_VERSION', 't' ); }
$SET['employer_show_pricing'] = 0; $_GET = array( 'aiww_tab' => 'workforce' ); $_SERVER['REQUEST_METHOD'] = 'POST'; $TRANS = array();
$list  = "role,headcount,team\nPayroll officer,3,Finance\nSupport worker,6,\"Care, north\"\nSupport worker,2,South\nZorblax wrangler,3,Ops\nPlaceholder,1,Ops,0000";
$_POST = array( 'aiww_roster_go' => 1, 'aiww_roster' => $list );
$html  = AIWW_Employer::view();
ok( strpos( $html, 'These results cover 3 of your 15 people (20%).' ) < strpos( $html, 'Matched people only: 3 of 15' ) && false !== strpos( $html, 'This is not an assessment of your whole organisation. 12 people with 3 job titles are not matched' ) && false === strpos( $html, 'Your workforce at a glance' ), 'partial coverage comes first and renames the results' );
ok( false !== strpos( $html, 'Not assessed 80%' ) && false !== strpos( $html, 'class="is-none" style="width:80%"' ) && false !== strpos( $html, 'class="r-partial"' ), 'people not matched take up their share of the chart, and the PDF says so' );
ok( 3 === preg_match_all( '#name="aiww_t\[\d+\]" value="(Support worker|Zorblax wrangler|Placeholder)"#', $html ) && false !== strpos( $html, '8 people · Care, north, South' ), 'one choice for each title, whatever the team' );
preg_match( '#<textarea name="aiww_roster" hidden[^>]*>(.*?)</textarea>#s', $html, $m ); $back = htmlspecialchars_decode( $m[1] );
ok( array_column( AIWW_Employer::parse_roster( $back )['rows'], 'count' ) === array( 3.0, 6.0, 2.0, 3.0, 1.0 ) && 2 === substr_count( $html, esc_textarea( $back ) . '</textarea>' ), 'the list goes back with the form, and stays in the box' );
$_POST = array( 'aiww_roster_go' => 1, 'aiww_fix' => '1', 'aiww_roster' => $back, 'aiww_t' => array( 'Support worker', 'Zorblax wrangler', 'Placeholder' ), 'aiww_pick' => array( '4231', '0000' ), 'aiww_find' => array( '', '', 'qwerty' ) );
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'Updated: 2 job titles changed. We could not find one occupation for: qwerty.' ) && false !== strpos( $html, 'These results cover 11 of your 15 people (73%).' ), 'a pick covers every row with that title, and text that fits nothing is reported' );
ok( false !== strpos( $html, 'You left this out.' ) && false !== strpos( $html, 'Match 1 more job title<' ), 'a title left out is not asked about again, but still counts as not covered' );
$rows = AIWW_Employer::parse_roster( $back )['rows'];
$p    = AIWW_Employer::apply_picks( $rows, array( 'aiww_t' => array( 'PAYROLL OFFICER', 'Support worker', 'Zorblax wrangler', array( 'x' ) ), 'aiww_pick' => array( '9999', '4231', 'x' ), 'aiww_find' => array( '', 'accounts officer', '2613' ) ) );
ok( array( '', '5511', '5511', '2613', '' ) === array_column( $p['rows'], 'code' ) && 2 === $p['changed'], 'typed text wins when it names one occupation, and unknown codes are ignored' );
$a = AIWW_Employer::analyse( AIWW_Employer::parse_roster( "role,headcount,anzsco\nPayroll officer,999\nZorblax,1" )['rows'] ); $r = new ReflectionMethod( 'AIWW_Employer', 'coverage_head' ); $r->setAccessible( true );
ok( false !== strpos( $r->invoke( null, $a ), 'over 99%' ), 'almost everyone is never shown as 100%' );
$_POST = array( 'aiww_roster_go' => 1, 'aiww_roster' => "role,headcount\nPayroll officer,3" ); $html = AIWW_Employer::view();
ok( false !== strpos( $html, 'These results cover everyone on your list: 3 people.' ) && false === strpos( $html, 'aiww-fix-open' ) && false !== strpos( $html, 'id="aiww-fix-done"' ), 'with everyone matched it says so, and matches can still be changed' );
$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = array(); $_GET = array( 'aiww_roles' => "Support worker\nPayroll officer" ); $html = rawurldecode( rawurldecode( AIWW_Employer::view() ) );
ok( false !== strpos( $html, "Support worker 4231\nPayroll officer" ), 'picking in the quick role check keeps the other titles' ); $_GET = array();

// The link to the research tracker: verdicts drive the wording.
class AIWW_Panel { static $h = array(); static function questions() { return array( 'hypotheses' => self::$h ); } }
$real = json_decode( file_get_contents( __DIR__ . '/../data/hypotheses.json' ), true )['hypotheses'];
$with = static function ( array $v ) use ( $real ) { foreach ( $real as &$h ) { if ( isset( $v[ $h['id'] ] ) ) { $h['result']['verdict'] = $v[ $h['id'] ]; } } return $real; };
$SET['employer_show_pricing'] = 0; $_GET = array( 'aiww_roles' => 'Payroll officer' );
ok( '' === AIWW_Evidence::panel() && '' === AIWW_Evidence::line( 'H4' ), 'nothing is claimed before the test results have loaded' );
AIWW_Panel::$h = $real; $html = AIWW_Employer::view();
ok( array( 'H1', 'H2', 'H4', 'H5', 'H8' ) === array_keys( AIWW_Evidence::tests() ) && false !== strpos( $html, 'What our own Australian tests show so far' ), 'role check shows the tracker\'s own tests, H8 included' );
ok( false !== strpos( $html, 'Our own Australian test of job ads is inconclusive.' ) && false === strpos( $html, 'slows before employment falls' ), 'hiring advice says the Australian test is inconclusive' );
AIWW_Panel::$h = $with( array( 'H4' => 'supported' ) ); $t = AIWW_Evidence::tests()['H4'];
ok( 'unproven' === $t['verdict'] && false !== strpos( $t['means'], 'Not established' ) && false !== strpos( AIWW_Evidence::line( 'H4' ), 'inconclusive' ), 'a Supported result is held back while the placebo check (H6) has not passed' );
AIWW_Panel::$h = $with( array( 'H4' => 'supported', 'H6' => 'rejected' ) );
ok( 'supported' === AIWW_Evidence::tests()['H4']['verdict'] && false !== strpos( AIWW_Employer::view(), 'Our own Australian test of job ads supports this.' ), 'when a verdict changes, the advice changes with it' );
$b = AIWW_Evidence::benchmarks(); $find = array_column( AIWW_Employer::evidence(), 'finding', 'id' ); $d = AIWW_Employer::benchmark_data(); $bad = array();
foreach ( array_merge( array( $d['time_saved'] ), $d['output_gain'] ) as $x ) { if ( false === strpos( $find[ $x['study'] ] ?? '', 'about ' . $x['pct'] . '%' ) ) { $bad[] = $x['study']; } }
ok( ! $bad && 3.0 === $b['time']['pct'] && 2 === count( $b['gain'] ), 'every benchmark figure appears in the finding of the study it cites ' . implode( ', ', $bad ) );
exit( $f ? 1 : 0 );
