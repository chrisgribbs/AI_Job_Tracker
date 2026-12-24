<?php
/**
 * Detailed workplace planner: an in-browser scenario tool for employers.
 *
 * The employer builds its workforce first (occupation rows with FTE by
 * department), then sets planning assumptions for the whole workforce, a
 * department or a single row, and sees the capacity each row would need
 * with and without AI. Everything runs in the visitor's browser
 * (assets/aiww-planner.js) and is kept in that browser; nothing is
 * sent to this site except requests for the public JSA task lists,
 * messages a person chooses to send to the question helper
 * (AIWW_Planner_Chat), and plans they choose to save to an account
 * (AIWW_Planner_Accounts). People meet it as a guided interview
 * (assets/aiww-interview.js, data/planner-interview.json) with a quick
 * path from one tick and a detailed path; the full form is still there.
 *
 * Model capacity-v4 follows the AI Readiness and Transformation addendum:
 * automation and augmentation are separate (role_capacity), readiness is a
 * five-domain diagnostic with critical gates that never scales capacity
 * (readiness), and money is a separate scenario (financial). The earlier
 * single-share model below (capacity) is kept as capacity-v1 for comparison:
 *   D = F × (1 + g)          future demand without AI
 *   r = e × a × s            share of demand released
 *   C = D × r                capacity released
 *   P = D − C                capacity needed with AI
 * summed row by row, never through an averaged exposure. capacity() here
 * is the reference implementation; tests/planner.php checks it and the
 * JavaScript copy against the same fixtures.
 *
 * Exposure scores suggest what kind of task each official task is
 * (suggest_type), and nothing else. A suggestion changes no figure until the
 * employer confirms the role's task list. From then on the share of work the
 * employer entered is spread between confirmed roles by their lists (spread):
 * the group's average never rises, and no role gets more than its list
 * supports. Scores never set the share itself, adoption or time saving: those
 * are the employer's assumptions, or uncalibrated starting estimates loaded
 * from the level it ticked. Estimates stay labelled until the employer
 * answers, and an estimated rating never clears a critical readiness item.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Planner {

	const MODEL_VERSION = 'capacity-v4';
	const TASKS_FILE    = 'role-tasks.json';

	private static $tasks     = null;
	private static $interview = null;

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
				$r = rest_ensure_response( array( 'code' => (string) $req['code'], 'source' => self::task_source(), 'tasks' => $t, 'skills' => AIWW_Employer::skills_for( (string) $req['code'] ) ) );
				$r->header( 'Cache-Control', 'public, max-age=86400' );
				return $r;
			},
		) );
		register_rest_route( 'aiww/v1', '/osca/(?P<code>\d{6})', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function ( $req ) {
				$o = AIWW_Employer::osca( (string) $req['code'] );
				if ( null === $o ) {
					return new WP_Error( 'aiww_no_osca', 'No OSCA occupation has this code.', array( 'status' => 404 ) );
				}
				$r = rest_ensure_response( $o );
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

	/* ------------------------------ Task types ------------------------------ */

	const AUTO_MIN = 0.7;
	const AUG_MIN  = 0.5;

	/**
	 * What a task's JSA scores suggest: 'a' AI could do a defined part (automation
	 * at least 0.7 and not below augmentation), 's' AI could help a person
	 * (augmentation at least 0.5), otherwise 'p', people keep it. The rule is
	 * ours, not JSA's. It suggests the kind of task, never the time saved.
	 */
	public static function suggest_type( $auto, $aug ) {
		return $auto >= self::AUTO_MIN && $auto >= $aug ? 'a' : ( $aug >= self::AUG_MIN ? 's' : 'p' );
	}

	/** Suggested types for an occupation, one letter for each task in tasks_for() order. */
	public static function types_for( $code ) {
		$out = '';
		foreach ( self::task_data()['tasks'][ $code ] ?? array() as $t ) {
			$out .= self::suggest_type( (float) $t[1], (float) $t[2] );
		}
		return $out;
	}

	/**
	 * Spreads one share of work time over roles by their task lists. Each row has
	 * fte and frac, the part of the role's tasks that are of this kind. With M the
	 * FTE-weighted mean of frac, a role gets frac × min(1, share ÷ M). So the
	 * weighted average equals the share entered, or less where the lists do not
	 * support it, and no role gets more than its frac.
	 */
	public static function spread( array $rows, $share ) {
		$fte = 0.0;
		$sum = 0.0;
		foreach ( $rows as $r ) {
			$fte += $r['fte'];
			$sum += $r['fte'] * $r['frac'];
		}
		$mean  = $fte > 0 ? $sum / $fte : 0.0;
		$scale = $mean > 0 ? min( 1, $share / $mean ) : 0.0;
		return array_map( static function ( $r ) use ( $scale ) {
			return $r['frac'] * $scale;
		}, $rows );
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

	/* ------------------- Readiness and transformation (capacity-v2) ------------------- */

	const DOMAINS  = array( 'S', 'W', 'G', 'P', 'L' );
	const CRITICAL = array( 'S4', 'G2', 'G3', 'G4', 'G5' );

	/**
	 * Five-domain readiness (addendum s.4). $responses maps S1..L5 to 0..4,
	 * or null / absent for unknown (never zero). A domain is scored with 4 of
	 * 5 answers; the overall index needs every domain and every critical item.
	 * Returns array( 'error' => ... ) on an invalid response.
	 */
	public static function readiness( array $responses ) {
		$domains = array();
		$unknown = array();
		foreach ( self::DOMAINS as $d ) {
			$vals = array();
			for ( $i = 1; $i <= 5; $i++ ) {
				$q = $d . $i;
				$v = $responses[ $q ] ?? null;
				if ( null === $v ) {
					$unknown[] = $q;
					continue;
				}
				if ( ! is_int( $v ) || $v < 0 || $v > 4 ) {
					return array( 'error' => 'Invalid response: ' . $q );
				}
				$vals[] = $v;
			}
			$n             = count( $vals );
			$domains[ $d ] = array( 'answered' => $n, 'total' => 5, 'coverage' => $n / 5, 'score' => $n >= 4 ? array_sum( $vals ) * 25 / $n : null, 'partial' => $n < 5 );
		}
		$review = array();
		foreach ( self::CRITICAL as $q ) {
			if ( ! isset( $responses[ $q ] ) || $responses[ $q ] <= 1 ) {
				$review[] = $q;
			}
		}
		$all  = ! in_array( null, array_column( $domains, 'score' ), true );
		$crit = true;
		foreach ( self::CRITICAL as $q ) {
			$crit = $crit && isset( $responses[ $q ] );
		}
		return array(
			'domains'          => $domains,
			'overall'          => $all && $crit ? array_sum( array_column( $domains, 'score' ) ) / count( self::DOMAINS ) : null,
			'provisional'      => true,
			'unknown'          => $unknown,
			'reviewRequired'   => $review,
			'coverage'         => ( 25 - count( $unknown ) ) / 25,
			'useCaseApproval'  => 'requires review',
		);
	}

	private static function finite( $n, $min, $max = INF ) {
		return ( is_int( $n ) || is_float( $n ) ) && is_finite( (float) $n ) && $n >= $min && $n <= $max;
	}

	/**
	 * One role (addendum s.7). automation: list of share/adoption/netSaving;
	 * augmentation: list of share/adoption/outputGain; proportions. Null
	 * inventories leave the role unmodelled. Returns array( 'error' => ... ) on bad input.
	 */
	public static function role_capacity( $fte, $growth, $automation, $augmentation, $new_demand = 0 ) {
		if ( ! self::finite( $fte, 0 ) || ! self::finite( $growth, -1 ) || ! self::finite( $new_demand, 0 ) ) {
			return array( 'error' => 'Invalid FTE, growth or additional work' );
		}
		if ( null === $automation || null === $augmentation ) {
			return null;
		}
		$share = 0.0;
		$auto  = 0.0;
		$aug   = 0.0;
		foreach ( $automation as $t ) {
			if ( ! self::finite( $t['share'] ?? null, 0, 1 ) || ! self::finite( $t['adoption'] ?? null, 0, 1 ) || ! self::finite( $t['netSaving'] ?? null, -1, 1 ) ) {
				return array( 'error' => 'Invalid automation input' );
			}
			$share += $t['share'];
			$auto  += $t['share'] * $t['adoption'] * $t['netSaving'];
		}
		foreach ( $augmentation as $t ) {
			if ( ! self::finite( $t['share'] ?? null, 0, 1 ) || ! self::finite( $t['adoption'] ?? null, 0, 1 ) || ! self::finite( $t['outputGain'] ?? null, -0.5, 4 ) ) {
				return array( 'error' => 'Invalid augmentation input' );
			}
			$share += $t['share'];
			$aug   += $t['share'] * $t['adoption'] * $t['outputGain'] / ( 1 + $t['outputGain'] );
		}
		if ( $share > 1 + 1e-10 ) {
			return array( 'error' => 'Automation and augmentation shares overlap or exceed 100%' );
		}
		$d    = $fte * ( 1 + $growth );
		$a    = $d * $auto;
		$u    = $d * $aug;
		$proj = $d - $a - $u + $new_demand;
		return array( 'fte' => $fte, 'demand' => $d, 'autoCapacity' => $a, 'augCapacity' => $u, 'grossReleased' => $a + $u, 'newDemand' => $new_demand, 'projected' => $proj, 'netReleased' => $d - $proj, 'assignedShare' => $share );
	}

	/** One year's money (addendum s.8). Any input null: unavailable. ROI only when costs are above zero. */
	public static function financial( $cash, $avoided, $margin, $other, $cost ) {
		foreach ( array( $cash, $avoided, $margin, $other, $cost ) as $v ) {
			if ( null === $v ) {
				return null;
			}
		}
		if ( ! self::finite( $cash, 0 ) || ! self::finite( $avoided, 0 ) || ! self::finite( $other, 0 ) || ! self::finite( $margin, -INF ) || ! self::finite( $cost, 0 ) ) {
			return array( 'error' => 'Invalid monetary input' );
		}
		$total = $cash + $avoided + $margin + $other;
		$net   = $total - $cost;
		return array( 'totalBenefit' => $total, 'cost' => $cost, 'net' => $net, 'roiPct' => $cost > 0 ? 100 * $net / $cost : null );
	}

	/** Share of full adoption in year $y: none before the start year, then an S-shaped adoption curve (logistic, steepness 6.8, scaled to 0 to 1). */
	public static function ramp( $y, $start, $years ) {
		if ( $y < $start ) {
			return 0.0;
		}
		$x = min( 1.0, ( $y - $start + 1 ) / $years );
		$s = static function ( $v ) {
			return 1 / ( 1 + exp( -6.8 * ( $v - 0.5 ) ) );
		};
		return 1.0 === (float) $x ? 1.0 : ( $s( $x ) - $s( 0 ) ) / ( $s( 1 ) - $s( 0 ) );
	}

	/**
	 * The addendum's mandatory caveat (s.12), for use beside any readiness
	 * score, scenario or financial figure. Shared with the other employer tools.
	 */
	public static function caveat( $short = false ) {
		return '<p class="aiww-plan-caveat" role="note"><strong>' . esc_html( self::caveat_text( $short ) ) . '</strong></p>';
	}

	public static function caveat_text( $short = false ) {
		return $short
			? __( 'Experimental and indicative only: scenarios under your assumptions, not forecasts, certifications or guaranteed savings.', 'ai-workwatch' )
			: __( 'Experimental decision-support tool: indicative results only. WorkWatch assesses potential AI opportunities, organisational readiness and conditional workforce outcomes using published research, your information and stated assumptions. The readiness diagnostic is not a validated forecast, certification or percentage of benefits achievable. Actual outcomes depend on your systems, data, workforce capability, task mix, business demand, service obligations, governance and implementation. AI exposure does not establish actual automation, productivity, job losses or savings. Validate assumptions with measured workplace evidence and relevant expert advice before making significant workforce, financial or technology decisions.', 'ai-workwatch' );
	}

	/* ------------------------------ Page ------------------------------ */

	/** Data the planner needs in the page: public occupation data only. */
	public static function boot_data() {
		$occ  = AIWW_Employer::occupations();
		$ads  = AIWW_Employer::ads();
		$list    = array();
		$studies = array();
		foreach ( $occ as $c => $o ) {
			$role   = AIWW_Employer::studies_for( $c )['role'];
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
				'r'  => count( $role ),
				's'  => array_column( $role, 'id' ),
				't'  => self::types_for( (string) $c ),
			);
			foreach ( $role as $s ) {
				$studies[ $s['id'] ] = array( 'f' => $s['finding'], 'n' => preg_replace( '/,.*$/', '', $s['authors'] ) . ( strpos( $s['authors'], ',' ) ? ' and others' : '' ) . ', ' . $s['year'], 'l' => $s['limits'], 'u' => $s['url'] );
			}
		}
		return array(
			'model'     => self::MODEL_VERSION,
			'occ'       => $list,
			'titles'    => AIWW_Employer::titles(),
			'studies'   => (object) $studies,
			'osca'      => AIWW_Employer::osca_index(),
			'oscaUrl'   => rest_url( 'aiww/v1/osca/' ),
			'taskSource' => self::task_source(),
			'skillSource' => AIWW_Employer::skills_source(),
			'tasksUrl'  => rest_url( 'aiww/v1/tasks/' ),
			'checkUrl'  => AIWW_App::url( 'employers' ),
			'examples'  => AIWW_Employer::tool_url( 'examples' ),
			'vintages'  => AIWW_Employer::vintages( $ads ),
			'tests'     => array_values( AIWW_Evidence::tests() ),
			'bench'     => AIWW_Evidence::benchmarks(),
			'industry'  => class_exists( 'AIWW_Payroll' ) ? AIWW_Payroll::benchmarks() : null,
			'research'  => AIWW_App::url( 'research' ),
			'adsPeriod' => $ads ? array( $ads['base'], $ads['latest'] ) : null,
			'notice' => AIWW_Employer::general_notice(),
			'brand'     => AIWW_Employer::brand(),
			'site'      => wp_parse_url( home_url(), PHP_URL_HOST ),
			'interview' => self::interview(),
			'offer'     => AIWW_Employer::offer(),
			'pay'       => self::pay(),
			'chat'      => class_exists( 'AIWW_Planner_Chat' ) && AIWW_Planner_Chat::available() ? rest_url( 'aiww/v1/planner/ask' ) : '',
			'fill'      => class_exists( 'AIWW_Planner_Assist' ) && AIWW_Planner_Chat::available() ? rest_url( 'aiww/v1/planner/fill' ) : '',
			'pdfUrl'    => AIWW_URL . 'assets/pdfjs/',
			'match'     => class_exists( 'AIWW_Planner_Assist' ) && AIWW_Planner_Assist::match_available() ? rest_url( 'aiww/v1/planner/match' ) : '',
			'account'   => class_exists( 'AIWW_Planner_Accounts' ) ? AIWW_Planner_Accounts::boot() : null,
			'payCheck'  => class_exists( 'AIWW_Planner_Assist' ) && AIWW_Planner_Assist::pay_available() ? rest_url( 'aiww/v1/planner/pay' ) : '',
		);
	}

	/** Average full-time pay by occupation, from ABS data, to start the ROI estimate from. */
	public static function pay() {
		$path = AIWW_DIR . 'data/occupation-pay.json';
		$d    = is_readable( $path ) ? json_decode( file_get_contents( $path ), true ) : null;
		return is_array( $d ) && isset( $d['pay'] ) ? $d : array( 'source' => '', 'url' => '', 'pay' => array() );
	}

	/**
	 * The guided interview: its questions, built-in explanations, starting
	 * levels and example teams. One file, read by the page and by the
	 * question helper, so the AI is told exactly what the person sees.
	 */
	public static function interview() {
		if ( null === self::$interview ) {
			$path            = AIWW_DIR . 'data/planner-interview.json';
			$d               = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$interview = is_array( $d ) ? $d : array();
		}
		return self::$interview;
	}

	public static function view() {
		wp_enqueue_script( 'aiww-accounts', AIWW_URL . 'assets/aiww-accounts.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-interview', AIWW_URL . 'assets/aiww-interview.js', array( 'aiww-accounts' ), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-pd', AIWW_URL . 'assets/aiww-pd.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-titles', AIWW_URL . 'assets/aiww-titles.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-roster', AIWW_URL . 'assets/aiww-roster.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-compare', AIWW_URL . 'assets/aiww-compare.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-planner', AIWW_URL . 'assets/aiww-planner.js', array( 'aiww-titles', 'aiww-interview', 'aiww-pd', 'aiww-roster', 'aiww-compare' ), AIWW_VERSION, true );
		$json = wp_json_encode( self::boot_data(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		$h    = '<details class="aiww-panel aiww-plan-notice"><summary><span><strong>' . esc_html__( 'Experimental and indicative only.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Your answers stay in this browser unless you save them to an account. Read the limits, Fair Work and privacy notes', 'ai-workwatch' ) . '</span></summary>' . self::caveat()
			. AIWW_Employer::fair_work()
			. '<p class="aiww-note">' . esc_html__( 'Your organisation, roles, figures and answers stay in this browser and are not sent to this site or anyone else, unless you save the plan to an account or use an AI helper. A plan you save to an account is kept on this website with your email address, name and organisation details, and later changes to it are saved there too, until you delete the plan or your account. The site\'s admin screens show those details and the names and dates of your plans, not your answers. When you ask a question or have it fill something in, what you wrote, the question you are on and your answers about type of work, size and AI level go to an AI model through OpenRouter. A position description you open or paste is read in this browser and is not sent or kept. If you ask for its duties to be matched to official tasks, only the duties you ticked and the occupation go to an AI model through OpenRouter. When you check pay, your role titles and type of work go to an AI web search, and what it finds is kept on this site for a month without anything about you. Use Export to keep a copy, and Start over to remove the plan you have open from this browser. Other organisations you saved stay until you delete them on the start page.', 'ai-workwatch' ) . '</p></details>';
		$h   .= '<div id="aiww-planner" class="aiww-planner" data-boot="aiww-planner-data"><p class="aiww-empty">' . esc_html__( 'The Detailed workplace planner needs JavaScript. The Quick role check and Quick workforce analysis work without it.', 'ai-workwatch' ) . '</p></div>';
		$h   .= '<script type="application/json" id="aiww-planner-data">' . $json . '</script>';
		$h   .= class_exists( 'AIWW_Payroll' ) ? AIWW_Payroll::panel( false ) : '';
		return $h;
	}
}
