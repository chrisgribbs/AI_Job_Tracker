<?php
/**
 * Job title matching: every official ABS title, titles used for several jobs,
 * general words, and the browser version giving the same answers.
 * Run: php tests/titles.php
 */
define( 'ABSPATH', '/' );
$dir = __DIR__ . '/../plugin/ai-workwatch/';
require $dir . 'includes/class-aiww-titles.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }
function data( $p ) { return json_decode( file_get_contents( $p ), true ); }

$occ      = array_column( data( __DIR__ . '/../data/occupations.json' )['occupations'], 'name', 'code' );
$ours     = data( $dir . 'data/role-titles.json' );
$official = data( $dir . 'data/official-titles.json' )['titles'];
$all      = $ours['ask'] + $ours['titles'] + $official;
$M        = new AIWW_Titles( $all, $occ );

// The lists.
$bad = array();
foreach ( $all as $t => $c ) {
	if ( AIWW_Titles::norm( $t ) !== (string) $t ) { $bad[] = "$t (not normalised)"; }
	foreach ( array_filter( (array) $c ) as $x ) { if ( ! isset( $occ[ $x ] ) ) { $bad[] = "$t => $x"; } }
}
ok( count( $official ) > 4000 && ! $bad, count( $all ) . ' titles, all with valid codes ' . implode( '; ', $bad ) );
ok( ! array_intersect_key( $ours['ask'], $ours['titles'] ) && ! array_filter( $ours['ask'], static function ( $c ) { return count( $c ) < 2; } ), 'a title is matched or asked about, never both' );

// Every official title goes to its official occupation, or asks. Ours differs only for these, on purpose.
$differs = array( 'ict trainer', 'nursing assistant', 'estimator', 'instructional designer' );
$wrong   = array();
$n       = array( 'matched' => 0, 'asks' => 0, 'unscored' => 0 );
foreach ( $official as $t => $c ) {
	$m = $M->match( $t );
	if ( '' === $m['code'] ) {
		++$n[ '' === $c ? 'unscored' : 'asks' ];
		if ( 'several' !== $m['how'] && '' !== $c ) { $wrong[] = "$t is not matched"; }
	} elseif ( in_array( $m['code'], (array) $c, true ) ) {
		++$n['matched'];
	} elseif ( ! in_array( $t, $differs, true ) ) {
		$wrong[] = "$t => {$m['code']} {$occ[ $m['code'] ]}, not " . implode( '/', (array) $c );
	}
}
ok( ! $wrong, "official titles: {$n['matched']} matched to the ABS's occupation, {$n['asks']} ask, {$n['unscored']} have no JSA score " . implode( '; ', array_slice( $wrong, 0, 20 ) ) );

// Case managers are never managers: the tool asks, and offers the jobs they do.
$bad = array();
foreach ( array( 'Case manager', 'Case Managers', 'Senior case manager', 'Case Manager - NDIS', 'Case manager (housing)', 'Disability case manager', 'Mental health case manager', 'Homelessness case manager', 'Case worker', 'Youth case worker 2' ) as $t ) {
	$m = $M->match( $t );
	if ( '' !== $m['code'] && 0 === strpos( $m['code'], '1' ) || '' === $m['code'] && ( 'several' !== $m['how'] || preg_grep( '/^1/', $m['alternatives'] ) ) ) { $bad[] = "$t => {$m['code']} {$m['how']}"; }
}
ok( ! $bad, 'case managers and case workers are never matched to a manager ' . implode( '; ', $bad ) );

// A general word is never enough, alone or after a word we don't know.
$bad = array();
foreach ( array( 'manager', 'officer', 'coordinator', 'assistant', 'supervisor', 'team leader', 'specialist', 'operator', 'technician', 'worker', 'adviser', 'consultant', 'analyst', 'engineer', 'clerk', 'inspector', 'director', 'administrator', 'designer' ) as $w ) {
	// Alone, "clerk" and "administrator" do have a usual meaning: a general office job.
	foreach ( array( in_array( $w, array( 'clerk', 'administrator' ), true ) ? "zorblax zorblax $w" : $w, "zorblax $w", "grommet $w" ) as $t ) {
		$m = $M->match( $t );
		if ( '' !== $m['code'] ) { $bad[] = "$t => {$occ[ $m['code'] ]}"; }
	}
}
ok( ! $bad, 'general words such as "manager" never decide a match ' . implode( '; ', $bad ) );

