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
		add_action( 'admin_notices', array( 'AIWW_Trends', 'admin_notice' ) );
		add_action( 'admin_post_aiww_history_snooze', array( 'AIWW_Trends', 'do_snooze' ) );
		foreach ( array( 'save_settings', 'update_check', 'sync', 'run', 'event_save', 'event_status', 'or_connect', 'or_disconnect', 'abs_import', 'export', 'second_code', 'sources_check', 'sources_save', 'panel_run', 'trends_upload', 'trends_compute', 'ai_toggle' ) as $a ) {
			add_action( 'admin_post_aiww_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function menu() {
		$pending = AIWW_Events::count_by_status()['pending'];
		$badge   = $pending ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '';
		$hook = add_menu_page( 'AI WorkWatch', 'WorkWatch' . $badge, self::CAP, 'aiww', array( __CLASS__, 'page' ), 'dashicons-chart-line', 58 );
		add_action( 'load-' . $hook, array( __CLASS__, 'help_tabs' ) );
	}

	/** What each admin tab is for: one line under the tab bar, and the first help tab. */
	const TAB_HELP = array(
		'overview' => array( 'Your control room: what needs attention, what the AI engine is spending, and whether data is flowing.', array(
			'The tiles at the top show what needs you: events waiting for review, spend against budget and broken sources. Click any link in a tile to go straight there.',
			'Live activity updates every 30 seconds with feed syncs, AI calls, new articles and your approvals.',
			'Use Sync feed now after Claude has published new data to GitHub. Run full update also fetches articles and runs the AI engine (if it is on).',
		) ),
		'review'   => array( 'Approve or reject events before they appear on the public tracker. Only approved events count.', array(
			'Read the evidence quote and open the source article. Check that the number and the AI link are in the employer\'s own words.',
			'Approve publishes the event and adds it to the counter if it meets the counting rule. Reject keeps it out. You can change your mind later from the Approved or Rejected tabs.',
			'Edit / history lets you correct any field. Every change is kept with a reason, and nothing is overwritten.',
			'If an event looks like a duplicate, the edit screen lists likely matches and lets you merge them.',
		) ),
		'costs'    => array( 'What the AI engine has cost, by day, task and model, against your budgets.', array(
			'The chart shows daily spend for the last 30 days, with the daily budget as a dashed line. Hover a bar for the exact figure, or open Show as table.',
			'When a budget is reached, AI processing pauses on its own until the next day or month. Budgets and alert levels are in Settings.',
		) ),
		'data'     => array( 'Where the tracker\'s data comes from: the Claude feed on GitHub, official ABS statistics, article sources and historical uploads.', array(
			'Sync feed now pulls the latest events, research and occupation data that Claude curates in the GitHub repository.',
			'ABS series refresh on their own schedule; use Import now to fetch them straight away. Search finds other ABS datasets to add in Settings.',
			'Article sources are checked automatically. Ones that block web servers are switched off and shown as not usable.',
		) ),
		'ai'       => array( 'Optional: let a low-cost AI model find and draft events from news articles for you to review.', array(
			'Sign in with OpenRouter connects your account without pasting a key. Set a spending limit on the key in OpenRouter too.',
			'Models are chosen automatically for each task: a cheap model screens articles, a stronger one extracts events, and a different provider double-checks important ones.',
			'The multi-model comparison asks several models the same research questions and publishes their answers as model judgements.',
		) ),
		'quality'  => array( 'Checks that the coding is reliable: blind second coding, agreement scores and follow-ups on announced cuts.', array(
			'Code it opens an event without the first coder\'s answers. Do this for events you did not verify yourself.',
			'Krippendorff\'s alpha of 0.800 or more means the coding is reliable. Under about 30 compared events, treat any figure as provisional.',
			'Planned cuts are due for a follow-up six months after the announcement: record whether they went ahead, changed or were reversed.',
		) ),
		'settings' => array( 'Branding, schedule, budgets, the GitHub repository and the ABS series the tracker shows.', array(
			'Changes take effect when you press Save at the bottom of the page.',
			'Brand name and accent colour change the public tracker\'s title and highlight colour.',
		) ),
		'updates'  => array( 'Plugin version and automatic updates from GitHub releases.', array(
			'New releases install on their own within about an hour when auto-update is on. Check now looks straight away.',
		) ),
		'help'     => array( 'Shortcodes for placing parts of the tracker on any page, and the tracker page itself.', array(
			'[ai_workwatch_app] is the full tracker with its own navigation. The other shortcodes show one part each.',
			'Create or repair pages restores the tracker page if it was deleted, drafted or edited by mistake.',
		) ),
	);

	/** WordPress Help tab (top right) for the current WorkWatch tab, plus a glossary. */
	public static function help_tabs() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		$tab  = sanitize_key( $_GET['tab'] ?? 'overview' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tab  = isset( self::TAB_HELP[ $tab ] ) ? $tab : 'overview';
		$info = self::TAB_HELP[ $tab ];
		$screen->add_help_tab( array(
			'id'      => 'aiww-this-page',
			'title'   => 'This page',
			'content' => '<p><strong>' . esc_html( $info[0] ) . '</strong></p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $info[1] ) ) . '</li></ul>',
		) );
		$screen->add_help_tab( array(
			'id'      => 'aiww-workflow',
			'title'   => 'Daily workflow',
			'content' => '<ol><li>Open <strong>Overview</strong> and check the tiles for anything waiting.</li><li>Go to <strong>Review queue</strong> and approve or reject each new event against its source.</li><li>Once a week, open <strong>Quality</strong> and second-code a few events you did not verify.</li><li>Glance at <strong>AI costs</strong> if the AI engine is on.</li></ol>',
		) );
		$screen->add_help_tab( array(
			'id'      => 'aiww-terms',
			'title'   => 'Counting rules',
			'content' => '<ul><li><strong>Counted</strong>: a verified Australian job cut where the employer itself says AI is the reason or one of the reasons, with a number.</li><li><strong>Planned</strong>: announced but not yet carried out. Followed up after six months.</li><li><strong>Linked by others</strong>: only journalists, unions or analysts made the AI link. Shown, never counted.</li><li><strong>Comparison round</strong>: a redundancy round with no AI link, logged so the share that cite AI can be reported.</li></ul>',
		) );
		$app = AIWW_App::url();
		$screen->set_help_sidebar( '<p><strong>More help</strong></p><p><a href="' . esc_url( $app ) . '" target="_blank">Open the public tracker</a></p><p><a href="' . esc_url( 'https://github.com/' . AIWW_Settings::get( 'github_repo' ) . '/blob/main/docs/METHODOLOGY.md' ) . '" target="_blank">Methodology</a></p><p><a href="' . esc_url( 'https://github.com/' . AIWW_Settings::get( 'github_repo' ) . '/blob/main/docs/CODEBOOK.md' ) . '" target="_blank">Codebook</a></p>' );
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

	public static function action_form( $action, $label, $fields = array(), $class = 'button' ) {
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
		$tab  = sanitize_key( $_GET['tab'] ?? 'overview' );
		$pend = AIWW_Events::count_by_status()['pending'];
		$tabs = array(
			'overview' => array( 'Overview', 'dashicons-dashboard' ),
			'review'   => array( 'Review queue', 'dashicons-yes-alt', $pend ),
			'costs'    => array( 'AI costs', 'dashicons-chart-bar' ),
			'data'     => array( 'Data sources', 'dashicons-rss' ),
			'ai'       => array( 'AI engine', 'dashicons-admin-generic' ),
			'quality'  => array( 'Quality', 'dashicons-awards' ),
			'settings' => array( 'Settings', 'dashicons-admin-settings' ),
			'updates'  => array( 'Updates', 'dashicons-update' ),
			'help'     => array( 'Shortcodes', 'dashicons-shortcode' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		$ai = AIWW_Settings::get( 'ai_enabled' );
		echo '<div class="wrap aiww-admin">';
		echo '<header class="aiww-head"><div class="aiww-brand"><span class="dashicons dashicons-chart-line"></span><div><h1>AI WorkWatch</h1><p>Tracking AI-related job changes in Australia</p></div></div>'
			. '<div class="aiww-head-meta"><span class="aiww-chip">v' . esc_html( AIWW_VERSION ) . '</span>'
			. '<span class="aiww-chip ' . ( $ai ? 'is-good' : 'is-muted' ) . '">AI engine ' . ( $ai ? 'on' : 'off' ) . '</span>'
			. '<span class="aiww-live"><i></i>Live</span>'
			. '<button type="button" class="aiww-helpbtn" aria-controls="contextual-help-wrap" onclick="var l=document.getElementById(\'contextual-help-link\');if(l){l.click();window.scrollTo({top:0,behavior:\'smooth\'});}"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span>Help</button></div></header>';
		echo '<hr class="wp-header-end">'; // WordPress places its notices after this.
		if ( ! empty( $_GET['aiww_msg'] ) && empty( $_GET['aiww_last'] ) ) { // An approve/reject shows its own, larger box instead.
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( wp_unslash( rawurldecode( $_GET['aiww_msg'] ) ) ) . '</p></div>';
		}
		echo '<nav class="aiww-nav" aria-label="WorkWatch sections">';
		foreach ( $tabs as $k => $t ) {
			echo '<a class="' . ( $k === $tab ? 'is-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=' . $k ) ) . '"' . ( $k === $tab ? ' aria-current="page"' : '' ) . '><span class="dashicons ' . esc_attr( $t[1] ) . '"></span>' . esc_html( $t[0] ) . ( ! empty( $t[2] ) ? '<b class="aiww-count">' . (int) $t[2] . '</b>' : '' ) . '</a>';
		}
		echo '</nav>';
		if ( isset( self::TAB_HELP[ $tab ] ) ) {
			echo '<p class="aiww-tabintro"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span>' . esc_html( self::TAB_HELP[ $tab ][0] ) . ' <a href="#contextual-help-wrap" onclick="var l=document.getElementById(\'contextual-help-link\');if(l){l.click();window.scrollTo({top:0,behavior:\'smooth\'});return false;}">How this page works</a></span></p>';
		}
		echo '<main class="aiww-body aiww-tab-' . esc_attr( $tab ) . '">';
		if ( 'overview' === $tab || 'costs' === $tab ) {
			call_user_func( array( 'AIWW_Dashboard', 'tab_' . $tab ) );
		} else {
			$m = 'tab_' . $tab;
			self::$m();
		}
		echo '</main></div>';
	}

	/* --------------------------- Review tab --------------------------- */

	private static function tab_review() {
		if ( isset( $_GET['event'] ) ) {
			self::edit_event( (int) $_GET['event'] );
			return;
		}
		$status = sanitize_key( $_GET['status'] ?? 'pending' );
		$counts = AIWW_Events::count_by_status();
		echo self::review_css();
		self::last_action_box();
		echo '<div class="aiww-filter">';
		foreach ( $counts as $s => $n ) {
			$b = self::STATUS_BADGE[ $s ] ?? array( ucfirst( $s ), '#50575e', '#f0f0f1' );
			echo '<a class="aiww-f' . ( $s === $status ? ' on' : '' ) . '" style="--c:' . esc_attr( $b[1] ) . ';--bg:' . esc_attr( $b[2] ) . '" href="' . esc_url( admin_url( "admin.php?page=aiww&tab=review&status=$s" ) ) . '">'
				. esc_html( self::STATUS_TAB[ $s ] ?? ucfirst( $s ) ) . ' <span class="n">' . (int) $n . '</span></a>';
		}
		echo '</div>';
		$intro = array(
			'pending'  => 'These events are <strong>not yet approved</strong> and are not shown on the public page. Approve or reject each one; it then moves to the matching tab.',
			'verified' => 'These events are <strong>approved</strong> and appear on the public page. Use "Back to pending" to withdraw one.',
			'rejected' => 'These events were <strong>rejected</strong> and are not shown publicly.',
			'merged'   => 'These events were merged into another event as duplicates.',
		);
		echo '<p class="aiww-intro">' . wp_kses( $intro[ $status ] ?? '', array( 'strong' => array() ) ) . '</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=0' ) ) . '">Add event</a> ';
		echo self::action_form( 'export', 'Export verified (CSV)' ) . self::action_form( 'export', 'Export all (JSON)', array( 'format' => 'json' ) ) . '</p>';

		$rows = AIWW_Events::query( array( 'status' => $status, 'limit' => 200 ) );
		if ( ! $rows ) {
			echo '<p>Nothing here.</p>';
		}
		$ns = '<span class="aiww-ns">Not stated in source</span>';
		foreach ( $rows as $e ) {
			$missing = self::missing_for_approval( $e );
			$num     = 'unknown' === $e['number_precision'] ? 'Not stated (not counted)' : number_format_i18n( (int) $e['au_jobs_min'] ) . ( $e['au_jobs_max'] && $e['au_jobs_max'] !== $e['au_jobs_min'] ? '–' . number_format_i18n( (int) $e['au_jobs_max'] ) : '' ) . ' (' . $e['number_precision'] . ')';
			$attr    = AIWW_Events::ATTRIBUTION[ $e['attribution'] ] ?? $e['attribution'];
			$counted = in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true );
			$dups    = AIWW_Events::possible_duplicates( $e );
			$link    = AIWW_Signals::of( $e );
			$badge = self::STATUS_BADGE[ $e['review_status'] ] ?? array( ucfirst( $e['review_status'] ), '#50575e', '#f0f0f1' );
			echo '<div class="aiww-card st-' . esc_attr( $e['review_status'] ) . ( $missing ? ' blocked' : '' ) . '" id="ev-' . (int) $e['id'] . '" style="--c:' . esc_attr( $badge[1] ) . ';--bg:' . esc_attr( $badge[2] ) . '">';
			echo '<div class="aiww-status"><span class="aiww-badge">' . esc_html( $badge[0] ) . '</span> <span class="aiww-who">' . esc_html( self::reviewed_line( $e ) ) . '</span></div>';
			echo '<div style="color:#50575e">' . esc_html( AIWW_Events::CATEGORIES[ $e['category'] ] ?? $e['category'] ) . ' · ' . esc_html( ucfirst( $e['change_status'] ) ) . ' · ' . esc_html( $e['origin'] ) . ' · #' . (int) $e['id'] . '</div>';
			echo '<h3>' . esc_html( $e['organisation'] ? $e['organisation'] : '(no organisation)' ) . ': ' . esc_html( $e['title'] ) . '</h3>';
			if ( $e['source_url'] ) {
				echo '<p><a class="aiww-src" href="' . esc_url( $e['source_url'] ) . '" target="_blank" rel="noopener noreferrer">Open source article ↗</a> &nbsp;' . esc_html( ( $e['source_name'] ? $e['source_name'] : wp_parse_url( $e['source_url'], PHP_URL_HOST ) ) . ' · ' . ( array( 'official' => 'Official source', 'primary' => 'Primary source (the organisation\'s own words)', 'secondary' => 'News report', 'unverified' => 'Unverified source' )[ $e['source_reliability'] ] ?? $e['source_reliability'] ) ) . '<br><code style="font-size:11px">' . esc_html( $e['source_url'] ) . '</code></p>';
			}
			echo '<p>' . esc_html( $e['summary'] ) . '</p>';
			if ( $e['evidence'] ) {
				echo '<blockquote>“' . esc_html( $e['evidence'] ) . '”<br><small>Check this quote appears in the article.</small></blockquote>';
			}
			echo '<dl>'
				. '<dt>Announced</dt><dd>' . ( $e['announcement_date'] ? esc_html( date_i18n( 'j F Y', strtotime( $e['announcement_date'] ) ) ) : '<span class="aiww-missing">Missing</span>' ) . '</dd>'
				. '<dt>Takes effect</dt><dd>' . ( $e['effective_date'] ? esc_html( date_i18n( 'j F Y', strtotime( $e['effective_date'] ) ) ) : $ns ) . '</dd>'
				. '<dt>Australian jobs</dt><dd>' . esc_html( $num ) . '</dd>'
				. '<dt>Global jobs</dt><dd>' . ( null !== $e['global_jobs'] && '' !== $e['global_jobs'] ? esc_html( number_format_i18n( (int) $e['global_jobs'] ) ) . ' (never shared out to Australia)' : $ns ) . '</dd>'
				. '<dt>Who links it to AI</dt><dd>' . esc_html( $attr ) . ' · AI role: ' . esc_html( $e['ai_role'] ) . ' · <strong>' . ( $counted ? 'counts in headline' : 'not counted' ) . '</strong></dd>'
				. '<dt>Strength of AI link</dt><dd>' . esc_html( AIWW_Signals::label( $link['grade'] ) ?: 'None (comparison round or not a cut)' ) . ( $link['note'] ? ' · ' . esc_html( $link['note'] ) : '' ) . ( $link['washing'] ? '<br>AI-washing warning signs: ' . esc_html( implode( '; ', array_map( array( 'AIWW_Signals', 'sign_label' ), $link['washing'] ) ) ) : '' ) . '</dd>'
				. '<dt>Other stated reasons</dt><dd>' . ( $e['other_reasons'] ? esc_html( $e['other_reasons'] ) : $ns ) . '</dd>'
				. '<dt>Scope · industry</dt><dd>' . esc_html( ( $e['scope'] ? $e['scope'] : 'not stated' ) . ' · ' . ( $e['industry'] ? $e['industry'] : 'not stated' ) ) . '</dd>'
				. '<dt>Occupations</dt><dd>' . ( $e['occupations'] ? esc_html( $e['occupations'] ) : $ns ) . '</dd>'
				. ( ! empty( $e['followup_outcome'] ) ? '<dt>Follow-up</dt><dd>' . esc_html( $e['followup_outcome'] ) . '</dd>' : '' )
				. '</dl>';
			if ( $e['review_note'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $e['review_note'] ) . '</p></div>';
			}
			if ( $dups ) {
				$links = array();
				foreach ( $dups as $d ) {
					$links[] = '#' . (int) $d['id'] . ' ' . esc_html( $d['title'] );
				}
				echo '<div class="notice notice-error inline"><p><strong>Possible duplicate of:</strong> ' . implode( '; ', $links ) . ' (merge from Edit)</p></div>';
			}
			echo '<div class="aiww-actions">';
			$back = array( 'id' => $e['id'], 'return_status' => $status );
			if ( $missing ) {
				echo '<p class="aiww-missing">Cannot approve: missing ' . esc_html( implode( ', ', $missing ) ) . '. Use Edit to add it.</p>';
			} elseif ( 'verified' !== $e['review_status'] ) {
				echo self::action_form( 'event_status', '✓ Approve', $back + array( 'status' => 'verified' ), 'button button-primary' );
			}
			if ( 'rejected' !== $e['review_status'] ) {
				echo self::action_form( 'event_status', 'Reject', $back + array( 'status' => 'rejected' ) );
			}
			if ( 'pending' !== $e['review_status'] ) {
				echo self::action_form( 'event_status', 'Back to pending', $back + array( 'status' => 'pending' ) );
			}
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=' . $e['id'] ) ) . '">Edit / history</a>';
			echo '</div></div>';
		}
	}

	/** Review status: badge text, colour, background. */
	const STATUS_BADGE = array(
		'pending'  => array( 'Waiting for review', '#996800', '#fcf9e8' ),
		'verified' => array( '✓ Approved', '#00700f', '#edfaef' ),
		'rejected' => array( '✗ Rejected', '#b32d2e', '#fcf0f1' ),
		'merged'   => array( 'Merged (duplicate)', '#50575e', '#f0f0f1' ),
	);
	const STATUS_TAB = array(
		'pending'  => 'Waiting for review',
		'verified' => 'Approved',
		'rejected' => 'Rejected',
		'merged'   => 'Merged',
	);

	private static function review_css() {
		return '<style>'
			. '.aiww-filter{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0 6px}'
			. '.aiww-f{display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border:2px solid var(--c);border-radius:999px;color:var(--c);background:#fff;font-weight:600;font-size:14px;text-decoration:none}'
			. '.aiww-f.on{background:var(--c);color:#fff}.aiww-f .n{background:var(--bg);color:var(--c);border-radius:999px;padding:1px 9px;font-size:13px}'
			. '.aiww-intro{font-size:14px;max-width:1100px}'
			. '.aiww-card{background:#fff;border:1px solid #dcdcde;border-left:8px solid var(--c,#2271b1);border-radius:6px;padding:16px 20px;margin:0 0 16px;max-width:1100px}'
			. '.aiww-card.st-verified,.aiww-card.st-rejected{background:var(--bg)}.aiww-card.blocked{border-left-color:#d63638}'
			. '.aiww-status{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:-4px 0 10px}'
			. '.aiww-badge{display:inline-block;background:var(--c);color:#fff;font-weight:700;font-size:14px;letter-spacing:.02em;padding:6px 14px;border-radius:4px;text-transform:uppercase}'
			. '.aiww-who{color:#3c434a;font-size:13px}'
			. '.aiww-card h3{margin:.2em 0 .4em;font-size:1.15em}.aiww-card dl{display:grid;grid-template-columns:190px 1fr;gap:4px 12px;margin:12px 0}.aiww-card dt{color:#50575e;font-weight:600}.aiww-card dd{margin:0}'
			. '.aiww-card blockquote{margin:10px 0;padding:8px 12px;background:#f6f7f7;border-left:3px solid #8c8f94;font-style:italic}.aiww-card .aiww-src{font-size:1.05em;font-weight:600}.aiww-card .aiww-actions{margin-top:12px}'
			. '.aiww-missing{color:#d63638;font-weight:600}.aiww-ns{color:#8c8f94;font-style:italic}'
			. '.aiww-done{max-width:1100px;margin:14px 0;padding:14px 18px;border-radius:6px;border:2px solid var(--c);background:var(--bg);font-size:15px}.aiww-done strong{color:var(--c)}.aiww-done form{display:inline}'
			. '</style>';
	}

	/** "Approved by Chris on 20 Dec 2026, 6:12 am" in the site's timezone. */
	private static function reviewed_line( array $e ) {
		if ( 'pending' === $e['review_status'] ) {
			return 'Not approved yet · not shown on the public page';
		}
		$verb = array( 'verified' => 'Approved', 'rejected' => 'Rejected', 'merged' => 'Merged' )[ $e['review_status'] ] ?? 'Changed';
		$who  = ! empty( $e['reviewed_by'] ) ? get_userdata( (int) $e['reviewed_by'] ) : null;
		$by   = $who ? ' by ' . $who->display_name : ( empty( $e['reviewed_by'] ) && ! empty( $e['reviewed_at'] ) ? ' automatically (feed)' : '' );
		$when = ! empty( $e['reviewed_at'] ) ? ' on ' . get_date_from_gmt( $e['reviewed_at'], 'j M Y, g:i a' ) : '';
		return $verb . $by . $when . ( 'verified' === $e['review_status'] ? ' · shown on the public page' : ' · not shown publicly' );
	}

	/** Large confirmation after Approve / Reject, with Undo. */
	private static function last_action_box() {
		$id = (int) ( $_GET['aiww_last'] ?? 0 );
		$e  = $id ? AIWW_Events::get( $id ) : null;
		if ( ! $e ) {
			return;
		}
		$b    = self::STATUS_BADGE[ $e['review_status'] ] ?? self::STATUS_BADGE['pending'];
		$text = array(
			'verified' => 'Approved and now shown on the public page. It has moved to the Approved tab.',
			'rejected' => 'Rejected. It is not shown publicly and has moved to the Rejected tab.',
			'pending'  => 'Moved back to Waiting for review. It is not shown publicly.',
		)[ $e['review_status'] ] ?? 'Status changed.';
		$tab  = 'pending' === $e['review_status'] ? 'pending' : $e['review_status'];
		echo '<div class="aiww-done" style="--c:' . esc_attr( $b[1] ) . ';--bg:' . esc_attr( $b[2] ) . '"><strong>' . esc_html( $b[0] ) . ':</strong> #' . (int) $id . ' ' . esc_html( $e['organisation'] . ' – ' . $e['title'] ) . '<br>' . esc_html( $text ) . ' &nbsp;'
			. '<a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&status=' . $tab . '#ev-' . $id ) ) . '">View it</a> &nbsp;'
			. ( 'pending' !== $e['review_status'] ? self::action_form( 'event_status', 'Undo', array( 'id' => $id, 'status' => 'pending', 'return_status' => sanitize_key( $_GET['status'] ?? 'pending' ) ), 'button button-small' ) : '' )
			. '</div>';
	}

	/** Fields an event must have before it can be verified. */
	public static function missing_for_approval( array $e ) {
		$m = array();
		if ( empty( $e['source_url'] ) || ! preg_match( '#^https?://#', (string) $e['source_url'] ) ) {
			$m[] = 'source link';
		}
		if ( empty( $e['announcement_date'] ) ) {
			$m[] = 'announcement date';
		}
		if ( '' === trim( (string) $e['organisation'] ) ) {
			$m[] = 'organisation';
		}
		if ( '' === trim( (string) $e['title'] ) ) {
			$m[] = 'headline';
		}
		if ( '' === trim( (string) $e['summary'] ) ) {
			$m[] = 'summary';
		}
		return $m;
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
		$e = $id ? AIWW_Events::get( $id ) : array_fill_keys( array_merge( AIWW_Events::CONTENT_FIELDS, array( 'id', 'review_status', 'origin', 'review_note', 'ai_model', 'discovered_date', 'event_key', 'ai_original', 'followup_due', 'followup_outcome' ) ), '' );
		if ( ! $e ) {
			echo '<p>Event not found.</p>';
			return;
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review' ) ) . '">&larr; Back to queue</a></p>';
		if ( $id ) {
			echo '<h2>' . esc_html( $e['organisation'] . ' — ' . $e['title'] ) . '</h2><p>' . self::review_css() . '<span class="aiww-status" style="display:inline-flex;--c:' . esc_attr( ( self::STATUS_BADGE[ $e['review_status'] ] ?? self::STATUS_BADGE['pending'] )[1] ) . '"><span class="aiww-badge">' . esc_html( ( self::STATUS_BADGE[ $e['review_status'] ] ?? array( $e['review_status'] ) )[0] ) . '</span> <span class="aiww-who">' . esc_html( self::reviewed_line( $e ) ) . '</span></span><br>Origin ' . esc_html( $e['origin'] ) . ( $e['ai_model'] ? ' (' . esc_html( $e['ai_model'] ) . ')' : '' ) . ' · found ' . esc_html( $e['discovered_date'] ) . '</p>';
			if ( $e['review_note'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $e['review_note'] ) . '</p></div>';
			}
			$dups = AIWW_Events::possible_duplicates( $e );
			if ( $dups ) {
				echo '<div class="notice notice-error inline"><p><strong>Possible duplicates</strong> (same organisation, after aliases, within 180 days):</p><ul>';
				foreach ( $dups as $d ) {
					echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=' . $d['id'] ) ) . '">#' . (int) $d['id'] . ' ' . esc_html( $d['organisation'] . ': ' . $d['title'] ) . '</a> (' . esc_html( $d['review_status'] ) . ') ' . self::action_form( 'event_status', 'Merge this event into #' . $d['id'], array( 'id' => $id, 'status' => 'merged', 'merged_into' => $d['id'] ), 'button-link' ) . '</li>';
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
		$row( 'Who links it to AI', self::select( 'e[attribution]', AIWW_Events::ATTRIBUTION, $e['attribution'] ) . ' <span class="description">Only the employer\'s own words count in the headline. See the codebook.</span>' );
		$row( 'AI role', self::select( 'e[ai_role]', AIWW_Events::AI_ROLE, $e['ai_role'] ) );
		$row( 'Other reasons given', $in( 'other_reasons', $e['other_reasons'], 'text', 'large-text' ) . ' <p class="description">Every other reason the source states, e.g. cost reduction, weak demand, restructuring, offshoring.</p>' );
		$row( 'Occurred or planned', self::select( 'e[change_status]', AIWW_Events::CHANGE, $e['change_status'] ) );
		$row( 'Scope', self::select( 'e[scope]', AIWW_Events::SCOPES, $e['scope'] ) );
		$row( 'Industry', $in( 'industry', $e['industry'] ) );
		$row( 'Occupations', $in( 'occupations', $e['occupations'], 'text', 'large-text' ) );
		$row( 'Source URL', $in( 'source_url', $e['source_url'], 'url', 'large-text' ) . ( $e['source_url'] ? ' <a href="' . esc_url( $e['source_url'] ) . '" target="_blank" rel="noopener">open</a>' : '' ) );
		$row( 'Source name', $in( 'source_name', $e['source_name'] ) );
		$row( 'Source reliability', self::select( 'e[source_reliability]', AIWW_Events::RELIABILITY, $e['source_reliability'] ) );
		$row( 'Follow-up (planned cuts)', $in( 'followup_due', $e['followup_due'] ?? '', 'date', '' ) . ' ' . self::select( 'e[followup_outcome]', AIWW_Events::FOLLOWUP, $e['followup_outcome'] ?? '' ) . ' <span class="description">Set automatically to six months after verification. When a cut has gone ahead, also change "Occurred or planned".</span>' );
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
		if ( 'verified' === $status ) {
			$ev      = AIWW_Events::get( $id );
			$missing = $ev ? self::missing_for_approval( $ev ) : array( 'event' );
			if ( $missing ) {
				self::back( 'review', 'Not approved: missing ' . implode( ', ', $missing ) . '.', array( 'event' => $id ) );
			}
		}
		$changes = array( 'review_status' => $status );
		if ( 'merged' === $status ) {
			$changes['merged_into'] = (int) ( $_POST['merged_into'] ?? 0 );
		}
		$ok  = AIWW_Events::update( $id, $changes, 'Status set to ' . $status );
		$ret = sanitize_key( $_POST['return_status'] ?? '' );
		if ( $ret ) {
			self::back( 'review', $ok ? 'Event #' . $id . ' marked ' . $status . '.' : 'Could not save the change to event #' . $id . '.', array( 'status' => $ret, 'aiww_last' => $ok ? $id : 0 ) );
		}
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
		$when = 'weekly' === $s['full_update'] ? 'every ' . $s['full_update_day'] . ' at ' . $s['full_update_time'] : ( 'daily' === $s['full_update'] ? 'every day at ' . $s['full_update_time'] : 'at ' . $s['schedule_times'] );
		echo '<p><strong>Automatic:</strong> the Claude feed syncs every hour; the full update (ABS statistics' . ( $s['ai_enabled'] ? ' and AI article discovery' : '' ) . ') runs ' . esc_html( $when ) . ' (' . esc_html( wp_timezone_string() ) . '). Change this in Settings.</p><p> Next check: ' . esc_html( $next ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ) ) : 'not scheduled' ) . '. WP-Cron runs on site traffic; for reliable timing add a real cron hitting <code>wp-cron.php</code>.</p>';

		self::sources_table();

		echo '<h2>ABS Data API</h2><p><strong>Nothing to enter: the ABS Data API is free and open, with no account or API key.</strong> The plugin already fetches the series listed in Settings → ABS series on its own schedule, and the forecast series for the model comparison before each run. "Import ABS series now" fetches them straight away; the box below shows what came in.</p><p>To add another series, search for a dataflow here, then add a line in Settings as <code>Label|DATAFLOW_ID|KEY|unit</code>. The <a href="https://explore.data.abs.gov.au/" target="_blank" rel="noopener">ABS Data Explorer</a> builds the exact key (one series per line).</p>';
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
		self::trends_box();
	}

	/** Historical occupation data upload and trend identification (methodology section 5). */
	private static function trends_box() {
		global $wpdb;
		echo '<h2 id="aiww-history">Historical occupation data</h2>';
		$st = AIWW_Trends::current_status();
		if ( $st ) {
			$labels = array( 'missing' => 'Missing', 'due' => 'Update due', 'current' => 'Up to date', 'final' => 'Final (no further releases)' );
			echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Dataset</th><th>Status</th><th>Latest period</th><th>Where to get it</th></tr></thead><tbody>';
			foreach ( $st as $d ) {
				echo '<tr><td>' . esc_html( $d['title'] ) . ( $d['note'] ? '<br><span class="description">' . esc_html( $d['note'] ) . '</span>' : '' ) . '</td><td>' . esc_html( $labels[ $d['state'] ] ) . '</td><td>' . esc_html( $d['last'] ? $d['last'] : '–' ) . '</td><td>' . ( $d['source_url'] ? '<a href="' . esc_url( $d['source_url'] ) . '" target="_blank" rel="noopener">Source</a>' . ( $d['file_hint'] ? '<br><code>' . esc_html( $d['file_hint'] ) . '</code>' : '' ) : '' ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">Files committed to the repo under <code>data/history/</code> load automatically with the feed. Upload the others here.</p>';
		}
		echo '<p>Upload historical series by occupation so the plugin can identify trends (step one of the method). Save each table as CSV in long format with a header row: <code>code,period,value</code>, plus an optional <code>age</code> column. <code>code</code> is the ANZSCO or OSCA unit group code; <code>period</code> is <code>2022-11</code> or <code>2022-Q4</code>. Repeat uploads update in place. The JSA job ads file can be uploaded as the original Excel workbook (ANZSCO 4-digit occupations, states and territories); only the national rows are kept. For OSCA codes, also upload the ABS correspondence as CSV with columns <code>osca,anzsco</code>.</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'aiww_trends_upload', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="aiww_trends_upload"><select name="dataset">';
		foreach ( AIWW_Trends::DATASETS as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '<option value="corr">ANZSCO-to-OSCA correspondence</option></select> <input type="file" name="file" accept=".csv,text/csv,.xlsx" required> <button class="button button-primary">Upload</button></form>';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT dataflow, COUNT(DISTINCT series_key) s, COUNT(*) n, MIN(period) a, MAX(period) b FROM ' . AIWW_DB::t( 'observations' ) . ' WHERE source = %s GROUP BY dataflow', AIWW_Trends::SOURCE ), ARRAY_A );
		echo '<table class="widefat striped" style="max-width:900px;margin-top:10px"><thead><tr><th>Dataset</th><th>Series</th><th>Observations</th><th>From</th><th>To</th></tr></thead><tbody>';
		foreach ( (array) $rows as $r ) {
			echo '<tr><td>' . esc_html( AIWW_Trends::DATASETS[ $r['dataflow'] ] ?? $r['dataflow'] ) . '</td><td>' . (int) $r['s'] . '</td><td>' . (int) $r['n'] . '</td><td>' . esc_html( $r['a'] ) . '</td><td>' . esc_html( $r['b'] ) . '</td></tr>';
		}
		echo $rows ? '' : '<tr><td colspan="5">Nothing uploaded yet.</td></tr>';
		echo '</tbody></table><p>Correspondence: ' . count( (array) get_option( AIWW_Trends::CORR_OPT, array() ) ) . ' OSCA codes. ' . self::action_form( 'trends_compute', 'Identify trends now' ) . '</p>';
		$t = AIWW_Trends::results();
		if ( ! empty( $t['time'] ) ) {
			echo '<p>Trends last computed ' . esc_html( get_date_from_gmt( $t['time'] ) ) . '. They are shown on the public Research page.</p>';
		}
	}

	public static function do_trends_upload() {
		self::guard( 'aiww_trends_upload' );
		$ds   = sanitize_key( $_POST['dataset'] ?? '' );
		$file = $_FILES['file'] ?? null;
		if ( ! $file || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'data', 'Upload failed.' );
		}
		if ( $file['size'] > 20 * MB_IN_BYTES ) {
			self::back( 'data', 'The file is over 20 MB. Split it or keep only the columns needed.' );
		}
		$name = sanitize_file_name( $file['name'] );
		$xlsx = (bool) preg_match( '/\.xlsx$/i', $name );
		if ( $xlsx && 'ads' !== $ds ) {
			self::back( 'data', 'Excel files are read only for the JSA job ads file. Save other tables as CSV.' );
		}
		$csv = $xlsx ? '' : (string) file_get_contents( $file['tmp_name'] );
		if ( 'corr' === $ds ) {
			$map = AIWW_Trends::parse_corr( $csv );
			if ( is_wp_error( $map ) ) {
				self::back( 'data', $map->get_error_message() );
			}
			update_option( AIWW_Trends::CORR_OPT, $map, false );
			self::back( 'data', sprintf( 'Correspondence loaded: %d OSCA codes.', count( $map ) ) );
		}
		if ( ! isset( AIWW_Trends::DATASETS[ $ds ] ) ) {
			self::back( 'data', 'Unknown dataset.' );
		}
		$p = $xlsx ? AIWW_Trends::parse_ivi_xlsx( $file['tmp_name'] ) : AIWW_Trends::parse( $csv );
		if ( is_wp_error( $p ) ) {
			self::back( 'data', $p->get_error_message() );
		}
		$n = AIWW_Trends::store( $ds, $p['rows'], $name );
		AIWW_Trends::compute();
		AIWW_Events::flush_cache();
		self::back( 'data', sprintf( '%s: %d observations loaded, %d rows skipped. Trends recomputed.', AIWW_Trends::DATASETS[ $ds ], $n, $p['skipped'] ) );
	}

	public static function do_trends_compute() {
		self::guard( 'aiww_trends_compute' );
		AIWW_Trends::compute();
		AIWW_Events::flush_cache();
		self::back( 'data', 'Trends recomputed.' );
	}

	public static function do_panel_run() {
		self::guard( 'aiww_panel_run' );
		$r = AIWW_Panel::start_background( 'manual' );
		self::back( 'ai', is_wp_error( $r ) ? $r->get_error_message() : 'Model comparison started in the background. It takes a few minutes: refresh this page to see the result under Recent runs.' );
	}

	private static function sources_table() {
		$health  = AIWW_Sources::health();
		$checked = (int) get_option( 'aiww_sources_checked', 0 );
		$tiers   = array(
			'official'  => array( 'Official', '#00700f' ),
			'primary'   => array( 'Primary', '#2271b1' ),
			'secondary' => array( 'News report', '#50575e' ),
		);
		echo '<h2>Article sources</h2><p>The AI engine reads only feeds that publishers themselves offer. Each article keeps its source\'s rating, shown on the review card: <strong>Official</strong> (government, regulators, ABS), <strong>Primary</strong> (the organisation\'s own announcement or a union\'s own release; it shows what they said, not that it is true) and <strong>News report</strong> (established outlets only). Every source is checked from this site; one without a working feed is marked and skipped, and checked again weekly.</p>'
			. '<p><strong>ASX announcements:</strong> the ASX website terms do not allow automated monitoring or commercial use of announcements without ASX\'s written consent, so they are not read directly. Companies\' own newsroom and investor feeds, which carry the same announcements, are used instead.</p>';
		echo '<p>' . self::action_form( 'sources_check', 'Check all sources now', array(), 'button button-primary' ) . ' Last checked: ' . esc_html( $checked ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $checked ), 'j M Y, g:i a' ) : 'never' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'aiww_sources_save', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="aiww_sources_save">';
		echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th style="width:40px">Use</th><th>Source</th><th>Type</th><th>Rating</th><th>Status</th></tr></thead><tbody>';
		foreach ( AIWW_Sources::all() as $k => $src ) {
			$h  = $health[ $k ] ?? null;
			$t  = $tiers[ $src['tier'] ] ?? $tiers['secondary'];
			$st = ! $h ? '<span style="color:#8c8f94">Not checked yet</span>'
				: ( $h['ok'] ? '<span style="color:#00700f;font-weight:600">✓ Working</span> · ' . (int) $h['items'] . ' items, newest ' . esc_html( $h['newest'] ) . ( $h['feed'] && $h['feed'] !== $src['url'] ? '<br><small>Feed found: <code>' . esc_html( $h['feed'] ) . '</code></small>' : '' )
				: '<span style="color:#b32d2e;font-weight:600">✗ Not usable</span> · ' . esc_html( $h['error'] ) );
			echo '<tr><td>' . ( $src['builtin'] ? '<input type="checkbox" name="use[]" value="' . esc_attr( $k ) . '"' . checked( $src['enabled'], true, false ) . '>' : '✓' ) . '</td>'
				. '<td><a href="' . esc_url( $src['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $src['name'] ) . '</a></td>'
				. '<td>' . esc_html( $src['kind'] ) . '</td>'
				. '<td><span style="color:' . esc_attr( $t[1] ) . ';font-weight:600">' . esc_html( $t[0] ) . '</span></td>'
				. '<td>' . $st . '</td></tr>'; // phpcs:ignore -- escaped above.
		}
		echo '</tbody></table><p>';
		submit_button( 'Save source choices', 'secondary', 'submit', false );
		echo ' <span class="description">Add your own feeds in Settings. Open discovery (GDELT) keeps only reports from the trusted outlets list in Settings.</span></p></form>';
	}

	public static function do_sources_check() {
		self::guard( 'aiww_sources_check' );
		list( $ok, $bad ) = AIWW_Sources::check_all();
		self::back( 'data', sprintf( 'Sources checked: %d working, %d not usable.', $ok, $bad ) );
	}

	public static function do_sources_save() {
		self::guard( 'aiww_sources_save' );
		$use = array_map( 'sanitize_key', (array) ( $_POST['use'] ?? array() ) );
		$off = array_diff( array_keys( AIWW_Sources::BUILTIN ), $use );
		AIWW_Settings::update( array( 'sources_off' => implode( ',', $off ) ) );
		self::back( 'data', 'Source choices saved: ' . ( count( AIWW_Sources::BUILTIN ) - count( $off ) ) . ' built-in sources in use.' );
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
		if ( empty( $_GET['code'] ) || empty( $_GET['state'] ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );
		if ( empty( $_GET['aiww_or_callback'] ) && ! AIWW_OpenRouter::is_our_state( $state ) ) {
			return; // Someone else's ?code= (another plugin); leave it alone.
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

	/** The on/off button next to "AI engine is ON/OFF" on the AI engine tab. */
	public static function do_ai_toggle() {
		self::guard( 'aiww_ai_toggle' );
		$on = ! empty( $_POST['on'] ) ? 1 : 0;
		AIWW_Settings::update( array( 'ai_enabled' => $on ) );
		$now = (int) AIWW_Settings::get( 'ai_enabled' );
		$msg = $now === $on
			? ( $on ? 'AI engine turned on. It runs on the schedule in Settings; use Run full update on Overview to run it now.' : 'AI engine turned off.' )
			: 'The setting did not save. Please try again, or tick Enable AI engine under Settings.';
		self::back( 'ai', $msg );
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
		echo '<p>AI engine is <strong>' . ( $s['ai_enabled'] ? 'ON' : 'OFF' ) . '</strong>. '
			. self::action_form( 'ai_toggle', $s['ai_enabled'] ? 'Turn the AI engine off' : 'Turn the AI engine on', array( 'on' => $s['ai_enabled'] ? '0' : '1' ), $s['ai_enabled'] ? 'button' : 'button button-primary' )
			. '</p><p class="description">The AI engine finds and reads news articles and drafts events for the review queue on its schedule. The report cross-check and the planner\'s helpers do not need it: they run whenever OpenRouter is connected, with their own daily budgets.'
			. ( AIWW_OpenRouter::connected() ? '' : ' Connect OpenRouter above first.' ) . '</p>';
		self::routing_table();
		self::panel_box();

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


	/** Multi-model comparison (methodology section 6). */
	private static function panel_box() {
		$q = AIWW_Panel::questions();
		echo '<h2>Multi-model comparison</h2><p>Puts the ' . count( $q['hypotheses'] ) . ' hypotheses and ' . count( $q['forecasts'] ) . ' forecast questions from <code>data/hypotheses.json</code> to one model from each provider below, with the same prompt and data. Answers are published on the Research page as model judgements, separately from statistical results. Cost cap per run: $' . esc_html( AIWW_Settings::get( 'panel_run_cap' ) ) . '; models are asked cheapest first, and the monthly AI budget also applies. Schedule: ' . esc_html( 'monthly' === AIWW_Settings::get( 'panel_schedule' ) ? 'monthly, on the 1st (site time zone)' : 'manual only (set Monthly under Settings)' ) . '.</p>';
		$pick = AIWW_Panel::pick_models();
		$cost = AIWW_Panel::expected_costs( $pick );
		$sum  = array_sum( array_filter( $cost ) );
		$cap  = (float) AIWW_Settings::get( 'panel_run_cap' );
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Provider</th><th>Model this run would use</th><th>Expected cost (USD)</th></tr></thead><tbody>';
		foreach ( $pick as $p => $m ) {
			echo '<tr><td>' . esc_html( AIWW_Panel::PROVIDER_NAMES[ $p ] ?? $p ) . '</td><td>' . ( $m ? '<code>' . esc_html( $m ) . '</code>' : '<em>none available under the price ceiling</em>' ) . '</td><td>' . ( null === $cost[ $p ] ? '&mdash;' : esc_html( number_format( $cost[ $p ], 2 ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $cap > 0 && $sum > $cap ) {
			echo '<div class="notice notice-warning inline"><p>The models above are expected to cost about $' . esc_html( number_format( $sum, 2 ) ) . ' a run, more than the $' . esc_html( number_format( $cap, 2 ) ) . ' cost cap, so the most expensive would be skipped. Raise the cap under Settings, Multi-model comparison.</p></div>';
		}
		$st = AIWW_Panel::status();
		if ( ! $st['running'] ) {
			echo '<p>' . self::action_form( 'panel_run', 'Run model comparison now', array(), 'button button-primary' ) . ' <span class="description">Runs in the background and takes a few minutes. Progress shows below.</span></p>';
		}
		echo self::panel_progress( $st );
		echo self::ai_error_log();
		$runs = AIWW_Panel::runs();
		if ( $runs ) {
			echo '<h3>Recent runs</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>Run</th><th>Trigger</th><th>Answered</th><th>Cost (USD)</th><th>Data fingerprint</th></tr></thead><tbody>';
			foreach ( array_slice( $runs, 0, 6 ) as $r ) {
				$ok = array();
				foreach ( $r['answers'] as $p => $a ) {
					$ok[] = ( empty( $a['ok'] ) ? '✗ ' : '✓ ' ) . $p . ( empty( $a['ok'] ) && ! empty( $a['error'] ) ? ' (' . $a['error'] . ')' : '' );
				}
				echo '<tr><td>' . esc_html( get_date_from_gmt( $r['time'] ?? '' ) ) . '</td><td>' . esc_html( $r['trigger'] ?? '' ) . '</td><td>' . esc_html( implode( ', ', $ok ) ) . '</td><td>' . esc_html( number_format( (float) ( $r['cost_usd'] ?? 0 ), 4 ) ) . '</td><td><code>' . esc_html( substr( (string) ( $r['packet_sha1'] ?? '' ), 0, 12 ) ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/** Live progress of a model comparison run: bar, current step, finished steps, result. */
	private static function panel_progress( array $st ) {
		$p = (array) ( $st['progress'] ?? array() );
		if ( empty( $p['state'] ) ) {
			return '';
		}
		$h  = '<div id="aiww-progress" class="aiww-progress" data-running="' . ( $st['running'] ? '1' : '0' ) . '" data-url="' . esc_url( rest_url( 'aiww/v1/model-panel/status' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '">';
		$h .= AIWW_Panel::progress_html( $p );
		$h .= '</div>';
		$h .= '<style>.aiww-progress{max-width:900px;margin:12px 0;padding:12px 14px;background:#fff;border:1px solid #c3c4c7;border-radius:6px}.aiww-bar{height:12px;background:#e5e7eb;border-radius:6px;overflow:hidden;margin:8px 0}.aiww-bar span{display:block;height:100%;background:#2271b1;transition:width .4s}.aiww-progress-in.is-done .aiww-bar span{background:#00a32a}.aiww-progress-in.is-failed .aiww-bar span{background:#d63638}.aiww-steps-log{margin:8px 0 0;padding:0;list-style:none}.aiww-steps-log li{margin:3px 0}.aiww-ok{color:#00a32a}.aiww-bad{color:#d63638}.aiww-now{font-weight:600}</style>';
		$h .= "<script>(function(){var b=document.getElementById('aiww-progress');if(!b||b.getAttribute('data-running')!=='1'){return;}function tick(){fetch(b.getAttribute('data-url'),{headers:{'X-WP-Nonce':b.getAttribute('data-nonce')},credentials:'same-origin',cache:'no-store'}).then(function(r){return r.json();}).then(function(d){if(d&&d.html){b.innerHTML=d.html;}if(d&&d.running){setTimeout(tick,3000);}else if(d&&d.progress&&d.progress.state==='done'){setTimeout(function(){location.reload();},2500);}}).catch(function(){setTimeout(tick,6000);});}setTimeout(tick,2000);})();</script>";
		return $h;
	}

	/** Recent failed AI calls, with the error each returned. */
	private static function ai_error_log() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT created_at, model, purpose, error FROM ' . AIWW_DB::t( 'ai_log' ) . ' WHERE ok = 0 ORDER BY id DESC LIMIT 20', ARRAY_A );
		$h    = '<h3>Error log</h3><p class="description">The last 20 AI calls that failed, newest first, with the reason OpenRouter or the model gave.</p>';
		if ( ! $rows ) {
			return $h . '<p>No failed AI calls.</p>';
		}
		$h .= '<table class="widefat striped" style="max-width:900px"><thead><tr><th>When</th><th>Model</th><th>Task</th><th>Error</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$h .= '<tr><td>' . esc_html( get_date_from_gmt( $r['created_at'], 'j M, g:i a' ) ) . '</td><td><code>' . esc_html( $r['model'] ) . '</code></td><td>' . esc_html( $r['purpose'] ) . '</td><td>' . esc_html( $r['error'] ) . '</td></tr>';
		}
		return $h . '</tbody></table>';
	}

	/* -------------------------- Quality tab --------------------------- */

	private static function tab_quality() {
		global $wpdb;
		$t = AIWW_DB::t( 'events' );

		// Blind second coding of one event.
		if ( isset( $_GET['code'] ) ) {
			$e = AIWW_Events::get( (int) $_GET['code'] );
			if ( ! $e ) {
				echo '<p>Event not found.</p>';
				return;
			}
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=quality' ) ) . '">&larr; Back</a></p>';
			echo '<h2>Blind second coding</h2><p>Read the source and code it from scratch using the <a href="https://github.com/' . esc_attr( AIWW_Settings::get( 'github_repo' ) ) . '/blob/main/docs/CODEBOOK.md" target="_blank" rel="noopener">codebook</a>. The first coder\'s answers are hidden so they cannot influence yours.</p>';
			echo '<p><strong>' . esc_html( $e['organisation'] ) . '</strong> · <a href="' . esc_url( $e['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $e['source_name'] ? $e['source_name'] : $e['source_url'] ) . '</a></p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . wp_nonce_field( 'aiww_second_code', '_wpnonce', true, false )
				. '<input type="hidden" name="action" value="aiww_second_code"><input type="hidden" name="id" value="' . (int) $e['id'] . '"><table class="form-table">'
				. '<tr><th>Category</th><td>' . self::select( 'c[category]', array( '' => '' ) + AIWW_Events::CATEGORIES, '' ) . '</td></tr>'
				. '<tr><th>Who links it to AI</th><td>' . self::select( 'c[attribution]', array( '' => '' ) + AIWW_Events::ATTRIBUTION, '' ) . '</td></tr>'
				. '<tr><th>Australian jobs (lower figure)</th><td><input type="number" class="small-text" name="c[au_jobs_min]" min="0"> <span class="description">Leave blank if no Australian number is reported.</span></td></tr>'
				. '</table>';
			submit_button( 'Save second coding' );
			echo '</form>';
			return;
		}

		$todo = $wpdb->get_results( "SELECT id, organisation, source_name, reviewed_by FROM $t WHERE needs_second = 1 AND coder2_at IS NULL AND review_status = 'verified' ORDER BY id DESC LIMIT 100", ARRAY_A );
		echo '<h2>Blind second coding</h2><p>' . count( $todo ) . ' events waiting. Second coding must be done by a different person from the one who verified the event. Set the rate in Settings.</p>';
		if ( $todo ) {
			echo '<table class="widefat striped" style="max-width:900px"><tbody>';
			foreach ( $todo as $r ) {
				$own = (int) $r['reviewed_by'] === get_current_user_id();
				echo '<tr><td>#' . (int) $r['id'] . ' ' . esc_html( $r['organisation'] ) . '</td><td>' . esc_html( $r['source_name'] ) . '</td><td>'
					. ( $own ? '<em>You verified this one</em>' : '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=quality&code=' . $r['id'] ) ) . '">Code it</a>' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$fmt = static function ( $x ) {
			$a = null === $x['alpha'] ? '—' : number_format( $x['alpha'], 3 );
			$g = $x['agree']['n'] ? sprintf( '%d%% (95%% CI %d–%d%%)', round( 100 * $x['agree']['ci'][0] ), round( 100 * $x['agree']['ci'][1] ), round( 100 * $x['agree']['ci'][2] ) ) : '—';
			return '<td>' . esc_html( $a ) . '</td><td>' . esc_html( AIWW_Reliability::verdict( $x['alpha'] ) ) . '</td><td>' . (int) $x['agree']['n'] . '</td><td>' . esc_html( $g ) . '</td>';
		};
		$sc = AIWW_Reliability::second_coder_report();
		$ai = AIWW_Reliability::ai_report();
		echo '<h2>Reliability</h2><p>Krippendorff\'s alpha: 0.800 or above is reliable, 0.667 to 0.800 tentative, below 0.667 below standard. Under about 30 compared events, treat any figure as provisional.</p>';
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Comparison</th><th>Field</th><th>Alpha</th><th>Verdict</th><th>Events</th><th>Exact agreement</th></tr></thead><tbody>';
		foreach ( array( 'category' => 'Category', 'attribution' => 'Who links it to AI', 'number' => 'Australian jobs' ) as $k => $l ) {
			echo '<tr><td>Editor vs second coder</td><td>' . esc_html( $l ) . '</td>' . $fmt( $sc[ $k ] ) . '</tr>'; // phpcs:ignore
		}
		foreach ( array( 'category' => 'Category', 'attribution' => 'Who links it to AI', 'number' => 'Australian jobs' ) as $k => $l ) {
			echo '<tr><td>AI draft vs editor</td><td>' . esc_html( $l ) . '</td>' . $fmt( $ai[ $k ] ) . '</tr>'; // phpcs:ignore
		}
		echo '</tbody></table>';
		$pct = static function ( $w ) {
			return null === $w[0] ? '—' : sprintf( '%d%% (95%% CI %d–%d%%)', round( 100 * $w[0] ), round( 100 * $w[1] ), round( 100 * $w[2] ) );
		};
		echo '<h3>Where the AI draft goes wrong</h3><p>Accepted events only. A miss is something the editor recorded and the AI left out. A false alarm is something the AI recorded and the editor removed. F1 is 1 when there are neither.</p>';
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Field</th><th>Events</th><th>Missed</th><th>False alarms</th><th>F1</th></tr></thead><tbody>';
		foreach ( array( 'attribution' => 'Employer linked it to AI', 'number' => 'An Australian number was reported' ) as $k => $l ) {
			$x = $ai['errors'][ $k ];
			echo '<tr><td>' . esc_html( $l ) . '</td><td>' . (int) $x['n'] . '</td><td>' . esc_html( $x['miss'] . ', ' . $pct( $x['miss_rate'] ) ) . '</td><td>' . esc_html( $x['false_alarm'] . ', ' . $pct( $x['false_alarm_rate'] ) ) . '</td><td>' . esc_html( null === $x['f1'] ? '—' : number_format( $x['f1'], 2 ) ) . '</td></tr>';
		}
		echo '</tbody></table><p>' . esc_html( sprintf( 'Both gave a number: %d events. The numbers differed in %d.', $ai['errors']['number']['both'], $ai['errors']['number']['wrong'] ) ) . '</p>';
		$rel = $ai['relevance'];
		echo '<p>AI-drafted events accepted by editors: ' . ( $rel['n'] ? esc_html( sprintf( '%d of %d, %d%% (95%% CI %d–%d%%)', $rel['k'], $rel['n'], round( 100 * $rel['ci'][0] ), round( 100 * $rel['ci'][1] ), round( 100 * $rel['ci'][2] ) ) ) : 'none reviewed yet' ) . '. Check these figures before changing the model or prompt.</p>';

		$due = AIWW_Events::followups_due();
		echo '<h2>Planned cuts due for follow-up</h2><p>Search for news on whether each went ahead, then record the outcome on the event.</p>';
		if ( ! $due ) {
			echo '<p>None due.</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:900px"><tbody>';
			foreach ( $due as $e ) {
				echo '<tr><td>' . esc_html( $e['followup_due'] ) . '</td><td><a href="' . esc_url( admin_url( 'admin.php?page=aiww&tab=review&event=' . $e['id'] ) ) . '">' . esc_html( $e['organisation'] . ': ' . $e['title'] ) . '</a></td><td>' . esc_html( (string) $e['au_jobs_min'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo AIWW_Planner_Assist::match_box(); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function do_second_code() {
		self::guard( 'aiww_second_code' );
		$id = (int) ( $_POST['id'] ?? 0 );
		$e  = AIWW_Events::get( $id );
		if ( ! $e ) {
			self::back( 'quality', 'Event not found.' );
		}
		if ( (int) $e['reviewed_by'] === get_current_user_id() ) {
			self::back( 'quality', 'Second coding must be done by someone other than the person who verified the event.' );
		}
		$c   = wp_unslash( (array) ( $_POST['c'] ?? array() ) );
		$cat = sanitize_key( $c['category'] ?? '' );
		$att = sanitize_key( $c['attribution'] ?? '' );
		if ( ! isset( AIWW_Events::CATEGORIES[ $cat ] ) || ! isset( AIWW_Events::ATTRIBUTION[ $att ] ) ) {
			self::back( 'quality', 'Choose a category and who links it to AI.', array( 'code' => $id ) );
		}
		$num = isset( $c['au_jobs_min'] ) && '' !== $c['au_jobs_min'] && is_numeric( $c['au_jobs_min'] ) ? max( 0, (int) $c['au_jobs_min'] ) : null;
		AIWW_Events::update( $id, array(
			'coder2_category'    => $cat,
			'coder2_attribution' => $att,
			'coder2_au_jobs_min' => $num,
			'coder2_by'          => wp_get_current_user()->user_login,
			'coder2_at'          => current_time( 'mysql', true ),
			'needs_second'       => 0,
		), 'Blind second coding' );
		$agree = $cat === $e['category'] && $att === $e['attribution'] && (string) $num === (string) $e['au_jobs_min'];
		self::back( 'quality', $agree ? 'Saved. Your coding matches the first coder.' : 'Saved. Your coding differs from the first coder: discuss the event and, if the published version is wrong, correct it on the review screen (the codebook may need a clearer rule).' );
	}

	/** Which model each task uses right now, and why. */
	private static function routing_table() {
		echo '<h3>Model routing (automatic)</h3><p>Each article goes through up to three steps. A cheap model screens it; a stronger model extracts the event; important events get a second reading from a different provider. If a model fails or stalls (45 seconds), the next one in the list takes over; a model that fails twice is skipped for the rest of the run, and an article gets at most three tries before it is marked failed. Choices update daily from OpenRouter\'s model list and from how each model performs here.</p>';
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Task</th><th>Model now</th><th>Price (in+out, $/M tokens)</th><th>Fallbacks</th><th>Track record here (90 days)</th></tr></thead><tbody>';
		$chain = array();
		foreach ( AIWW_Router::TASKS as $task => $prof ) {
			// Same choice the engine makes: verify skips the extractor's provider.
			$excl  = 'verify' === $task && ! empty( $chain['extract'][0] ) ? AIWW_Router::provider( $chain['extract'][0] ) : '';
			$ids   = AIWW_Router::models_for( $task, $excl, true );
			$chain[ $task ] = $ids;
			$by_id = array();
			foreach ( AIWW_Router::rank( $task, $excl ) as $r ) {
				$by_id[ $r['id'] ] = $r;
			}
			$override  = (string) AIWW_Settings::get( 'ai_model_' . $task );
			$first     = $ids[0] ?? '';
			$r         = $by_id[ $first ] ?? null;
			$st        = $r['stats'] ?? ( AIWW_Router::stats( $task )[ $first ] ?? array() );
			$record    = ! empty( $st['calls'] ) ? sprintf( '%d calls, %d%% valid, avg $%.5f', $st['calls'], round( 100 * $st['ok'] / max( 1, $st['calls'] ) ), $st['avg_cost'] ) : 'No calls yet';
			if ( ! empty( $st['judged'] ) ) {
				$record .= sprintf( '; editors accepted %d%% of %d', round( 100 * $st['good'] / $st['judged'] ), $st['judged'] );
			}
			$fallbacks = array_slice( $ids, 1 );
			echo '<tr><td><strong>' . esc_html( $prof['label'] ) . '</strong>' . ( 'verify' === $task ? '<br><small>always a different provider from extraction' . ( $excl ? ' (not ' . esc_html( $excl ) . ')' : '' ) . '</small>' : '' ) . '</td>'
				. '<td>' . ( $first ? '<code>' . esc_html( $first ) . '</code>' . ( $override && $override === $first ? ' <em>(set manually)</em>' : '' ) : '<em>No suitable model (is OpenRouter reachable?)</em>' ) . '</td>'
				. '<td>' . ( $r ? esc_html( sprintf( '$%.2f', $r['price'] ) ) : '—' ) . ' <small>limit $' . esc_html( $prof['max_price'] ) . '</small></td>'
				. '<td>' . esc_html( $fallbacks ? implode( ', ', $fallbacks ) : '—' ) . '</td>'
				. '<td>' . esc_html( $record ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/* --------------------------- Updates tab --------------------------- */

	private static function tab_updates() {
		$base   = plugin_basename( AIWW_FILE );
		$rel    = AIWW_Updater::latest_release();
		$diag   = (array) get_option( 'aiww_release_checked', array() );
		$t      = get_site_transient( 'update_plugins' );
		$wp_new = isset( $t->response[ $base ] ) ? $t->response[ $base ]->new_version : null;
		$newer  = ! empty( $rel['version'] ) && version_compare( $rel['version'], AIWW_VERSION, '>' );
		$hdr    = get_file_data( AIWW_FILE, array( 'uri' => 'Update URI' ) );

		echo '<h2>Plugin updates</h2>';
		if ( $newer ) {
			$url = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $base ) ), 'upgrade-plugin_' . $base );
			echo '<div class="notice notice-warning inline"><p><strong>Version ' . esc_html( $rel['version'] ) . ' is available</strong> (you have ' . esc_html( AIWW_VERSION ) . '). ';
			echo $wp_new ? '<a class="button button-primary" href="' . esc_url( $url ) . '">Update now</a>' : 'Click <em>Check for updates now</em> first, then <em>Update now</em> appears.';
			echo '</p></div>';
		} elseif ( ! empty( $rel['version'] ) ) {
			echo '<div class="notice notice-success inline"><p>You have the latest version (' . esc_html( AIWW_VERSION ) . ').</p></div>';
		}
		echo '<p>' . self::action_form( 'update_check', 'Check for updates now', array(), 'button button-primary' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:900px"><tbody>'
			. '<tr><th>Installed version</th><td>' . esc_html( AIWW_VERSION ) . '</td></tr>'
			. '<tr><th>Latest on GitHub</th><td>' . esc_html( $rel['version'] ?? 'unknown' ) . ( ! empty( $rel['url'] ) ? ' · <a href="' . esc_url( $rel['url'] ) . '" target="_blank" rel="noopener">release notes</a>' : '' ) . '</td></tr>'
			. '<tr><th>Last checked</th><td>' . esc_html( ( $diag['time'] ?? 'never' ) . ( ! empty( $diag['method'] ) ? ' via ' . $diag['method'] : '' ) ) . '</td></tr>'
			. '<tr><th>Errors at last check</th><td>' . ( empty( $diag['errors'] ) ? 'None' : '<span style="color:#b32d2e">' . esc_html( implode( ' | ', $diag['errors'] ) ) . '</span>' ) . '</td></tr>'
			. '<tr><th>WordPress update list</th><td>' . esc_html( $wp_new ? 'Offers ' . $wp_new : ( isset( $t->checked[ $base ] ) ? 'Checked, no update listed' : 'This plugin not checked yet' ) ) . ( isset( $t->last_checked ) ? ' · last WordPress check ' . esc_html( wp_date( 'Y-m-d H:i', $t->last_checked ) ) : '' ) . '</td></tr>'
			. '<tr><th>Repository</th><td>' . esc_html( (string) AIWW_Settings::get( 'github_repo' ) ) . '</td></tr>'
			. '<tr><th>Plugin file</th><td><code>' . esc_html( $base ) . '</code> · Update URI: <code>' . esc_html( $hdr['uri'] ? $hdr['uri'] : 'missing' ) . '</code></td></tr>'
			. '<tr><th>Auto-update</th><td>' . ( AIWW_Settings::get( 'auto_update' ) ? 'On (WordPress installs new versions on its twice-daily run)' : 'Off' ) . '</td></tr>'
			. '</tbody></table>';
	}

	public static function do_update_check() {
		self::guard( 'aiww_update_check' );
		$r    = AIWW_Updater::check_now();
		$diag = (array) get_option( 'aiww_release_checked', array() );
		$msg  = empty( $diag['found'] ) ? 'Could not read the latest release from GitHub: ' . implode( ' | ', (array) ( $diag['errors'] ?? array() ) )
			: ( $r['wp_update'] ? 'Version ' . $r['wp_update'] . ' is ready. Click Update now.' : 'Latest on GitHub is ' . $diag['found'] . '. ' . ( version_compare( $diag['found'], AIWW_VERSION, '>' ) ? 'WordPress did not list it; see the details below.' : 'You are up to date.' ) );
		self::back( 'updates', $msg );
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
		echo '</table><h2>Research method</h2><table class="form-table">';
		$area( 'source_panel', 'Fixed source panel', 'Domains, one per line (e.g. <code>abc.net.au</code>, <code>asx.com.au</code>). Counts from these sources alone are shown so periods can be compared fairly. Change the panel rarely, and bump the version below when you do.' );
		$text( 'panel_version', 'Panel version', 'e.g. <code>P1 (from 2027-01-01)</code>. Shown publicly with the panel figure.' );
		$area( 'org_aliases', 'Organisation aliases', 'One organisation per line: <code>Commonwealth Bank | CBA | CommBank</code>. Used to spot duplicate events.' );
		$text( 'second_coding_rate', 'Second coding rate (%)', 'Share of verified events drawn at random for blind second coding. 10 to 20% is usual.', 'small-text', 'number' );
		$text( 'second_coding_threshold', 'Always second-code at', 'Events with at least this many Australian jobs are always second-coded. 0 turns this off.', 'small-text', 'number' );
		echo '</table><h2>GitHub (Claude feed and updates)</h2><table class="form-table">';
		$text( 'github_repo', 'Repository', 'owner/name' );
		$text( 'github_branch', 'Branch', '', 'small-text' );
		echo '<tr><th>GitHub token</th><td><input type="password" class="regular-text" name="github_token" autocomplete="new-password" placeholder="' . ( AIWW_Settings::has_secret( 'github_token' ) ? 'Saved (leave blank to keep)' : 'Only needed for a private repo' ) . '"> <label><input type="checkbox" name="github_token_clear" value="1"> clear</label></td></tr>';
		$check( 'auto_update', 'Auto-update plugin', 'Install new releases from GitHub automatically (WordPress checks twice a day).' );
		$check( 'feed_trust_status', 'Trust feed status', 'Accept "verified"/"rejected" from the Claude feed without re-review here. Off is safer.' );
		echo '</table><h2>AI engine (OpenRouter)</h2><table class="form-table">';
		$check( 'ai_enabled', 'Enable AI engine', 'Discover articles and extract events on schedule. Results always go to the review queue.' );
		$models = AIWW_OpenRouter::models();
		foreach ( AIWW_Router::TASKS as $task => $prof ) {
			$k = 'ai_model_' . $task;
			echo '<tr><th>' . esc_html( $prof['label'] ) . '</th><td><select name="s[' . esc_attr( $k ) . ']"><option value="">Automatic (recommended)</option>';
			foreach ( is_wp_error( $models ) ? array() : $models as $m ) {
				if ( empty( $m['structured'] ) ) {
					continue;
				}
				echo '<option value="' . esc_attr( $m['id'] ) . '"' . selected( $s[ $k ], $m['id'], false ) . '>' . esc_html( sprintf( '%s — $%.2f in / $%.2f out per M tokens', $m['name'], $m['in'], $m['out'] ) ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '<tr><th></th><td><p class="description">Automatic picks the best model for each task from OpenRouter\'s live list and learns from results on this site. See the AI engine tab for the current choices. Pick a model only to force it.</p></td></tr>';
		$text( 'ai_preferred_providers', 'Preferred providers', 'Comma-separated OpenRouter provider names that get a small boost, e.g. deepseek, qwen, mistralai.', 'large-text' );
		$text( 'ai_verify_min_jobs', 'Second opinion from', 'Australian jobs. Events at or above this, employer-attributed events and low-confidence readings get an independent check by a different provider.', 'small-text', 'number' );
		$text( 'ai_monthly_budget', 'Monthly budget (USD)', '', 'small-text', 'number' );
		$text( 'cost_alert_pct', 'Cost alert at (% of budget)', 'Show a warning across WordPress admin when this month\'s AI spend reaches this share of the monthly budget.', 'small-text', 'number' );
		$text( 'credit_alert', 'Low OpenRouter balance alert (USD)', 'Warn when your OpenRouter credit balance falls below this.', 'small-text', 'number' );
		$check( 'cost_alert_email', 'Email cost alerts', 'Also email the site admin address when an alert first triggers (at most once per alert per month).' );
		$text( 'ai_daily_budget', 'Daily budget (USD)', '', 'small-text', 'number' );
		$text( 'ai_items_per_run', 'Max articles per run', '', 'small-text', 'number' );
		$text( 'ai_max_input_chars', 'Max input characters', '', 'small-text', 'number' );
		$text( 'ai_max_output_tokens', 'Max output tokens', '', 'small-text', 'number' );
		echo '<tr><th>Full update</th><td><select name="s[full_update]">';
		foreach ( array( 'weekly' => 'Once a week', 'daily' => 'Once a day', 'custom' => 'At the run times below' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['full_update'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> on <select name="s[full_update_day]">';
		foreach ( array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ) as $d ) {
			echo '<option' . selected( $s['full_update_day'], $d, false ) . '>' . esc_html( $d ) . '</option>';
		}
		echo '</select> at <input type="time" name="s[full_update_time]" value="' . esc_attr( $s['full_update_time'] ) . '"><p class="description">The full update pulls ABS statistics and, if the AI engine is on, finds and reads new articles. The day is used for weekly updates only. The Claude feed is still checked every hour, because it is free and brings in each day\'s new events.</p></td></tr>';
		$text( 'schedule_times', 'Run times', 'Only used when Full update is "At the run times below". Comma-separated HH:MM in the site timezone (' . esc_html( wp_timezone_string() ) . '). Set Settings → General → Timezone to Brisbane.' );
		$area( 'rss_sources', 'Your own feeds', 'Added to the built-in sources (Data sources tab). One per line: <code>URL</code> or <code>URL | official</code> / <code>| primary</code> / <code>| secondary</code> (default secondary). Use only feeds the publisher offers.' );
		$area( 'news_domains', 'Trusted news outlets', 'Reports found by open discovery (GDELT) are kept only from these domains (subdomains included). Leave blank for the built-in list: ' . esc_html( AIWW_Sources::NEWS_DOMAINS ) . '.' );
		$check( 'gdelt_enabled', 'GDELT discovery', 'Query the GDELT DOC 2.0 API (headlines and links only).' );
		$text( 'gdelt_query', 'GDELT query', '', 'large-text' );
		$text( 'kw_ai', 'AI keywords', 'An article must match one of these…', 'large-text' );
		$text( 'kw_jobs', 'Jobs keywords', '…and one of these before any AI call is made.', 'large-text' );
		echo '</table><h2>Multi-model comparison</h2><table class="form-table">';
		$text( 'panel_providers', 'Providers', 'Comma-separated OpenRouter provider names, one model each: <code>deepseek, anthropic, openai, qwen, mistralai</code>.', 'large-text' );
		$area( 'panel_models', 'Pinned models', 'Optional. One OpenRouter model id per line, e.g. <code>anthropic/claude-sonnet-4.5</code>, to use instead of the automatic choice for that provider.' );
		$text( 'panel_max_price', 'Price ceiling (USD per M tokens)', 'Input plus output price. The automatic choice is the newest flagship model under this ceiling.', 'small-text', 'number' );
		$text( 'panel_run_cap', 'Cost cap per run (USD)', 'Models are asked cheapest first, and a model is skipped only if its expected cost no longer fits in what is left. Five flagship models cost about $0.75 a run. The monthly AI budget also applies; the daily budget does not.', 'small-text', 'number' );
		echo '<tr><th>Schedule</th><td><select name="s[panel_schedule]">';
		foreach ( array( 'off' => 'Manual only', 'monthly' => 'Monthly, on the 1st' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['panel_schedule'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '</table><h2>Employer tools</h2><table class="form-table">';
		$text( 'employer_brand', 'Product name', 'Shown on the For employers section, kept separate from the research tracker\'s name.' );
		echo '<tr><th>Free and paid split</th><td><select name="s[employer_access]">';
		foreach ( array( 'free' => 'Off: everything is free (preview)', 'split' => 'On: full report and cross-check paid' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['employer_access'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><p class="description">When on, the full planner report, its results file, re-runs and the AI cross-check need an account with a plan. Everything else stays free, and every employer page lists what is free and what is paid. To give someone a plan, set <strong>Paid until</strong> on their profile in <a href="' . esc_url( admin_url( 'users.php' ) ) . '">Users</a>.</p>';
		if ( AIWW_Employer::split() && '' === AIWW_Employer::buy_link()['url'] ) {
			echo '<p class="description"><strong>There is no way to buy yet:</strong> add a checkout link or a pilot or briefing link below. Until then people see "It is not on sale yet".</p>';
		}
		echo '</td></tr>';
		$check( 'employer_show_pricing', 'Show plans', 'Show the plans below on the For employers section. They always show while the split is on.' );
		$area( 'employer_plans', 'Plans', 'One per line: <code>Name | price | what is included</code>. The first with a price in figures is the paid plan named across the tools.' );
		$text( 'employer_checkout_url', 'Checkout link', 'A payment page, such as a Stripe Payment Link. Used only while the split is on.', 'large-text', 'url' );
		$text( 'employer_contact_url', 'Pilot or briefing link', 'Optional. A contact or booking page; adds a "Get in touch" panel.', 'large-text', 'url' );
		$text( 'employer_contact_text', 'Pilot or briefing text', '', 'large-text' );
		$t = AIWW_Planner_Accounts::totals();
		$check( 'planner_accounts', 'Planner accounts', 'Let people save plans to an account and open them on another device. They sign in on the planner page with a code sent to their email. Their accounts are WordPress users with the role WorkWatch member and no access to wp-admin.' );
		$check( 'planner_signup', 'New planner accounts', 'Let new people create an account. Untick to keep saving open only to people who already have one. This does not change the site\'s own Membership setting.' );
		echo '<tr><th>Members</th><td><a href="' . esc_url( admin_url( 'users.php?role=' . AIWW_Planner_Accounts::ROLE ) ) . '">' . esc_html( sprintf( _n( '%s member', '%s members', $t['members'], 'ai-workwatch' ), number_format_i18n( $t['members'] ) ) ) . '</a>, ' . esc_html( sprintf( _n( '%s saved plan', '%s saved plans', $t['plans'], 'ai-workwatch' ), number_format_i18n( $t['plans'] ) ) ) . '. See their organisations and ban, unban or delete them on the Users screen.</td></tr>';
		$check( 'planner_chat', 'Planner question helper', 'Let people ask an AI about the question they are on in the guided planner, or describe their workplace and have it suggest answers. It helps only with the planner. Needs OpenRouter; without it, people still see the built-in explanations.' );
		$text( 'planner_chat_daily_budget', 'Helper daily spend cap (USD)', 'Across everyone, separate from the AI engine\'s budget. Spent today: US$' . number_format( AIWW_OpenRouter::spend( gmdate( 'Y-m-d 00:00:00' ), 'planner_chat' ), 3 ) . '. The day resets at 10am Brisbane time.', 'small-text', 'number' );
		$text( 'planner_chat_per_day', 'Helper questions per visitor a day', 'Counted by connection, using a salted hash kept for a day.', 'small-text', 'number' );
		$check( 'planner_match', 'Match position descriptions', 'Let people have an AI match the duties in their position description to official tasks. Works only once its test on the Quality tab has passed with the model in use. Only the duties they tick are sent. Uses the helper\'s model, spend cap and daily limit. Without it, people choose the matches themselves.' );
		$check( 'planner_pay', 'Planner pay check', 'Let people have an AI look up award and advertised pay for their roles with a web search. Role titles and type of work are sent. Results are kept for a month, so a common role is paid for once.' );
		$text( 'planner_pay_daily_budget', 'Pay check daily spend cap (USD)', 'Its own pot. A new role costs about 1.5 US cents for its two searches, by our estimate. Spent today: US$' . number_format( AIWW_OpenRouter::spend( gmdate( 'Y-m-d 00:00:00' ), 'planner_pay' ), 3 ) . '.', 'small-text', 'number' );
		$text( 'planner_pay_per_day', 'Pay checks per visitor a day', 'Roles, not searches.', 'small-text', 'number' );
		$text( 'planner_chat_model', 'Helper model', 'OpenRouter model id. Blank: <code>' . AIWW_Planner_Chat::DEFAULT_MODEL . '</code>.' );
		echo '</table><h2>ABS series</h2><table class="form-table">';
		$area( 'abs_series', 'Series', 'Leave blank to use the built-in headline series: employed persons, unemployment rate, participation rate and job vacancies. To add others, one per line: <code>Label|DATAFLOW_ID|KEY|unit</code> (find IDs on the Data sources tab).' );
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
			if ( is_int( $d ) && in_array( $k, array( 'feed_trust_status', 'ai_enabled', 'gdelt_enabled', 'auto_update', 'cost_alert_email', 'employer_show_pricing', 'planner_chat', 'planner_pay', 'planner_match', 'planner_accounts', 'planner_signup' ), true ) ) {
				$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
			} elseif ( ! array_key_exists( $k, $in ) ) {
				continue;
			} elseif ( is_int( $d ) || is_float( $d ) ) {
				$out[ $k ] = max( 0, 0 + ( is_numeric( $in[ $k ] ) ? $in[ $k ] : $d ) );
			} elseif ( in_array( $k, array( 'rss_sources', 'news_domains', 'abs_series', 'source_panel', 'org_aliases', 'panel_models', 'employer_plans' ), true ) ) {
				$out[ $k ] = sanitize_textarea_field( $in[ $k ] );
			} else {
				$out[ $k ] = sanitize_text_field( $in[ $k ] );
			}
		}
		if ( isset( $out['full_update'] ) && ! in_array( $out['full_update'], array( 'weekly', 'daily', 'custom' ), true ) ) {
			$out['full_update'] = 'weekly';
		}
		if ( isset( $out['panel_schedule'] ) && ! in_array( $out['panel_schedule'], array( 'off', 'monthly' ), true ) ) {
			$out['panel_schedule'] = 'off';
		}
		if ( isset( $out['full_update_day'] ) && ! in_array( $out['full_update_day'], array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ), true ) ) {
			$out['full_update_day'] = 'Monday';
		}
		if ( isset( $out['full_update_time'] ) && ! preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', $out['full_update_time'] ) ) {
			$out['full_update_time'] = '06:00';
		}
		if ( isset( $out['employer_access'] ) && ! in_array( $out['employer_access'], array( 'free', 'split' ), true ) ) {
			$out['employer_access'] = 'free';
		}
		foreach ( array( 'employer_checkout_url', 'employer_contact_url' ) as $k ) {
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ] = esc_url_raw( $out[ $k ] );
			}
		}
		if ( isset( $out['planner_chat_model'] ) && ! preg_match( AIWW_Planner_Chat::MODEL_RE, $out['planner_chat_model'] ) ) {
			$out['planner_chat_model'] = '';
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
		echo AIWW_App::admin_box(); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<table class="widefat striped" style="max-width:900px"><tbody>'
			. '<tr><td><code>[ai_workwatch_app]</code></td><td>The tracker as its own section, with sub-navigation (Overview, Events, Occupations, Statistics, Research, Briefings, Methodology). Set up automatically by the box above.</td></tr>'
			. '<tr><td><code>[ai_workwatch_dashboard]</code></td><td>Everything below on one page.</td></tr>'
			. '<tr><td><code>[ai_workwatch_counter]</code></td><td>Documented AI-attributed job cuts, with official figures for scale.</td></tr>'
			. '<tr><td><code>[ai_workwatch_events limit="10" category="" scope="QLD"]</code></td><td>Latest verified events.</td></tr>'
			. '<tr><td><code>[ai_workwatch_occupations]</code></td><td>Searchable occupation and AI exposure table.</td></tr>'
			. '<tr><td><code>[ai_workwatch_briefing count="1"]</code></td><td>Latest daily briefing.</td></tr>'
			. '<tr><td><code>[ai_workwatch_stats label="…"]</code></td><td>Chart of one ABS series (label as in Settings).</td></tr>'
			. '<tr><td><code>[ai_workwatch_research limit="20" type=""]</code></td><td>What the research says: published studies with method and limits. <code>type</code>: causal, descriptive, scenario, exposure, adoption, attribution, foresight.</td></tr>'
			. '<tr><td><code>[ai_workwatch_methodology open="1"]</code></td><td>Methodology, quality and limitations (ABS Data Quality Framework), with live reliability figures.</td></tr>'
			. '</tbody></table>';
	}
}
