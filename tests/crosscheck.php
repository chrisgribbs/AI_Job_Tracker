<?php
/**
 * Multi-AI cross-check: facts, code checks, prompts and schemas, the four
 * passes with a fake model, sign-up checks, tokens, settings and the panel,
 * with WordPress stubbed. Run: php tests/crosscheck.php
 */
define( 'ABSPATH', '/' );
define( 'AIWW_DIR', __DIR__ . '/../plugin/ai-workwatch/' );
define( 'AIWW_URL', '/wp-content/plugins/ai-workwatch/' );
define( 'AIWW_VERSION', 'test' );
define( 'DAY_IN_SECONDS', 86400 );
$OPT = array( 'permalink_structure' => '/%postname%/' );
$SET = array( 'employer_access' => 'free', 'employer_brand' => '', 'crosscheck_access' => 'everyone', 'crosscheck_daily_budget' => 5, 'crosscheck_runs_per_person' => 1, 'crosscheck_per_day' => 3, 'crosscheck_model_draft' => '', 'crosscheck_model_review1' => '', 'crosscheck_model_review2' => '', 'crosscheck_model_final' => '', 'crosscheck_contact_name' => 'Chris Gribble' );
$CAN = false; $TRANS = array(); $CONNECTED = true;
function __( $s ) { return $s; } function esc_html__( $s ) { return htmlspecialchars( $s ); } function _n( $a, $b, $n ) { return 1 == $n ? $a : $b; }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); } function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); } function wp_unslash( $s ) { return $s; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; } function update_option( $k, $v ) { global $OPT; $OPT[ $k ] = $v; return true; } function add_option( $k, $v = '' ) { global $OPT; if ( isset( $OPT[ $k ] ) ) { return false; } $OPT[ $k ] = $v; return true; } function delete_option( $k ) { global $OPT; unset( $OPT[ $k ] ); return true; } function apply_filters( $h, $v ) { return $v; } function add_action() {}
function current_user_can() { global $CAN; return $CAN; } function get_current_user_id() { return 0; } function get_user_meta() { return ''; } function wp_salt() { return 'salt'; }
function get_transient( $k ) { global $TRANS; return $TRANS[ $k ] ?? false; } function set_transient( $k, $v ) { global $TRANS; $TRANS[ $k ] = $v; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); } function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_generate_password( $n ) { return substr( str_repeat( 'abc123xyz', 4 ), 0, $n ); }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
class WP_Error { public $c; public $m; public $d; function __construct( $c, $m, $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } function get_error_code() { return $this->c; } }
class AIWW_Settings { static function get( $k ) { global $SET; return $SET[ $k ] ?? null; } }
class AIWW_App { const QUERY_VAR = 'aiww_view'; static function url( $v = 'overview', $a = array() ) { return '/ai-jobs-tracker/' . $v . '/'; } }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); } function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function add_query_arg( $a, $b = null ) { if ( ! is_array( $a ) ) { $a = array( $a => $b ); $b = func_get_args()[2] ?? ''; } return $b . ( strpos( $b, '?' ) === false ? '?' : '&' ) . http_build_query( $a ); }
function wp_login_url( $r ) { return '/wp-login.php'; } function is_user_logged_in() { return false; }
class AIWW_OpenRouter { static function connected() { global $CONNECTED; return $CONNECTED; } }
require AIWW_DIR . 'includes/class-aiww-icons.php';
require AIWW_DIR . 'includes/class-aiww-evidence.php';
require AIWW_DIR . 'includes/class-aiww-titles.php'; require AIWW_DIR . 'includes/class-aiww-employer.php';
require AIWW_DIR . 'includes/class-aiww-crosscheck.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$OPT['aiww_occupations'] = json_decode( file_get_contents( __DIR__ . '/../data/occupations.json' ), true );
$ads   = array( 'base' => '2022-11', 'latest' => '2026-10', 'change' => array( '5411' => -0.25 ) );
$rows  = AIWW_Employer::parse_roster( "role,headcount,team\nSenior platform wizard 2613,10,Skunkworks\nAccounts payable officer,5,Finance\nCustomer service officer,20,Service\nElectrician,5,Facilities\nZorblax wrangler,3,Tech" )['rows'];
$a     = AIWW_Employer::analyse( $rows, $ads );
$facts = AIWW_CrossCheck::facts_from_workforce( $a, $ads );
$fj    = json_encode( $facts );

