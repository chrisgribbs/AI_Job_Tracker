<?php
/**
 * Accounts for the Detailed workplace planner: people can save plans to a WordPress
 * user account and open them on another device.
 *
 * Accounts are ordinary WordPress users with the role "WorkWatch member",
 * so they are managed on the normal Users screen. Members sign in on the
 * planner page with a code sent to their email address. There is no password
 * to choose, and the page never links to the site's WordPress login, which
 * may be hidden. The code only ever signs in accounts that can do nothing but
 * read; anyone who helps run the site signs in to WordPress as usual.
 *
 * Plans are kept in their own table (AIWW_DB, "plans"), one row each, and only
 * after the person chooses to save. New members first give their name and
 * organisation details. Site admins can ban a member, and see whose plans exist, their
 * names and dates, not the answers in them. Plans go when the user is deleted.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Planner_Accounts {

	const ROLE      = 'aiww_member';
	const MAX_PLANS = 20;
	const MAX_BYTES = 262144;  // One plan, as JSON. A large one is about 60 KB.
	const CODE_MINS = 10;
	const TRIES     = 5;       // Wrong codes before a new one is needed.
	const PER_EMAIL = 5;       // Codes per address an hour.
	const PER_IP    = 20;      // Codes per visitor address a day.
	const BANNED    = 'aiww_banned'; // User meta: the date someone was banned.
	const DETAILS   = array( 'org' => 'aiww_org', 'sector' => 'aiww_org_sector', 'size' => 'aiww_org_size' ); // User meta.
	const PER_DAY   = 300;     // Codes a day across everyone, so the form can't be used to send mail in bulk.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'deleted_user', array( __CLASS__, 'forget_user' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_cell' ), 10, 3 );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_aiww_ban', array( __CLASS__, 'do_ban' ) );
		add_action( 'admin_notices', array( __CLASS__, 'ban_notice' ) );
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'refuse_banned' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'profile_save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'profile_save' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/** Called when the database schema is installed or upgraded. */
	public static function add_role() {
		add_role( self::ROLE, 'WorkWatch member', array( 'read' => true ) );
	}

	public static function enabled() {
		return (bool) AIWW_Settings::get( 'planner_accounts' );
	}

	private static function page_url() {
		return add_query_arg( 'aiww_tab', 'planner', AIWW_App::url( 'employers' ) );
	}

	/** What the planner page needs. Nothing personal unless someone is signed in, when pages are not cached. */
	public static function boot() {
		if ( ! self::enabled() ) {
			return null;
		}
		$u = wp_get_current_user();
		$p = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		return array(
			'api'     => rest_url( 'aiww/v1/planner/' ),
			'signup'  => (bool) AIWW_Settings::get( 'planner_signup' ),
			'max'     => self::MAX_PLANS,
			'minutes' => self::CODE_MINS,
			'privacy' => $p,
			'user'    => $u->ID ? array( 'id' => $u->ID, 'name' => self::is_plain( $u ) ? $u->user_email : $u->display_name, 'plain' => self::is_plain( $u ), 'member' => self::is_member( $u ) ) : null,
			'nonce'   => $u->ID ? wp_create_nonce( 'wp_rest' ) : '',
		);
	}

	/* ------------------------------ Who ------------------------------ */

	/** Whether this account can do nothing but read, so an emailed code is enough to sign in to it. */
	public static function is_plain( $user ) {
		$caps = array_keys( array_filter( (array) $user->allcaps ) );
		return ! is_super_admin( $user->ID ) && ! array_diff( $caps, array_merge( array( 'read', 'level_0' ), (array) $user->roles ) );
	}

	public static function is_member( $user ) {
		return $user && $user->ID && in_array( self::ROLE, (array) $user->roles, true ) && self::is_plain( $user );
	}

	public static function is_banned( $user_id ) {
		return '' !== (string) get_user_meta( $user_id, self::BANNED, true );
	}

	/** Bans or unbans someone. Banning signs them out everywhere at once. Their plans are kept in case it is undone. */
	public static function set_ban( $user_id, $on ) {
		if ( ! $on ) {
			delete_user_meta( $user_id, self::BANNED );
			return;
		}
		update_user_meta( $user_id, self::BANNED, gmdate( 'Y-m-d' ) );
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}

	/** Banned people cannot log in to WordPress with a password either. */
	public static function refuse_banned( $user ) {
		return $user instanceof WP_User && self::is_banned( $user->ID ) ? new WP_Error( 'aiww_banned', __( 'This account has been closed by the site.', 'ai-workwatch' ) ) : $user;
	}

	/** The listed sizes: key => label. */
	private static function sizes() {
		$iv = AIWW_Planner::interview();
		return array_column( $iv['questions']['size']['options'], 1, 0 );
	}

	/** Name and organisation as given at sign-up. */
	public static function details_of( $user ) {
		$out = array( 'name' => trim( $user->first_name . ' ' . $user->last_name ) );
		foreach ( self::DETAILS as $k => $meta ) {
			$out[ $k ] = (string) get_user_meta( $user->ID, $meta, true );
		}
		return $out;
	}

	/** Checks the sign-up details. Returns them cleaned, or a WP_Error. */
	public static function read_details( $in ) {
		$d = array();
		foreach ( array( 'name', 'org', 'sector', 'size' ) as $k ) {
			$d[ $k ] = isset( $in[ $k ] ) && is_string( $in[ $k ] ) ? mb_substr( sanitize_text_field( $in[ $k ] ), 0, 120 ) : '';
		}
		$iv = AIWW_Planner::interview();
		if ( '' === $d['name'] || '' === $d['org'] ) {
			return self::err( 'details', __( 'Please fill in your name and your organisation\'s name.', 'ai-workwatch' ), 400 );
		}
		if ( ! in_array( $d['sector'], array_merge( $iv['sectors'], array( 'Other' ) ), true ) || ! isset( self::sizes()[ $d['size'] ] ) ) {
			return self::err( 'details', __( 'Please choose your type of work and how many people work there.', 'ai-workwatch' ), 400 );
		}
		return $d;
	}

	private static function keep_details( $user_id, array $d ) {
		$n = explode( ' ', $d['name'], 2 );
		wp_update_user( array( 'ID' => $user_id, 'first_name' => wp_slash( $n[0] ), 'last_name' => wp_slash( $n[1] ?? '' ) ) );
		foreach ( self::DETAILS as $k => $meta ) {
			update_user_meta( $user_id, $meta, wp_slash( $d[ $k ] ) );
		}
	}

	/** Members have nothing to do in wp-admin; the planner is their home. */
	public static function keep_out_of_admin() {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! self::is_member( wp_get_current_user() ) ) {
			return;
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function admin_bar( $show ) {
		return $show && ! self::is_member( wp_get_current_user() );
	}

	/* ------------------------------ Routes ------------------------------ */

	public static function routes() {
		$r = static function ( $path, $method, $cb, $perm ) {
			register_rest_route( 'aiww/v1', '/planner/' . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => array( __CLASS__, $perm ) ) );
		};
		$r( 'account/code', 'POST', 'rest_code', 'can_sign_in' );
		$r( 'account/verify', 'POST', 'rest_verify', 'can_sign_in' );
		$r( 'account/details', 'POST', 'rest_details', 'can_sign_in' );
		$r( 'account/signout', 'POST', 'rest_signout', 'can_sign_out' );
		$r( 'account', 'DELETE', 'rest_close', 'can_close' );
		$r( 'plans', 'GET', 'rest_list', 'can_save' );
		$r( 'plans', 'POST', 'rest_create', 'can_save' );
		$r( 'plans/(?P<id>\d+)', 'GET', 'rest_get', 'can_save' );
		$r( 'plans/(?P<id>\d+)', 'POST', 'rest_update', 'can_save' );
		$r( 'plans/(?P<id>\d+)', 'DELETE', 'rest_delete', 'can_save' );
	}

	/** Signing in must come from this site's own pages, or another site could sign a visitor in to an account of its choosing. */
	public static function can_sign_in() {
		$from = get_http_origin();
		return self::enabled() && ( ! $from || in_array( self::host( $from ), array( self::host( home_url() ), self::host( site_url() ) ), true ) );
	}

	/** Host and port, whatever the scheme: a site behind a proxy may not know it is on https. */
	private static function host( $url ) {
		$p = wp_parse_url( $url );
		return strtolower( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/** WordPress counts a request as signed in only when it carries a valid nonce, so other sites cannot make these calls. */
	public static function can_save() {
		return self::enabled() && is_user_logged_in() && ! self::is_banned( get_current_user_id() );
	}

	/** People who can sign in with a code can sign out here. Anyone else does that in WordPress. */
	public static function can_sign_out() {
		return is_user_logged_in() && self::is_plain( wp_get_current_user() );
	}

	/** Only accounts made for the planner can be closed from it. */
	public static function can_close() {
		return self::is_member( wp_get_current_user() );
	}

	private static function err( $code, $text, $status, $more = array() ) {
		return new WP_Error( 'aiww_' . $code, $text, array( 'status' => $status ) + $more );
	}

	private static function send( $data ) {
		$r = rest_ensure_response( $data );
		$r->header( 'Cache-Control', 'no-store, private' );
		return $r;
	}

	/* ------------------------------ Signing in ------------------------------ */

	private static function ticket_key( $ticket ) {
		return 'aiww_signin_' . substr( hash( 'sha256', (string) $ticket ), 0, 40 );
	}

	private static function code_hash( $code, $email ) {
		return hash_hmac( 'sha256', $code . '|' . $email, wp_salt( 'auth' ) );
	}

	/** Adds one to a counter for the current hour or day. True once it is over the limit. */
	private static function over( $what, $max, $period, $ttl ) {
		$k = 'aiww_signin_n_' . substr( hash_hmac( 'sha256', $what . gmdate( $period ), wp_salt( 'nonce' ) ), 0, 30 );
		$n = (int) get_transient( $k );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $k, $n + 1, $ttl );
		return false;
	}

	/**
	 * Emails a sign-in code. The page gets the same answer whether or not the
	 * address has an account; only the email says.
	 */
	public static function rest_code( $req ) {
		$email = $req->get_param( 'email' );
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
		if ( strlen( $email ) > 100 || ! is_email( $email ) ) {
			return self::err( 'email', __( 'That email address doesn\'t look right. Please check it.', 'ai-workwatch' ), 400 );
		}
		if ( AIWW_Employer::limited( 'planner_code', self::PER_IP ) || self::over( 'e|' . $email, self::PER_EMAIL, 'YmdH', HOUR_IN_SECONDS ) || self::over( 'all', self::PER_DAY, 'Ymd', DAY_IN_SECONDS ) ) {
			return self::err( 'busy', __( 'Too many codes have been asked for. Use the last one we sent, or try again in an hour. Your plan is still saved in this browser.', 'ai-workwatch' ), 429 );
		}
		$user   = get_user_by( 'email', $email );
		$banned = $user && self::is_banned( $user->ID );
		$ok     = $user ? self::is_plain( $user ) && ! $banned : (bool) AIWW_Settings::get( 'planner_signup' );
		$ticket = bin2hex( random_bytes( 16 ) );
		$code   = sprintf( '%08d', random_int( 0, 99999999 ) );
		$brand  = AIWW_Employer::brand();
		$nice   = substr( $code, 0, 4 ) . ' ' . substr( $code, 4 );
		if ( $ok ) {
			$subject = sprintf( __( 'Your %1$s code is %2$s', 'ai-workwatch' ), $brand, $nice );
			$body    = sprintf( __( "Your code is %1\$s\n\nType it into the Detailed workplace planner to %2\$s. It works for %3\$d minutes, on the device where you asked for it.\n\nIf you didn't ask for this, you can ignore this email. Nobody can sign in without the code, so please don't share it.\n\n%4\$s", 'ai-workwatch' ), $nice, $user ? __( 'sign in', 'ai-workwatch' ) : __( 'create your account', 'ai-workwatch' ), self::CODE_MINS, self::page_url() );
		} else {
			$subject = sprintf( __( 'Signing in to %s', 'ai-workwatch' ), $brand );
			$body    = $banned ? sprintf( __( "Someone, probably you, asked for a code to sign in to the Detailed workplace planner with this address.\n\nThis account has been closed by the site, so it can't be used to sign in. You can still use the planner without an account:\n\n%s", 'ai-workwatch' ), self::page_url() ) : ( $user
				? sprintf( __( "Someone, probably you, asked for a code to sign in to the Detailed workplace planner with this address.\n\nThis address belongs to an account that helps run the website, so it can't be signed in to with a code. Log in to WordPress the way you usually do, then open the planner:\n\n%s", 'ai-workwatch' ), self::page_url() )
				: sprintf( __( "Someone, probably you, asked for a code to sign in to the Detailed workplace planner with this address.\n\nThere is no account for this address, and new accounts are closed at the moment. You can still use the planner without one:\n\n%s", 'ai-workwatch' ), self::page_url() ) );
		}
		set_transient( self::ticket_key( $ticket ), array( 'email' => $email, 'hash' => $ok ? self::code_hash( $code, $email ) : '', 'tries' => 0, 'until' => time() + self::CODE_MINS * MINUTE_IN_SECONDS ), self::CODE_MINS * MINUTE_IN_SECONDS );
		if ( ! wp_mail( $email, $subject, $body ) ) {
			delete_transient( self::ticket_key( $ticket ) );
			return self::err( 'mail', __( 'The email could not be sent just now. Please try again later. Your plan is still saved in this browser.', 'ai-workwatch' ), 502 );
		}
		return self::send( array( 'ticket' => $ticket ) );
	}

	/** Checks a code, then signs the person in. Someone new, or without organisation details, is asked for those first. */
	public static function rest_verify( $req ) {
		$ticket = $req->get_param( 'ticket' );
		$code   = $req->get_param( 'code' );
		$key    = self::ticket_key( is_string( $ticket ) ? $ticket : '' );
		$t      = get_transient( $key );
		if ( ! is_array( $t ) || $t['until'] <= time() ) {
			return self::err( 'expired', __( 'That code has run out. Please ask for a new one.', 'ai-workwatch' ), 410 );
		}
		if ( ++$t['tries'] >= self::TRIES ) {
			delete_transient( $key ); // The last try: right or wrong, this code is finished.
		} else {
			set_transient( $key, $t, $t['until'] - time() );
		}
		$code = preg_replace( '/\D/', '', is_string( $code ) ? $code : '' );
		if ( '' === $t['hash'] || ! hash_equals( $t['hash'], self::code_hash( $code, $t['email'] ) ) ) {
			return $t['tries'] >= self::TRIES
				? self::err( 'expired', __( 'That code isn\'t right, and it was the last try. Please ask for a new one.', 'ai-workwatch' ), 410 )
				: self::err( 'code', __( 'That code isn\'t right. Check the latest email from us, including your junk folder.', 'ai-workwatch' ), 400 );
		}
		delete_transient( $key );
		$user = get_user_by( 'email', $t['email'] );
		if ( $user && ( ! self::is_plain( $user ) || self::is_banned( $user->ID ) ) ) {
			return self::no_account();
		}
		if ( ! $user || '' === self::details_of( $user )['org'] ) {
			set_transient( $key . '_ok', $t['email'], 30 * MINUTE_IN_SECONDS );
			return self::send( array( 'details' => true ) );
		}
		return self::sign_in( $user );
	}

	private static function no_account() {
		return self::err( 'account', __( 'The account could not be opened. Please try again later. Your plan is still saved in this browser.', 'ai-workwatch' ), 500 );
	}

	/** Takes the sign-up details from someone whose code was right, makes the account if it is new, and signs them in. */
	public static function rest_details( $req ) {
		$ticket = $req->get_param( 'ticket' );
		$key    = self::ticket_key( is_string( $ticket ) ? $ticket : '' ) . '_ok';
		$email  = get_transient( $key );
		if ( ! is_string( $email ) || '' === $email ) {
			return self::err( 'expired', __( 'That took a while, so please ask for a new code.', 'ai-workwatch' ), 410 );
		}
		$d = self::read_details( (array) $req->get_json_params() );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		delete_transient( $key );
		$user = get_user_by( 'email', $email );
		if ( ! $user && AIWW_Settings::get( 'planner_signup' ) ) {
			$user = self::create( $email );
		}
		if ( ! $user || is_wp_error( $user ) || ! self::is_plain( $user ) || self::is_banned( $user->ID ) ) {
			return self::no_account();
		}
		self::keep_details( $user->ID, $d );
		return self::sign_in( $user );
	}

	private static function sign_in( $user ) {
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- as wp_signon() does, for security plugins.
		return self::send( array( 'ok' => true ) );
	}

	/** A new member. The address is confirmed by now. The random password is never shown or used. */
	private static function create( $email ) {
		$login = substr( sanitize_user( $email, true ), 0, 60 );
		if ( '' === $login || username_exists( $login ) ) {
			$login = 'member-' . strtolower( wp_generate_password( 12, false ) );
		}
		$id = wp_insert_user( array(
			'user_login'    => $login,
			'user_email'    => $email,
			'user_pass'     => wp_generate_password( 32 ),
			// Kept apart from the address, because WordPress can show these two in public.
			'user_nicename' => 'member-' . strtolower( wp_generate_password( 12, false ) ),
			'display_name'  => __( 'WorkWatch member', 'ai-workwatch' ),
			'nickname'      => __( 'WorkWatch member', 'ai-workwatch' ),
			'role'          => self::ROLE,
		) );
		return is_wp_error( $id ) ? $id : get_user_by( 'id', $id );
	}

	public static function rest_signout() {
		wp_logout();
		return self::send( array( 'ok' => true ) );
	}

	/** A member closing their own account: the user and every plan in it. */
	public static function rest_close() {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$id = get_current_user_id();
		wp_logout();
		if ( ! wp_delete_user( $id ) ) {
			return self::err( 'account', __( 'Your account could not be deleted just now. Please try again.', 'ai-workwatch' ), 500 );
		}
		self::forget_user( $id );
		return self::send( array( 'ok' => true ) );
	}

	/* ------------------------------ Plans ------------------------------ */

	private static function row( $r ) {
		return array( 'id' => (string) $r['id'], 'name' => $r['name'], 'roles' => (int) $r['roles'], 'rev' => (int) $r['rev'], 'updated' => str_replace( ' ', 'T', $r['updated_at'] ) . 'Z' );
	}

	/** Every plan of one user, newest first, without the answers in them. */
	public static function plans_of( $user_id ) {
		global $wpdb;
		$t = AIWW_DB::t( 'plans' );
		return array_map( array( __CLASS__, 'row' ), (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, name, roles, rev, updated_at FROM $t WHERE user_id = %d ORDER BY updated_at DESC, id DESC", $user_id ), ARRAY_A ) );
	}

	private static function find( $id ) {
		global $wpdb;
		$t = AIWW_DB::t( 'plans' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d AND user_id = %d", $id, get_current_user_id() ), ARRAY_A );
	}

	/**
	 * Checks a plan sent by the page. It arrives as a JSON string and is decoded to
	 * objects, because PHP arrays would turn the planner's empty {} into [].
	 * Returns the columns to store, or a WP_Error.
	 */
	public static function read_plan( $name, $json ) {
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			return self::err( 'plan', __( 'This plan is too large to save to an account. Use "Save a copy of my plan" on the results page.', 'ai-workwatch' ), 413 );
		}
		$s = json_decode( $json );
		if ( ! is_object( $s ) || ! isset( $s->roles ) || ! is_array( $s->roles ) || array_filter( $s->roles, static function ( $r ) {
			return ! is_object( $r ) || ! isset( $r->title ) || ! is_string( $r->title );
		} ) ) {
			return self::err( 'plan', __( 'That doesn\'t look like a plan from this planner.', 'ai-workwatch' ), 400 );
		}
		unset( $s->acct ); // Which account it belongs to is this table's business.
		$name = mb_substr( sanitize_text_field( is_string( $name ) ? $name : '' ), 0, 120 );
		return array( 'name' => '' !== $name ? $name : __( 'Unnamed organisation', 'ai-workwatch' ), 'roles' => count( $s->roles ), 'data' => wp_json_encode( $s ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
	}

	public static function rest_list() {
		return self::send( array( 'plans' => self::plans_of( get_current_user_id() ) ) );
	}

	public static function rest_get( $req ) {
		$r = self::find( (int) $req['id'] );
		return $r ? self::send( self::row( $r ) + array( 'state' => json_decode( $r['data'] ) ) ) : self::gone();
	}

	private static function gone() {
		return self::err( 'plan_gone', __( 'That plan is no longer in your account.', 'ai-workwatch' ), 404 );
	}

	private static function failed() {
		return self::err( 'plan_failed', __( 'The plan could not be saved to your account just now.', 'ai-workwatch' ), 500 );
	}

	public static function rest_create( $req ) {
		global $wpdb;
		$p = self::read_plan( $req->get_param( 'name' ), $req->get_param( 'state' ) );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$uid = get_current_user_id();
		if ( count( self::plans_of( $uid ) ) >= self::MAX_PLANS ) {
			return self::err( 'plan_full', sprintf( __( 'Your account already holds %d plans. Delete one on the start page first.', 'ai-workwatch' ), self::MAX_PLANS ), 409 );
		}
		if ( ! $wpdb->insert( AIWW_DB::t( 'plans' ), $p + array( 'user_id' => $uid, 'rev' => 1, 'created_at' => $p['updated_at'] ) ) ) {
			return self::failed();
		}
		return self::send( self::row( $p + array( 'id' => $wpdb->insert_id, 'rev' => 1 ) ) );
	}

	/** Saves over a plan, only if it is still the version the page last saw. Checked and written in one statement. */
	public static function rest_update( $req ) {
		global $wpdb;
		$p = self::read_plan( $req->get_param( 'name' ), $req->get_param( 'state' ) );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$id  = (int) $req['id'];
		$rev = (int) $req->get_param( 'rev' );
		$n   = $wpdb->update( AIWW_DB::t( 'plans' ), $p + array( 'rev' => $rev + 1 ), array( 'id' => $id, 'user_id' => get_current_user_id(), 'rev' => $rev ) );
		if ( false === $n ) {
			return self::failed();
		}
		if ( ! $n ) {
			return self::find( $id ) ? self::err( 'plan_conflict', __( 'This plan was changed somewhere else.', 'ai-workwatch' ), 409 ) : self::gone();
		}
		return self::send( self::row( $p + array( 'id' => $id, 'rev' => $rev + 1 ) ) );
	}

	public static function rest_delete( $req ) {
		self::delete_plans( get_current_user_id(), array( (int) $req['id'] ) );
		return self::send( array( 'ok' => true ) );
	}

	private static function delete_plans( $user_id, array $ids ) {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->delete( AIWW_DB::t( 'plans' ), array( 'id' => (int) $id, 'user_id' => (int) $user_id ) );
		}
	}

	public static function forget_user( $user_id ) {
		global $wpdb;
		$wpdb->delete( AIWW_DB::t( 'plans' ), array( 'user_id' => (int) $user_id ) );
	}

	/* ------------------------------ Users screen ------------------------------ */

	/** Members and their plans, for the settings page. */
	public static function totals() {
		global $wpdb;
		$c = count_users();
		return array( 'members' => (int) ( $c['avail_roles'][ self::ROLE ] ?? 0 ), 'plans' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AIWW_DB::t( 'plans' ) ) );
	}

	public static function users_column( $cols ) {
		return $cols + array( 'aiww_org' => 'Organisation', 'aiww_plans' => 'Saved plans', 'aiww_until' => 'Paid until' );
	}

	public static function users_cell( $out, $col, $user_id ) {
		static $n = null;
		if ( 'aiww_org' === $col ) {
			$d = self::details_of( get_userdata( $user_id ) );
			$s = implode( ', ', array_filter( array( $d['sector'], isset( self::sizes()[ $d['size'] ] ) ? self::sizes()[ $d['size'] ] . ' people' : '' ) ) );
			return ( self::is_banned( $user_id ) ? '<strong style="color:#b32d2e">Banned</strong><br>' : '' ) . esc_html( $d['org'] ) . ( $s ? '<br><small>' . esc_html( $s ) . '</small>' : '' );
		}
		if ( 'aiww_until' === $col ) {
			$until = AIWW_Employer::plan_until( $user_id );
			return '' === $until ? '' : esc_html( wp_date( 'j M Y', strtotime( $until . ' 12:00' ) ) ) . ( AIWW_Employer::has_plan( $user_id ) ? '' : '<br><small>Ended</small>' );
		}
		if ( 'aiww_plans' !== $col ) {
			return $out;
		}
		if ( null === $n ) {
			global $wpdb;
			$n = array_column( (array) $wpdb->get_results( 'SELECT user_id, COUNT(*) AS n FROM ' . AIWW_DB::t( 'plans' ) . ' GROUP BY user_id', ARRAY_A ), 'n', 'user_id' );
		}
		return empty( $n[ $user_id ] ) ? '0' : '<a href="' . esc_url( get_edit_user_link( $user_id ) . '#aiww-plans' ) . '">' . (int) $n[ $user_id ] . '</a>';
	}

	/** Only accounts that can do nothing but read can be banned, never staff or yourself. */
	private static function can_ban( $user ) {
		return $user && self::is_plain( $user ) && get_current_user_id() !== $user->ID && current_user_can( 'edit_users' ) && current_user_can( 'edit_user', $user->ID );
	}

	public static function row_actions( $actions, $user ) {
		if ( self::can_ban( $user ) ) {
			$on  = self::is_banned( $user->ID );
			$url = wp_nonce_url( add_query_arg( array( 'action' => 'aiww_ban', 'user' => $user->ID, 'on' => $on ? 0 : 1 ), admin_url( 'admin-post.php' ) ), 'aiww_ban_' . $user->ID );
			$actions['aiww_ban'] = '<a href="' . esc_url( $url ) . '"' . ( $on ? '' : ' style="color:#b32d2e"' ) . ' aria-label="' . esc_attr( ( $on ? 'Unban ' : 'Ban ' ) . $user->user_email ) . '">' . ( $on ? 'Unban' : 'Ban' ) . '</a>';
		}
		return $actions;
	}

	public static function do_ban() {
		$id = absint( $_GET['user'] ?? 0 );
		check_admin_referer( 'aiww_ban_' . $id );
		if ( ! self::can_ban( get_userdata( $id ) ) ) {
			wp_die( 'You can\'t ban this account.' );
		}
		$on = ! empty( $_GET['on'] );
		self::set_ban( $id, $on );
		wp_safe_redirect( add_query_arg( 'aiww_banned', $on ? 'yes' : 'no', wp_get_referer() ? wp_get_referer() : admin_url( 'users.php' ) ) );
		exit;
	}

	public static function ban_notice() {
		$x = sanitize_key( $_GET['aiww_banned'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'users' === get_current_screen()->id && in_array( $x, array( 'yes', 'no' ), true ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . ( 'yes' === $x ? 'Banned. They have been signed out and can\'t sign in again. Their plans are kept. Don\'t delete the user, or they could sign up again with the same address.' : 'Unbanned. They can sign in again.' ) . '</p></div>';
		}
	}

	/** Organisation details, for an admin to correct, and the ban. */
	private static function profile_details( $user ) {
		$d = self::details_of( $user );
		if ( ! self::can_ban( $user ) || ( '' === $d['org'] && ! self::is_member( $user ) ) ) {
			return;
		}
		$iv  = AIWW_Planner::interview();
		$sel = static function ( $name, $list, $cur ) {
			$h = '<select name="aiww_details[' . $name . ']" id="aiww-d-' . $name . '"><option value=""></option>';
			foreach ( $list as $k => $l ) {
				$h .= '<option value="' . esc_attr( $k ) . '"' . selected( $cur, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
			}
			return $h . '</select>';
		};
		$s = array_merge( $iv['sectors'], array( 'Other' ) );
		echo '<h2>WorkWatch member</h2><table class="form-table"><tr><th><label for="aiww-d-org">Organisation</label></th><td><input type="text" class="regular-text" maxlength="120" id="aiww-d-org" name="aiww_details[org]" value="' . esc_attr( $d['org'] ) . '"></td></tr>'
			. '<tr><th><label for="aiww-d-sector">Type of work</label></th><td>' . $sel( 'sector', array_combine( $s, $s ), $d['sector'] ) . '</td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th><label for="aiww-d-size">People</label></th><td>' . $sel( 'size', self::sizes(), $d['size'] ) . '</td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th>Ban</th><td><label><input type="checkbox" name="aiww_ban" value="1"' . checked( self::is_banned( $user->ID ), true, false ) . '> Banned: signed out and can\'t sign in. Plans are kept. If you delete the user instead, they can sign up again.</label></td></tr></table>';
	}

	/** The paid plan, for an admin to give, extend or end. */
	private static function profile_paid( $user ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<h2>' . esc_html( AIWW_Employer::brand() ) . ' plan</h2><table class="form-table"><tr><th><label for="aiww-until">Paid until</label></th><td><input type="date" id="aiww-until" name="aiww_until" value="' . esc_attr( AIWW_Employer::plan_until( $user->ID ) ) . '"> '
			. '<button type="button" class="button" onclick="document.getElementById(\'aiww-until\').value=\'' . esc_attr( wp_date( 'Y-m-d', strtotime( '+1 year' ) ) ) . '\'">12 months from today</button>'
			. '<p class="description">Up to and including this day they can make the full planner report and run the AI cross-check. Clear it to end the plan. Then save this page.' . ( AIWW_Employer::split() ? '' : ' Everything is free at the moment, so this has no effect until you switch on the free and paid split in Settings.' ) . '</p></td></tr></table>';
	}

	public static function profile( $user ) {
		self::profile_paid( $user );
		self::profile_details( $user );
		$plans = self::plans_of( $user->ID );
		if ( ! $plans ) {
			return;
		}
		echo '<h2 id="aiww-plans">Saved workforce plans</h2><p>Names and dates only: the answers inside a plan are for the person who made it. Tick any to delete, then save this page. Deleting the user deletes all of them.</p>'
			. '<table class="widefat striped" style="max-width:760px"><thead><tr><th>Delete</th><th>Plan</th><th>Roles</th><th>Last saved</th></tr></thead><tbody>';
		foreach ( $plans as $p ) {
			echo '<tr><td><input type="checkbox" name="aiww_plan_delete[]" value="' . esc_attr( $p['id'] ) . '" aria-label="' . esc_attr( 'Delete ' . $p['name'] ) . '"></td><td>' . esc_html( $p['name'] ) . '</td><td>' . (int) $p['roles'] . '</td><td>' . esc_html( wp_date( 'j M Y, g:i a', strtotime( $p['updated'] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** WordPress has checked the form's nonce before this runs. */
	public static function profile_save( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_POST['aiww_until'] ) && is_string( $_POST['aiww_until'] ) && current_user_can( 'manage_options' ) ) {
			$until = sanitize_text_field( wp_unslash( $_POST['aiww_until'] ) );
			if ( '' === $until ) {
				AIWW_Employer::revoke( $user_id );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) && strtotime( $until ) ) {
				AIWW_Employer::grant( $user_id, $until );
			}
		}
		if ( isset( $_POST['aiww_details'] ) && is_array( $_POST['aiww_details'] ) && self::can_ban( get_userdata( $user_id ) ) ) {
			$in = wp_unslash( $_POST['aiww_details'] );
			foreach ( self::DETAILS as $k => $meta ) {
				update_user_meta( $user_id, $meta, wp_slash( mb_substr( sanitize_text_field( $in[ $k ] ?? '' ), 0, 120 ) ) );
			}
			if ( self::is_banned( $user_id ) !== ! empty( $_POST['aiww_ban'] ) ) {
				self::set_ban( $user_id, ! empty( $_POST['aiww_ban'] ) );
			}
		}
		// phpcs:enable
		if ( current_user_can( 'edit_user', $user_id ) && ! empty( $_POST['aiww_plan_delete'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::delete_plans( $user_id, array_map( 'absint', (array) $_POST['aiww_plan_delete'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/* ------------------------------ Privacy tools ------------------------------ */

	public static function exporters( $list ) {
		$list['aiww-plans'] = array( 'exporter_friendly_name' => 'WorkWatch saved plans', 'callback' => array( __CLASS__, 'export' ) );
		return $list;
	}

	public static function erasers( $list ) {
		$list['aiww-plans'] = array( 'eraser_friendly_name' => 'WorkWatch saved plans', 'callback' => array( __CLASS__, 'erase' ) );
		return $list;
	}

	/** One plan a page, because each can be large. */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$u   = get_user_by( 'email', $email );
		$out = array();
		$t   = AIWW_DB::t( 'plans' );
		$r   = $u ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE user_id = %d ORDER BY id LIMIT 1 OFFSET %d", $u->ID, max( 0, (int) $page - 1 ) ), ARRAY_A ) : null;
		if ( $r ) {
			$out[] = array( 'group_id' => 'aiww-plans', 'group_label' => 'Saved workforce plans', 'item_id' => 'aiww-plan-' . $r['id'], 'data' => array(
				array( 'name' => 'Plan', 'value' => esc_html( $r['name'] ) ),
				array( 'name' => 'Created (UTC)', 'value' => $r['created_at'] ),
				array( 'name' => 'Last saved (UTC)', 'value' => $r['updated_at'] ),
				array( 'name' => 'Contents', 'value' => esc_html( $r['data'] ) ),
			) );
		}
		if ( $u && 1 === (int) $page ) {
			$d = array();
			foreach ( array( 'org' => 'Organisation', 'sector' => 'Type of work', 'size' => 'People' ) as $k => $l ) {
				$d[] = array( 'name' => $l, 'value' => esc_html( self::details_of( $u )[ $k ] ) );
			}
			$d[] = array( 'name' => 'Paid until', 'value' => esc_html( AIWW_Employer::plan_until( $u->ID ) ) );
			$out[] = array( 'group_id' => 'aiww-member', 'group_label' => 'WorkWatch member', 'item_id' => 'aiww-member-' . $u->ID, 'data' => $d );
		}
		return array( 'data' => $out, 'done' => ! $r );
	}

	public static function erase( $email ) {
		$u = get_user_by( 'email', $email );
		$n = $u ? count( self::plans_of( $u->ID ) ) : 0;
		if ( $n ) {
			self::forget_user( $u->ID );
		}
		foreach ( $u ? self::DETAILS : array() as $meta ) {
			$n += (int) delete_user_meta( $u->ID, $meta );
		}
		return array( 'items_removed' => $n, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	public static function policy_text() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'AI WorkWatch', '<p>If you choose to save a workforce plan to an account, we store your email address, your name, your organisation\'s name, type of work and size, and what you entered in the plan on this website, so you can open it again on another device. We email you a code each time you sign in. The site\'s admin screens show those details and the names and dates of your plans, not your answers. You can delete a plan, or your account and everything in it, on the planner\'s start page at any time.</p>' );
		}
	}
}
