<?php
/**
 * Admin dashboard: Overview (live activity), Costs (OpenRouter spend and
 * balance), cost alerts, and the admin-only live data endpoint.
 *
 * All numbers come from this site's AI log and from OpenRouter's own key
 * and credits endpoints. Nothing is estimated; a figure OpenRouter does not
 * return is shown as unavailable.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Dashboard {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_notices', array( __CLASS__, 'cost_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_aiww' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'aiww-admin', AIWW_URL . 'assets/aiww-admin.css', array(), AIWW_VERSION );
		wp_enqueue_script( 'aiww-admin', AIWW_URL . 'assets/aiww-admin.js', array(), AIWW_VERSION, true );
		wp_localize_script( 'aiww-admin', 'AIWW_LIVE', array(
			'url'   => esc_url_raw( rest_url( 'aiww/v1/admin-live' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'every' => 30,
		) );
	}

	public static function routes() {
		register_rest_route( 'aiww/v1', '/admin-live', array(
			'methods'             => 'GET',
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => array( __CLASS__, 'live' ),
		) );
	}

	/* ----------------------------- Data ------------------------------ */

	/** Spend figures from this site's AI log (UTC day and month, as the budget uses). */
	public static function costs() {
		$s     = AIWW_Settings::all();
		$month = AIWW_OpenRouter::spend( gmdate( 'Y-m-01 00:00:00' ) );
		$day   = AIWW_OpenRouter::spend( gmdate( 'Y-m-d 00:00:00' ) );
		$mb    = max( 0.0, (float) $s['ai_monthly_budget'] );
		$db    = max( 0.0, (float) $s['ai_daily_budget'] );
		// Forecast: other AI use at its daily rate over the days the plugin has actually been in use,
		// plus the model comparison at PANEL_RUNS runs a month at its average cost per run.
		global $wpdb;
		$days   = (int) gmdate( 't' );
		$start  = gmdate( 'Y-m-01 00:00:00' );
		$first  = (string) $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . AIWW_DB::t( 'ai_log' ) );
		$from   = $first && $first > $start ? $first : $start;
		$active = $first ? max( 1, (int) floor( ( time() - strtotime( substr( $from, 0, 10 ) . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS ) + 1 ) : 0;
		$panel  = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(cost_usd) FROM ' . AIWW_DB::t( 'ai_log' ) . ' WHERE purpose = %s AND created_at >= %s', 'model_panel', $start ) );
		$avg    = self::avg_run_cost( class_exists( 'AIWW_Panel' ) ? AIWW_Panel::runs() : array() );
		$fc     = self::forecast( max( 0.0, $month - $panel ), $active, $days, $avg, self::PANEL_RUNS );
		return array(
			'today'        => $day,
			'month'        => $month,
			'daily_budget' => $db,
			'month_budget' => $mb,
			'month_pct'    => $mb > 0 ? 100 * $month / $mb : 0,
			'day_pct'      => $db > 0 ? 100 * $day / $db : 0,
			'pace'         => $fc,
			'active_days'  => $active,
			'avg_run'      => $avg,
			'suspended'    => ! AIWW_OpenRouter::budget_ok(),
			'alert_pct'    => (float) $s['cost_alert_pct'],
		);
	}

	const PANEL_RUNS = 2; // Model comparison runs expected each month.

	/**
	 * Expected spend for the month: other AI use at its daily rate over the days in use,
	 * plus the expected model comparison runs at their average cost. Pure.
	 */
	public static function forecast( $other, $active_days, $days_in_month, $avg_run, $runs ) {
		$rate = $active_days > 0 ? (float) $other / $active_days : 0.0;
		return $rate * $days_in_month + $runs * (float) $avg_run;
	}

	/** Average cost of the recent model comparison runs (up to six), or 0 if none. Pure. */
	public static function avg_run_cost( array $runs ) {
		$c = array();
		foreach ( array_slice( $runs, 0, 6 ) as $r ) {
			if ( isset( $r['cost_usd'] ) && (float) $r['cost_usd'] > 0 ) {
				$c[] = (float) $r['cost_usd'];
			}
		}
		return $c ? array_sum( $c ) / count( $c ) : 0.0;
	}

	/** Daily spend for the last $n days (UTC), oldest first; days with no calls are 0. */
	public static function daily( $n = 30 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d 00:00:00', time() - ( $n - 1 ) * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(created_at) d, SUM(cost_usd) c, COUNT(*) n FROM ' . AIWW_DB::t( 'ai_log' ) . ' WHERE created_at >= %s GROUP BY DATE(created_at)', $since ), ARRAY_A );
		$by    = array();
		foreach ( $rows as $r ) {
			$by[ $r['d'] ] = array( (float) $r['c'], (int) $r['n'] );
		}
		$out = array();
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			$d     = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$out[] = array( 'date' => $d, 'cost' => $by[ $d ][0] ?? 0.0, 'calls' => $by[ $d ][1] ?? 0 );
		}
		return $out;
	}

	/** Recent happenings across the system, newest first. */
	public static function activity( $limit = 20 ) {
		global $wpdb;
		$out = array();
		$add = static function ( $gmt, $type, $text, $state = '' ) use ( &$out ) {
			if ( $gmt ) {
				$out[] = array( 'ts' => strtotime( $gmt . ' UTC' ), 'type' => $type, 'text' => $text, 'state' => $state );
			}
		};
		$ev = AIWW_DB::t( 'events' );
		foreach ( $wpdb->get_results( 'SELECT r.created_at, r.reason, r.changed_by, e.id, e.organisation, e.title FROM ' . AIWW_DB::t( 'event_revisions' ) . " r JOIN $ev e ON e.id = r.event_id ORDER BY r.id DESC LIMIT 12", ARRAY_A ) as $r ) {
			$st = false !== stripos( $r['reason'], 'verified' ) ? 'good' : ( false !== stripos( $r['reason'], 'rejected' ) ? 'bad' : '' );
			$add( $r['created_at'], 'Event', '#' . $r['id'] . ' ' . $r['organisation'] . ': ' . self::reason_text( $r['reason'] ) . ( $r['changed_by'] ? ' (' . $r['changed_by'] . ')' : '' ), $st );
		}
		foreach ( $wpdb->get_results( 'SELECT created_at, model, purpose, ok, cost_usd, error FROM ' . AIWW_DB::t( 'ai_log' ) . ' ORDER BY id DESC LIMIT 10', ARRAY_A ) as $r ) {
			$add( $r['created_at'], 'AI', ucfirst( $r['purpose'] ) . ' with ' . $r['model'] . ' · $' . number_format( (float) $r['cost_usd'], 4 ) . ( $r['ok'] ? '' : ' · failed: ' . $r['error'] ), $r['ok'] ? '' : 'bad' );
		}
		foreach ( $wpdb->get_results( 'SELECT created_at, title, source, status FROM ' . AIWW_DB::t( 'items' ) . " WHERE status <> 'alias' ORDER BY id DESC LIMIT 8", ARRAY_A ) as $r ) {
			$add( $r['created_at'], 'Article', 'Found in ' . $r['source'] . ': ' . $r['title'] . ' (' . $r['status'] . ')' );
		}
		$feed = get_option( 'aiww_feed_last' );
		if ( ! empty( $feed['time'] ) ) {
			$rep = (array) ( $feed['report'] ?? array() );
			$add( get_gmt_from_date( $feed['time'] ), 'Feed', 'Claude feed synced: ' . (int) ( $rep['created'] ?? 0 ) . ' new, ' . (int) ( $rep['updated'] ?? 0 ) . ' updated' . ( empty( $feed['ok'] ) ? ', with errors' : '' ), empty( $feed['ok'] ) ? 'bad' : 'good' );
		}
		$run = get_option( 'aiww_last_run' );
		if ( ! empty( $run['time'] ) ) {
			$add( get_gmt_from_date( $run['time'] ), 'Run', 'Full update (' . $run['trigger'] . ') finished' );
		}
		$rel = get_option( 'aiww_release_checked' );
		if ( ! empty( $rel['time'] ) ) {
			$add( get_gmt_from_date( $rel['time'] ), 'Update', 'Checked GitHub: latest ' . ( $rel['found'] ?? 'unknown' ) . ( version_compare( (string) ( $rel['found'] ?? '0' ), AIWW_VERSION, '>' ) ? ' (update available)' : ' (up to date)' ) );
		}
		usort( $out, static function ( $a, $b ) {
			return $b['ts'] <=> $a['ts'];
		} );
		return array_slice( $out, 0, $limit );
	}

	private static function reason_text( $r ) {
		$map = array( 'Status set to verified' => 'approved', 'Status set to rejected' => 'rejected', 'Status set to pending' => 'moved back to review', 'Status set to merged' => 'merged as duplicate' );
		return $map[ $r ] ?? $r;
	}

	/** Everything the live panels show, for the polling script. */
	public static function live() {
		global $wpdb;
		$c     = self::costs();
		$acct  = AIWW_OpenRouter::account();
		$feed  = get_option( 'aiww_feed_last' );
		$run   = get_option( 'aiww_last_run' );
		$next  = wp_next_scheduled( AIWW_Engine::HOOK );
		$rel   = get_site_transient( 'aiww_release_' . str_replace( '.', '_', AIWW_VERSION ) );
		$src   = AIWW_Sources::summary();
		$queue = array();
		foreach ( $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . AIWW_DB::t( 'items' ) . " WHERE status IN ('queued','retry','failed') GROUP BY status", ARRAY_A ) as $r ) {
			$queue[ $r['status'] ] = (int) $r['n'];
		}
		$acts = array();
		foreach ( self::activity() as $a ) {
			$acts[] = array( 'when' => wp_date( 'j M, g:i a', $a['ts'] ), 'ago' => human_time_diff( $a['ts'] ) . ' ago', 'type' => $a['type'], 'text' => $a['text'], 'state' => $a['state'] );
		}
		return array(
			'now'      => wp_date( 'g:i:s a' ),
			'events'   => AIWW_Events::count_by_status(),
			'queue'    => $queue + array( 'queued' => 0, 'retry' => 0, 'failed' => 0 ),
			'costs'    => $c,
			'account'  => $acct,
			'feed'     => array( 'time' => $feed['time'] ?? null, 'ok' => $feed['ok'] ?? null ),
			'run'      => array( 'time' => $run['time'] ?? null, 'trigger' => $run['trigger'] ?? null ),
			'next'     => $next ? wp_date( 'D j M, g:i a', $next ) : null,
			'sources'  => array( 'ok' => $src['ok'], 'failed' => $src['failed'] ),
			'version'  => AIWW_VERSION,
			'latest'   => $rel['version'] ?? null,
			'ai'       => array( 'enabled' => (bool) AIWW_Settings::get( 'ai_enabled' ), 'connected' => AIWW_OpenRouter::connected() ),
			'activity' => $acts,
		);
	}

	/* ---------------------------- Alerts ----------------------------- */

	/** Current cost alerts: [level, text]. */
	public static function alerts() {
		$c   = self::costs();
		$out = array();
		if ( $c['suspended'] ) {
			$out[] = array( 'critical', sprintf( 'AI budget reached ($%s of $%s this month, $%s of $%s today). AI processing is paused until the budget resets.', self::usd( $c['month'] ), self::usd( $c['month_budget'], 2 ), self::usd( $c['today'] ), self::usd( $c['daily_budget'], 2 ) ) );
		} elseif ( $c['month_budget'] > 0 && $c['month_pct'] >= $c['alert_pct'] ) {
			$out[] = array( 'warning', sprintf( 'AI spend is at %d%% of this month\'s budget ($%s of $%s).', round( $c['month_pct'] ), self::usd( $c['month'] ), self::usd( $c['month_budget'], 2 ) ) );
		}
		$a = AIWW_OpenRouter::connected() ? get_transient( 'aiww_or_account' ) : null; // Cached only: never call OpenRouter on every admin page.
		if ( is_array( $a ) && null !== $a['balance'] && $a['balance'] < (float) AIWW_Settings::get( 'credit_alert' ) ) {
			$out[] = array( 'warning', sprintf( 'OpenRouter credit balance is low: $%s left.', self::usd( $a['balance'], 2 ) ) );
		}
		return $out;
	}

	public static function cost_notice() {
		if ( ! current_user_can( AIWW_Admin::CAP ) ) {
			return;
		}
		foreach ( self::alerts() as $al ) {
			echo '<div class="notice notice-' . ( 'critical' === $al[0] ? 'error' : 'warning' ) . '"><p><strong>AI WorkWatch:</strong> ' . esc_html( $al[1] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=costs' ) ) . '">See costs</a></p></div>';
		}
	}

	/** Hourly from cron: optional email, once per alert per month. */
	public static function maybe_email() {
		if ( ! AIWW_Settings::get( 'cost_alert_email' ) ) {
			return;
		}
		if ( AIWW_OpenRouter::connected() ) {
			AIWW_OpenRouter::account(); // Refresh the cached balance hourly.
		}
		$sent = (array) get_option( 'aiww_alert_sent', array() );
		foreach ( self::alerts() as $al ) {
			$key = gmdate( 'Y-m' ) . '|' . md5( preg_replace( '/[\d.$%]+/', '', $al[1] ) );
			if ( isset( $sent[ $key ] ) ) {
				continue;
			}
			wp_mail( get_option( 'admin_email' ), '[AI WorkWatch] Cost alert', $al[1] . "\n\n" . admin_url( 'admin.php?page=aiww&tab=costs' ) );
			$sent[ $key ] = time();
		}
		update_option( 'aiww_alert_sent', array_slice( $sent, -50, null, true ), false );
	}

	/* ---------------------------- Helpers ---------------------------- */

	public static function usd( $v, $dp = 4 ) {
		return number_format( (float) $v, $v >= 1 && 4 === $dp ? 2 : $dp );
	}

	private static function meter( $pct, $label ) {
		$p     = max( 0, min( 100, $pct ) );
		$level = $pct >= 100 ? 'critical' : ( $pct >= (float) AIWW_Settings::get( 'cost_alert_pct' ) ? 'warning' : 'good' );
		return '<div class="aiww-meter" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( round( $p ) ) . '" aria-label="' . esc_attr( $label ) . '"><span class="is-' . $level . '" style="width:' . esc_attr( round( $p, 1 ) ) . '%"></span></div>';
	}

	private static function tile( $label, $value_html, $sub_html = '', $live = '' ) {
		return '<div class="aiww-tile"><div class="aiww-tile-label">' . esc_html( $label ) . '</div><div class="aiww-tile-value"' . ( $live ? ' data-live="' . esc_attr( $live ) . '"' : '' ) . '>' . $value_html . '</div>' . ( $sub_html ? '<div class="aiww-tile-sub">' . $sub_html . '</div>' : '' ) . '</div>';
	}

	/* --------------------------- Overview ---------------------------- */

	/**
	 * Getting started: the steps that make the tracker work, each with a link
	 * to do it. Shown until every required step is done.
	 */
	private static function setup_checklist( array $ev, $feed, $url ) {
		$page   = (int) get_option( AIWW_App::PAGE_OPT );
		$series = AIWW_ABS::series();
		$abs    = $series ? count( AIWW_ABS::latest( $series[0]['label'], 1 ) ) > 0 : false;
		$steps  = array(
			array( ! empty( $feed['ok'] ), 'Load the data', 'Pull events, research and occupation data from the Claude feed.', AIWW_Admin::action_form( 'sync', 'Sync feed now', array(), 'button button-small' ) ),
			array( $page && 'publish' === get_post_status( $page ), 'Publish the tracker page', 'The public tracker lives on its own page with [ai_workwatch_app].', '<a class="button button-small" href="' . $url( 'tab=help' ) . '">Create or repair page</a>' ),
			array( $ev['verified'] > 0, 'Approve your first events', 'Nothing appears publicly until you approve it.', '<a class="button button-small" href="' . $url( 'tab=review' ) . '">Open review queue</a>' ),
			array( $abs, 'Import official statistics', 'ABS labour market figures give the counts their scale.', '<a class="button button-small" href="' . $url( 'tab=data' ) . '">Data sources</a>' ),
			array( (bool) AIWW_Settings::get( 'auto_update' ), 'Turn on automatic updates', 'New plugin releases install by themselves.', '<a class="button button-small" href="' . $url( 'tab=settings' ) . '">Settings</a>' ),
		);
		$left = count( array_filter( $steps, static function ( $st ) {
			return ! $st[0];
		} ) );
		if ( ! $left ) {
			return '';
		}
		$done = count( $steps ) - $left;
		$h    = '<section class="aiww-panel aiww-setup"><header><h2>Get set up <span class="aiww-muted">' . (int) $done . ' of ' . count( $steps ) . ' done</span></h2><span class="aiww-meter" style="width:160px;margin:0"><span class="is-good" style="width:' . (int) round( 100 * $done / count( $steps ) ) . '%"></span></span></header><ol class="aiww-steps-admin">';
		foreach ( $steps as $st ) {
			$h .= '<li class="' . ( $st[0] ? 'is-done' : '' ) . '"><span class="aiww-step-dot" aria-hidden="true">' . ( $st[0] ? '✓' : '' ) . '</span><span class="aiww-step-text"><strong>' . esc_html( $st[1] ) . '</strong><span class="aiww-muted">' . esc_html( $st[2] ) . '</span></span>'
				. ( $st[0] ? '<span class="aiww-chip is-good">Done</span>' : '<span class="aiww-step-act">' . $st[3] . '</span>' ) . '</li>';
		}
		return $h . '</ol></section>';
	}

	public static function tab_overview() {
		$ev   = AIWW_Events::count_by_status();
		$c    = self::costs();
		$acct = AIWW_OpenRouter::account();
		$src  = AIWW_Sources::summary();
		$s    = AIWW_Settings::all();
		$feed = get_option( 'aiww_feed_last' );
		$run  = get_option( 'aiww_last_run' );
		$next = wp_next_scheduled( AIWW_Engine::HOOK );
		$url  = static function ( $q ) {
			return esc_url( admin_url( 'admin.php?page=aiww&' . $q ) );
		};

		echo self::setup_checklist( $ev, $feed, $url );
		echo '<div class="aiww-grid">';
		echo self::tile( 'Waiting for review', '<span data-live="events.pending">' . (int) $ev['pending'] . '</span>', $ev['pending'] ? '<a class="aiww-link" href="' . $url( 'tab=review' ) . '">Review now →</a>' : 'All caught up' );
		echo self::tile( 'Approved events', '<span data-live="events.verified">' . (int) $ev['verified'] . '</span>', '<span data-live="events.rejected">' . (int) $ev['rejected'] . '</span> rejected' );
		echo self::tile( 'AI spend this month', '$<span data-live="costs.month">' . esc_html( self::usd( $c['month'] ) ) . '</span>', self::meter( $c['month_pct'], 'Share of monthly budget' ) . 'of $' . esc_html( self::usd( $c['month_budget'], 2 ) ) . ' budget · <a class="aiww-link" href="' . $url( 'tab=costs' ) . '">Costs →</a>' );
		echo self::tile( 'OpenRouter balance', null !== ( $acct['balance'] ?? null ) ? '$<span data-live="account.balance">' . esc_html( self::usd( $acct['balance'], 2 ) ) . '</span>' : '<span class="aiww-muted">' . ( AIWW_OpenRouter::connected() ? 'Unavailable' : 'Not connected' ) . '</span>', AIWW_OpenRouter::connected() ? 'Credits left on your account' : '<a class="aiww-link" href="' . $url( 'tab=ai' ) . '">Connect OpenRouter →</a>' );
		echo self::tile( 'Article sources', '<span data-live="sources.ok">' . (int) $src['ok'] . '</span> working', $src['failed'] ? (int) $src['failed'] . ' not usable · <a class="aiww-link" href="' . $url( 'tab=data' ) . '">Details →</a>' : 'All working' );
		echo '</div>';

		echo '<div class="aiww-cols"><section class="aiww-panel aiww-panel-wide"><header><h2>Live activity</h2><span class="aiww-live"><i></i>Live · updated <span data-live="now">' . esc_html( wp_date( 'g:i:s a' ) ) . '</span></span></header><ol class="aiww-feed" id="aiww-activity">';
		foreach ( self::activity() as $a ) {
			echo '<li class="is-' . esc_attr( $a['state'] ? $a['state'] : 'plain' ) . '"><span class="aiww-feed-type">' . esc_html( $a['type'] ) . '</span><span class="aiww-feed-text">' . esc_html( $a['text'] ) . '</span><time title="' . esc_attr( wp_date( 'j M Y, g:i a', $a['ts'] ) ) . '">' . esc_html( human_time_diff( $a['ts'] ) ) . ' ago</time></li>';
		}
		echo '</ol></section>';

		$row = static function ( $label, $value, $state = '' ) {
			return '<li><span>' . esc_html( $label ) . '</span><strong class="' . ( $state ? 'is-' . esc_attr( $state ) : '' ) . '">' . $value . '</strong></li>';
		};
		echo '<section class="aiww-panel"><header><h2>System status</h2></header><ul class="aiww-status-list">';
		echo $row( 'AI engine', $s['ai_enabled'] ? '● On' : '○ Off', $s['ai_enabled'] ? 'good' : 'muted' );
		echo $row( 'OpenRouter', AIWW_OpenRouter::connected() ? '● Connected' : '○ Not connected', AIWW_OpenRouter::connected() ? 'good' : 'muted' );
		echo $row( 'Claude feed sync', '<span data-live="feed.time">' . esc_html( $feed['time'] ?? 'never' ) . '</span>', empty( $feed ) ? 'muted' : ( empty( $feed['ok'] ) ? 'bad' : 'good' ) );
		echo $row( 'Last full update', esc_html( isset( $run['time'] ) ? $run['time'] . ' (' . $run['trigger'] . ')' : 'never' ) );
		echo $row( 'Next check', '<span data-live="next">' . esc_html( $next ? wp_date( 'D j M, g:i a', $next ) : 'not scheduled' ) . '</span>' );
		echo $row( 'Article queue', '<span data-live="queue.queued">0</span> queued · <span data-live="queue.retry">0</span> retrying · <span data-live="queue.failed">0</span> failed' );
		$rel = get_site_transient( 'aiww_release_' . str_replace( '.', '_', AIWW_VERSION ) );
		$new = ! empty( $rel['version'] ) && version_compare( $rel['version'], AIWW_VERSION, '>' );
		echo $row( 'Plugin version', esc_html( AIWW_VERSION ) . ( $new ? ' → <a href="' . $url( 'tab=updates' ) . '">' . esc_html( $rel['version'] ) . ' available</a>' : ' (latest)' ), $new ? 'warning' : 'good' );
		echo '</ul><div class="aiww-actions-row">' . AIWW_Admin::action_form( 'sync', 'Sync feed now', array(), 'button' ) . AIWW_Admin::action_form( 'run', 'Run full update', array(), 'button' ) . '</div></section></div>';
	}

	/* ----------------------------- Costs ----------------------------- */

	public static function tab_costs() {
		global $wpdb;
		if ( isset( $_GET['refresh'] ) && check_admin_referer( 'aiww_costs_refresh' ) ) {
			AIWW_OpenRouter::account( true );
		}
		$c    = self::costs();
		$acct = AIWW_OpenRouter::account();

		foreach ( self::alerts() as $al ) {
			echo '<div class="aiww-alert is-' . esc_attr( $al[0] ) . '"><strong>' . ( 'critical' === $al[0] ? '⛔ Paused' : '⚠ Warning' ) . '</strong> ' . esc_html( $al[1] ) . '</div>';
		}

		echo '<div class="aiww-grid">';
		echo self::tile( 'Today', '$<span data-live="costs.today">' . esc_html( self::usd( $c['today'] ) ) . '</span>', self::meter( $c['day_pct'], 'Share of daily budget' ) . 'of $' . esc_html( self::usd( $c['daily_budget'], 2 ) ) . ' daily budget' );
		echo self::tile( 'This month', '$<span data-live="costs.month">' . esc_html( self::usd( $c['month'] ) ) . '</span>', self::meter( $c['month_pct'], 'Share of monthly budget' ) . round( $c['month_pct'] ) . '% of $' . esc_html( self::usd( $c['month_budget'], 2 ) ) . ' monthly budget' );
		echo self::tile( 'Expected this month', '$' . esc_html( self::usd( $c['pace'] ) ), esc_html( sprintf( 'Other AI use at its daily rate over the %1$d %2$s the plugin has been in use, plus %3$d model comparison runs at $%4$s each (their average so far)', (int) $c['active_days'], 1 === (int) $c['active_days'] ? 'day' : 'days', self::PANEL_RUNS, self::usd( $c['avg_run'], 2 ) ) ) );
		if ( $acct ) {
			echo self::tile( 'OpenRouter balance', null !== $acct['balance'] ? '$' . esc_html( self::usd( $acct['balance'], 2 ) ) : '<span class="aiww-muted">Unavailable</span>', null !== $acct['credits'] ? '$' . esc_html( self::usd( $acct['credits_used'], 2 ) ) . ' used of $' . esc_html( self::usd( $acct['credits'], 2 ) ) . ' purchased' : esc_html( $acct['error'] ) );
			echo self::tile( 'OpenRouter says (this key)', null !== $acct['usage_monthly'] ? '$' . esc_html( self::usd( $acct['usage_monthly'] ) ) . ' <small>this month</small>' : '<span class="aiww-muted">Unavailable</span>', null !== $acct['usage_daily'] ? '$' . esc_html( self::usd( $acct['usage_daily'] ) ) . ' today' . ( null !== $acct['limit_remaining'] ? ' · key limit left $' . esc_html( self::usd( $acct['limit_remaining'], 2 ) ) : '' ) : '' );
		} else {
			echo self::tile( 'OpenRouter', '<span class="aiww-muted">Not connected</span>', '<a class="aiww-link" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=ai' ) ) . '">Connect →</a>' );
		}
		echo '</div>';
		if ( $acct ) {
			echo '<p class="aiww-muted">OpenRouter figures checked ' . esc_html( human_time_diff( $acct['time'] ) ) . ' ago. <a href="' . esc_url( wp_nonce_url( admin_url( 'admin.php?page=aiww&tab=costs&refresh=1' ), 'aiww_costs_refresh' ) ) . '">Refresh now</a>. OpenRouter counts by UTC day and month, as the budget does.</p>';
		}

		echo '<section class="aiww-panel"><header><h2>Daily AI spend, last 30 days</h2><span class="aiww-muted">USD · UTC days · dashed line = daily budget</span></header>';
		echo self::chart( self::daily( 30 ), $c['daily_budget'] );
		echo '</section>';

		$month = gmdate( 'Y-m-01 00:00:00' );
		$tbl   = static function ( $title, $col, $label ) use ( $wpdb, $month ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $col k, COUNT(*) n, SUM(ok=0) e, SUM(input_tokens) i, SUM(output_tokens) o, SUM(cost_usd) c FROM " . AIWW_DB::t( 'ai_log' ) . " WHERE created_at >= %s GROUP BY $col ORDER BY c DESC", $month ), ARRAY_A ); // $col is a fixed column name.
			$tot  = array_sum( array_map( 'floatval', wp_list_pluck( $rows, 'c' ) ) );
			echo '<section class="aiww-panel"><header><h2>' . esc_html( $title ) . '</h2><span class="aiww-muted">this month</span></header><table class="aiww-table"><thead><tr><th>' . esc_html( $label ) . '</th><th class="num">Calls</th><th class="num">Failed</th><th class="num">Tokens in / out</th><th class="num">Cost</th><th class="num">Per call</th><th class="num">Share</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$share = $tot > 0 ? 100 * $r['c'] / $tot : 0;
				echo '<tr><td>' . esc_html( $r['k'] ? $r['k'] : '—' ) . '</td><td class="num">' . (int) $r['n'] . '</td><td class="num">' . (int) $r['e'] . '</td><td class="num">' . esc_html( number_format_i18n( (int) $r['i'] ) . ' / ' . number_format_i18n( (int) $r['o'] ) ) . '</td><td class="num">$' . esc_html( number_format( (float) $r['c'], 4 ) ) . '</td><td class="num">$' . esc_html( number_format( $r['n'] ? $r['c'] / $r['n'] : 0, 5 ) ) . '</td><td class="num"><span class="aiww-share"><i style="width:' . esc_attr( round( $share ) ) . '%"></i></span>' . esc_html( round( $share ) ) . '%</td></tr>';
			}
			echo $rows ? '' : '<tr><td colspan="7" class="aiww-muted">No AI calls this month.</td></tr>';
			echo '</tbody></table></section>';
		};
		$tbl( 'Cost by task', 'purpose', 'Task' );
		$tbl( 'Cost by model', 'model', 'Model' );
		echo '<p class="aiww-muted">Budgets and alert levels are in Settings. When either budget is reached, AI processing pauses by itself until the next UTC day or month.</p>';
	}

	/** Bar chart of daily spend: one series, so no legend; hover tooltip plus a table view. */
	private static function chart( array $days, $budget ) {
		$w     = 1200;
		$h     = 280;
		$l     = 52;
		$r     = 12;
		$t     = 12;
		$b     = 28;
		$max   = max( array_merge( array( (float) $budget * 1.1, 0.0001 ), wp_list_pluck( $days, 'cost' ) ) );
		$step  = self::nice( $max / 4 );
		$top   = $step * ceil( $max / $step );
		$pw    = $w - $l - $r;
		$ph    = $h - $t - $b;
		$bw    = $pw / count( $days );
		$y     = static function ( $v ) use ( $t, $ph, $top ) {
			return $t + $ph - $ph * $v / $top;
		};
		$svg   = '<svg class="aiww-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Daily AI spend for the last 30 days">';
		for ( $v = 0; $v <= $top + 1e-9; $v += $step ) {
			$yy   = round( $y( $v ), 1 );
			$svg .= '<line class="grid" x1="' . $l . '" x2="' . ( $w - $r ) . '" y1="' . $yy . '" y2="' . $yy . '"/><text class="axis" x="' . ( $l - 8 ) . '" y="' . ( $yy + 4 ) . '" text-anchor="end">$' . esc_html( rtrim( rtrim( number_format( $v, 3 ), '0' ), '.' ) ) . '</text>';
		}
		foreach ( $days as $i => $d ) {
			$x  = $l + $i * $bw;
			$bh = $ph * $d['cost'] / $top;
			$hx = round( $x, 1 );
			$tip = esc_attr( wp_date( 'D j M', strtotime( $d['date'] . ' 12:00 UTC' ) ) . ': $' . number_format( $d['cost'], 4 ) . ' · ' . $d['calls'] . ' calls' );
			// Hit target is the full column, larger than the bar.
			$svg .= '<g class="bar" tabindex="0" data-tip="' . $tip . '"><rect class="hit" x="' . $hx . '" y="' . $t . '" width="' . round( $bw, 1 ) . '" height="' . $ph . '"/>';
			if ( $d['cost'] > 0 ) {
				$bx   = round( $x + 1, 1 );
				$bwid = round( max( 1, $bw - 2 ), 1 );
				$by   = round( $t + $ph - max( 2, $bh ), 1 );
				$rad  = min( 4, $bwid / 2, max( 2, $bh ) / 2 );
				$base = $t + $ph;
				$svg .= '<path class="mark" d="M' . $bx . ' ' . $base . 'V' . ( $by + $rad ) . 'Q' . $bx . ' ' . $by . ' ' . ( $bx + $rad ) . ' ' . $by . 'H' . ( $bx + $bwid - $rad ) . 'Q' . ( $bx + $bwid ) . ' ' . $by . ' ' . ( $bx + $bwid ) . ' ' . ( $by + $rad ) . 'V' . $base . 'Z"/>';
			}
			$svg .= '</g>';
			if ( 0 === $i % 7 || ( count( $days ) - 1 === $i && $i % 7 > 3 ) ) {
				$svg .= '<text class="axis" x="' . round( $x + $bw / 2, 1 ) . '" y="' . ( $h - 8 ) . '" text-anchor="middle">' . esc_html( wp_date( 'j M', strtotime( $d['date'] . ' 12:00 UTC' ) ) ) . '</text>';
			}
		}
		$svg .= '<line class="baseline" x1="' . $l . '" x2="' . ( $w - $r ) . '" y1="' . ( $t + $ph ) . '" y2="' . ( $t + $ph ) . '"/>';
		if ( $budget > 0 ) {
			$yb   = round( $y( $budget ), 1 );
			$svg .= '<line class="budget" x1="' . $l . '" x2="' . ( $w - $r ) . '" y1="' . $yb . '" y2="' . $yb . '"/><text class="axis budget-label" x="' . ( $w - $r ) . '" y="' . ( $yb - 5 ) . '" text-anchor="end">Daily budget $' . esc_html( number_format( $budget, 2 ) ) . '</text>';
		}
		$svg .= '</svg><div class="aiww-tip" hidden></div>';
		$rows = '';
		foreach ( array_reverse( $days ) as $d ) {
			$rows .= '<tr><td>' . esc_html( $d['date'] ) . '</td><td class="num">' . (int) $d['calls'] . '</td><td class="num">$' . esc_html( number_format( $d['cost'], 4 ) ) . '</td></tr>';
		}
		return '<div class="aiww-chart-wrap">' . $svg . '</div><details class="aiww-table-view"><summary>Show as table</summary><table class="aiww-table"><thead><tr><th>Day (UTC)</th><th class="num">Calls</th><th class="num">Cost</th></tr></thead><tbody>' . $rows . '</tbody></table></details>';
	}

	private static function nice( $x ) {
		if ( $x <= 0 ) {
			return 0.01;
		}
		$e = pow( 10, floor( log10( $x ) ) );
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $m ) {
			if ( $x <= $m * $e ) {
				return $m * $e;
			}
		}
		return 10 * $e;
	}
}