// Facts.
ok( count( $facts ) > 15 && count( $facts ) <= AIWW_CrossCheck::MAX_FACTS, 'builds a facts packet (' . count( $facts ) . ' facts)' );
ok( 'F1' === $facts[0]['id'] && '43' === $facts[0]['value'], 'facts are numbered and carry the computed figures' );
ok( false === stripos( $fj, 'wizard' ) && false === stripos( $fj, 'Zorblax' ) && false === stripos( $fj, 'Skunkworks' ) && false === stripos( $fj, 'Facilities' ), 'no employer role title or team name reaches the facts' );
ok( false !== strpos( $fj, 'ANZSCO 5411' ) && false !== strpos( $fj, '-25% from' ), 'official occupation names and job-ad change are included' );
ok( (bool) array_filter( $facts, static function ( $x ) { return 'research' === $x['group']; } ) && (bool) array_filter( $facts, static function ( $x ) { return 'definitions' === $x['group']; } ), 'research and definitions are included' );
ok( AIWW_CrossCheck::sign( $fj ) === AIWW_CrossCheck::sign( $fj ) && AIWW_CrossCheck::sign( $fj ) !== AIWW_CrossCheck::sign( $fj . ' ' ), 'facts are signed so the endpoint only takes this site\'s figures' );

ok( (bool) preg_match( '/\[[a-z0-9-]+\] /', implode( ' ', array_column( array_filter( $facts, static function ( $x ) { return 'research' === $x['group']; } ), 'label' ) ) ), 'research facts carry their evidence id' );

// Numbers.
ok( array( '1234', '42', '0.62', '-15', '2022' ) === AIWW_CrossCheck::numbers( 'About 1,234 people, 42% of staff, 0.62 exposure, −15% ads since 2022.' ), 'reads numbers from text' );
$date = static function ( $t ) { return AIWW_CrossCheck::verify( array( array( 'id' => 'C1', 'kind' => 'caveat', 'text' => $t, 'sources' => array() ) ), array() )['claims'][0]['ok']; };
ok( $date( 'Freelance posts fell after ChatGPT\'s release on 30 November 2022.' ), 'ChatGPT\'s release date needs no source' );
ok( ! $date( 'Posts fell from 30 November 2022.' ) && ! $date( 'Posts fell 21% after ChatGPT\'s release on 30 November 2022.' ), 'other dates and figures still do' );
ok( AIWW_CrossCheck::number_in( '0.6', array( '0.62' ) ) && AIWW_CrossCheck::number_in( '42', array( '42' ) ) && ! AIWW_CrossCheck::number_in( '43', array( '42' ) ) && ! AIWW_CrossCheck::number_in( '0.62', array( '0.6' ) ), 'a number may be rounded from a fact, never made more precise or changed' );