// Expected matches.
$cases = array(
	'Payroll manager' => '5513', 'Manager - Payroll' => '5513', 'Manager, human resources' => '1323', 'Volunteer manager' => '4117', 'Support coordinator' => '4117', 'Senior Software Engineer' => '2613',
	'Payroll Officer - Casual (Brisbane)' => '5513', 'Executive Assistant to the CEO' => '5211', 'Registered nurse - emergency' => '2544', 'Hospital receptionist' => '5421', 'Painter' => '3322', 'Painter (Visual Arts)' => '2114',
	'Primary School Teachers' => '2412', 'Data analyst' => '2241', 'HR officer' => '2231', 'Nurse' => '2544', 'Administrator' => '5311', 'Project manager' => '', 'Business analyst' => '', 'Arborist' => '3622', 'Zorblax wrangler' => '', 'Receptionist / bookkeeper' => '', 'Dairy herd manager' => '', '' => '', '&' => '',
);
$bad = array();
foreach ( $cases as $t => $c ) { $m = $M->match( $t ); if ( $m['code'] !== (string) $c ) { $bad[] = "$t => {$m['code']}"; } }
ok( ! $bad, count( $cases ) . ' everyday titles ' . implode( '; ', $bad ) );
// The 15-person test of 2 January 2027: HR, support, operations, purchasing and sales administration. Every title is matched or comes with choices.
$team = array( 'HR Assistant' => '5994', 'Human Resources Assistant' => '5994', 'People and Culture Coordinator' => '5994', 'Learning and Development Coordinator' => '2233', 'NDIS Support Worker' => '4231', 'Support Worker - NDIS' => '4231', 'Support Worker' => '', 'Support Worker Team Leader' => '', 'Operations Manager' => '', 'Operations Assistant' => '5311', 'Operations Officer' => '', 'Purchasing Coordinator' => '5911', 'Purchasing Assistant' => '5911', 'Procurement Coordinator' => '5911', 'Sales Administrator' => '5311', 'Sales Administration Officer' => '5311', 'Sales Coordinator' => '', 'Sales Support Coordinator' => '', 'Roster Coordinator' => '5994', 'Safety Officer' => '2513' );
$bad  = array();
foreach ( $team as $t => $c ) { $m = $M->match( $t ); if ( $m['code'] !== (string) $c || '' === $c && count( $m['alternatives'] ) < 2 ) { $bad[] = "$t => {$m['code']} " . implode( '/', $m['alternatives'] ); } }
ok( ! $bad, count( $team ) . ' HR, support, operations, purchasing and sales titles are matched or offer choices ' . implode( '; ', $bad ) );
ok( '5995' === $M->match( 'Compliance Team Leader' )['alternatives'][0] && '6211' === $M->match( 'Sales Guru' )['alternatives'][0], 'suggestions follow the kind of work, not the level' );
ok( array( '5421', '5512' ) === $M->match( 'Receptionist / bookkeeper' )['alternatives'], 'two jobs in one title: both are offered' );
ok( 'unscored' === $M->match( 'Dairy herd manager' )['how'], 'an official title without a JSA score says so' );

// The browser version gives the same answers.
$node = trim( (string) shell_exec( 'command -v node' ) );
if ( $node ) {
	$ask = array_map( 'strval', array_merge( array_keys( $all ), array_keys( $cases ) ) );
	foreach ( array_keys( $all ) as $i => $t ) {
		// Titles neither list has: a word swapped in, taken off, or a detail added.
		$w     = explode( ' ', $t );
		$ask[] = array( "Zorblax $t", implode( ' ', array_slice( $w, 1 ) ), "$t - Brisbane", 'Senior ' . strrev( $w[0] ) . ' ' . end( $w ), "$t / Manager", 'Manager, ' . $w[0], "Case $t (NDIS)" )[ $i % 7 ];
	}
	$in = tempnam( sys_get_temp_dir(), 'aiww' );
	file_put_contents( $in, json_encode( array( 'titles' => $all, 'occ' => $occ, 'ask' => $ask ) ) );
	$js  = 'const T=require(' . json_encode( realpath( $dir . 'assets/aiww-titles.js' ) ) . '),d=JSON.parse(require("fs").readFileSync(' . json_encode( $in ) . ')),m=new T(d.titles,d.occ);console.log(JSON.stringify(d.ask.map(t=>m.match(t))))';
	$got = json_decode( (string) shell_exec( $node . ' -e ' . escapeshellarg( $js ) ), true );
	unlink( $in );
	$bad = array();
	foreach ( $ask as $i => $t ) { if ( $M->match( $t ) !== ( $got[ $i ] ?? null ) ) { $bad[] = $t . ' ' . json_encode( array( $M->match( $t ), $got[ $i ] ?? null ) ); } }
	ok( ! $bad, 'JavaScript matches PHP on ' . count( $ask ) . ' titles ' . implode( '; ', array_slice( $bad, 0, 5 ) ) );
} else {
	echo "SKIP node not installed: JavaScript parity not checked\n";
}

exit( $f ? 1 : 0 );
