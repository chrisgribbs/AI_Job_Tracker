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
		foreach ( array( 'dashboard', 'counter', 'events', 'occupations', 'briefing', 'stats', 'methodology' ) as $s ) {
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
			. '<p>' . esc_html__( 'Documented, verified AI-related employment events in Australia, alongside official labour statistics.', 'ai-workwatch' ) . '</p></header>';
		$h .= self::counter( array( 'wrap' => 0 ) );
		$h .= '<div class="aiww-grid"><section><h3>' . esc_html__( 'Latest verified events', 'ai-workwatch' ) . '</h3>' . self::events( array( 'wrap' => 0, 'limit' => 8 ) ) . '</section>';
		$h .= '<section><h3>' . esc_html__( 'Daily briefing', 'ai-workwatch' ) . '</h3>' . self::briefing( array( 'wrap' => 0 ) ) . '</section></div>';
		foreach ( AIWW_ABS::series() as $s ) {
			$h .= self::stats( array( 'label' => $s['label'], 'wrap' => 0 ) );
		}
		$h .= '<section><h3>' . esc_html__( 'Occupations and AI exposure', 'ai-workwatch' ) . '</h3>' . self::occupations( array( 'wrap' => 0 ) ) . '</section>';
		$h .= self::methodology( array( 'wrap' => 0 ) );
		return $h . '</div>';
	}

	public static function counter( $atts = array() ) {
		$a  = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$s  = AIWW_Events::stats();
		$h  = $a['wrap'] ? self::open() : '';
		$h .= self::freshness();
		$h .= '<div class="aiww-counter" role="group" aria-label="' . esc_attr__( 'Verified AI-related job reductions', 'ai-workwatch' ) . '">';
		$cells = array(
			array( $s['reductions_today'], __( 'Recorded today', 'ai-workwatch' ), 'neg' ),
			array( $s['reductions_month'], __( 'This month', 'ai-workwatch' ), 'neg' ),
			array( $s['reductions_year'], __( 'This year', 'ai-workwatch' ), 'neg' ),
			array( $s['reductions_total'], __( 'Since tracking began', 'ai-workwatch' ), 'neg big' ),
			array( $s['planned_total'], __( 'Announced future reductions', 'ai-workwatch' ), 'warn' ),
			array( $s['created_total'], __( 'AI-related jobs created', 'ai-workwatch' ), 'pos' ),
		);
		foreach ( $cells as $c ) {
			$h .= '<div class="aiww-cell ' . esc_attr( $c[2] ) . '"><span class="aiww-num">' . esc_html( self::n( $c[0] ) ) . '</span><span class="aiww-lbl">' . esc_html( $c[1] ) . '</span></div>';
		}
		$h .= '</div>';
		$notes = array();
		if ( 0 === (int) $s['reductions_today'] ) {
			$notes[] = __( 'No AI-related job reductions were verified for today. This does not mean no jobs were affected in Australia.', 'ai-workwatch' );
		}
		if ( $s['events_unknown_num'] ) {
			$notes[] = sprintf( _n( '%s further verified event reported reductions without a number and is not counted.', '%s further verified events reported reductions without a number and are not counted.', $s['events_unknown_num'], 'ai-workwatch' ), self::n( $s['events_unknown_num'] ) );
		}
		$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'These figures count Australian jobs in verified, documented events captured by this tracker since %s, dated by when the change took effect (or was announced). They are not the total number of Australian jobs affected by AI.', 'ai-workwatch' ), self::d( $s['since'] ) ) ) . ' ' . esc_html( implode( ' ', $notes ) ) . '</p>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}

	public static function events( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'limit' => 10, 'category' => '', 'scope' => '' ), $atts );
		$rows = AIWW_Events::query( array(
			'status'   => 'verified',
			'limit'    => min( 100, max( 1, (int) $a['limit'] ) ),
			'category' => array_key_exists( $a['category'], AIWW_Events::CATEGORIES ) ? $a['category'] : '',
			'scope'    => in_array( $a['scope'], AIWW_Events::SCOPES, true ) ? $a['scope'] : '',
		) );
		$h = $a['wrap'] ? self::open() : '';
		if ( ! $rows ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No verified events have been recorded yet.', 'ai-workwatch' ) . '</p>' . ( $a['wrap'] ? '</div>' : '' );
		}
		$h .= '<ul class="aiww-events">';
		foreach ( $rows as $e ) {
			$num = 'unknown' === $e['number_precision'] ? __( 'Number not reported', 'ai-workwatch' )
				: ( 'approximate' === $e['number_precision'] ? '~' : '' ) . self::n( $e['au_jobs_min'] ) . ( $e['au_jobs_max'] && $e['au_jobs_max'] !== $e['au_jobs_min'] ? '–' . self::n( $e['au_jobs_max'] ) : '' ) . ' ' . __( 'Australian jobs', 'ai-workwatch' );
			$h  .= '<li class="aiww-event cat-' . esc_attr( $e['category'] ) . '">'
				. '<div class="aiww-meta"><span class="aiww-tag">' . esc_html( AIWW_Events::CATEGORIES[ $e['category'] ] ?? $e['category'] ) . '</span> '
				. '<time>' . esc_html( self::d( $e['effective_date'] ? $e['effective_date'] : $e['announcement_date'] ) ) . '</time>'
				. ( $e['scope'] ? ' · ' . esc_html( $e['scope'] ) : '' ) . '</div>'
				. '<strong>' . esc_html( $e['organisation'] ) . '</strong> ' . esc_html( $e['title'] )
				. '<div class="aiww-facts">' . esc_html( $num ) . ' · ' . esc_html( 'occurred' === $e['change_status'] ? __( 'Occurred', 'ai-workwatch' ) : __( 'Planned', 'ai-workwatch' ) )
				. ' · ' . esc_html( sprintf( __( 'AI role: %s', 'ai-workwatch' ), $e['ai_role'] ) ) . '</div>'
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
		$h .= '<input type="search" class="aiww-search" placeholder="' . esc_attr__( 'Search occupations…', 'ai-workwatch' ) . '" oninput="var q=this.value.toLowerCase();this.nextElementSibling.querySelectorAll(\'tbody tr\').forEach(function(r){r.hidden=r.dataset.s.indexOf(q)<0})">';
		$h .= '<div class="aiww-scroll"><table class="aiww-table"><thead><tr><th>' . esc_html__( 'Occupation', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Code', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Employed', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Automation exposure', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Augmentation exposure', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $data['occupations'] as $o ) {
			$h .= '<tr data-s="' . esc_attr( strtolower( $o['name'] . ' ' . $o['aliases'] . ' ' . $o['group'] ) ) . '"><td>' . esc_html( $o['name'] ) . '</td><td>' . esc_html( trim( $o['classification'] . ' ' . $o['code'] ) ) . '</td><td>'
				. ( null === $o['employment'] ? '<span class="aiww-na">' . esc_html__( 'Not available', 'ai-workwatch' ) . '</span>' : esc_html( self::n( $o['employment'] ) ) . ' <small>' . esc_html( $o['employment_period'] ) . '</small>' )
				. '</td><td>' . esc_html( $o['automation_exposure'] ? $o['automation_exposure'] : '—' ) . '</td><td>' . esc_html( $o['augmentation_exposure'] ? $o['augmentation_exposure'] : '—' ) . '</td></tr>';
		}
		$h .= '</tbody></table></div>';
		$h .= '<p class="aiww-note">' . esc_html__( 'Exposure measures indicate potential change to the tasks in an occupation. They are not the probability that workers will lose their jobs.', 'ai-workwatch' ) . ' '
			. ( $data['source_url'] ? '<a href="' . esc_url( $data['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $data['source'] ? $data['source'] : __( 'Source', 'ai-workwatch' ) ) . '</a>' : esc_html( $data['source'] ) )
			. ( $data['updated'] ? ' · ' . esc_html( $data['updated'] ) : '' ) . '</p>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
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

	/** Official series as a small server-rendered SVG line chart. */
	public static function stats( $atts = array() ) {
		$a    = shortcode_atts( array( 'wrap' => 1, 'label' => '' ), $atts );
		$rows = array_reverse( AIWW_ABS::latest( $a['label'], 36 ) );
		$h    = $a['wrap'] ? self::open() : '';
		$h   .= '<section class="aiww-stat"><h3>' . esc_html( $a['label'] ) . '</h3>';
		if ( count( $rows ) < 2 ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No official data has been imported for this series yet.', 'ai-workwatch' ) . '</p></section>' . ( $a['wrap'] ? '</div>' : '' );
		}
		$vals = array_map( 'floatval', wp_list_pluck( $rows, 'value' ) );
		$min  = min( $vals );
		$max  = max( $vals );
		$rng  = ( $max - $min ) ? ( $max - $min ) : 1;
		$w    = 600;
		$ht   = 140;
		$pts  = array();
		foreach ( $vals as $i => $v ) {
			$pts[] = round( $i * $w / ( count( $vals ) - 1 ), 1 ) . ',' . round( $ht - 10 - ( $v - $min ) / $rng * ( $ht - 20 ), 1 );
		}
		$last = end( $rows );
		$h   .= '<p class="aiww-latest"><span class="aiww-num">' . esc_html( number_format_i18n( (float) $last['value'], 1 ) ) . '</span> ' . esc_html( $last['unit'] ) . ' <small>' . esc_html( $last['period'] ) . '</small></p>';
		$h   .= '<svg class="aiww-chart" viewBox="0 0 ' . $w . ' ' . $ht . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $a['label'] . ', ' . $rows[0]['period'] . ' to ' . $last['period'] ) . '"><polyline fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke" points="' . esc_attr( implode( ' ', $pts ) ) . '"/></svg>';
		$h   .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Source: Australian Bureau of Statistics. Period %1$s to %2$s. Imported %3$s.', 'ai-workwatch' ), $rows[0]['period'], $last['period'], get_date_from_gmt( $last['imported_at'], 'j M Y' ) ) ) . ' <a href="' . esc_url( $last['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Data query', 'ai-workwatch' ) . '</a></p>';
		return $h . '</section>' . ( $a['wrap'] ? '</div>' : '' );
	}

	public static function methodology( $atts = array() ) {
		$a  = shortcode_atts( array( 'wrap' => 1 ), $atts );
		$h  = $a['wrap'] ? self::open() : '';
		$h .= '<details class="aiww-method"><summary>' . esc_html__( 'Methodology and limitations', 'ai-workwatch' ) . '</summary><ul>'
			. '<li>' . esc_html__( 'Only events reviewed and verified by an editor are shown or counted. AI-assisted discovery never publishes on its own.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Job reductions are counted only when AI is reported as the main or a contributing cause and a number of Australian jobs is stated. Where a range is reported, the lower figure is used.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Reductions that have happened and reductions only announced for the future are counted separately.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Events are dated by when the change took effect, or else when it was announced, not when we found the report.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Each real-world event is recorded once, however many outlets report it. Revisions are kept and never overwrite history.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Unknown numbers stay unknown. They are never estimated.', 'ai-workwatch' ) . '</li>'
			. '<li>' . esc_html__( 'Online job advertisement data (such as the Internet Vacancy Index) measures recruitment demand, not job losses.', 'ai-workwatch' ) . '</li>'
			. '</ul></details>';
		return $h . ( $a['wrap'] ? '</div>' : '' );
	}
}