// Code check.
$fx = array(
	array( 'id' => 'F1', 'group' => 'w', 'label' => 'People in the list', 'value' => '43' ),
	array( 'id' => 'F2', 'group' => 'p', 'label' => 'Share in Redesign', 'value' => '47% (20 people)' ),
);
$v = AIWW_CrossCheck::verify( array(
	array( 'id' => 'C1', 'kind' => 'finding', 'text' => 'Of the 43 people, 47% are in Redesign roles.', 'sources' => array( 'F1', 'F2' ) ),
	array( 'id' => 'C2', 'kind' => 'finding', 'text' => 'About 52% are in Redesign roles.', 'sources' => array( 'F2' ) ),
	array( 'id' => 'C3', 'kind' => 'finding', 'text' => 'Most roles are exposed.', 'sources' => array( 'F9' ) ),
	array( 'id' => 'C4', 'kind' => 'implication', 'text' => 'Hiring will slow.', 'sources' => array() ),
	array( 'id' => 'C5', 'kind' => 'implication', 'text' => 'These jobs will be replaced by AI.', 'sources' => array( 'F2' ) ),
	array( 'id' => 'C6', 'kind' => 'caveat', 'text' => 'Exposure is potential, not a prediction of job losses, and changes are subject to the Fair Work Act 2009.', 'sources' => array() ),
), $fx );
$ok = array_column( $v['claims'], 'ok', 'id' );
ok( $ok['C1'] && $ok['C6'], 'claims that match their figures pass' );
ok( ! $ok['C2'] && 'numbers' === $v['claims'][1]['issues'][0]['dimension'], 'a wrong number fails' );
ok( ! $ok['C3'] && 'sources' === $v['claims'][2]['issues'][0]['dimension'], 'a citation to a figure that does not exist fails' );
ok( ! $ok['C4'], 'a finding with no source fails' );
ok( ! $ok['C5'] && 'overreach' === $v['claims'][4]['issues'][0]['dimension'], 'job-loss wording fails as overreach' );
ok( $v['caveat'] && 0 === $v['dims']['caveats'] && 4 === $v['failed'], 'finds the caveat and counts failures' );
ok( 1 === AIWW_CrossCheck::verify( array( array( 'id' => 'C1', 'kind' => 'finding', 'text' => '43 people.', 'sources' => array( 'F1' ) ) ), $fx )['dims']['caveats'], 'a missing caveat is counted' );
$bad = 0;
foreach ( array( 'Staff will be cut.', 'There is a 60% probability of job loss.', 'You could cut headcount in finance.', '40% of your staff could be replaced by AI.', 'Job losses are inevitable.' ) as $t ) {
	$bad += AIWW_CrossCheck::verify( array( array( 'id' => 'X', 'kind' => 'caveat', 'text' => $t, 'sources' => array() ) ), $fx )['dims']['overreach'] ? 0 : 1;
}
ok( 0 === $bad, 'catches every overreach phrasing tested' );
ok( 0 === AIWW_CrossCheck::verify( array( array( 'id' => 'X', 'kind' => 'implication', 'text' => 'AI could potentially assist with drafting and checking in these roles.', 'sources' => array( 'F2' ) ) ), $fx )['dims']['overreach'], 'careful wording is not flagged' );
// False failures seen in live runs, now fixed.
$fx2 = array_merge( $fx, array( array( 'id' => 'F3', 'group' => 'o', 'label' => 'Developers (ANZSCO 2613)', 'value' => 'automation 0.63 (Medium); online job ads: no trend data' ), array( 'id' => 'F4', 'group' => 'r', 'label' => '[peng-2023] Study', 'value' => 'Finished 55.8% faster.' ) ) );
$v2 = AIWW_CrossCheck::verify( array(
	array( 'id' => 'P1', 'kind' => 'finding', 'text' => 'About 63% of tasks could potentially be automated.', 'sources' => array( 'F3' ) ),
	array( 'id' => 'P2', 'kind' => 'implication', 'text' => 'AI could help with certain tasks.', 'sources' => array( 'F3' ) ),
	array( 'id' => 'P3', 'kind' => 'caveat', 'text' => 'This does not mean these roles will be replaced by AI.', 'sources' => array() ),
	array( 'id' => 'P4', 'kind' => 'finding', 'text' => 'One trial found a task done 55.8% faster.', 'sources' => array( 'F3' ) ),
	array( 'id' => 'P5', 'kind' => 'finding', 'text' => 'Job ads for developers fell 25%.', 'sources' => array( 'F3' ) ),
	array( 'id' => 'P6', 'kind' => 'finding', 'text' => 'Exposure of 63 means most work is automated.', 'sources' => array( 'F3' ) ),
), $fx2 );
$o2 = array_column( $v2['claims'], 'ok', 'id' );
ok( ! $o2['P1'], 'an exposure score written as a percentage of tasks (0.63 as 63%) fails: it is a rating, not a share' );
ok( $o2['P2'] && $o2['P3'], '"certain tasks" and negated phrases ("does not mean ... will be replaced") are not overreach' );
ok( $o2['P4'] && array( 'F4' ) === $v2['claims'][3]['added'] && $v2['claims'][3]['repairs'], 'a real figure cited from the wrong fact is repaired by code and says so, not failed' );
ok( ! $o2['P5'] && ! $o2['P6'], 'a number in no figure still fails, and 63 without % is not taken for 0.63' );

