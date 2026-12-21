<?php
// Run inside WordPress: wp eval-file tests/wp-accounts.php (sends no email; removes the test users it makes).
$GLOBALS['F'] = 0; function ok( $c, $m ) { echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $GLOBALS['F']++; } }
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$MAIL = array();
add_filter( 'pre_wp_mail', static function ( $n, $a ) { $GLOBALS['MAIL'][] = $a; return true; }, 1, 2 );
add_filter( 'send_auth_cookies', '__return_false' );
AIWW_Settings::update( array( 'planner_accounts' => 1, 'planner_signup' => 1 ) );
$reset = static function () use ( $wpdb ) { $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%transient%aiww_signin%' OR option_name LIKE '%transient%aiww_emp_planner_code%'" ); wp_cache_flush(); };
$call  = static function ( $method, $path, $data = array() ) {
	$r = new WP_REST_Request( $method, '/aiww/v1/planner/' . $path );
	$r->set_header( 'Content-Type', 'application/json' ); $r->set_body( wp_json_encode( $data ) );
	$x = rest_do_request( $r );
	return array( $x->get_status(), json_decode( wp_json_encode( $x->get_data() ) ) );
};
$code  = static function () { preg_match( '/(\d{4}) (\d{4})/', end( $GLOBALS['MAIL'] )['message'], $m ); return $m ? $m[1] . $m[2] : ''; };
$gone  = static function ( $email ) { $u = get_user_by( 'email', $email ); if ( $u ) { wp_delete_user( $u->ID ); } };
foreach ( array( 'ann+x@example.org', 'bob@example.org', 'ed@example.org', 'new@example.org' ) as $e ) { $gone( $e ); }
$reset();
$plan  = '{"model":"capacity-v2","org":"Café \\"One\\" \\\\ Ltd","roles":[{"id":"r1","title":"Cook","fte":1.5,"ov":{}}],"depts":{},"iv":{"at":"results"},"acct":{"u":9,"id":"9"}}';

// Signing in.
wp_set_current_user( 0 );
ok( 401 === $call( 'GET', 'plans' )[0] && 401 === $call( 'POST', 'plans', array( 'name' => 'x', 'state' => $plan ) )[0], 'plans need someone signed in' );
ok( 400 === $call( 'POST', 'account/code', array( 'email' => 'nope' ) )[0] && ! $MAIL, 'a bad address sends nothing' );
$t = $call( 'POST', 'account/code', array( 'email' => ' Ann+X@Example.org ' ) )[1]->ticket;
ok( 1 === count( $MAIL ) && 'ann+x@example.org' === $MAIL[0]['to'] && 8 === strlen( $code() ) && ! get_user_by( 'email', 'ann+x@example.org' ), 'a new address gets a code, and no account until it is used' );
ok( false === strpos( $MAIL[0]['message'], 'wp-login' ), 'the email does not give away the WordPress login page' );
$c = $code(); $bad = '00000000' === $c ? '11111111' : '00000000';
ok( 400 === $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => $bad ) )[0] && 410 === $call( 'POST', 'account/verify', array( 'ticket' => 'x', 'code' => $c ) )[0], 'a wrong code, or the right code from another browser, is refused' );
$who = array( 'name' => "Ann O'Hara Lee", 'org' => 'Bay \\ <i>Co</i>', 'sector' => 'Retail', 'size' => 'small' );
ok( 410 === $call( 'POST', 'account/details', array( 'ticket' => $t ) + $who )[0], 'details are refused before the code' );
$r = $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => substr( $c, 0, 4 ) . ' ' . substr( $c, 4 ) ) );
ok( 200 === $r[0] && ! empty( $r[1]->details ) && ! get_user_by( 'email', 'ann+x@example.org' ) && ! get_current_user_id(), 'the right code asks a new person for their details, with no account yet' );
ok( 400 === $call( 'POST', 'account/details', array( 'ticket' => $t, 'org' => ' ' ) + $who )[0] && 400 === $call( 'POST', 'account/details', array( 'ticket' => $t, 'size' => 'vast' ) + $who )[0] && ! get_user_by( 'email', 'ann+x@example.org' ), 'the organisation details are required' );
ok( 200 === $call( 'POST', 'account/details', array( 'ticket' => $t ) + $who )[0], 'with them, the account is made and signed in' );
ok( array( 'name' => "Ann O'Hara Lee", 'org' => 'Bay \\ Co', 'sector' => 'Retail', 'size' => 'small' ) === AIWW_Planner_Accounts::details_of( get_user_by( 'email', 'ann+x@example.org' ) ), 'and the details are kept as given' );
$ann = get_user_by( 'email', 'ann+x@example.org' );
ok( $ann && array( 'aiww_member' ) === $ann->roles && get_current_user_id() === $ann->ID && ! user_can( $ann, 'edit_posts' ), 'it makes a WordPress user with the member role, who can only read' );
ok( 0 === strpos( $ann->user_nicename, 'member-' ) && false === strpos( $ann->display_name, 'ann' ), 'the public name does not contain the address' );
ok( 410 === $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => $c ) )[0], 'a code works once' );
$t = $call( 'POST', 'account/code', array( 'email' => 'ann+x@example.org' ) )[1]->ticket; $c = $code(); $bad = '00000000' === $c ? '11111111' : '00000000'; $last = 0;
for ( $i = 0; $i < 5; $i++ ) { $last = $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => $bad ) )[0]; }
ok( 410 === $last && 410 === $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => $c ) )[0], 'five wrong tries finish a code' );

