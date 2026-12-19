<?php
/**
 * Admin: review queue, data sources, AI engine and settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Admin {

	const CAP = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'oauth_callback' ) );
		foreach ( array( 'save_settings', 'sync', 'run', 'event_save', 'event_status', 'or_connect', 'or_disconnect', 'abs_import', 'export' ) as $a ) {
			add_action( 'admin_post_aiww_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function menu() {
		$pending = AIWW_Events::count_by_status()['pending'];
		$badge   = $pending ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '';
		add_menu_page( 'AI WorkWatch', 'WorkWatch' . $badge, self::CAP, 'aiww', array( __CLASS__, 'page' ), 'dashicons-chart-line', 58 );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	private static function back( $tab, $msg = '', $extra = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'aiww', 'tab' => $tab, 'aiww_msg' => rawurlencode( $msg ) ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function action_form( $action, $label, $fields = array(), $class = 'button' ) {
		$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		$h .= wp_nonce_field( 'aiww_' . $action, '_wpnonce', true, false ) . '<input type="hidden" name="action" value="aiww_' . esc_attr( $action ) . '">';
		foreach ( $fields as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $h . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/* ------------------------------ Page ------------------------------ */

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab  = sanitize_key( $_GET['tab'] ?? 'review' );
		$tabs = array( 'review' => 'Review queue', 'data' => 'Data sources', 'ai' => 'AI engine', 'settings' => 'Settings', 'help' => 'Shortcodes' );
		echo '<div class="wrap"><h1>AI WorkWatch</h1>';
		if ( ! empty( $_GET['aiww_msg'] ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( wp_unslash( rawurldecode( $_GET['aiww_msg'] ) ) ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=' . $k ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav><div style="margin-top:16px">';
		$m = 'tab_' . ( isset( $tabs[ $tab ] ) ? $tab : 'review' );
		self::$m();
		echo '</div></div>';
	}

	/* --------------------------- Review tab --------------------------- */

	private static function tab_review() {
		if ( isset( $_GET['event'] ) ) {
			self::edit_event( (int) $_GET['event'] );
			return;
		}
		$status = sanitize_key( $_GET['status'] ?? 'pending' );
		$counts = AIWW_Events::count_by_status();
		echo '<ul class="subsubsub">';
		foreach ( $counts as $s => $n ) {
			echo '<li><a ' . ( $s === $status ? 'class="current" ' : '' ) . 'href="' . esc_url( admin_url( "admin.php?page=aiww&tab=review&status=$s" ) ) . '">' . esc_html( ucfirst( $s ) ) . ' <span class="count">(' . (int) $n . ')</span></a> | </li>';
		}
		echo '</ul><p style="clear:both"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=0' ) ) . '">Add event</a> ';
		echo self::action_form( 'export', 'Export verified (CSV)' ) . self::action_form( 'export', 'Export all (JSON)', array( 'format' => 'json' ) ) . '</p>';

		$rows = AIWW_Events::query( array( 'status' => $status, 'limit' => 200 ) );
		echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Organisation / title</th><th>Category</th><th>AU jobs</th><th>Status</th><th>AI role</th><th>Origin</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">Nothing here.</td></tr>';
		}
		foreach ( $rows as $e ) {
			$num = 'unknown' === $e['number_precision'] ? 'unknown' : $e['au_jobs_min'] . ( $e['au_jobs_max'] !== $e['au_jobs_min'] ? '–' . $e['au_jobs_max'] : '' ) . ( 'approximate' === $e['number_precision'] ? ' (approx)' : '' );
			echo '<tr><td>' . esc_html( $e['effective_date'] ? $e['effective_date'] : ( $e['announcement_date'] ? $e['announcement_date'] : $e['discovered_date'] . ' (found)' ) ) . '</td>'
				. '<td><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=' . $e['id'] ) ) . '"><strong>' . esc_html( $e['organisation'] ? $e['organisation'] : '(no organisation)' ) . '</strong></a><br>' . esc_html( $e['title'] ) . '</td>'
				. '<td>' . esc_html( AIWW_Events::CATEGORIES[ $e['category'] ] ?? $e['category'] ) . '</td><td>' . esc_html( $num ) . '</td>'
				. '<td>' . esc_html( $e['change_status'] ) . '</td><td>' . esc_html( $e['ai_role'] ) . '</td><td>' . esc_html( $e['origin'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function select( $name, $options, $current ) {
		$h = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $k => $l ) {
			$k  = is_int( $k ) ? $l : $k;
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( $current, $k, false ) . '>' . esc_html( '' === $l ? '—' : $l ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function edit_event( $id ) {
		$e = $id ? AIWW_Events::get( $id ) : array_fill_keys( array_merge( AIWW_Events::CONTENT_FIELDS, array( 'id', 'review_status', 'origin', 'review_note', 'ai_model', 'discovered_date', 'event_key', 'ai_original' ) ), '' );
		if ( ! $e ) {
			echo '<p>Event not found.</p>';
			return;
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review' ) ) . '">&larr; Back to queue</a></p>';
		if ( $id ) {
			echo '<h2>' . esc_html( $e['organisation'] . ' — ' . $e['title'] ) . '</h2><p>Status: <strong>' . esc_html( $e['review_status'] ) . '</strong> · origin ' . esc_html( $e['origin'] ) . ( $e['ai_model'] ? ' (' . esc_html( $e['ai_model'] ) . ')' : '' ) . ' · found ' . esc_html( $e['discovered_date'] ) . '</p>';
			if ( $e['review_note'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $e['review_note'] ) . '</p></div>';
			}
			$dups = AIWW_Events::possible_duplicates( $e );
			if ( $dups ) {
				echo '<div class="notice notice-error inline"><p><strong>Possible duplicates</strong> (same organisation within 60 days):</p><ul>';
				foreach ( $dups as $d ) {
					echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=' . $d['id'] ) ) . '">#' . (int) $d['id'] . ' ' . esc_html( $d['title'] ) . '</a> (' . esc_html( $d['review_status'] ) . ') ' . self::action_form( 'event_status', 'Merge this event into #' . $d['id'], array( 'id' => $id, 'status' => 'merged', 'merged_into' => $d['id'] ), 'button-link' ) . '</li>';
				}
				echo '</ul></div>';
			}
			echo '<p>' . self::action_form( 'event_status', 'Approve (verified)', array( 'id' => $id, 'status' => 'verified' ), 'button button-primary' )
				. self::action_form( 'event_status', 'Reject', array( 'id' => $id, 'status' => 'rejected' ) )
				. self::action_form( 'event_status', 'Back to pending', array( 'id' => $id, 'status' => 'pending' ) ) . '</p>';
		} else {
			echo '<h2>Add event</h2>';
		}

		$cats = AIWW_Events::CATEGORIES;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'aiww_event_save', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="aiww_event_save"><input type="hidden" name="id" value="' . (int) $id . '"><table class="form-table">';
		$row = static function ( $label, $html ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore
		};
		$in = static function ( $n, $v, $type = 'text', $w = 'regular-text' ) {
			return '<input type="' . $type . '" class="' . $w . '" name="e[' . $n . ']" value="' . esc_attr( (string) $v ) . '">';
		};
		$row( 'Organisation', $in( 'organisation', $e['organisation'] ) );
		$row( 'Headline', $in( 'title', $e['title'], 'text', 'large-text' ) );
		$row( 'Summary', '<textarea class="large-text" rows="3" name="e[summary]">' . esc_textarea( (string) $e['summary'] ) . '</textarea>' );
		$row( 'Category', self::select( 'e[category]', $cats, $e['category'] ) );
		$row( 'Announcement date', $in( 'announcement_date', $e['announcement_date'], 'date', '' ) );
		$row( 'Effective date', $in( 'effective_date', $e['effective_date'], 'date', '' ) . ' <span class="description">When the change happened or takes effect.</span>' );
		$row( 'Australian jobs (min / max)', $in( 'au_jobs_min', $e['au_jobs_min'], 'number', 'small-text' ) . ' – ' . $in( 'au_jobs_max', $e['au_jobs_max'], 'number', 'small-text' ) . ' ' . self::select( 'e[number_precision]', AIWW_Events::PRECISION, $e['number_precision'] ) . ' <span class="description">Leave blank and choose "unknown" if no number was reported.</span>' );
		$row( 'Global jobs', $in( 'global_jobs', $e['global_jobs'], 'number', 'small-text' ) );
		$row( 'AI role', self::select( 'e[ai_role]', AIWW_Events::AI_ROLE, $e['ai_role'] ) );
		$row( 'Occurred or planned', self::select( 'e[change_status]', AIWW_Events::CHANGE, $e['change_status'] ) );
		$row( 'Scope', self::select( 'e[scope]', AIWW_Events::SCOPES, $e['scope'] ) );
		$row( 'Industry', $in( 'industry', $e['industry'] ) );
		$row( 'Occupations', $in( 'occupations', $e['occupations'], 'text', 'large-text' ) );
		$row( 'Source URL', $in( 'source_url', $e['source_url'], 'url', 'large-text' ) . ( $e['source_url'] ? ' <a href="' . esc_url( $e['source_url'] ) . '" target="_blank" rel="noopener">open</a>' : '' ) );
		$row( 'Source name', $in( 'source_name', $e['source_name'] ) );
		$row( 'Source reliability', self::select( 'e[source_reliability]', AIWW_Events::RELIABILITY, $e['source_reliability'] ) );
		$row( 'Evidence (quote)', '<textarea class="large-text" rows="3" name="e[evidence]">' . esc_textarea( (string) $e['evidence'] ) . '</textarea>' );
		$row( 'Reason for change', '<input type="text" class="large-text" name="reason" placeholder="Required when editing: what changed and why">' );
		echo '</table>';
		submit_button( $id ? 'Save changes (keeps a revision)' : 'Add to review queue' );
		echo '</form>';

		if ( $id ) {
			if ( $e['ai_original'] ) {
				echo '<details><summary>Original AI extraction</summary><pre style="white-space:pre-wrap">' . esc_html( wp_json_encode( json_decode( $e['ai_original'] ), JSON_PRETTY_PRINT ) ) . '</pre></details>';
			}
			$revs = AIWW_Events::revisions( $id );
			echo '<h3>History</h3>';
			if ( ! $revs ) {
				echo '<p>No changes yet.</p>';
			}
			foreach ( $revs as $r ) {
				echo '<details><summary>' . esc_html( get_date_from_gmt( $r['created_at'] ) . ' · ' . $r['changed_by'] . ' · ' . $r['reason'] ) . '</summary><pre style="white-space:pre-wrap">' . esc_html( wp_json_encode( json_decode( $r['snapshot'] ), JSON_PRETTY_PRINT ) ) . '</pre></details>';
			}
		}
	}

	public static function do_event_save() {
		self::guard( 'aiww_event_save' );
		$id   = (int) ( $_POST['id'] ?? 0 );
		$data = wp_unslash( (array) ( $_POST['e'] ?? array() ) );
		if ( ! $id ) {
			$new = AIWW_Events::create( $data, 'manual' );
			self::back( 'review', $new ? 'Event added to the review queue.' : 'Could not add event.', array( 'event' => $new ) );
		}
		$reason = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
		if ( '' === $reason ) {
			self::back( 'review', 'Please give a reason for the change.', array( 'event' => $id ) );
		}
		$old = AIWW_Events::get( $id );
		$ok  = AIWW_Events::update( $id, $data, 'Edited: ' . $reason );
		// Record AI corrections as reviewed examples for future prompt tests.
		if ( $ok && $old && 'ai' === $old['origin'] ) {
			$ex   = get_option( 'aiww_examples', array() );
			$ex[] = array( 'event_id' => $id, 'reason' => $reason, 'ai' => $old['ai_original'], 'corrected' => AIWW_Events::sanitize( $data ), 'at' => current_time( 'mysql' ) );
			update_option( 'aiww_examples', array_slice( $ex, -500 ), false );
		}
		self::back( 'review', $ok ? 'Saved. The previous version is kept in History.' : 'Save failed.', array( 'event' => $id ) );
	}

	public static function do_event_status() {
		self::guard( 'aiww_event_status' );
		$id     = (int) ( $_POST['id'] ?? 0 );
		$status = sanitize_key( $_POST['status'] ?? '' );
		if ( ! in_array( $status, AIWW_Events::REVIEW, true ) ) {
			self::back( 'review', 'Unknown status.' );
		}
		$changes = array( 'review_status' => $status );
		if ( 'merged' === $status ) {
			$changes['merged_into'] = (int) ( $_POST['merged_into'] ?? 0 );
		}
		AIWW_Events::update( $id, $changes, 'Status set to ' . $status );
		self::back( 'review', 'Event #' . $id . ' marked ' . $status . '.', 'verified' === $status || 'rejected' === $status ? array() : array( 'event' => $id ) );
	}

	public static function do_export() {
		self::guard( 'aiww_export' );
		global $wpdb;
		$json = 'json' === ( $_POST['format'] ?? '' );
		$rows = $wpdb->get_results( 'SELECT * FROM ' . AIWW_DB::t( 'events' ) . ( $json ? '' : " WHERE review_status = 'verified'" ) . ' ORDER BY id', ARRAY_A );
		nocache_headers();
		if ( $json ) {
			header( 'Content-Type: application/json' );
			header( 'Content-Disposition: attachment; filename=aiww-events-' . gmdate( 'Ymd' ) . '.json' );
			echo wp_json_encode( array( 'exported' => gmdate( 'c' ), 'events' => $rows ), JSON_PRETTY_PRINT );
			exit;
		}
		header( 'Content-Type: text/csv' );
		header( 'Content-Disposition: attachment; filename=aiww-verified-' . gmdate( 'Ymd' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		if ( $rows ) {
			fputcsv( $out, array_keys( $rows[0] ) );
			foreach ( $rows as $r ) {
				// Neutralise spreadsheet formulas.
				fputcsv( $out, array_map( static function ( $v ) {
					return is_string( $v ) && preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v;
				}, $r ) );
			}
		}
		exit;
	}

	/* ---------------------------- Data tab ---------------------------- */

	private static function tab_data() {
		$s    = AIWW_Settings::all();
		$last = get_option( 'aiww_feed_last' );
		$run  = get_option( 'aiww_last_run' );
		echo '<h2>Claude data feed (GitHub)</h2><p>Claude curates <code>data/events.json</code>, <code>data/occupations.json</code> and <code>data/briefings.json</code> in <a href="' . esc_url( 'https://github.com/' . $s['github_repo'] ) . '" target="_blank">' . esc_html( $s['github_repo'] ) . '</a>. Feed events land in the review queue' . ( $s['feed_trust_status'] ? ', <strong>except that the feed\'s own verified/rejected status is trusted</strong>' : '' ) . '.</p>';
		echo '<p>' . self::action_form( 'sync', 'Sync feed now', array(), 'button button-primary' ) . self::action_form( 'run', 'Run full update now' ) . '</p>';
		if ( $last ) {
			echo '<p>Last sync: ' . esc_html( $last['time'] ) . ' — ' . ( $last['ok'] ? 'OK' : '<strong>errors</strong>' ) . '</p><pre>' . esc_html( wp_json_encode( $last['report'], JSON_PRETTY_PRINT ) ) . '</pre>';
		}
		if ( $run ) {
			echo '<p>Last full run (' . esc_html( $run['trigger'] ) . '): ' . esc_html( $run['time'] ) . '</p><pre>' . esc_html( implode( "\n", $run['log'] ) ) . '</pre>';
		}
		$next = wp_next_scheduled( AIWW_Engine::HOOK );
		echo '<p>Scheduled runs at ' . esc_html( $s['schedule_times'] ) . ' (' . esc_html( wp_timezone_string() ) . '). Next check: ' . esc_html( $next ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ) ) : 'not scheduled' ) . '. WP-Cron runs on site traffic; for reliable timing add a real cron hitting <code>wp-cron.php</code>.</p>';

		echo '<h2>ABS Data API</h2><p>Find a dataflow, then add a series line in Settings as <code>Label|DATAFLOW_ID|KEY|unit</code>. Use the ABS Data Explorer to build an exact key (one series per line).</p>';
		echo '<form method="get"><input type="hidden" name="page" value="aiww"><input type="hidden" name="tab" value="data"><input type="search" name="abs_q" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['abs_q'] ?? '' ) ) ) . '" placeholder="e.g. labour force, vacancies"> <button class="button">Search ABS dataflows</button></form>';
		if ( ! empty( $_GET['abs_q'] ) ) {
			$r = AIWW_ABS::discover( sanitize_text_field( wp_unslash( $_GET['abs_q'] ) ) );
			if ( is_wp_error( $r ) ) {
				echo '<p class="notice notice-error inline">' . esc_html( $r->get_error_message() ) . '</p>';
			} else {
				echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Dataflow ID</th><th>Version</th><th>Name</th></tr></thead><tbody>';
				foreach ( array_slice( $r, 0, 50 ) as $d ) {
					echo '<tr><td><code>' . esc_html( $d['id'] ) . '</code></td><td>' . esc_html( $d['version'] ) . '</td><td>' . esc_html( $d['name'] ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}
		$series = AIWW_ABS::series();
		echo '<p>Configured series: ' . count( $series ) . '. ' . ( $series ? self::action_form( 'abs_import', 'Import ABS series now' ) : '' ) . '</p>';
		$abs = get_option( 'aiww_abs_last' );
		if ( $abs ) {
			echo '<pre>' . esc_html( $abs['time'] . "\n" . implode( "\n", $abs['report'] ) ) . '</pre>';
		}
	}

	public static function do_sync() {
		self::guard( 'aiww_sync' );
		$r = AIWW_Feed::sync();
		self::back( 'data', sprintf( 'Feed synced: %d new, %d updated, %d unchanged.%s', $r['created'], $r['updated'], $r['unchanged'], $r['errors'] ? ' Errors: ' . implode( '; ', $r['errors'] ) : '' ) );
	}

	public static function do_run() {
		self::guard( 'aiww_run' );
		self::back( 'data', implode( ' | ', AIWW_Engine::run( 'manual' ) ) );
	}

	public static function do_abs_import() {
		self::guard( 'aiww_abs_import' );
		self::back( 'data', implode( ' | ', AIWW_ABS::import_all() ) );
	}

	/* ----------------------------- AI tab ----------------------------- */

	public static function oauth_callback() {
		if ( empty( $_GET['aiww_or_callback'] ) || empty( $_GET['code'] ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		$r = AIWW_OpenRouter::handle_callback( sanitize_text_field( wp_unslash( $_GET['code'] ) ), sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ) );
		self::back( 'ai', is_wp_error( $r ) ? 'OpenRouter sign-in failed: ' . $r->get_error_message() : 'Connected to OpenRouter.' );
	}

	public static function do_or_connect() {
		self::guard( 'aiww_or_connect' );
		wp_redirect( AIWW_OpenRouter::auth_url() ); // External: openrouter.ai.
		exit;
	}

	public static function do_or_disconnect() {
		self::guard( 'aiww_or_disconnect' );
		AIWW_OpenRouter::disconnect();
		self::back( 'ai', 'Disconnected from OpenRouter. The stored key was deleted from this site (revoke it at openrouter.ai/settings/keys too).' );
	}

	private static function tab_ai() {
		global $wpdb;
		$s = AIWW_Settings::all();
		echo '<h2>OpenRouter</h2>';
		if ( AIWW_OpenRouter::connected() ) {
			$info = AIWW_OpenRouter::key_info();
			echo '<p>✅ Connected. ' . ( is_wp_error( $info ) ? '' : esc_html( sprintf( 'OpenRouter usage on this key: $%.4f%s.', $info['usage'] ?? 0, isset( $info['limit'] ) && null !== $info['limit'] ? ' of $' . $info['limit'] . ' limit' : '' ) ) ) . ' ' . self::action_form( 'or_disconnect', 'Disconnect' ) . '</p>';
		} else {
			echo '<p>Sign in with your OpenRouter account. No API key to copy: OpenRouter creates one for this site and sends it back securely (OAuth PKCE). Tip: set a spending limit on the key in OpenRouter too.</p><p>' . self::action_form( 'or_connect', 'Sign in with OpenRouter', array(), 'button button-primary' ) . '</p>';
		}

		$month = AIWW_OpenRouter::spend( gmdate( 'Y-m-01 00:00:00' ) );
		$day   = AIWW_OpenRouter::spend( gmdate( 'Y-m-d 00:00:00' ) );
		echo '<h2>Budget</h2><p>This month: <strong>$' . esc_html( number_format( $month, 4 ) ) . '</strong> of $' . esc_html( $s['ai_monthly_budget'] ) . ' · Today: $' . esc_html( number_format( $day, 4 ) ) . ' of $' . esc_html( $s['ai_daily_budget'] ) . ( AIWW_OpenRouter::budget_ok() ? '' : ' · <strong style="color:#b32d2e">Suspended: budget reached</strong>' ) . '</p>';
		echo '<p>AI engine is <strong>' . ( $s['ai_enabled'] ? 'ON' : 'OFF' ) . '</strong>. Model: <code>' . esc_html( $s['ai_model'] ? $s['ai_model'] : 'none' ) . '</code>' . ( $s['ai_fallback_model'] ? ', fallback <code>' . esc_html( $s['ai_fallback_model'] ) . '</code>' : '' ) . '. Change these in Settings.</p>';

		$by = $wpdb->get_results( $wpdb->prepare( 'SELECT model, COUNT(*) n, SUM(input_tokens) i, SUM(output_tokens) o, SUM(cost_usd) c, SUM(ok=0) e FROM ' . AIWW_DB::t( 'ai_log' ) . ' WHERE created_at >= %s GROUP BY model', gmdate( 'Y-m-01 00:00:00' ) ), ARRAY_A );
		echo '<h3>Usage this month by model</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>Model</th><th>Requests</th><th>Errors</th><th>Input tokens</th><th>Output tokens</th><th>Cost (USD)</th></tr></thead><tbody>';
		foreach ( $by as $r ) {
			echo '<tr><td>' . esc_html( $r['model'] ) . '</td><td>' . (int) $r['n'] . '</td><td>' . (int) $r['e'] . '</td><td>' . (int) $r['i'] . '</td><td>' . (int) $r['o'] . '</td><td>' . esc_html( number_format( (float) $r['c'], 5 ) ) . '</td></tr>';
		}
		echo $by ? '' : '<tr><td colspan="6">No AI requests yet.</td></tr>';
		echo '</tbody></table>';

		$items = $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . AIWW_DB::t( 'items' ) . " WHERE status <> 'alias' GROUP BY status", ARRAY_A );
		echo '<h3>Discovered articles</h3><p>';
		foreach ( $items as $r ) {
			echo esc_html( $r['status'] . ': ' . $r['n'] ) . ' &nbsp; ';
		}
		echo $items ? '' : 'None yet.';
		echo '</p><p>Corrected AI examples saved for prompt testing: ' . count( (array) get_option( 'aiww_examples', array() ) ) . '. Prompt version: <code>' . esc_html( AIWW_Engine::PROMPT_VERSION ) . '</code>.</p>';
	}

	/* -------------------------- Settings tab -------------------------- */

	private static function tab_settings() {
		$s = AIWW_Settings::all();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'aiww_save_settings', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="aiww_save_settings">';
		$text = static function ( $k, $label, $desc = '', $class = 'regular-text', $type = 'text' ) use ( $s ) {
			echo '<tr><th><label for="aiww_' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input id="aiww_' . esc_attr( $k ) . '" type="' . esc_attr( $type ) . '" step="any" class="' . esc_attr( $class ) . '" name="s[' . esc_attr( $k ) . ']" value="' . esc_attr( $s[ $k ] ) . '">' . ( $desc ? '<p class="description">' . wp_kses_post( $desc ) . '</p>' : '' ) . '</td></tr>';
		};
		$area = static function ( $k, $label, $desc = '' ) use ( $s ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><textarea class="large-text code" rows="4" name="s[' . esc_attr( $k ) . ']">' . esc_textarea( $s[ $k ] ) . '</textarea>' . ( $desc ? '<p class="description">' . wp_kses_post( $desc ) . '</p>' : '' ) . '</td></tr>';
		};
		$check = static function ( $k, $label, $desc = '' ) use ( $s ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="s[' . esc_attr( $k ) . ']" value="1"' . checked( $s[ $k ], 1, false ) . '> ' . wp_kses_post( $desc ) . '</label></td></tr>';
		};

		echo '<h2>Branding</h2><table class="form-table">';
		$text( 'brand_name', 'Brand name' );
		$text( 'accent_color', 'Accent colour', '', 'small-text' );
		$text( 'tracking_start', 'Tracking start date', 'YYYY-MM-DD. Shown as "since" on the counter.', 'regular-text', 'date' );
		$text( 'cache_minutes', 'Cache (minutes)', '', 'small-text', 'number' );
		echo '</table><h2>GitHub (Claude feed and updates)</h2><table class="form-table">';
		$text( 'github_repo', 'Repository', 'owner/name' );
		$text( 'github_branch', 'Branch', '', 'small-text' );
		echo '<tr><th>GitHub token</th><td><input type="password" class="regular-text" name="github_token" autocomplete="new-password" placeholder="' . ( AIWW_Settings::has_secret( 'github_token' ) ? 'Saved (leave blank to keep)' : 'Only needed for a private repo' ) . '"> <label><input type="checkbox" name="github_token_clear" value="1"> clear</label></td></tr>';
		$check( 'auto_update', 'Auto-update plugin', 'Install new releases from GitHub automatically (WordPress checks twice a day).' );
		$check( 'feed_trust_status', 'Trust feed status', 'Accept "verified"/"rejected" from the Claude feed without re-review here. Off is safer.' );
		echo '</table><h2>AI engine (OpenRouter)</h2><table class="form-table">';
		$check( 'ai_enabled', 'Enable AI engine', 'Discover articles and extract events on schedule. Results always go to the review queue.' );
		$models = AIWW_OpenRouter::models();
		if ( is_wp_error( $models ) || ! $models ) {
			$text( 'ai_model', 'Model ID', 'Could not load the model list. Enter an OpenRouter model id.' );
			$text( 'ai_fallback_model', 'Fallback model ID' );
		} else {
			foreach ( array( 'ai_model' => 'Model', 'ai_fallback_model' => 'Fallback model' ) as $k => $l ) {
				echo '<tr><th>' . esc_html( $l ) . '</th><td><select name="s[' . esc_attr( $k ) . ']"><option value="">—</option>';
				foreach ( $models as $m ) {
					echo '<option value="' . esc_attr( $m['id'] ) . '"' . selected( $s[ $k ], $m['id'], false ) . '>' . esc_html( sprintf( '%s — $%.2f in / $%.2f out per M tokens%s', $m['name'], $m['in'], $m['out'], $m['structured'] ? '' : ' (JSON mode only)' ) ) . '</option>';
				}
				echo '</select></td></tr>';
			}
			echo '<tr><th></th><td><p class="description">Only models that list structured-output support are shown, cheapest first (live from OpenRouter). DeepSeek, Qwen and Mistral models are good low-cost choices.</p></td></tr>';
		}
		$text( 'ai_monthly_budget', 'Monthly budget (USD)', '', 'small-text', 'number' );
		$text( 'ai_daily_budget', 'Daily budget (USD)', '', 'small-text', 'number' );
		$text( 'ai_items_per_run', 'Max articles per run', '', 'small-text', 'number' );
		$text( 'ai_max_input_chars', 'Max input characters', '', 'small-text', 'number' );
		$text( 'ai_max_output_tokens', 'Max output tokens', '', 'small-text', 'number' );
		$text( 'schedule_times', 'Run times', 'Comma-separated HH:MM in the site timezone (' . esc_html( wp_timezone_string() ) . '). Set Settings → General → Timezone to Brisbane.' );
		$area( 'rss_sources', 'RSS feeds', 'One URL per line: newsrooms, government media releases, unions, industry bodies. Respect each publisher\'s terms.' );
		$check( 'gdelt_enabled', 'GDELT discovery', 'Query the GDELT DOC 2.0 API (headlines and links only).' );
		$text( 'gdelt_query', 'GDELT query', '', 'large-text' );
		$text( 'kw_ai', 'AI keywords', 'An article must match one of these…', 'large-text' );
		$text( 'kw_jobs', 'Jobs keywords', '…and one of these before any AI call is made.', 'large-text' );
		echo '</table><h2>ABS series</h2><table class="form-table">';
		$area( 'abs_series', 'Series', 'One per line: <code>Label|DATAFLOW_ID|KEY|unit</code>. Find IDs on the Data sources tab.' );
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	public static function do_save_settings() {
		self::guard( 'aiww_save_settings' );
		$in  = wp_unslash( (array) ( $_POST['s'] ?? array() ) );
		$def = AIWW_Settings::defaults();
		$out = array();
		foreach ( $def as $k => $d ) {
			if ( is_int( $d ) && in_array( $k, array( 'feed_trust_status', 'ai_enabled', 'gdelt_enabled', 'auto_update' ), true ) ) {
				$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
			} elseif ( ! array_key_exists( $k, $in ) ) {
				continue;
			} elseif ( is_int( $d ) || is_float( $d ) ) {
				$out[ $k ] = max( 0, 0 + ( is_numeric( $in[ $k ] ) ? $in[ $k ] : $d ) );
			} elseif ( in_array( $k, array( 'rss_sources', 'abs_series' ), true ) ) {
				$out[ $k ] = sanitize_textarea_field( $in[ $k ] );
			} else {
				$out[ $k ] = sanitize_text_field( $in[ $k ] );
			}
		}
		if ( isset( $out['accent_color'] ) && ! sanitize_hex_color( $out['accent_color'] ) ) {
			$out['accent_color'] = $def['accent_color'];
		}
		AIWW_Settings::update( $out );
		if ( ! empty( $_POST['github_token_clear'] ) ) {
			AIWW_Settings::set_secret( 'github_token', '' );
		} elseif ( ! empty( $_POST['github_token'] ) ) {
			AIWW_Settings::set_secret( 'github_token', sanitize_text_field( wp_unslash( $_POST['github_token'] ) ) );
		}
		AIWW_Events::flush_cache();
		delete_site_transient( 'aiww_release' );
		self::back( 'settings', 'Settings saved.' );
	}

	/* ---------------------------- Help tab ---------------------------- */

	private static function tab_help() {
		echo '<table class="widefat striped" style="max-width:900px"><tbody>'
			. '<tr><td><code>[ai_workwatch_dashboard]</code></td><td>Everything below on one page.</td></tr>'
			. '<tr><td><code>[ai_workwatch_counter]</code></td><td>Verified national counter.</td></tr>'
			. '<tr><td><code>[ai_workwatch_events limit="10" category="" scope="QLD"]</code></td><td>Latest verified events.</td></tr>'
			. '<tr><td><code>[ai_workwatch_occupations]</code></td><td>Searchable occupation and AI exposure table.</td></tr>'
			. '<tr><td><code>[ai_workwatch_briefing count="1"]</code></td><td>Latest daily briefing.</td></tr>'
			. '<tr><td><code>[ai_workwatch_stats label="…"]</code></td><td>Chart of one ABS series (label as in Settings).</td></tr>'
			. '<tr><td><code>[ai_workwatch_methodology]</code></td><td>Methodology and limitations.</td></tr>'
			. '</tbody></table>';
	}
}