// Prompts and schemas.
function strict_ok( $s, &$why, $path = '$' ) {
	if ( 'object' === ( $s['type'] ?? '' ) ) {
		if ( false !== ( $s['additionalProperties'] ?? null ) ) { $why = "$path additionalProperties"; return false; }
		$keys = array_keys( $s['properties'] ); sort( $keys ); $req = $s['required']; sort( $req );
		if ( $keys !== $req ) { $why = "$path required"; return false; }
		foreach ( $s['properties'] as $k => $p ) { if ( ! strict_ok( $p, $why, "$path.$k" ) ) { return false; } }
	}
	if ( 'array' === ( $s['type'] ?? '' ) ) { return strict_ok( $s['items'], $why, $path . '[]' ); }
	return true;
}
$run = AIWW_CrossCheck::new_run( $facts );
ok( 4 === count( $run['stages'] ) && array( 'anthropic/claude-sonnet-5.5', 'openai/gpt-6.2-sol', 'google/gemini-4-neon', 'anthropic/claude-sonnet-5.5' ) === array_column( $run['stages'], 'model' ), 'four passes: Claude, ChatGPT, Gemini, then Claude again' );
ok( array( 'Claude', 'ChatGPT', 'Gemini' ) === array( AIWW_CrossCheck::vendor( 'anthropic/x' ), AIWW_CrossCheck::vendor( 'openai/x' ), AIWW_CrossCheck::vendor( 'google/x' ) ), 'names the models the way readers know them' );
$SET['crosscheck_model_final'] = 'anthropic/claude-opus-5.5';
ok( 'anthropic/claude-opus-5.5' === AIWW_CrossCheck::stages()['final']['model'], 'the final model can differ from the drafting model' );
$SET['crosscheck_model_final'] = '';
$why = '';
$allstrict = true;
foreach ( array_keys( AIWW_CrossCheck::stages() ) as $k ) {
	list( $sys, $usr, $schema ) = AIWW_CrossCheck::prompt( $k, $run );
	$allstrict = $allstrict && strict_ok( $schema, $why, $k );
	if ( false !== stripos( $sys . $usr, 'Zorblax' ) || false !== stripos( $sys . $usr, 'Skunkworks' ) ) { $allstrict = false; $why = 'leaks a role title'; }
}
list( $sys ) = AIWW_CrossCheck::prompt( 'review2', $run );
ok( false !== strpos( $sys, 'agreeing with a claim is not evidence' ) && false !== strpos( $sys, 'Unknown is unknown' ), 'every pass is told model agreement is not evidence and unknown is not zero' );
ok( $allstrict, 'every pass has a strict JSON schema and no employer entries in its prompt ' . $why );

