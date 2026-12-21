<?php
/**
 * Workforce planner: an in-browser scenario tool for employers.
 *
 * The employer builds its workforce first (occupation rows with FTE by
 * department), then sets planning assumptions for the whole workforce, a
 * department or a single row, and sees the capacity each row would need
 * with and without AI. Everything runs in the visitor's browser
 * (assets/aiww-planner.js) and is kept only in that browser; nothing is
 * sent to this site except requests for the public JSA task lists.
 *
 * The capacity model is the deterministic one in the planner brief:
 *   D = F × (1 + g)          future demand without AI
 *   r = e × a × s            share of demand released
 *   C = D × r                capacity released
 *   P = D − C                capacity needed with AI
 * summed row by row, never through an averaged exposure. capacity() here
 * is the reference implementation; tests/planner.php checks it and the
 * JavaScript copy against the same fixtures.
 *
 * Exposure scores are shown as context only. They never fill in the
 * eligible share, adoption or time saving: those are the employer's
 * assumptions, or come from its own task breakdown.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Planner {

	const MODEL_VERSION = 'capacity-v1';
	const TASKS_FILE    = 'role-tasks.json';

	private static $tasks = null;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route( 'aiww/v1', '/tasks/(?P<code>\d{4})', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function ( $req ) {
				$t = self::tasks_for( (string) $req['code'] );
				if ( null === $t ) {
					return new WP_Error( 'aiww_no_tasks', 'No tasks for this occupation.', array( 'status' => 404 ) );
				}
				$r = rest_ensure_response( array( 'code' => (string) $req['code'], 'source' => self::task_source(), 'tasks' => $t ) );
				$r->header( 'Cache-Control', 'public, max-age=86400' );
				return $r;
			},
		) );
	}

	/* ------------------------------ Data ------------------------------ */

	private static function task_data() {
		if ( null === self::$tasks ) {
			$path        = AIWW_DIR . 'data/' . self::TASKS_FILE;
			$raw         = is_readable( $path ) ? file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			$d           = $raw ? json_decode( $raw, true ) : null;
			self::$tasks = is_array( $d ) ? $d : array();
		}
		return self::$tasks;
	}

	public static function task_source() {
		$d = self::task_data();
		return array( 'source' => $d['source'] ?? '', 'url' => $d['source_url'] ?? '' );
	}

	/**
	 * JSA's ANZSCO v1.3 tasks for an occupation, each with its automation
	 * and augmentation score and JSA's AI-generated justification.
	 */
	public static function tasks_for( $code ) {
		$d = self::task_data();
		if ( ! isset( $d['tasks'][ $code ] ) ) {
			return null;
		}
		$out = array();
		foreach ( $d['tasks'][ $code ] as $i => $t ) {
			$out[] = array( 'i' => $i, 'task' => $t[0], 'auto' => (float) $t[1], 'aug' => (float) $t[2], 'why_auto' => $t[3], 'why_aug' => $t[4] );
		}
		return $out;
	}

	/** JSA's own method: an occupation's score is the unweighted mean of its task scores. */
	public static function task_mean( array $tasks, $key ) {
		if ( ! $tasks ) {
			return null;
		}
		return array_sum( array_column( $tasks, $key ) ) / count( $tasks );
	}

	/* ------------------------------ Engine ------------------------------ */

	/**
	 * Capacity for one row. All rates are proportions (0.1 = 10%).
	 * Returns null when any input is missing (the row is unmodelled), or
	 * a WP_Error-like array with 'error' when an input is invalid.
	 */
	public static function capacity( $fte, $growth, $eligible, $adoption, $saving ) {
		foreach ( array( $fte, $growth, $eligible, $adoption, $saving ) as $v ) {
			if ( null === $v || '' === $v ) {
				return null;
			}
			if ( ! is_numeric( $v ) || ! is_finite( (float) $v ) ) {
				return array( 'error' => 'not a number' );
			}
		}
		$f = (float) $fte;
		$g = (float) $growth;
		if ( $f < 0 ) {
			return array( 'error' => 'FTE cannot be negative' );
		}
		if ( $g < -1 ) {
			return array( 'error' => 'Growth cannot be below -100%' );
		}
		foreach ( array( $eligible, $adoption, $saving ) as $p ) {
			if ( (float) $p < 0 || (float) $p > 1 ) {
				return array( 'error' => 'Percentages must be between 0 and 100' );
			}
		}
		$d = $f * ( 1 + $g );
		$r = (float) $eligible * (float) $adoption * (float) $saving;
		$c = $d * $r;
		return array( 'demand' => $d, 'rate' => $r, 'released' => $c, 'post' => $d - $c, 'change' => $d - $c - $f );
	}

	/** Cumulative growth from an annual rate over a horizon: (1 + g)^years − 1. */
	public static function cumulative( $annual, $years ) {
		return pow( 1 + (float) $annual, (float) $years ) - 1;
	}

	/**
	 * Sums modelled rows. Unmodelled rows are reported apart, never as zero.
	 * Each row: fte, growth, eligible, adoption, saving (null = not set).
	 */
	public static function totals( array $rows ) {
		$t = array( 'baseline' => 0.0, 'modelled_fte' => 0.0, 'demand' => 0.0, 'released' => 0.0, 'post' => 0.0, 'unmodelled_fte' => 0.0, 'errors' => 0 );
		foreach ( $rows as $r ) {
			$t['baseline'] += (float) $r['fte'];
			$c = self::capacity( $r['fte'], $r['growth'] ?? null, $r['eligible'] ?? null, $r['adoption'] ?? null, $r['saving'] ?? null );
			if ( null === $c || isset( $c['error'] ) ) {
				$t['unmodelled_fte'] += (float) $r['fte'];
				$t['errors']         += isset( $c['error'] ) ? 1 : 0;
				continue;
			}
			$t['modelled_fte'] += (float) $r['fte'];
			$t['demand']       += $c['demand'];
			$t['released']     += $c['released'];
			$t['post']         += $c['post'];
		}
		return $t;
	}

	/* ------------------------------ Readiness ------------------------------ */

	const READINESS_ITEMS = 7;

	/**
	 * Readiness levels by index (0 to 100) and the default share of modelled
	 * released capacity likely to be realised within the horizon, in percent.
	 * Planning judgements, shown to the user and editable, not measured values.
	 */
	public static function levels() {
		return array(
			array( 'id' => 'early', 'label' => 'Early', 'min' => 0, 'low' => 20, 'high' => 45 ),
			array( 'id' => 'developing', 'label' => 'Developing', 'min' => 25, 'low' => 35, 'high' => 65 ),
			array( 'id' => 'established', 'label' => 'Established', 'min' => 50, 'low' => 55, 'high' => 85 ),
			array( 'id' => 'advanced', 'label' => 'Advanced', 'min' => 75, 'low' => 75, 'high' => 100 ),
		);
	}

	/** Seven items scored 0 to 4: index is the mean as a percentage; a level only when all are answered. */
	public static function readiness( array $answers ) {
		$v = array();
		foreach ( $answers as $a ) {
			if ( is_int( $a ) || is_float( $a ) ) {
				if ( $a >= 0 && $a <= 4 ) {
					$v[] = (float) $a;
				}
			}
		}
		if ( ! $v ) {
			return array( 'answered' => 0, 'index' => null, 'level' => null );
		}
		$idx = 100 * array_sum( $v ) / ( 4 * count( $v ) );
		$lv  = null;
		if ( count( $v ) >= self::READINESS_ITEMS ) {
			foreach ( self::levels() as $l ) {
				if ( $idx >= $l['min'] ) {
					$lv = $l;
				}
			}
		}
		return array( 'answered' => count( $v ), 'index' => $idx, 'level' => $lv );
	}

	/** Released capacity scaled by a realisation range in percent (linear, the same as scaling adoption). */
	public static function adjust( $released, $low, $high ) {
		if ( ! is_numeric( $released ) || ! is_finite( (float) $released ) || ! is_numeric( $low ) || ! is_numeric( $high ) || $low < 0 || $high > 100 || $low > $high ) {
			return null;
		}
		return array( 'low' => $released * $low / 100, 'high' => $released * $high / 100 );
	}

	/* ------------------------------ Page ------------------------------ */

	/** Data the planner needs in the page: public occupation data only. */
	public static function boot_data() {
		$occ  = AIWW_Employer::occupations();
		$ads  = AIWW_Employer::ads();
		$list = array();
		foreach ( $occ as $c => $o ) {
			$list[] = array(
				'c'  => (string) $c,
				'n'  => $o['name'],
				'g'  => $o['group'],
				'a'  => $o['auto'],
				'u'  => $o['aug'],
				'k'  => $o['skills'],
				'e'  => $o['entry'],
				'j'  => isset( $ads['change'][ $c ] ) ? round( (float) $ads['change'][ $c ], 4 ) : null,
				'p'  => AIWW_Employer::pattern( $o ),
				'r'  => count( AIWW_Employer::studies_for( $c )['role'] ),
			);
		}
		return array(
			'model'     => self::MODEL_VERSION,
			'occ'       => $list,
			'titles'    => AIWW_Employer::titles(),
			'tasksUrl'  => rest_url( 'aiww/v1/tasks/' ),
			'checkUrl'  => AIWW_App::url( 'employers' ),
			'vintages'  => AIWW_Employer::vintages( $ads ),
			'adsPeriod' => $ads ? array( $ads['base'], $ads['latest'] ) : null,
			'brand'     => AIWW_Employer::brand(),
			'site'      => wp_parse_url( home_url(), PHP_URL_HOST ),
		);
	}

	public static function view() {
		wp_enqueue_script( 'aiww-planner', AIWW_URL . 'assets/aiww-planner.js', array(), AIWW_VERSION, true );
		$json = wp_json_encode( self::boot_data(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		$h    = '<section class="aiww-panel aiww-plan-notice" role="note"><p><strong>' . esc_html__( 'Experimental workforce scenario tool: indicative results only.', 'ai-workwatch' ) . '</strong> '
			. esc_html__( 'This tool models potential workforce capacity under the assumptions you provide. It is not a prediction of future job losses, a recommendation to reduce staff, or a guarantee of productivity or financial savings. Occupational AI exposure describes potential task exposure, not actual automation, adoption or redundancy. Results depend on your organisation\'s roles, job design, workload, technology, implementation, workforce skills, service obligations and human oversight. Validate assumptions with task-level measurement and professional judgement before making workforce decisions.', 'ai-workwatch' ) . '</p>'
			. AIWW_Employer::fair_work()
			. '<p class="aiww-note">' . esc_html__( 'Everything you enter stays in this browser. It is not sent to this site or anyone else; only the public JSA task lists are fetched. Use Export to keep a copy, and Clear to remove it from this browser.', 'ai-workwatch' ) . '</p></section>';
		$h   .= '<div id="aiww-planner" class="aiww-planner" data-boot="aiww-planner-data"><p class="aiww-empty">' . esc_html__( 'The workforce planner needs JavaScript. The quick role check and workforce analysis work without it.', 'ai-workwatch' ) . '</p></div>';
		$h   .= '<script type="application/json" id="aiww-planner-data">' . $json . '</script>';
		return $h;
	}
}
