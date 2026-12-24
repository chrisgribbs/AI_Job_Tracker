<?php
/**
 * Public shortcodes. Server-rendered HTML (good for SEO), no AI calls,
 * no external requests on page view.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Public {

	public static function init() {
		add_action( 'wp_enqueue_scripts', static function () {
			wp_register_style( 'aiww', AIWW_URL . 'assets/aiww.css', array(), AIWW_VERSION );
		} );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'snapshot_route' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'export_route' ) );
		foreach ( array( 'dashboard', 'counter', 'events', 'occupations', 'briefing', 'stats', 'methodology', 'research' ) as $s ) {
			add_shortcode( 'ai_workwatch_' . $s, array( __CLASS__, $s ) );
		}
	}

	/** Public health check: no secrets, only versions, times and counts. */
	public static function routes() {
		register_rest_route( 'aiww/v1', '/status', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				$feed = get_option( 'aiww_feed_last' );
				$run  = get_option( 'aiww_last_run' );
				$abs  = get_option( 'aiww_abs_last' );
				$rel  = AIWW_Updater::latest_release();
				return array(
					'plugin_version'  => AIWW_VERSION,
					'latest_release'  => $rel['version'] ?? null,
					'sources'         => AIWW_Sources::summary(),
					'release_check'   => array_intersect_key( (array) get_option( 'aiww_release_checked', array() ), array_flip( array( 'time', 'method', 'found', 'errors' ) ) ),
					'auto_update'     => (bool) AIWW_Settings::get( 'auto_update' ),
					'timezone'        => wp_timezone_string(),
					'feed_last_sync'  => $feed['time'] ?? null,
					'feed_ok'         => $feed['ok'] ?? null,
					'feed_errors'     => $feed['report']['errors'] ?? array(),
					'last_run'        => $run['time'] ?? null,
					'last_run_trigger'=> $run['trigger'] ?? null,
					'abs_last'        => $abs['time'] ?? null,
					'next_check'      => wp_next_scheduled( AIWW_Engine::HOOK ) ? gmdate( 'c', wp_next_scheduled( AIWW_Engine::HOOK ) ) : null,
					'events'          => AIWW_Events::count_by_status(),
					'ai_enabled'      => (bool) AIWW_Settings::get( 'ai_enabled' ),
					'ai_connected'    => AIWW_OpenRouter::connected(),
				);
			},
		) );
	}

	/** Public counter history: every daily snapshot, for reproducibility. */
	public static function snapshot_route() {
		register_rest_route( 'aiww/v1', '/counter-history', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				return array( 'method_version' => AIWW_METHOD_VERSION, 'snapshots' => AIWW_Events::snapshots() );
			},
		) );
	}

	/** Fields published in the open event dataset (verified events only). */
	const EXPORT_FIELDS = array(
		'event_key', 'organisation', 'title', 'summary', 'category', 'announcement_date', 'effective_date',
		'au_jobs_min', 'au_jobs_max', 'global_jobs', 'number_precision', 'ai_role', 'attribution', 'other_reasons',
		'change_status', 'followup_outcome', 'scope', 'industry', 'occupations', 'source_url', 'source_name',
		'source_reliability', 'evidence', 'reviewed_at', 'updated_at',
	);

	/**
	 * Open data: every verified event as JSON, or CSV with ?format=csv.
	 * Licensed CC BY 4.0, with the method version on every download.
	 */
	public static function export_route() {
		register_rest_route( 'aiww/v1', '/events', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'export' ),
		) );
	}

	public static function export( $request ) {
		$rows = AIWW_Events::query( array( 'status' => 'verified', 'limit' => 5000 ) );
		$rows = array_map( array( __CLASS__, 'export_row' ), $rows );
		$meta = array(
			'licence'        => 'CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/)',
			'citation'       => 'AI WorkWatch Australia, documented AI-attributed job changes, method version ' . AIWW_METHOD_VERSION,
			'method_version' => AIWW_METHOD_VERSION,
			'codebook'       => 'https://github.com/' . AIWW_Settings::get( 'github_repo' ) . '/blob/main/docs/CODEBOOK.md',
			'generated'      => current_time( 'c' ),
			'count'          => count( $rows ),
		);
		if ( 'csv' !== $request->get_param( 'format' ) ) {
			return array_merge( $meta, array( 'events' => $rows ) );
		}
		$csv = self::to_csv( $rows );
		$out = new WP_REST_Response( null, 200 );
		$out->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$out->header( 'Content-Disposition', 'attachment; filename="ai-workwatch-events.csv"' );
		// WordPress would JSON-encode the body; send the CSV as it is instead.
		add_filter( 'rest_pre_serve_request', static function ( $served, $result, $req ) use ( $csv ) {
			if ( ! $served && '/aiww/v1/events' === $req->get_route() && 'csv' === $req->get_param( 'format' ) ) {
				echo $csv; // phpcs:ignore -- CSV body, cells escaped in to_csv().
				return true;
			}
			return $served;
		}, 10, 3 );
		return $out;
	}

	/** One event in the published shape. */
	public static function export_row( array $r ) {
		$out = array();
		foreach ( self::EXPORT_FIELDS as $f ) {
			$out[ $f ] = $r[ $f ] ?? null;
		}
		$out['event_key'] = preg_replace( '/^feed-/', '', (string) $out['event_key'] );
		foreach ( array( 'au_jobs_min', 'au_jobs_max', 'global_jobs' ) as $f ) {
			$out[ $f ] = null === $out[ $f ] || '' === $out[ $f ] ? null : (int) $out[ $f ];
		}
		$out['counted'] = '' !== AIWW_Events::bucket( $r );
		// Strength of the AI link and the AI-washing check: a separate layer, never part of "counted".
		$s                        = AIWW_Signals::of( $r );
		$out['ai_link']           = $s['grade'];
		$out['ai_link_by']        = implode( ', ', $s['linked_by'] );
		$out['ai_link_tech']      = $s['technology'];
		$out['employer_response'] = $s['employer_response'];
		$out['washing_signs']     = null === $s['washing'] ? null : implode( ', ', $s['washing'] );
		return $out;
	}

	/**
	 * RFC 4180 CSV. Cells that a spreadsheet would run as a formula are
	 * prefixed with an apostrophe.
	 */
	public static function to_csv( array $rows ) {
		if ( ! $rows ) {
			return implode( ',', array_merge( self::EXPORT_FIELDS, array( 'counted', 'ai_link', 'ai_link_by', 'ai_link_tech', 'employer_response', 'washing_signs' ) ) ) . "\r\n";
		}
		$cell = static function ( $v ) {
			if ( is_bool( $v ) ) {
				$v = $v ? 'true' : 'false';
			}
			$v = (string) $v;
			if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@' ), true ) && ! is_numeric( $v ) ) {
				$v = "'" . $v;
			}
			return preg_match( '/[",\r\n]/', $v ) ? '"' . str_replace( '"', '""', $v ) . '"' : $v;
		};
		$lines = array( implode( ',', array_map( $cell, array_keys( $rows[0] ) ) ) );
		foreach ( $rows as $r ) {
			$lines[] = implode( ',', array_map( $cell, array_values( $r ) ) );
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}

	private static function open( $class = '' ) {
		wp_enqueue_style( 'aiww' );
		$accent = sanitize_hex_color( (string) AIWW_Settings::get( 'accent_color' ) );
		return '<div class="aiww ' . esc_attr( $class ) . '"' . ( $accent ? ' style="--aiww-accent:' . esc_attr( $accent ) . '"' : '' ) . '>';
	}

	private static function n( $v ) {
		return number_format_i18n( (int) $v );
	}

	private static function d( $date ) {
		return $date ? date_i18n( 'j M Y', strtotime( $date ) ) : '';
	}

	/** Notice when the last data refresh failed or is old. */
	private static function freshness() {
		$last = get_option( 'aiww_feed_last' );
		if ( empty( $last['time'] ) ) {
			return '<p class="aiww-stale">' . esc_html__( 'Data has not been loaded yet.', 'ai-workwatch' ) . '</p>';
		}
		$age = time() - strtotime( get_gmt_from_date( $last['time'] ) );
		if ( empty( $last['ok'] ) || $age > 2 * DAY_IN_SECONDS ) {
			return '<p class="aiww-stale">' . esc_html( sprintf( __( 'Showing the most recent data we hold. Last successful update: %s.', 'ai-workwatch' ), $last['time'] ) ) . '</p>';
		}
		return '';
	}

	public static function dashboard( $atts = array() ) {
		$h  = self::open( 'aiww-dashboard' );
		$h .= '<header class="aiww-head"><h2>' . esc_html( AIWW_Settings::get( 'brand_name' ) ) . '</h2>'
			. '<p>' . esc_html__( 'Documented Australian job changes that employers have linked to AI, set beside official labour statistics and the published research.', 'ai-workwatch' ) . '</p></header>';
		$h .= self::counter( array( 'wrap' => 0 ) );
		$h .= self::research( array( 'wrap' => 0, 'limit' => 6 ) );
		$h .= '<div class="aiww-grid"><section><h3>' . esc_html__( 'Latest verified events', 'ai-workwatch' ) . '</h3>' . self::events( array( 'wrap' => 0, 'limit' => 8 ) ) . '</section>';
		$h .= '<section><h3>' . esc_html__( 'Daily briefing', 'ai-workwatch' ) . '</h3>' . self::briefing( array( 'wrap' => 0 ) ) . '</section></div>';
		foreach ( AIWW_ABS::series() as $s ) {
			$h .= self::stats( array( 'label' => $s['label'], 'wrap' => 0 ) );
		}
		$h .= '<section><h3>' . esc_html__( 'Occupations and AI exposure', 'ai-workwatch' ) . '</h3>' . self::occupations( array( 'wrap' => 0 ) ) . '</section>';
		$h .= self::methodology( array( 'wrap' => 0 ) );
		return $h . '</div>';
	}

	/**
	 * "1,200 Australian jobs", "~300–400", "up to 400", "at least 1,000", or
	 * "Number not reported". A ceiling alone is shown but never counted. Pure.
	 */
	public static function jobs_label( array $e ) {
		$min = ( null === $e['au_jobs_min'] || '' === (string) $e['au_jobs_min'] ) ? null : (int) $e['au_jobs_min'];
		$max = empty( $e['au_jobs_max'] ) ? null : (int) $e['au_jobs_max'];
		$p   = (string) $e['number_precision'];
		if ( 'unknown' === $p || ( null === $min && null === $max ) ) {
			return __( 'Number not reported', 'ai-workwatch' );
		}
		if ( 'upper_bound' === $p || null === $min ) {
			return sprintf( __( 'Up to %s Australian jobs', 'ai-workwatch' ), self::n( $max ) );
		}
		if ( 'lower_bound' === $p ) {
			return sprintf( __( 'At least %s Australian jobs', 'ai-workwatch' ), self::n( $min ) );
		}
		return ( 'approximate' === $p ? '~' : '' ) . self::n( $min ) . ( $max && $max !== $min ? '–' . self::n( $max ) : '' ) . ' ' . __( 'Australian jobs', 'ai-workwatch' );
	}

	public static function counter( $atts = array() ) {
		$a  = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$s  = AIWW_Events::stats();
		$h  = $a['wrap'] ? self::open() : '';
		$h .= self::freshness();
		$levels = AIWW_Signals::levels();
		if ( $levels ) {
			$h .= '<h3>' . esc_html__( 'Job cuts linked to AI in Australia', 'ai-workwatch' ) . '</h3>'
				. '<p class="aiww-note aiww-sub">' . esc_html__( 'Some links to AI are stronger than others, so each level has its own number. Verified reports only. This is a record of documented cases, not an estimate of all jobs affected by AI.', 'ai-workwatch' ) . '</p>' . $levels
				. '<h4 class="aiww-strict">' . esc_html__( 'The formal count: only cuts the employer linked to AI', 'ai-workwatch' ) . '</h4>';
		} else {
			$h .= '<h3>' . esc_html__( 'Documented AI-attributed job cuts', 'ai-workwatch' ) . '</h3>'
				. '<p class="aiww-note aiww-sub">' . esc_html__( 'Australian job cuts that the employer itself has linked to AI, in verified reports. A record of documented cases, not an estimate of all jobs affected by AI.', 'ai-workwatch' ) . '</p>';
		}
		$h .= self::formal( $s );
		$h .= self::findings( $s );
		$h .= self::scale( $s );
		$h .= self::share_line( $s );

		$notes = array();
		$notes[] = sprintf( __( 'Counts Australian jobs in verified events since %s where the employer said AI was the reason or one of the reasons. Cuts already made are dated by when they took effect (or were announced); announced cuts by the announcement. Neither is dated by when we found the report. Where a range was reported, the lower figure is used.', 'ai-workwatch' ), self::d( $s['since'] ) );
		if ( 0 === (int) $s['reductions_month'] ) {
			$notes[] = __( 'No AI-attributed cuts are documented as taking effect this month so far. This does not mean no jobs were affected in Australia.', 'ai-workwatch' );
		}
		if ( $s['reductions_events'] && $s['reductions_other'] ) {
			$notes[] = sprintf( __( 'In %1$s of the %2$s counted events, the employer also gave other reasons, such as cost cutting or weaker demand.', 'ai-workwatch' ), self::n( $s['reductions_other'] ), self::n( $s['reductions_events'] ) );
		}
		if ( AIWW_Signals::unconfirmed_rounds() ) {
			$notes[] = __( 'Cuts that only others linked to AI are graded by strength and shown separately. They are not counted here.', 'ai-workwatch' );
		}
		if ( $s['events_unknown_num'] ) {
			$notes[] = sprintf( _n( '%s further event reported cuts without a number and is not counted.', '%s further events reported cuts without a number and are not counted.', $s['events_unknown_num'], 'ai-workwatch' ), self::n( $s['events_unknown_num'] ) );
		}
		if ( ! empty( $s['events_upper_only'] ) ) {
			$notes[] = sprintf( _n( '%s further event gave only a ceiling ("up to") and is not counted until the outcome is known.', '%s further events gave only a ceiling ("up to") and are not counted until the outcome is known.', $s['events_upper_only'], 'ai-workwatch' ), self::n( $s['events_upper_only'] ) );
		}
		if ( $s['planned_reversed'] ) {
			$notes[] = sprintf( _n( '%s announced cut was later reversed and has been removed from the planned total.', '%s announced cuts were later reversed and have been removed from the planned total.', $s['planned_reversed'], 'ai-workwatch' ), self::n( $s['planned_reversed'] ) );
		}
		if ( null !== $s['panel_total'] ) {
			$notes[] = sprintf( __( 'From the fixed source panel%1$s alone: %2$s jobs. Coverage of the news changes over time, so compare periods only on the panel figure.', 'ai-workwatch' ), $s['panel_version'] ? ' (' . $s['panel_version'] . ')' : '', self::n( $s['panel_total'] ) );
		}
		$h .= '<details class="aiww-howcount"><summary>' . esc_html__( 'How these numbers are counted', 'ai-workwatch' ) . '</summary>'
			. '<p class="aiww-note">' . esc_html( implode( ' ', $notes ) ) . ' <span class="aiww-ver">' . esc_html( sprintf( __( 'Method version %s.', 'ai-workwatch' ), AIWW_METHOD_VERSION ) ) . '</span></p></details>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}

	/**
	 * The formal count: cuts already made and cuts announced, side by side.
	 * Both run month by month on one scale, and each names the events it is
	 * made of, so a card marked "Counted" can always be found in a number.
	 */
	private static function formal( array $s ) {
		$ev   = AIWW_Events::counted();
		$rows = array(
			array( 'occurred', 'neg', 'reductions', __( 'Already cut', 'ai-workwatch' ), __( 'By the date the cut took effect, or the announcement date if no other date is known.', 'ai-workwatch' ) ),
			array( 'planned', 'warn', 'planned', __( 'Announced, not yet carried out', 'ai-workwatch' ), __( 'By the date of the announcement. A cut moves to "Already cut" once it is confirmed to have happened.', 'ai-workwatch' ) ),
		);
		$list = self::last_months( (string) $s['today'] );
		$prev = $list[ count( $list ) - 2 ];
		$max  = 1;
		foreach ( $list as $m ) {
			$max = max( $max, $s['reductions_months'][ $m ] ?? 0, $s['planned_months'][ $m ] ?? 0 );
		}
		$h = '<div class="aiww-formal" id="aiww-formal" role="group" aria-label="' . esc_attr__( 'Documented AI-attributed job cuts', 'ai-workwatch' ) . '">';
		foreach ( $rows as $r ) {
			list( $k, $tone, $f, $label, $dated ) = $r;
			$h .= '<section class="aiww-cell ' . esc_attr( $tone ) . '"><h5>' . esc_html( $label ) . '</h5>'
				. '<p class="aiww-formal-n"><span class="aiww-num">' . esc_html( self::n( $s[ $f . '_total' ] ) ) . '</span> <span class="aiww-lbl">' . esc_html__( 'Australian jobs since tracking began', 'ai-workwatch' ) . '</span></p><dl>';
			foreach ( array(
				array( __( 'This month', 'ai-workwatch' ), $s[ $f . '_month' ] ),
				array( __( 'Last month', 'ai-workwatch' ), $s[ $f . '_months' ][ $prev ] ?? 0 ),
				array( __( 'This year', 'ai-workwatch' ), $s[ $f . '_year' ] ),
			) as $p ) {
				$h .= '<div><dt>' . esc_html( $p[0] ) . '</dt><dd>' . esc_html( self::n( $p[1] ) ) . '</dd></div>';
			}
			$h .= '</dl>' . self::month_bars( $s[ $f . '_months' ], $list, $max );
			if ( $ev[ $k ] ) {
				$h .= '<p class="aiww-formal-t">' . esc_html__( 'Made up of', 'ai-workwatch' ) . '</p><ul>';
				foreach ( array_slice( $ev[ $k ], 0, 6 ) as $e ) {
					$date = 'planned' === $k || ! $e['effective_date'] ? $e['announcement_date'] : $e['effective_date'];
					$h   .= '<li><a href="' . esc_url( AIWW_App::url( 'events', array( 'aiww_signal' => 'stated' ) ) . '#' . self::anchor( $e ) ) . '">' . esc_html( $e['organisation'] ) . '</a> <strong>' . esc_html( self::n( $e['au_jobs_min'] ) ) . '</strong> <time>' . esc_html( self::d( $date ) ) . '</time></li>';
				}
				$h .= '</ul>';
				if ( count( $ev[ $k ] ) > 6 ) {
					$h .= '<p class="aiww-formal-t"><a href="' . esc_url( AIWW_App::url( 'events', array( 'aiww_signal' => 'stated' ) ) ) . '">' . esc_html( sprintf( _n( 'and %s more event', 'and %s more events', count( $ev[ $k ] ) - 6, 'ai-workwatch' ), self::n( count( $ev[ $k ] ) - 6 ) ) ) . '</a></p>';
				}
			}
			$h .= '<p class="aiww-note">' . esc_html( $dated ) . '</p></section>';
		}
		return $h . '<section class="aiww-cell pos"><h5>' . esc_html__( 'AI-related jobs created', 'ai-workwatch' ) . '</h5><p class="aiww-formal-n"><span class="aiww-num">' . esc_html( self::n( $s['created_total'] ) ) . '</span> <span class="aiww-lbl">' . esc_html__( 'Australian jobs since tracking began', 'ai-workwatch' ) . '</span></p></section></div>';
	}

	/** The last twelve calendar months up to a date, oldest first, as '2026-11'. Pure. */
	public static function last_months( $today, $count = 12 ) {
		$n   = 12 * (int) substr( $today, 0, 4 ) + (int) substr( $today, 5, 2 ) - 1;
		$out = array();
		for ( $i = $n - $count + 1; $i <= $n; $i++ ) {
			$out[] = sprintf( '%04d-%02d', intdiv( $i, 12 ), $i % 12 + 1 );
		}
		return $out;
	}

	/** One bar a month, each with its number. $max is shared by both totals so their bars can be compared. */
	private static function month_bars( array $jobs, array $list, $max ) {
		$h = '<p class="aiww-formal-t">' . esc_html( sprintf( __( 'Month by month, %1$s to %2$s', 'ai-workwatch' ), self::period( $list[0] ), self::period( end( $list ) ) ) ) . '</p><ol class="aiww-months">';
		foreach ( $list as $m ) {
			$v    = (int) ( $jobs[ $m ] ?? 0 );
			$full = self::period( $m ) . ': ' . sprintf( _n( '%s job', '%s jobs', $v, 'ai-workwatch' ), self::n( $v ) );
			$h   .= '<li' . ( $v ? '' : ' class="is-zero"' ) . ' title="' . esc_attr( $full ) . '" aria-label="' . esc_attr( $full ) . '"><span class="aiww-m-bar" aria-hidden="true"><b>' . esc_html( self::n( $v ) ) . '</b>'
				. ( $v ? '<i style="height:' . esc_attr( round( 100 * $v / $max, 1 ) ) . '%"></i>' : '' ) . '</span><span class="aiww-m-l" aria-hidden="true">' . esc_html( substr( self::period( $m ), 0, 1 ) ) . '<span>' . esc_html( substr( self::period( $m ), 1, 2 ) ) . '</span></span></li>';
		}
		return $h . '</ol>';
	}

	/** The id of an event in the list, so a number can link to the case behind it. */
	private static function anchor( array $e ) {
		return 'ev-' . preg_replace( '/[^a-z0-9-]+/', '-', strtolower( preg_replace( '/^feed-/', '', (string) $e['event_key'] ) ) );
	}

	/**
	 * The outcome in plain words, next to the counts: what has happened,
	 * what is still to come and what was left out, so readers do not have
	 * to work it out from the numbers and the notes.
	 */
	private static function findings( array $s ) {
		$items = array();
		$ev    = (int) $s['reductions_events'];
		if ( (int) $s['reductions_total'] > 0 ) {
			$items[] = array( 'neg', sprintf(
				/* translators: 1 jobs, 2 events */
				_n( '%1$s Australian jobs have been cut where the employer itself named AI, in %2$s event.', '%1$s Australian jobs have been cut where the employer itself named AI, across %2$s events.', max( 1, $ev ), 'ai-workwatch' ),
				self::n( $s['reductions_total'] ), self::n( $ev )
			) );
		} else {
			$items[] = array( 'neg', __( 'No job cuts that the employer itself linked to AI have taken effect yet in the verified record.', 'ai-workwatch' ) );
		}
		if ( (int) $s['planned_total'] > 0 ) {
			$items[] = array( 'warn', sprintf( __( 'A further %s jobs have been announced but not yet carried out. They are followed up after six months.', 'ai-workwatch' ), self::n( $s['planned_total'] ) ) );
		}
		$left = AIWW_Signals::unconfirmed_rounds();
		if ( $left > 0 ) {
			$items[] = array( 'muted', sprintf(
				_n( 'In %s more round of cuts AI was raised, but the employer has not said it was a reason. It has its own level above and is not in the formal count.', 'In %s more rounds of cuts AI was raised, but the employer has not said it was a reason. They have their own levels above and are not in the formal count.', $left, 'ai-workwatch' ),
				self::n( $left )
			) );
		}
		$items[] = array( 'pos', (int) $s['created_total'] > 0
			? sprintf( __( '%s jobs have been created that employers link to AI.', 'ai-workwatch' ), self::n( $s['created_total'] ) )
			: __( 'No new jobs that employers link to AI have been documented with a number yet.', 'ai-workwatch' ) );
		$h = '<div class="aiww-findings"><h4>' . esc_html__( 'What this means', 'ai-workwatch' ) . '</h4><ul>';
		foreach ( $items as $i ) {
			$h .= '<li class="is-' . esc_attr( $i[0] ) . '">' . esc_html( $i[1] ) . '</li>';
		}
		return $h . '</ul></div>';
	}

	/**
	 * What employers say, in proportion: the share of all logged
	 * redundancy rounds where the employer itself linked the cuts to AI.
	 * Shown only once enough rounds are logged to mean something.
	 */
	private static function share_line( array $s ) {
		$sh = AIWW_Events::ai_share( $s );
		if ( null === $sh ) {
			$n = (int) ( $s['rounds_total'] ?? 0 );
			return '<p class="aiww-scale">' . esc_html( sprintf(
				__( 'Share of redundancy rounds that cite AI: not shown yet. The tracker logs every reported redundancy round, whatever its cause, and shows the share once %1$d rounds are verified (%2$d so far).', 'ai-workwatch' ),
				AIWW_Events::MIN_ROUNDS, $n
			) ) . '</p>';
		}
		return '<p class="aiww-scale">' . esc_html( sprintf(
			__( 'Of %1$s reported Australian redundancy rounds logged and verified, the employer itself linked %2$s to AI: %3$s%% (95%% interval %4$s%% to %5$s%%). In %6$s more, AI was raised but the employer did not give it as a reason.', 'ai-workwatch' ),
			self::n( $sh['n'] ), self::n( $sh['k'] ),
			number_format_i18n( 100 * $sh['ci'][0], 0 ), number_format_i18n( 100 * $sh['ci'][1], 0 ), number_format_i18n( 100 * $sh['ci'][2], 0 ),
			self::n( AIWW_Signals::unconfirmed_rounds() )
		) ) . '</p>';
	}

	/**
	 * Puts the counter beside official figures (employment, retrenchments),
	 * so readers can judge the scale. Figures come from data/context.json.
	 */
	private static function scale( array $s ) {
		$ctx = (array) get_option( 'aiww_context', array() );
		$out = array();
		$pct = static function ( $part, $whole ) {
			if ( $whole <= 0 ) {
				return '';
			}
			$p = 100 * $part / $whole;
			return $p > 0 && $p < 0.01 ? '<0.01%' : number_format_i18n( $p, 2 ) . '%';
		};
		if ( ! empty( $ctx['employed'] ) ) {
			$e     = $ctx['employed'];
			$out[] = sprintf(
				/* translators: 1 number employed, 2 period, 3 source link, 4 share */
				__( '%1$s people were employed in Australia (%2$s, %3$s). The documented cuts since tracking began equal %4$s of that.', 'ai-workwatch' ),
				esc_html( self::n( $e['value'] ) ), esc_html( $e['period'] ),
				'<a href="' . esc_url( $e['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $e['source'] ) . '</a>',
				esc_html( $pct( $s['reductions_total'], $e['value'] ) )
			);
		}
		if ( ! empty( $ctx['retrenched_year'] ) ) {
			$r     = $ctx['retrenched_year'];
			$out[] = sprintf(
				__( 'For comparison, %1$s people were retrenched from a job in Australia for any reason over %2$s (%3$s).', 'ai-workwatch' ),
				esc_html( self::n( $r['value'] ) ), esc_html( $r['period'] ),
				'<a href="' . esc_url( $r['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $r['source'] ) . '</a>'
			);
		}
		return $out ? '<p class="aiww-scale">' . implode( ' ', $out ) . '</p>' : '';
	}

	public static function events( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'limit' => 10, 'category' => '', 'scope' => '', 'ai_only' => 0, 'signal' => '' ), $atts );
		$sig  = in_array( $a['signal'], AIWW_Signals::GRADES, true ) ? $a['signal'] : '';
		$lim  = min( 100, max( 1, (int) $a['limit'] ) );
		$rows = AIWW_Events::query( array(
			'status'   => 'verified',
			'limit'    => $sig ? 5000 : ( $a['ai_only'] ? 100 : $lim ),
			'category' => array_key_exists( $a['category'], AIWW_Events::CATEGORIES ) ? $a['category'] : '',
			'scope'    => in_array( $a['scope'], AIWW_Events::SCOPES, true ) ? $a['scope'] : '',
		) );
		if ( $a['ai_only'] ) {
			$rows = array_slice( array_values( array_filter( $rows, static function ( $e ) {
				return ! in_array( $e['category'], array( 'reductions_not_ai', 'unrelated' ), true );
			} ) ), 0, $lim );
		}
		if ( $sig ) {
			$rows = array_slice( array_values( array_filter( $rows, static function ( $e ) use ( $sig ) {
				return $sig === AIWW_Signals::of( $e )['grade'];
			} ) ), 0, $lim );
		}
		$h = $a['wrap'] ? self::open() : '';
		if ( ! $rows ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No verified events have been recorded yet.', 'ai-workwatch' ) . '</p>' . ( $a['wrap'] ? '</div>' : '' );
		}
		$h .= '<ul class="aiww-events">';
		foreach ( $rows as $e ) {
			$num     = self::jobs_label( $e );
			$known   = __( 'Number not reported', 'ai-workwatch' ) !== $num;
			$is_cut  = in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true );
			$bucket  = AIWW_Events::bucket( $e );
			$title   = (string) $e['title'];
			$link    = AIWW_Signals::of( $e );
			$org     = (string) $e['organisation'];
			$flag    = $bucket ? '<span class="aiww-flag is-counted' . ( 'planned' === $bucket ? ' is-plan' : '' ) . '"><a href="' . esc_url( AIWW_App::url() . '#aiww-formal' ) . '">' . esc_html( 'planned' === $bucket ? __( 'Counted as announced', 'ai-workwatch' ) : __( 'Counted as already cut', 'ai-workwatch' ) ) . '</a></span>'
				: ( $is_cut ? '<span class="aiww-flag">' . esc_html__( 'Not counted', 'ai-workwatch' ) . '</span>' : '' );
			$h      .= '<li id="' . esc_attr( self::anchor( $e ) ) . '" class="aiww-event cat-' . esc_attr( $e['category'] ) . ( $bucket ? ' is-counted' : '' ) . '">'
				. '<div class="aiww-meta"><span class="aiww-tag">' . esc_html( AIWW_Events::CATEGORIES[ $e['category'] ] ?? $e['category'] ) . '</span> '
				. '<time>' . esc_html( self::d( $e['effective_date'] ? $e['effective_date'] : $e['announcement_date'] ) ) . '</time>'
				. ( $e['scope'] ? ' · ' . esc_html( AIWW_Events::SCOPE_LABELS[ $e['scope'] ] ?? $e['scope'] ) : '' ) . '</div>'
				. '<div class="aiww-ev-org">' . esc_html( $org ) . '</div>'
				. '<div class="aiww-ev-title">' . esc_html( $title ) . '</div>'
				. '<div class="aiww-ev-chips"><span class="aiww-ev-num' . ( $known ? '' : ' is-unknown' ) . '">' . esc_html( $num ) . '</span>'
				. '<span>' . esc_html( 'occurred' === $e['change_status'] ? __( 'Occurred', 'ai-workwatch' ) : __( 'Planned', 'ai-workwatch' ) ) . '</span>'
				. ( 'none' === $link['grade'] ? '<span>' . esc_html( AIWW_Events::ATTRIBUTION[ $e['attribution'] ] ?? $e['attribution'] ) . '</span>' : AIWW_Signals::chip( $link ) ) . $flag . '</div>'
				. AIWW_Signals::detail( $link )
				. ( $e['other_reasons'] ? '<div class="aiww-facts">' . esc_html( sprintf( __( 'Other reasons given: %s', 'ai-workwatch' ), $e['other_reasons'] ) ) . '</div>' : '' )
				. ( 'planned' === $e['change_status'] && $e['followup_outcome'] ? '<div class="aiww-facts">' . esc_html( sprintf( __( 'Follow-up: %s', 'ai-workwatch' ), AIWW_Events::FOLLOWUP[ $e['followup_outcome'] ] ?? '' ) ) . '</div>' : '' )
				. ( $e['source_url'] ? '<a class="aiww-src" href="' . esc_url( $e['source_url'] ) . '" rel="nofollow noopener" target="_blank">' . esc_html( $e['source_name'] ? $e['source_name'] : __( 'Source', 'ai-workwatch' ) ) . '</a>' : '' )
				. '</li>';
		}
		return $h . '</ul>' . ( $a['wrap'] ? '</div>' : '' );
	}

	public static function occupations( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$data = get_option( 'aiww_occupations' );
		$h    = $a['wrap'] ? self::open() : '';
		if ( empty( $data['occupations'] ) ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'Occupation data has not been imported yet.', 'ai-workwatch' ) . '</p>' . ( $a['wrap'] ? '</div>' : '' );
		}
		$has_emp = false;
		foreach ( $data['occupations'] as $o ) {
			if ( null !== $o['employment'] && '' !== (string) $o['employment'] ) {
				$has_emp = true;
				break;
			}
		}
		$h .= '<div class="aiww-tablectl"><input type="search" class="aiww-search" data-aiww-filter placeholder="' . esc_attr__( 'Search occupations, aliases or groups…', 'ai-workwatch' ) . '" aria-label="' . esc_attr__( 'Search occupations', 'ai-workwatch' ) . '">'
			. '<span class="aiww-legend-x"><i class="aiww-lvl is-high"></i>' . esc_html__( 'High', 'ai-workwatch' ) . ' <i class="aiww-lvl is-medium"></i>' . esc_html__( 'Medium', 'ai-workwatch' ) . ' <i class="aiww-lvl is-low"></i>' . esc_html__( 'Low', 'ai-workwatch' ) . '</span></div>';
		$h .= '<p class="aiww-note aiww-count" aria-live="polite" data-aiww-count></p>';
		$h .= '<div class="aiww-scroll"><table class="aiww-table aiww-occ" data-aiww-table data-page="25"><thead><tr>'
			. '<th scope="col" aria-sort="none"><button type="button" data-sort="text">' . esc_html__( 'Occupation', 'ai-workwatch' ) . '</button></th>'
			. ( $has_emp ? '<th scope="col" class="num" aria-sort="none"><button type="button" data-sort="num">' . esc_html__( 'Employed', 'ai-workwatch' ) . '</button></th>' : '' )
			. '<th scope="col" aria-sort="descending"><button type="button" data-sort="num">' . esc_html__( 'Automation exposure', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col" aria-sort="none"><button type="button" data-sort="num">' . esc_html__( 'Augmentation exposure', 'ai-workwatch' ) . '</button></th>'
			. '</tr></thead><tbody>';
		$rows = $data['occupations'];
		usort( $rows, static function ( $x, $y ) {
			return (float) $y['automation_exposure'] <=> (float) $x['automation_exposure'] ?: strcmp( $x['name'], $y['name'] );
		} );
		foreach ( $rows as $o ) {
			$h .= '<tr data-s="' . esc_attr( strtolower( $o['name'] . ' ' . $o['aliases'] . ' ' . $o['group'] . ' ' . $o['code'] ) ) . '">'
				. '<td data-v="' . esc_attr( $o['name'] ) . '"><span class="aiww-occ-name">' . esc_html( $o['name'] ) . '</span><small class="aiww-occ-sub">' . esc_html( trim( ( $o['group'] ? $o['group'] . ' · ' : '' ) . trim( $o['classification'] . ' ' . $o['code'] ) ) ) . '</small></td>'
				. ( $has_emp ? '<td class="num" data-v="' . esc_attr( null === $o['employment'] ? -1 : (int) $o['employment'] ) . '">' . ( null === $o['employment'] || '' === (string) $o['employment'] ? '<span class="aiww-na">' . esc_html__( 'n/a', 'ai-workwatch' ) . '</span>' : esc_html( self::n( $o['employment'] ) ) . ' <small>' . esc_html( $o['employment_period'] ) . '</small>' ) . '</td>' : '' )
				. self::exposure_cell( $o['automation_exposure'] ) . self::exposure_cell( $o['augmentation_exposure'] ) . '</tr>';
		}
		$h .= '</tbody></table></div>';
		$h .= '<p class="aiww-more"><button type="button" class="aiww-btn" data-aiww-more hidden>' . esc_html__( 'Show more', 'ai-workwatch' ) . '</button></p>';
		$h .= '<p class="aiww-note">' . esc_html__( 'Exposure measures indicate potential change to the tasks in an occupation. They are not the probability that workers will lose their jobs.', 'ai-workwatch' ) . ' '
			. ( $data['source_url'] ? '<a href="' . esc_url( $data['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $data['source'] ? $data['source'] : __( 'Source', 'ai-workwatch' ) ) . '</a>' : esc_html( $data['source'] ) )
			. ( $data['updated'] ? ' · ' . esc_html( $data['updated'] ) : '' ) . '</p>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}

	/** One exposure score as a small meter with its level, e.g. "0.81 (High)". */
	private static function exposure_cell( $raw ) {
		$raw = (string) $raw;
		if ( '' === $raw || ! preg_match( '/^\s*([0-9.]+)\s*(?:\((\w+)\))?/', $raw, $m ) ) {
			return '<td data-v="-1"><span class="aiww-na">—</span></td>';
		}
		$v   = (float) $m[1];
		$lvl = strtolower( $m[2] ?? '' );
		$lvl = in_array( $lvl, array( 'high', 'medium', 'low' ), true ) ? $lvl : ( $v >= 0.7 ? 'high' : ( $v >= 0.4 ? 'medium' : 'low' ) );
		return '<td data-v="' . esc_attr( $v ) . '"><span class="aiww-expo is-' . esc_attr( $lvl ) . '"><span class="aiww-expo-bar"><i style="width:' . esc_attr( round( min( 1, $v ) * 100 ) ) . '%"></i></span><span class="aiww-expo-v">' . esc_html( number_format_i18n( $v, 2 ) ) . '</span><span class="aiww-expo-l">' . esc_html( ucfirst( $lvl ) ) . '</span></span></td>';
	}

	public static function briefing( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'count' => 1 ), $atts );
		$list = array_slice( (array) get_option( 'aiww_briefings', array() ), 0, max( 1, (int) $a['count'] ) );
		$h    = $a['wrap'] ? self::open() : '';
		if ( ! $list ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No briefing has been published yet.', 'ai-workwatch' ) . '</p>' . ( $a['wrap'] ? '</div>' : '' );
		}
		foreach ( $list as $b ) {
			$h .= '<article class="aiww-brief"><time>' . esc_html( self::d( $b['date'] ) ) . '</time>' . ( $b['title'] ? '<h4>' . esc_html( $b['title'] ) . '</h4>' : '' ) . wp_kses_post( wpautop( $b['body'] ) );
			if ( $b['sources'] ) {
				$h .= '<p class="aiww-note">' . esc_html__( 'Sources:', 'ai-workwatch' );
				foreach ( $b['sources'] as $i => $u ) {
					$h .= ' <a href="' . esc_url( $u ) . '" target="_blank" rel="nofollow noopener">[' . ( $i + 1 ) . ']</a>';
				}
				$h .= '</p>';
			}
			$h .= '</article>';
		}
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}

	/** Official series as a server-rendered SVG line chart with axes, the latest value and the change over a year. */
	public static function stats( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'label' => '' ), $atts );
		$rows = array_reverse( AIWW_ABS::latest( $a['label'], 36 ) );
		$h    = $a['wrap'] ? self::open() : '';
		$h   .= '<section class="aiww-stat"><h3>' . esc_html( $a['label'] ) . '</h3>';
		if ( count( $rows ) < 2 ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No official data has been imported for this series yet.', 'ai-workwatch' ) . '</p></section>' . ( $a['wrap'] ? '</div>' : '' );
		}
		$vals = array_map( 'floatval', wp_list_pluck( $rows, 'value' ) );
		$last = end( $rows );
		$unit = (string) $last['unit'];
		$pct  = '%' === trim( $unit );
		$dp   = abs( max( $vals ) ) >= 1000 ? 0 : 1;
		$fmt  = static function ( $v ) use ( $dp ) {
			return number_format_i18n( $v, $dp );
		};

		// A tidy axis: round the range out to a step of 1, 2 or 5 times a power of ten.
		$min  = min( $vals );
		$max  = max( $vals );
		$span = $max - $min ? $max - $min : max( 1, abs( $max ) * 0.1 );
		$raw  = $span / 3;
		$pow  = pow( 10, floor( log10( $raw ) ) );
		$step = $pow * ( $raw / $pow > 5 ? 10 : ( $raw / $pow > 2 ? 5 : ( $raw / $pow > 1 ? 2 : 1 ) ) );
		$lo   = floor( $min / $step ) * $step;
		$hi   = ceil( $max / $step ) * $step;
		if ( $hi <= $lo ) {
			$hi = $lo + $step;
		}
		$w = 600;
		$ht = 220;
		$pl = 74;
		$pr = 14;
		$pt = 12;
		$pb = 34;
		$n  = count( $vals );
		$x  = static function ( $i ) use ( $n, $w, $pl, $pr ) {
			return round( $pl + $i * ( $w - $pl - $pr ) / ( $n - 1 ), 1 );
		};
		$y  = static function ( $v ) use ( $lo, $hi, $ht, $pt, $pb ) {
			return round( $pt + ( $hi - $v ) / ( $hi - $lo ) * ( $ht - $pt - $pb ), 1 );
		};
		$pts = array();
		foreach ( $vals as $i => $v ) {
			$pts[] = $x( $i ) . ',' . $y( $v );
		}
		$svg = '<svg class="aiww-chart" viewBox="0 0 ' . $w . ' ' . $ht . '" role="img" aria-label="' . esc_attr( sprintf( __( '%1$s from %2$s to %3$s. Latest %4$s %5$s.', 'ai-workwatch' ), $a['label'], $rows[0]['period'], $last['period'], $fmt( (float) $last['value'] ), $unit ) ) . '">';
		for ( $t = $lo; $t <= $hi + $step / 2; $t += $step ) {
			$svg .= '<line class="aiww-grid-l" x1="' . $pl . '" x2="' . ( $w - $pr ) . '" y1="' . $y( $t ) . '" y2="' . $y( $t ) . '"/><text class="aiww-axis" x="' . ( $pl - 8 ) . '" y="' . ( $y( $t ) + 4 ) . '" text-anchor="end">' . esc_html( number_format_i18n( $t, $step < 1 ? 1 : 0 ) ) . '</text>';
		}
		$svg .= '<polygon class="aiww-area" points="' . esc_attr( $x( 0 ) . ',' . ( $ht - $pb ) . ' ' . implode( ' ', $pts ) . ' ' . $x( $n - 1 ) . ',' . ( $ht - $pb ) ) . '"/>';
		$svg .= '<polyline class="aiww-line" points="' . esc_attr( implode( ' ', $pts ) ) . '"/>';
		$svg .= '<circle class="aiww-dot" cx="' . $x( $n - 1 ) . '" cy="' . $y( end( $vals ) ) . '" r="4.5"/>';
		$mid  = (int) floor( ( $n - 1 ) / 2 );
		foreach ( array( 0 => 'start', $mid => 'middle', $n - 1 => 'end' ) as $i => $anchor ) {
			$svg .= '<text class="aiww-axis" x="' . $x( $i ) . '" y="' . ( $ht - 8 ) . '" text-anchor="' . $anchor . '">' . esc_html( self::period( $rows[ $i ]['period'] ) ) . '</text>';
		}
		$svg .= '</svg>';

		// Change over a year: the same month or quarter a year earlier.
		$change = '';
		$prev   = self::year_before( (string) $last['period'] );
		foreach ( $rows as $r ) {
			if ( $prev && $r['period'] === $prev ) {
				$d      = (float) $last['value'] - (float) $r['value'];
				$dir    = $d > 0 ? 'up' : ( $d < 0 ? 'down' : '' );
				$amount = $pct ? sprintf( __( '%s pts', 'ai-workwatch' ), number_format_i18n( abs( $d ), 1 ) ) : $fmt( abs( $d ) ) . ' ' . $unit;
				$change = '<span class="aiww-delta' . ( $dir ? ' is-' . $dir : '' ) . '">' . ( $dir ? AIWW_Icons::svg( $dir ) : '' ) . esc_html( ( $dir ? $amount : __( 'No change', 'ai-workwatch' ) ) . ' ' . sprintf( __( 'on %s', 'ai-workwatch' ), self::period( $prev ) ) ) . '</span>';
				break;
			}
		}
		$h .= '<p class="aiww-latest"><span class="aiww-num">' . esc_html( $fmt( (float) $last['value'] ) ) . '</span> <span class="aiww-unit">' . esc_html( $unit ) . '</span> <small>' . esc_html( self::period( $last['period'] ) ) . '</small>' . $change . '</p>';
		$h .= $svg;
		$h .= '<details class="aiww-figs"><summary>' . AIWW_Icons::svg( 'table' ) . esc_html__( 'Show the figures', 'ai-workwatch' ) . '</summary><div class="aiww-scroll"><table class="aiww-table"><thead><tr><th scope="col">' . esc_html__( 'Period', 'ai-workwatch' ) . '</th><th scope="col" class="num">' . esc_html( $unit ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( array_reverse( $rows ), 0, 12 ) as $r ) {
			$h .= '<tr><td>' . esc_html( self::period( $r['period'] ) ) . '</td><td class="num">' . esc_html( $fmt( (float) $r['value'] ) ) . '</td></tr>';
		}
		$h .= '</tbody></table></div></details>';
		$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Source: Australian Bureau of Statistics. Imported %s.', 'ai-workwatch' ), get_date_from_gmt( $last['imported_at'], 'j M Y' ) ) ) . ' <a href="' . esc_url( $last['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Data query', 'ai-workwatch' ) . '</a></p>';
		return $h . '</section>' . ( $a['wrap'] ? '</div>' : '' );
	}

	/** "2026-11" as "Nov 2026", "2026-Q3" as "Sep qtr 2026"; anything else as given. */
	public static function period( $p ) {
		if ( preg_match( '/^(\d{4})-(\d{2})$/', $p, $m ) ) {
			return date_i18n( 'M Y', gmmktime( 0, 0, 0, (int) $m[2], 1, (int) $m[1] ) );
		}
		if ( preg_match( '/^(\d{4})-Q([1-4])$/', $p, $m ) ) {
			return sprintf( __( '%1$s qtr %2$s', 'ai-workwatch' ), date_i18n( 'M', gmmktime( 0, 0, 0, 3 * (int) $m[2], 1, 2000 ) ), $m[1] );
		}
		return $p;
	}

	/** The same month or quarter one year earlier, or '' if the period is not monthly or quarterly. */
	public static function year_before( $p ) {
		if ( preg_match( '/^(\d{4})-(\d{2}|Q[1-4])$/', $p, $m ) ) {
			return ( (int) $m[1] - 1 ) . '-' . $m[2];
		}
		return '';
	}

	/** "What the research says": published studies from data/research.json. */
	public static function research( $atts = array() ) {
		$a     = shortcode_atts( array( 'wrap' => 1, 'limit' => 20, 'type' => '' ), $atts );
		$data  = get_option( 'aiww_research' );
		$h     = $a['wrap'] ? self::open() : '';
		$types = array(
			'causal'      => __( 'Comparison-group study', 'ai-workwatch' ),
			'descriptive' => __( 'Monitoring report', 'ai-workwatch' ),
			'scenario'    => __( 'Scenario modelling', 'ai-workwatch' ),
			'exposure'    => __( 'Exposure measure', 'ai-workwatch' ),
			'adoption'    => __( 'AI use data', 'ai-workwatch' ),
			'attribution' => __( 'Layoff announcements', 'ai-workwatch' ),
			'foresight'   => __( 'Leader interviews and foresight', 'ai-workwatch' ),
		);
		$evid  = array(
			'peer_reviewed' => __( 'Peer-reviewed', 'ai-workwatch' ),
			'working_paper' => __( 'Working paper, not yet peer-reviewed', 'ai-workwatch' ),
			'report'        => __( 'Report', 'ai-workwatch' ),
			'news'          => __( 'News report', 'ai-workwatch' ),
		);
		$h .= '<section class="aiww-research"><h3>' . esc_html__( 'What the research says', 'ai-workwatch' ) . '</h3>';
		if ( empty( $data['studies'] ) ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'The research summary has not been loaded yet.', 'ai-workwatch' ) . '</p></section>' . ( $a['wrap'] ? '</div>' : '' );
		}
		if ( $data['intro'] ) {
			$h .= '<p>' . esc_html( $data['intro'] ) . '</p>';
		}
		$list = $data['studies'];
		if ( $a['type'] && isset( $types[ $a['type'] ] ) ) {
			$list = array_values( array_filter( $list, static function ( $r ) use ( $a ) {
				return $r['type'] === $a['type'];
			} ) );
		}
		$h .= '<div class="aiww-studies">';
		foreach ( array_slice( $list, 0, max( 1, (int) $a['limit'] ) ) as $r ) {
			$h .= '<article class="aiww-study type-' . esc_attr( $r['type'] ) . '">'
				. '<div class="aiww-meta"><span class="aiww-tag">' . esc_html( $types[ $r['type'] ] ?? $r['type'] ) . '</span> '
				. ( ! empty( $r['evidence'] ) && isset( $evid[ $r['evidence'] ] ) ? '<span class="aiww-tag aiww-evid aiww-evid-' . esc_attr( str_replace( '_', '-', $r['evidence'] ) ) . '">' . esc_html( $evid[ $r['evidence'] ] ) . '</span> ' : '' ) . esc_html( trim( $r['country'] . ' · ' . $r['published'], ' ·' ) ) . '</div>'
				. '<h4><a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $r['title'] ) . '</a></h4>'
				. ( $r['authors'] ? '<p class="aiww-facts">' . esc_html( $r['authors'] ) . '</p>' : '' )
				. '<p>' . esc_html( $r['finding'] ) . '</p>'
				. ( $r['method'] || $r['data'] ? '<p class="aiww-facts"><strong>' . esc_html__( 'How:', 'ai-workwatch' ) . '</strong> ' . esc_html( trim( $r['data'] . ( $r['data'] && $r['method'] ? '; ' : '' ) . $r['method'] ) ) . '</p>' : '' )
				. ( $r['limitations'] ? '<p class="aiww-facts"><strong>' . esc_html__( 'Limits:', 'ai-workwatch' ) . '</strong> ' . esc_html( $r['limitations'] ) . '</p>' : '' )
				. ( ! empty( $r['compare'] ) ? '<p class="aiww-facts aiww-compare"><strong>' . esc_html__( 'How this compares with our data:', 'ai-workwatch' ) . '</strong> ' . esc_html( $r['compare'] ) . '</p>' : '' )
				. '</article>';
		}
		$h .= '</div>';
		if ( $data['updated'] ) {
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Research summary updated %s. Findings are summarised from each study as published, with AI assistance; follow the links for the full papers.', 'ai-workwatch' ), $data['updated'] ) ) . '</p>';
		}
		$h .= '<p class="aiww-note"><a href="' . esc_url( 'https://github.com/' . ( class_exists( 'AIWW_Settings' ) ? AIWW_Settings::get( 'github_repo' ) : 'chrisgribbs/ai_job_tracker' ) . '/blob/main/docs/LITERATURE-REVIEW.md' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Our review of 34 papers, and how it changed our method', 'ai-workwatch' ) . '</a></p>';
		return $h . '</section>' . ( $a['wrap'] ? '</div>' : '' );
	}

	/**
	 * Methodology, set out under the seven dimensions of the ABS Data
	 * Quality Framework, with live reliability figures.
	 */
	public static function methodology( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'open' => 0 ), $atts );
		$h    = $a['wrap'] ? self::open() : '';
		$repo = 'https://github.com/' . AIWW_Settings::get( 'github_repo' ) . '/blob/main/docs/';
		$li   = static function ( $t ) {
			return '<li>' . esc_html( $t ) . '</li>';
		};
		$sec  = static function ( $title, array $items ) use ( $li ) {
			return '<h4>' . esc_html( $title ) . '</h4><ul>' . implode( '', array_map( $li, $items ) ) . '</ul>';
		};
		$h .= '<details class="aiww-method"' . ( $a['open'] ? ' open' : '' ) . '><summary>' . esc_html__( 'Methodology, quality and limitations', 'ai-workwatch' ) . '</summary>';
		$h .= '<p>' . esc_html( sprintf( __( 'Method version %s. This page follows the seven dimensions of the Australian Bureau of Statistics Data Quality Framework.', 'ai-workwatch' ), AIWW_METHOD_VERSION ) ) . '</p>';

		$h .= $sec( __( 'How AI is used in this research', 'ai-workwatch' ), self::ai_use_items() );

		$h .= $sec( __( 'This research does not stand still', 'ai-workwatch' ), self::living_items() );
		$h .= self::indicators_section();

		$h .= $sec( __( '1. What is measured (relevance)', 'ai-workwatch' ), array(
			__( 'The counter records Australian job cuts that the employer itself has linked to AI, as documented in verified public reports. It measures what employers say, not what caused the cuts: companies can blame AI for cuts made for other reasons, and researchers call this "AI washing".', 'ai-workwatch' ),
			__( 'Beside the counter, every round of cuts that raises AI is graded by who made the link: stated by the employer, reported by others, possible, or disputed by the employer. The weaker grades are signals to watch. They are never added to the counter or used in the tests.', 'ai-workwatch' ),
			AIWW_Signals::washing_definition() . ' ' . __( 'The tracker lists warning signs that readers can check. It cannot see an employer\'s motives, so it never says that an employer is AI washing.', 'ai-workwatch' ),
			AIWW_Signals::unstated_definition() . ' ' . __( 'If this happens often, the formal count is too low. The weaker levels are where it could show. Our searches found no Australian study that measures how often employers overstate or leave out AI.', 'ai-workwatch' ),
			__( 'Stories about AI agents acting on their own raise real questions about safety. This research asks a different question: what are Australian employers doing with AI, and what is happening to jobs? A dramatic failure does not show that jobs are being lost, and a lack of job losses does not show that AI is safe.', 'ai-workwatch' ),
			__( 'It is not an estimate of all jobs lost to AI. Research that measures AI\'s effect on employment compares occupations more and less exposed to AI over time; see "What the research says".', 'ai-workwatch' ),
			__( 'Exposure scores rate how strongly AI could affect an occupation\'s tasks. They are not a share of tasks or working hours, or the probability that workers will lose their jobs.', 'ai-workwatch' ),
			__( 'Online job advertisement data (such as the Internet Vacancy Index) measures recruitment demand, not job losses.', 'ai-workwatch' ),
			__( 'Worry about AI and jobs runs well ahead of measured losses. The University of Sydney\'s 2027 Skills Horizon found media talk of layoffs up 129% from 2021 to mid-2026, and cites a Stanford survey in which 73% of AI experts but 23% of the public expect AI to help jobs. That gap is one reason this tracker counts only what employers themselves say and checks it against official statistics.', 'ai-workwatch' ),
		) );
		$h .= $sec( __( '2. Counting rules (accuracy)', 'ai-workwatch' ), array(
			__( 'An event is counted only if an editor has verified it against the source, the employer states that AI is the reason or one of the reasons, and a number of Australian jobs is reported. Links made only by journalists or analysts are shown separately and never added in.', 'ai-workwatch' ),
			__( 'Where a range is reported, the lower figure is used. Global figures are never shared out to Australia.', 'ai-workwatch' ),
			__( 'Cuts that have happened and cuts only announced are counted separately. Announced cuts are checked again after six months, and reversed cuts are removed from the planned total.', 'ai-workwatch' ),
			__( 'Unknown numbers stay unknown. They are never estimated, by people or by AI.', 'ai-workwatch' ),
			__( 'Each real-world event is recorded once, however many outlets report it. Revisions are kept and never overwrite history.', 'ai-workwatch' ),
		) );
		$h .= self::reliability_section();
		$h .= $sec( __( '4. Coverage and bias', 'ai-workwatch' ), array(
			__( 'Events found through the news are a biased sample: large and listed companies are reported far more than small businesses, the public sector or contractors. The counter is therefore a lower bound of documented cases.', 'ai-workwatch' ),
			__( 'Many of our records come from news reports. When AI is in the headlines, reporters may be quicker to connect job cuts with it, and employers may be quicker to give it as a reason. We record who made the link and what the employer said, and we show weaker links separately. We have not yet measured how large this effect is.', 'ai-workwatch' ),
			__( 'If more sources are monitored, the count rises without any change in the world. Comparisons between periods are only meaningful on the fixed source panel figure, when one is shown.', 'ai-workwatch' ),
		) );
		$h .= self::recall_section();
		$h .= $sec( __( '5. Timeliness', 'ai-workwatch' ), array(
			__( 'News sources are checked several times a day. Official statistics follow their own release schedules and are never treated as daily data.', 'ai-workwatch' ),
			__( 'Events are dated by when the change took effect, or else when it was announced, not when we found the report. A newly found report of an old event does not appear as a new cut this month.', 'ai-workwatch' ),
		) );
		$h .= $sec( __( '6. Coherence with official statistics', 'ai-workwatch' ), array(
			__( 'Occupation data follow the ABS classifications. From September 2026 the ABS Labour Force survey codes occupations to OSCA, while the AI exposure scores and job advertisement series use ANZSCO. Mappings between them use official ABS correspondences, and occupations that split or merge between the two are flagged.', 'ai-workwatch' ),
			__( 'The 2026 modernisation of the Labour Force survey may cause small breaks in occupation series. Monthly occupation data are not seasonally adjusted, so compare the same month across years.', 'ai-workwatch' ),
		) );
		$h .= '<h4>' . esc_html__( '7. Interpretability and access', 'ai-workwatch' ) . '</h4><ul>'
			. '<li>' . esc_html__( 'Every event links to its source. The full coding rules are published in the codebook, and every daily counter value is kept so any figure shown here can be reproduced.', 'ai-workwatch' )
			. ' <a href="' . esc_url( $repo . 'CODEBOOK.md' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Codebook', 'ai-workwatch' ) . '</a> · '
			. '<a href="' . esc_url( $repo . 'METHODOLOGY.md' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Full methodology and change log', 'ai-workwatch' ) . '</a> · '
			. '<a href="' . esc_url( rest_url( 'aiww/v1/counter-history' ) ) . '">' . esc_html__( 'Counter history (JSON)', 'ai-workwatch' ) . '</a> · '
			. '<a href="' . esc_url( add_query_arg( 'format', 'csv', rest_url( 'aiww/v1/events' ) ) ) . '">' . esc_html__( 'Verified events (CSV, CC BY 4.0)', 'ai-workwatch' ) . '</a> · '
			. '<a href="' . esc_url( rest_url( 'aiww/v1/events' ) ) . '">' . esc_html__( 'JSON', 'ai-workwatch' ) . '</a></li>'
			. '<li>' . esc_html__( 'AI helps find and draft events, but never publishes on its own and never supplies a number that is not in the source text. Calculations are done in the database, not by AI.', 'ai-workwatch' ) . '</li>'
			. '</ul>';
		$h .= $sec( __( '8. Testing whether AI is affecting jobs (research plan)', 'ai-workwatch' ), array(
			__( 'The historical data are the ABS employment and hours figures for each occupation from 2014 to February 2026 (the last release at this level of detail) and, where loaded, Jobs and Skills Australia job ads by occupation. The principal researcher is prompted when a newer release is due.', 'ai-workwatch' ),
			__( 'Step one identifies trends in historical official data: each occupation\'s employment, hours and job ads are compared, month for month, with their own 2014 to 2019 path, and WorkWatch AI checks whether occupations more exposed to AI have moved differently since 2022, the year ChatGPT was released (on 30 November 2022). This is computed in code and is descriptive only.', 'ai-workwatch' ),
			__( 'Step two is the main test. The outcome data are public and step one has already described them, so the pre-registration cannot be blind to the data; instead it fixes the model, the hypotheses and the verdict rules before the test is run: a difference-in-differences and event-study comparison of more and less exposed occupations, with occupation and period fixed effects, each occupation\'s own pre-2020 trend, business-cycle controls and 95% confidence intervals. Robustness checks use synthetic difference-in-differences, bounds for broken pre-trends, a second exposure index, and controls for work from home, education and gender.', 'ai-workwatch' ),
			__( 'Each hypothesis has a smallest effect worth detecting and fixed rules for what counts as supported, rejected or inconclusive. A placebo test, which runs the same model as if AI had arrived in late 2018, must show nothing, or the other results are not treated as credible. All results are published, including null and inconclusive ones.', 'ai-workwatch' ),
			__( 'Forecasts of official series are always ranges (80% and 95%), never single numbers, and their past accuracy is checked and shown. The tracker does not forecast a number of jobs lost to AI: no such effect has been identified, and exposure is not the same as use.', 'ai-workwatch' ),
		) );
		$h .= AIWW_App::MODEL_PANEL_PUBLIC ? $sec( __( '9. AI model comparison and review', 'ai-workwatch' ), array(
			__( 'The same hypotheses and forecast questions are put to five AI models through OpenRouter: DeepSeek, Claude, ChatGPT, Qwen and Mistral. Each receives the same instructions and the same data, answers once without seeing the others, and is published under its exact model name and date with a fingerprint of the data it saw.', 'ai-workwatch' ),
			__( 'Each model gives the result it expects for each hypothesis with a probability, an 80% range for each forecast, a description of the trends it sees, and a review of the method and of the outcomes so far. The spread between models is shown.', 'ai-workwatch' ),
			__( 'These are model judgements, not statistical results. They are never used to calculate any figure or chart on this site. When real results arrive, each model is scored in code (Brier score for hypotheses, hit rate and interval score for forecasts) against the statistical baseline.', 'ai-workwatch' ),
			__( 'The answers are then synthesised in code, not by a model. The consensus is the median answer, so one extreme model cannot move it. Each model also tags its reasons from a fixed list, so where models differ the page shows which models disagree, on what, and the reasons each side gives. A consensus is called robust only when at least four models answered, they do not split, and leaving out any one model does not change the conclusion.', 'ai-workwatch' ),
			__( 'The models share much of their training data, so agreement between them is weak evidence. Providers update models under the same name, so answers are tied to the date they were given.', 'ai-workwatch' ),
		) ) : $sec( __( '9. AI model comparison (paused)', 'ai-workwatch' ), array(
			__( 'A comparison of what five AI models expect for each hypothesis is built but not shown. It will be published once the formal tests have results the models can be scored against; until then their agreement says little, because the models share much of their training data.', 'ai-workwatch' ),
		) );
		$h .= '</details>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}

	/** Why and how the research keeps changing. */
	public static function living_items() {
		return array(
			__( 'AI changes faster than official statistics can follow, so every result here is a reading at a date, not a final answer. Each one says what period its data cover.', 'ai-workwatch' ),
			__( 'Most data on jobs lag. Employment, unemployment and published studies show what has already happened, often months or years later. So we also follow measures that may move first.', 'ai-workwatch' ),
			__( 'Each month, new job ads are loaded. Each quarter, we check new official releases, new peer-reviewed studies, what other trackers found that we missed, and whether the list of measures below still makes sense.', 'ai-workwatch' ),
			__( 'A new test has its rules fixed and published before it is run. When results change, the earlier ones stay on the record beside the new ones.', 'ai-workwatch' ),
		);
	}

	/** Measures that may move first, and those that show what has happened. */
	public static function indicators_section() {
		$rows = array(
			array( __( 'Job ads by occupation', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'Monthly', 'ai-workwatch' ), __( 'In use. Tested on our own data: ads do move ahead of jobs, but only slightly, and they did not improve our predictions. Still a candidate.', 'ai-workwatch' ) ),
			array( __( 'Employers\' own view of AI and vacancies (ABS)', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'Quarterly, from August 2026', 'ai-workwatch' ), __( 'Being followed. In August 2026, 4% said AI had cut their vacancies and 8% expected it to within a year. Employers\' plans have not forecast unemployment well in the past.', 'ai-workwatch' ) ),
			array( __( 'Announced job cuts not yet made', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'As reported', 'ai-workwatch' ), __( 'In use. Each is checked again after six months.', 'ai-workwatch' ) ),
			array( __( 'Weaker AI links: reported and possible', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'As reported', 'ai-workwatch' ), __( 'New, and recorded daily from now. Not yet tested. The test is whether these links are later confirmed by the employer.', 'ai-workwatch' ) ),
			array( __( 'Entry-level hiring and young workers', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'Quarterly', 'ai-workwatch' ), __( 'In use (H2). No clear result, and young people\'s jobs also swing with the economy.', 'ai-workwatch' ) ),
			array( __( 'What AI can do', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'As models are released', 'ai-workwatch' ), __( 'In use (H8). It has grown quickly without a matching change in jobs.', 'ai-workwatch' ) ),
			array( __( 'AI skills asked for in job ads', 'ai-workwatch' ), __( 'May move first', 'ai-workwatch' ), __( 'To be decided', 'ai-workwatch' ), __( 'Planned, as a measure of use rather than exposure. Suggested by Australian research, but not yet tested against later jobs.', 'ai-workwatch' ) ),
			array( __( 'Hours worked', 'ai-workwatch' ), __( 'Moves with jobs, or just before', 'ai-workwatch' ), __( 'Quarterly', 'ai-workwatch' ), __( 'In use (H5). No clear result.', 'ai-workwatch' ) ),
			array( __( 'Employment and unemployment', 'ai-workwatch' ), __( 'Lags', 'ai-workwatch' ), __( 'Monthly or quarterly', 'ai-workwatch' ), __( 'In use (H1). Free figures for each occupation stop at February 2026.', 'ai-workwatch' ) ),
			array( __( 'Verified AI-attributed job cuts', 'ai-workwatch' ), __( 'Lags', 'ai-workwatch' ), __( 'As reported', 'ai-workwatch' ), __( 'In use: the counter.', 'ai-workwatch' ) ),
		);
		$h = '<h4>' . esc_html__( 'Looking ahead: leading and lagging measures', 'ai-workwatch' ) . '</h4><p>' . esc_html__( 'A measure that may move first is only a candidate until it has been shown to do so in past Australian data. Until then it is a prompt to look closer, never evidence that AI has affected jobs.', 'ai-workwatch' ) . '</p>'
			. '<div class="aiww-scroll"><table class="aiww-table aiww-ind"><thead><tr><th scope="col">' . esc_html__( 'Measure', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'Timing', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'New data', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'Where it stands', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$h .= '<tr><th scope="row">' . esc_html( $r[0] ) . '</th><td data-label="' . esc_attr__( 'Timing', 'ai-workwatch' ) . '">' . esc_html( $r[1] ) . '</td><td data-label="' . esc_attr__( 'New data', 'ai-workwatch' ) . '">' . esc_html( $r[2] ) . '</td><td>' . esc_html( $r[3] ) . '</td></tr>';
		}
		return $h . '</tbody></table></div><p class="aiww-note"><a href="https://www.abs.gov.au/media-centre/media-releases/ai-has-low-impact-job-vacancies-august" target="_blank" rel="noopener">' . esc_html__( 'ABS on AI and job vacancies, August 2026', 'ai-workwatch' ) . '</a></p>';
	}

	/** What AI does and does not do in this research. Shown first on the methodology page. */
	public static function ai_use_items() {
		return array(
			__( 'This research is AI-assisted. It is not directed by AI. The principal researcher, Dr Chris Gribble, sets the questions, the scope, the standards and the guardrails, brings the human resources expertise, and decides what is adopted. AI helped with the original hypotheses, and from there the work has been a collaboration.', 'ai-workwatch' ),
			__( 'Dr Gribble\'s questions and corrections shaped the design. Examples from December 2026: asking how the method would have performed in the past, which led to a back-test and three new rules; proposing the test of whether effects grow as AI improves (H8); supplying nine corrections to the employer tools; requiring every reviewed paper to be read in full; and asking for weaker AI links to be graded, not ignored.', 'ai-workwatch' ),
			__( 'AI\'s suggestions are judged on their merit. Some were adopted, some were changed and some were rejected.', 'ai-workwatch' ),
			__( 'AI helps speed up the work. Claude (by Anthropic) drafted most of the original hypotheses within the guardrails Dr Gribble had set, wrote the software and the analysis code, drafted the method, the test plan and the literature review, and wrote most of the text on this site, including the study summaries. Dr Gribble also used ChatGPT (by OpenAI) for separate analysis, reviewed what it said and brought in only what they judged valid.', 'ai-workwatch' ),
			__( 'AI models also find news articles and draft event records. A person checks every event against its source before it counts, and the AI\'s numbers are dropped unless they appear word for word in the source.', 'ai-workwatch' ),
			__( 'Every statistic, interval and verdict is computed in code from official ABS and Jobs and Skills Australia data, with rules fixed in advance. The code and data are public. AI model predictions are never used to calculate a figure.', 'ai-workwatch' ),
			__( 'AI-written summaries can misread a source or overstate a finding. Follow the links to the original studies and data before relying on a summary, and tell us about errors.', 'ai-workwatch' ),
			__( 'The method is improved in dated steps: rules fixed before testing, results published, then a back-test and a review of 20 peer-reviewed studies, each of which added checks. Changes made after seeing results are recorded as amendments, with the earlier results kept beside the new ones.', 'ai-workwatch' ),
		);
	}

	/**
	 * Recall audit: how many events listed by other Australian trackers
	 * are in this one. Read from data/recall_audit.json.
	 */
	private static function recall_section() {
		$a = (array) get_option( 'aiww_recall', array() );
		if ( empty( $a['items'] ) ) {
			return '';
		}
		$c = array( 'in_tracker' => 0, 'excluded' => 0, 'missing' => 0 );
		foreach ( $a['items'] as $i ) {
			if ( isset( $c[ $i['status'] ] ) ) {
				$c[ $i['status'] ]++;
			}
		}
		$den = $c['in_tracker'] + $c['missing'];
		$pct = $den ? number_format_i18n( 100 * $c['in_tracker'] / $den, 0 ) : '0';
		$names = array();
		foreach ( (array) ( $a['compared_with'] ?? array() ) as $t ) {
			$names[] = '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $t['name'] ) . '</a>';
		}
		$h  = '<ul><li>' . sprintf(
			/* translators: 1 date, 2 found, 3 total, 4 percent, 5 excluded, 6 tracker links */
			esc_html__( 'Recall audit, %1$s: %2$s of %3$s Australian events listed by other trackers are in this tracker (%4$s%%). %5$s were left out under the codebook. Compared with: %6$s.', 'ai-workwatch' ),
			esc_html( self::d( $a['audit_date'] ?? '' ) ), (int) $c['in_tracker'], (int) $den, esc_html( $pct ), (int) $c['excluded'], implode( ', ', $names )
		) . '</li>';
		$miss = array();
		foreach ( $a['items'] as $i ) {
			if ( 'missing' === $i['status'] ) {
				$miss[] = $i['organisation'] . ' (' . $i['period'] . ')';
			}
		}
		if ( $miss ) {
			$h .= '<li>' . esc_html( sprintf( __( 'Not yet added: %s. Each is checked against the codebook before it goes in.', 'ai-workwatch' ), implode( '; ', $miss ) ) ) . '</li>';
		}
		return $h . '</ul>';
	}

	/** Live inter-coder reliability, reported honestly when there is too little data. */
	private static function reliability_section() {
		$r   = AIWW_Reliability::public_summary();
		$fmt = static function ( $x ) {
			$n = (int) $x['agree']['n'];
			if ( null === $x['alpha'] || ! AIWW_Reliability::reportable( $n ) ) {
				return sprintf( __( 'not yet measured (%1$d of the %2$d double-coded events needed)', 'ai-workwatch' ), $n, AIWW_Reliability::MIN_UNITS );
			}
			$ci = empty( $x['ci'] ) ? '' : sprintf( __( ', 95%% interval %1$s to %2$s', 'ai-workwatch' ), number_format_i18n( $x['ci'][0], 2 ), number_format_i18n( $x['ci'][1], 2 ) );
			return sprintf( __( 'alpha %1$s%2$s, %3$s (%4$d compared, %5$s%% agree)', 'ai-workwatch' ), number_format_i18n( $x['alpha'], 2 ), $ci, AIWW_Reliability::verdict( $x['alpha'] ), $n, number_format_i18n( 100 * ( $x['agree']['ci'][0] ?? 0 ), 0 ) );
		};
		$h  = '<h4>' . esc_html__( '3. Coding reliability', 'ai-workwatch' ) . '</h4><ul>';
		$h .= '<li>' . esc_html__( 'A random share of verified events, and every large event, is coded again by a second person who cannot see the first coding. Agreement is measured with Krippendorff\'s alpha: 0.80 or above is the usual standard for reliable conclusions, and 0.67 for tentative ones.', 'ai-workwatch' ) . '</li>';
		$h .= '<li>' . esc_html( sprintf( __( 'Second-coder agreement on category: %1$s. On who linked the change to AI: %2$s. On the number of jobs: %3$s.', 'ai-workwatch' ), $fmt( $r['second']['category'] ), $fmt( $r['second']['attribution'] ), $fmt( $r['second']['number'] ) ) ) . '</li>';
		$rel = $r['ai']['relevance'];
		if ( $rel['n'] ) {
			$h .= '<li>' . esc_html( sprintf( __( 'Of %1$d AI-drafted events reviewed, editors accepted %2$s%% (95%% interval %3$s%% to %4$s%%). AI draft against final category: %5$s.', 'ai-workwatch' ), $rel['n'], number_format_i18n( 100 * $rel['ci'][0], 0 ), number_format_i18n( 100 * $rel['ci'][1], 0 ), number_format_i18n( 100 * $rel['ci'][2], 0 ), $fmt( $r['ai']['category'] ) ) ) . '</li>';
		}
		$ea = $r['ai']['errors']['attribution'];
		$en = $r['ai']['errors']['number'];
		if ( AIWW_Reliability::reportable( min( $ea['n'], $en['n'] ) ) ) {
			$h .= '<li>' . esc_html( sprintf( __( 'Where the AI draft went wrong, on accepted events. Employer linking the cut to AI: %1$d missed and %2$d wrongly added, of %3$d. A number of Australian jobs: %4$d missed, %5$d wrongly added and %6$d different, of %7$d. Every one was corrected before publication.', 'ai-workwatch' ), $ea['miss'], $ea['false_alarm'], $ea['n'], $en['miss'], $en['false_alarm'], $en['wrong'], $en['n'] ) ) . '</li>';
		} else {
			$h .= '<li>' . esc_html( sprintf( __( 'How often the AI draft misses something or adds something wrongly will be shown for each field once %1$d reviewed drafts can be compared (%2$d so far).', 'ai-workwatch' ), AIWW_Reliability::MIN_UNITS, min( $ea['n'], $en['n'] ) ) ) . '</li>';
		}
		return $h . '</ul>';
	}
}