// The four passes, with a fake model.
$calls = array();
$fake  = static function ( $model, $sys, $usr, $schema ) use ( &$calls ) {
	$calls[] = array( $model, $sys, $usr );
	$n = count( $calls );
	$claims = array(
		array( 'id' => 'C1', 'kind' => 'finding', 'text' => 'The list covers 43 people.', 'sources' => array( 'F1' ) ),
		array( 'id' => 'C2', 'kind' => 'finding', 'text' => 'About 99% are in Redesign roles.', 'sources' => array( 'F7' ) ),
	);
	if ( 1 === $n ) { return array( 'data' => array( 'claims' => $claims ), 'model' => $model, 'cost' => 0.01 ); }
	$review = array( 'checks' => array( array( 'claim_id' => 'C2', 'verdict' => 'wrong_number', 'issues' => array( array( 'dimension' => 'numbers', 'note' => 'F7 does not say 99%.' ) ) ) ), 'assumptions' => array( array( 'claim_id' => 'C1', 'assumption' => 'All roles were matched', 'status' => 'not_supported', 'test' => 'F4 shows 3 unmatched.' ) ), 'missing' => array( array( 'fact_id' => 'F4', 'why' => 'Coverage gap.' ) ), 'recommendations' => array( 'Fix C2.' ), 'claims' => $claims );
	if ( $n < 4 ) { return array( 'data' => $review, 'model' => $model, 'cost' => 0.02 ); }
	$claims[] = array( 'id' => 'C3', 'kind' => 'caveat', 'text' => 'Exposure is potential, not a prediction of job losses.', 'sources' => array() );
	return array( 'data' => array( 'claims' => $claims, 'resolutions' => array( array( 'claim_id' => 'C2', 'issue' => 'Wrong number', 'action' => 'kept', 'reason' => 'x' ) ), 'summary' => 'Moderate.', 'extra' => '<script>' ), 'model' => $model, 'cost' => 0.03 );
};
for ( $i = 0; $i < 4; $i++ ) { $run = AIWW_CrossCheck::advance( $run, $fake ); }
ok( 4 === count( $calls ) && null === AIWW_CrossCheck::next_stage( $run ), 'runs the four passes one at a time' );
ok( false !== strpos( $calls[1][2], 'CODE CHECK' ) && false !== strpos( $calls[1][2], 'C2: FAILED' ), 'the code check of each pass goes to the next pass' );
ok( false !== strpos( $calls[2][2], "PREVIOUS CHECKER'S FINDINGS" ) && false !== strpos( $calls[2][2], 'F7 does not say 99%' ), 'the third pass sees and checks the second pass\'s findings' );
ok( false !== strpos( $calls[3][2], "CHECKERS' FINDINGS" ) && false !== strpos( $calls[3][2], 'review2' ), 'the final pass sees both checkers' );
ok( false !== strpos( $calls[1][0], 'openai' ) && false !== strpos( $calls[2][0], 'google' ) && false !== strpos( $calls[3][0], 'anthropic' ), 'each pass goes to its own model' );
$rr = AIWW_CrossCheck::advance( AIWW_CrossCheck::new_run( $facts ), static function () { return array( 'data' => array( 'claims' => array( array( 'id' => 'C1', 'kind' => 'finding', 'text' => 'The list covers 43 people.', 'sources' => array( 'F3' ) ) ) ), 'model' => 'x', 'cost' => 0 ); } );
ok( in_array( 'F1', $rr['stages']['draft']['output']['claims'][0]['sources'], true ) && $rr['stages']['draft']['verify']['claims'][0]['ok'], 'sources added by code are kept on the claim for later passes' );
$fin = $run['final'];
ok( 2 === count( $fin['claims'] ) && 1 === count( $fin['blocked'] ) && 'C2' === $fin['blocked'][0]['id'], 'the final commentary blocks the claim the code check failed' );
ok( $fin['caveat'] && 2 === $fin['issues'] && abs( $fin['cost'] - 0.08 ) < 1e-9, 'totals issues and cost' );
ok( ! isset( $run['stages']['final']['output']['extra'] ), 'drops anything outside the expected answer shape' );
$pub = AIWW_CrossCheck::public_run( $run );
ok( 'Gemini' === $pub['stages']['review2']['vendor'] && false === strpos( json_encode( $pub ), 'Rules that apply' ), 'the page gets results, not prompts' );
$t = AIWW_CrossCheck::tally( $run );
ok( 1 === $t['done'] && 2 === $t['published'] && 1 === $t['blocked'] && 2 === $t['ai_issues'] && $t['code_fails'] >= 4, 'tallies what the checks caught for the admin page' );
$run2 = AIWW_CrossCheck::advance( AIWW_CrossCheck::new_run( $facts ), static function () { return new WP_Error( 'x', 'timed out', array( 'cost' => 0.001 ) ); } );
ok( 'failed' === $run2['stages']['draft']['status'] && null === AIWW_CrossCheck::next_stage( $run2 ) && null === $run2['final'], 'a failed pass stops the run with nothing marked final' );
ok( 1 === AIWW_CrossCheck::tally( $run2, $t )['failed'], 'counts runs that stopped early' );

// Sign-up.
$g = AIWW_CrossCheck::validate_signup( array( 'first_name' => ' Sam ', 'last_name' => 'Lee', 'email' => 'Sam@Example.org ', 'organisation' => '<b>Acme</b>' ) );
ok( is_array( $g ) && 'sam@example.org' === $g['email'] && 'Acme' === $g['organisation'] && 0 === $g['contact_ok'], 'cleans sign-up details; contact is off unless ticked' );
ok( 1 === AIWW_CrossCheck::validate_signup( array( 'first_name' => 'a', 'last_name' => 'b', 'email' => 'a@b.co', 'organisation' => 'c', 'contact_ok' => '1' ) )['contact_ok'], 'records a ticked contact box' );
ok( is_wp_error( AIWW_CrossCheck::validate_signup( array( 'first_name' => 'a', 'last_name' => 'b', 'email' => 'nope', 'organisation' => 'c' ) ) ) && is_wp_error( AIWW_CrossCheck::validate_signup( array( 'first_name' => 'a', 'last_name' => '', 'email' => 'a@b.co', 'organisation' => 'c' ) ) ), 'needs every field and a valid email' );
$tk = AIWW_CrossCheck::token( 42 );
ok( 42 === AIWW_CrossCheck::token_id( $tk ) && 0 === AIWW_CrossCheck::token_id( '43' . substr( $tk, 2 ) ) && 0 === AIWW_CrossCheck::token_id( 'x' ), 'sign-up tokens cannot be forged' );
ok( 1 === AIWW_CrossCheck::runs_left( array( 'runs' => 0 ) ) && 0 === AIWW_CrossCheck::runs_left( array( 'runs' => 1 ) ), 'one run per person' );
$CAN = true; ok( 99 === AIWW_CrossCheck::runs_left( array( 'runs' => 5 ) ), 'admins are not limited' ); $CAN = false;