// Accounts with more access.
$ed = wp_insert_user( array( 'user_login' => 'ed-test', 'user_email' => 'ed@example.org', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$r  = $call( 'POST', 'account/code', array( 'email' => 'ed@example.org' ) );
ok( 200 === $r[0] && '' === $code() && 400 === $call( 'POST', 'account/verify', array( 'ticket' => $r[1]->ticket, 'code' => '' ) )[0], 'an editor gets an email without a code, and the page cannot tell' );
$t = $call( 'POST', 'account/code', array( 'email' => 'ann+x@example.org' ) )[1]->ticket; $c = $code(); $ann->set_role( 'administrator' );
ok( 500 === $call( 'POST', 'account/verify', array( 'ticket' => $t, 'code' => $c ) )[0], 'a code sent before an account gained access no longer works' );
get_user_by( 'id', $ann->ID )->set_role( 'aiww_member' );
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example'; ok( in_array( $call( 'POST', 'account/code', array( 'email' => 'bob@example.org' ) )[0], array( 401, 403 ), true ), 'another website cannot start a sign-in' ); unset( $_SERVER['HTTP_ORIGIN'] );
AIWW_Settings::update( array( 'planner_signup' => 0 ) );
$r = $call( 'POST', 'account/code', array( 'email' => 'new@example.org' ) );
ok( 200 === $r[0] && '' === $code() && ! get_user_by( 'email', 'new@example.org' ), 'with new accounts off, a new address gets no code' );
AIWW_Settings::update( array( 'planner_signup' => 1 ) );
$reset(); wp_set_current_user( 0 ); $s = array();
for ( $i = 0; $i < 6; $i++ ) { $s[] = $call( 'POST', 'account/code', array( 'email' => 'bob@example.org' ) )[0]; }
ok( array( 200, 200, 200, 200, 200, 429 ) === $s, 'five codes an hour for one address' );
$reset(); $r = $call( 'POST', 'account/code', array( 'email' => 'bob@example.org' ) ); $call( 'POST', 'account/verify', array( 'ticket' => $r[1]->ticket, 'code' => $code() ) ); $call( 'POST', 'account/details', array( 'ticket' => $r[1]->ticket, 'name' => 'Bob', 'org' => 'Bob Pty', 'sector' => 'Other', 'size' => 'micro' ) );
$bob = get_user_by( 'email', 'bob@example.org' );

// Plans.
wp_set_current_user( $ann->ID );
$r = $call( 'POST', 'plans', array( 'name' => 'Café <b>One</b>', 'state' => $plan ) ); $id = $r[1]->id;
ok( 200 === $r[0] && 1 === $r[1]->rev && 1 === $r[1]->roles && 'Café One' === $r[1]->name, 'a plan is saved, with a plain-text name' );
$g = $call( 'GET', "plans/$id" )[1]; $want = json_decode( $plan ); unset( $want->acct );
ok( wp_json_encode( $want ) === wp_json_encode( $g->state ), 'it comes back exactly as sent: quotes, slashes, accents and empty {} included' );
$r = $call( 'POST', "plans/$id", array( 'name' => 'Two', 'state' => $plan, 'rev' => 1 ) );
ok( 200 === $r[0] && 2 === $r[1]->rev && 409 === $call( 'POST', "plans/$id", array( 'name' => 'Old', 'state' => $plan, 'rev' => 1 ) )[0] && 'Two' === $call( 'GET', 'plans' )[1]->plans[0]->name, 'an older copy cannot replace a newer one' );
ok( 400 === $call( 'POST', 'plans', array( 'name' => 'x', 'state' => '{"roles":"no"}' ) )[0] && 400 === $call( 'POST', 'plans', array( 'name' => 'x', 'state' => 'null' ) )[0] && 413 === $call( 'POST', 'plans', array( 'name' => 'x', 'state' => str_repeat( ' ', AIWW_Planner_Accounts::MAX_BYTES ) . $plan ) )[0], 'only a reasonably sized plan is accepted' );
wp_set_current_user( $bob->ID );
$call( 'DELETE', "plans/$id" );
ok( ! $call( 'GET', 'plans' )[1]->plans && 404 === $call( 'GET', "plans/$id" )[0] && 404 === $call( 'POST', "plans/$id", array( 'name' => 'x', 'state' => $plan, 'rev' => 2 ) )[0] && 1 === count( AIWW_Planner_Accounts::plans_of( $ann->ID ) ), 'nobody else can list, open, change or delete it' );
$s = 0; for ( $i = 0; $i < 21; $i++ ) { $s = $call( 'POST', 'plans', array( 'name' => "P$i", 'state' => $plan ) )[0]; }
ok( 409 === $s && 20 === count( AIWW_Planner_Accounts::plans_of( $bob->ID ) ), 'an account holds 20 plans' );

// Managing them.
ok( 0 === strpos( wp_strip_all_tags( AIWW_Planner_Accounts::users_cell( '', 'aiww_plans', $bob->ID ) ), '20' ), 'the Users screen counts them' );
ob_start(); AIWW_Planner_Accounts::profile( $ann ); $h = ob_get_clean();
ok( false !== strpos( $h, 'Two' ) && false === strpos( $h, 'Cook' ), 'the profile lists plans by name, without the answers' );
$_POST['aiww_plan_delete'] = array( $id ); AIWW_Planner_Accounts::profile_save( $ann->ID );
ok( 1 === count( AIWW_Planner_Accounts::plans_of( $ann->ID ) ), 'someone without permission cannot delete from a profile' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
AIWW_Planner_Accounts::profile_save( $ann->ID ); unset( $_POST['aiww_plan_delete'] );
ok( ! AIWW_Planner_Accounts::plans_of( $ann->ID ), 'an admin can' );
ok( false !== strpos( wp_json_encode( AIWW_Planner_Accounts::export( 'bob@example.org', 1 ) ), 'Cook' ) && true === AIWW_Planner_Accounts::export( 'bob@example.org', 21 )['done'], 'the privacy export includes every plan in full' );
// Banning.
$admin = get_current_user_id(); $has = static function ( $u ) { return isset( AIWW_Planner_Accounts::row_actions( array(), get_userdata( $u ) )['aiww_ban'] ); };
ok( $has( $bob->ID ) && ! $has( $ed ) && ! $has( $admin ), 'an admin can ban a member, not an editor or themselves' );
WP_Session_Tokens::get_instance( $bob->ID )->create( time() + 999 ); AIWW_Planner_Accounts::set_ban( $bob->ID, true );
ok( ! WP_Session_Tokens::get_instance( $bob->ID )->get_all() && 20 === count( AIWW_Planner_Accounts::plans_of( $bob->ID ) ) && false !== strpos( AIWW_Planner_Accounts::users_cell( '', 'aiww_org', $bob->ID ), 'Banned' ), 'a ban signs them out, keeps their plans and shows on the Users screen' );
wp_set_current_user( $bob->ID ); ok( 403 === $call( 'GET', 'plans' )[0], 'a banned person cannot reach their plans' ); wp_set_current_user( 0 ); $reset();
$r = $call( 'POST', 'account/code', array( 'email' => 'bob@example.org' ) ); ok( 200 === $r[0] && '' === $code(), 'or get a code' );
wp_set_password( 'pw-test-1', $bob->ID ); ok( is_wp_error( wp_authenticate( 'bob@example.org', 'pw-test-1' ) ), 'or log in to WordPress with a password' );
AIWW_Planner_Accounts::set_ban( $bob->ID, false ); $reset();
$r = $call( 'POST', 'account/code', array( 'email' => 'bob@example.org' ) ); $r = $call( 'POST', 'account/verify', array( 'ticket' => $r[1]->ticket, 'code' => $code() ) );
ok( 200 === $r[0] && empty( $r[1]->details ) && get_current_user_id() === $bob->ID, 'once unbanned they sign in as before, without giving details again' );
wp_set_current_user( $admin );
wp_delete_user( $bob->ID );
ok( ! AIWW_Planner_Accounts::plans_of( $bob->ID ), 'deleting the user deletes their plans' );
wp_set_current_user( $ed ); ok( 403 === $call( 'DELETE', 'account' )[0] && 403 === $call( 'POST', 'account/signout' )[0], 'closing an account here is for members only' );
wp_set_current_user( $ann->ID ); $call( 'POST', 'plans', array( 'name' => 'x', 'state' => $plan ) );
ok( 200 === $call( 'DELETE', 'account' )[0] && ! get_user_by( 'email', 'ann+x@example.org' ) && ! AIWW_Planner_Accounts::plans_of( $ann->ID ), 'a member can delete their account and everything in it' );
wp_delete_user( $ed ); $reset();
echo $GLOBALS['F'] ? "\n{$GLOBALS['F']} FAILED\n" : "\nALL PASSED\n";