// Access and settings.
ok( AIWW_CrossCheck::allowed(), 'everyone can run it by default' );
$SET['crosscheck_access'] = 'admins'; ok( ! AIWW_CrossCheck::allowed() && false !== strpos( AIWW_CrossCheck::unavailable(), 'administrators' ), 'admins-only mode' );
$SET['crosscheck_access'] = 'members'; ok( ! AIWW_CrossCheck::allowed(), 'members mode needs a plan' );
$SET['crosscheck_access'] = 'everyone'; $SET['employer_access'] = 'split'; ok( ! AIWW_CrossCheck::allowed() && false !== strpos( AIWW_CrossCheck::unavailable(), 'comes with the Workforce Diagnostic (A$750 one-off)' ), 'with the free and paid split on, "everyone" needs a plan too and is told the price' ); $SET['employer_access'] = 'free';
$SET['crosscheck_access'] = 'everyone';
$cs = AIWW_CrossCheck::clean_settings( array( 'crosscheck_access' => 'hack', 'crosscheck_daily_budget' => '5.555', 'crosscheck_runs_per_person' => '0', 'crosscheck_model_draft' => 'anthropic/claude-sonnet-5.5', 'crosscheck_model_review1' => 'bad model id', 'crosscheck_contact_name' => '<i>Chris</i>' ) );
ok( 'everyone' === $cs['crosscheck_access'] && 5.56 === $cs['crosscheck_daily_budget'] && 1 === $cs['crosscheck_runs_per_person'] && 'anthropic/claude-sonnet-5.5' === $cs['crosscheck_model_draft'] && '' === $cs['crosscheck_model_review1'] && 'Chris' === $cs['crosscheck_contact_name'], 'cleans admin settings' );

// Panel.
$html = AIWW_CrossCheck::panel( $facts );
ok( 4 === substr_count( $html, 'class="aiww-cc-stage"' ) && false !== strpos( $html, 'Numbers match the report' ) && false !== strpos( $html, 'No underreach' ), 'panel lays out the four passes and what each checks' );
ok( false !== strpos( $html, 'name="first_name"' ) && false !== strpos( $html, 'name="organisation"' ) && preg_match( '/<input type="checkbox" name="contact_ok" value="1">/', $html ) && ! preg_match( '/<input[^>]*\schecked/', $html ), 'visitors sign up first, and the contact box is not ticked' );
ok( false !== strpos( $html, 'Experimental decision-support tool: indicative results only.' ) && false !== strpos( $html, 'AI exposure does not establish actual automation' ), 'the addendum section 12 caveat sits beside the cross-check' );
ok( false !== strpos( $html, 'Agreement between the AI models is not proof' ) || false !== strpos( html_entity_decode( $html ), 'Agreement between the AI models is not proof' ), 'the page says model agreement is not proof' );
ok( false !== strpos( $html, 'Chris Gribble to contact me' ) && false !== strpos( $html, 'never sent to the AI models' ), 'the sign-up names who may contact them and says where details go' );
ok( false !== strpos( $html, 'data-sig="' . AIWW_CrossCheck::sign( json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"' ), 'panel carries the signed facts' );
$CAN = true; $html = AIWW_CrossCheck::panel( $facts ); ok( false === strpos( $html, 'name="first_name"' ) && false !== strpos( $html, 'aiww-cc-go' ), 'admins skip the sign-up' ); $CAN = false;
$CONNECTED = false; ok( false !== strpos( AIWW_CrossCheck::panel( $facts ), 'not set up' ), 'says when OpenRouter is not connected' ); $CONNECTED = true;
$SET['crosscheck_access'] = 'off'; ok( '' === AIWW_CrossCheck::panel( $facts ), 'off hides the panel' ); $SET['crosscheck_access'] = 'everyone';

// Quick role check.
$rf  = AIWW_CrossCheck::facts_from_roles( array( '2613', '5511', '2613', '9999' ), 1, $ads );
$rfj = json_encode( $rf );
ok( 2 === substr_count( $rfj, '"group":"occupation"' ) && false !== strpos( $rfj, 'ANZSCO 2613' ) && '2' === $rf[0]['value'] && '1' === $rf[1]['value'], 'role-check facts: each matched occupation once, unknown codes dropped, unmatched counted' );
ok( (bool) array_filter( $rf, static function ( $x ) { return 'research' === $x['group'] && false !== strpos( $x['value'], 'Covers Software' ); } ) && false !== strpos( $rfj, 'What JSA exposure measures' ), 'role-check facts carry the research for those occupations and the definitions' );
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_GET = array( 'aiww_roles' => "Chief vibes officer of software\nPayroll officer\nZorblax wrangler" );
$html = AIWW_Employer::view();
ok( false !== strpos( $html, 'class="aiww-panel aiww-cc"' ) && false !== strpos( $html, 'Every figure on the role cards above' ), 'the quick role check offers the four-AI cross-check under its results' );
$pc = strpos( $html, 'class="aiww-panel aiww-cc"' ); $pr = strpos( $html, 'The research behind this reading' ); $pcard = strpos( $html, 'aiww-emp-card' );
ok( false !== $pr && $pcard < $pc && $pc < $pr && 1 === substr_count( $html, 'Economy-wide evidence' ), 'order: role cards, then the cross-checked commentary, then the research, last' );
preg_match( '/data-facts="([^"]*)"/', $html, $mm );
$sent = html_entity_decode( $mm[1] ?? '', ENT_QUOTES );
ok( '' !== $sent && false === stripos( $sent, 'vibes' ) && false === stripos( $sent, 'Zorblax' ) && false === stripos( $sent, 'Payroll officer' ), 'typed job titles never reach the facts sent to the models' );
$_GET = array( 'aiww_roles' => 'Zorblax wrangler' );
ok( false === strpos( AIWW_Employer::view(), 'class="aiww-panel aiww-cc"' ), 'no cross-check when nothing matched' );

// Runs live in their own table with direct queries: transients and then options both went through an object cache
// on the live site that lost the run between passes (Chris hit "expired" and then "not found" on pass 1).
if ( ! class_exists( 'AIWW_DB' ) ) { class AIWW_DB { static function t( $n ) { return 'wp_aiww_' . $n; } } }
function wp_rand( $a = 0, $b = 0 ) { return 0; }
class FakeRunsDb {
	public $rows = array(); public $installed = true; public $prefix = 'wp_';
	public $a = array();
	function prepare( $q, ...$a ) { $this->a = $a; return $q; }
	private function str( $q, $i ) { $s = array_values( array_filter( $this->a, 'is_string' ) ); return $s[ $i ]; }
	private function ints( $q ) { return array_values( array_filter( $this->a, 'is_int' ) ); }
	function query( $q ) {
		if ( ! $this->installed ) { return false; }
		if ( 0 === strpos( $q, 'INSERT INTO wp_aiww_ccruns' ) ) { $id = $this->str( $q, 0 ); $data = $this->str( $q, 1 ); $n = $this->ints( $q ); if ( isset( $this->rows[ $id ] ) ) { $this->rows[ $id ]['data'] = $data; } else { $this->rows[ $id ] = array( 'created' => $n[0], 'lock_at' => 0, 'data' => $data ); } return 1; }
		if ( 0 === strpos( $q, 'DELETE FROM wp_aiww_ccruns WHERE created' ) ) { $n = $this->ints( $q ); $c = 0; foreach ( $this->rows as $k => $r ) { if ( $r['created'] < $n[0] ) { unset( $this->rows[ $k ] ); $c++; } } return $c; }
		if ( 0 === strpos( $q, 'DELETE FROM wp_aiww_ccruns WHERE id' ) ) { unset( $this->rows[ $this->str( $q, 0 ) ] ); return 1; }
		if ( false !== strpos( $q, 'SET lock_at = 0' ) ) { $id = $this->str( $q, 0 ); if ( isset( $this->rows[ $id ] ) ) { $this->rows[ $id ]['lock_at'] = 0; } return 1; }
		if ( false !== strpos( $q, 'SET lock_at' ) ) { $id = $this->str( $q, 0 ); $n = $this->ints( $q ); if ( isset( $this->rows[ $id ] ) && $this->rows[ $id ]['lock_at'] < $n[1] ) { $this->rows[ $id ]['lock_at'] = $n[0]; return 1; } return 0; }
		return 0;
	}
	function get_var( $q ) { $id = $this->str( $q, 0 ); $n = $this->ints( $q ); return isset( $this->rows[ $id ] ) && $this->rows[ $id ]['created'] >= $n[0] ? $this->rows[ $id ]['data'] : null; }
	function get_charset_collate() { return ''; }
}
$wpdb = new FakeRunsDb();
class Req { public $p; function __construct( $p ) { $this->p = $p; } function get_param( $k ) { return $this->p[ $k ] ?? null; } }
$sr = AIWW_CrossCheck::new_run( $facts ); $sr['id'] = 'runstore1'; $sr['signup'] = 7;
ok( AIWW_CrossCheck::save_run( $sr ) && 'runstore1' === AIWW_CrossCheck::load_run( 'runstore1' )['id'] && isset( $wpdb->rows['runstore1'] ) && ! isset( $OPT['aiww_ccrun_runstore1'] ), 'a run is saved in its own table, not in options or transients, and read back' );
ok( AIWW_CrossCheck::load_run( 'runstore1' )['facts'] === $sr['facts'], 'the run reads back unchanged' );
ok( ! isset( AIWW_CrossCheck::public_run( $sr )['signup'] ), 'the sign-up id is not sent to the page' );
$lk = new ReflectionMethod( 'AIWW_CrossCheck', 'lock' ); $lk->setAccessible( true ); $ul = new ReflectionMethod( 'AIWW_CrossCheck', 'unlock' ); $ul->setAccessible( true );
ok( $lk->invoke( null, 'runstore1' ) && ! $lk->invoke( null, 'runstore1' ), 'only one pass at a time can hold a run' );
$ul->invoke( null, 'runstore1' ); ok( $lk->invoke( null, 'runstore1' ), 'the lock is released after a pass' );
$wpdb->rows['runstore1']['lock_at'] = time() - 400;
ok( $lk->invoke( null, 'runstore1' ), 'a stale lock from a crashed request clears after 330 seconds' ); $ul->invoke( null, 'runstore1' );
$sr['stages']['draft']['status'] = 'done'; AIWW_CrossCheck::save_run( $sr );
ok( 'done' === AIWW_CrossCheck::load_run( 'runstore1' )['stages']['draft']['status'] && 1 === count( $wpdb->rows ), 'saving again updates the same run' );
$cr = AIWW_CrossCheck::rest_cancel( new Req( array( 'run' => 'runstore1' ) ) );
ok( ! empty( $cr['cancelled'] ) && null === AIWW_CrossCheck::load_run( 'runstore1' ), 'Cancel removes the run from the server' );
$gone = AIWW_CrossCheck::rest_step( new Req( array( 'run' => 'runstore1' ) ) );
ok( $gone instanceof WP_Error && 'aiww_cc_gone' === $gone->get_error_code() && false !== strpos( $gone->get_error_message(), 'an unfinished run is not counted' ), 'a missing run says so and that restarting is free' );
$old = AIWW_CrossCheck::new_run( $facts ); $old['id'] = 'oldrun1'; $old['created'] = time() - 4000; AIWW_CrossCheck::save_run( $old );
ok( null === AIWW_CrossCheck::load_run( 'oldrun1' ), 'runs older than an hour are not resumed' );
$nw = AIWW_CrossCheck::new_run( $facts ); $nw['id'] = 'newrun1'; AIWW_CrossCheck::save_run( $nw );
ok( ! isset( $wpdb->rows['oldrun1'] ) && isset( $wpdb->rows['newrun1'] ), 'old runs are cleared when a new one starts' );
$src = file_get_contents( AIWW_DIR . 'includes/class-aiww-crosscheck.php' );
ok( false === strpos( $src, 'set_transient( \'aiww_cc_' ) && false === strpos( $src, 'update_option( self::RUN_OPT' ) && preg_match( '/null !== \$run\[\'final\'\]\s*\)\s*\{\s*self::charge/', $src ), 'runs are not stored as transients, and only a finished run uses up the free run' );
$js = file_get_contents( AIWW_DIR . 'assets/aiww-crosscheck.js' );
ok( false !== strpos( $js, "'Cancel'" ) && false !== strpos( $js, "'Start again'" ) && false !== strpos( $js, "post('cancel'" ), 'the page has Cancel and Start again buttons' );
$_GET = array();
exit( $f ? 1 : 0 );
