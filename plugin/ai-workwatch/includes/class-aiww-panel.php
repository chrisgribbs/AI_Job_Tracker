<?php
/**
 * Multi-model comparison (methodology section 6).
 *
 * The pre-registered hypotheses and forecast questions in
 * data/hypotheses.json are put to one model from each of five providers
 * through the site's OpenRouter connection. Every model gets the same
 * prompt and the same data packet, at temperature 0, once per run, and
 * each answer is published under its exact model id.
 *
 * Each model gives: its expected verdict and probability for each
 * hypothesis, an 80% range for each forecast, a description of the trend
 * it sees in each series, and a review of the method and of the outcomes
 * so far.
 *
 * These are model judgements, never statistics. Nothing a model returns is
 * used to compute an estimate, interval or chart: charts are drawn from the
 * ABS observations, baselines come from the data file (computed in code),
 * and the models are scored in code (Brier score, interval score) when
 * results arrive. No AI call is ever made on a page view.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Panel {

	const OPT            = 'aiww_hypotheses';
	const RUNS_OPT       = 'aiww_panel_runs';
	const PROMPT_VERSION = 'panel-v3';
	const KEEP_RUNS      = 24;
	const MAX_TOKENS     = 4000;
	const ALPHA          = 0.2; // 80% ranges.
	const VERDICTS       = array( 'supported', 'rejected', 'inconclusive' );
	const DIRECTIONS     = array( 'rising', 'falling', 'flat', 'mixed' );

	/** Fixed reason categories, so differences between models can be counted in code. */
	const REASON_TAGS = array(
		'overseas_evidence'     => 'evidence from overseas studies',
		'australian_evidence'   => 'Australian evidence so far',
		'short_post_period'     => 'too little time since 2022',
		'exposure_not_adoption' => 'exposure is not actual AI use',
		'business_cycle'        => 'the business cycle',
		'data_limitations'      => 'limits of the data',
		'statistical_power'     => 'too few occupations or noisy estimates',
		'trend_continuation'    => 'recent trends continuing',
		'structural_change'     => 'structural or policy change',
		'other'                 => 'other reasons',
	);
	const WEAKNESS_TAGS = array(
		'exposure_measure'     => 'the exposure measure',
		'confounding'          => 'confounding shocks',
		'data_quality'         => 'data quality',
		'classification_break' => 'the occupation classification break',
		'short_post_period'    => 'the short post-2022 period',
		'statistical_power'    => 'statistical power',
		'pre_trends'           => 'differing pre-trends',
		'aggregation'          => 'aggregation hiding effects',
		'forecast_model'       => 'the forecast model',
		'model_judgement'      => 'reliance on AI model judgement',
		'other'                => 'other',
	);
	const OUTLIER_P   = 0.25; // A model this far from the median probability is explained individually.
	const MIN_ROBUST  = 4;    // Answers needed before a consensus can be called robust.

	/** OpenRouter provider prefix => public name. */
	const PROVIDER_NAMES = array(
		'deepseek'  => 'DeepSeek',
		'anthropic' => 'Claude (Anthropic)',
		'openai'    => 'ChatGPT (OpenAI)',
		'qwen'      => 'Qwen',
		'mistralai' => 'Mistral',
	);

	public static function init() {
		self::raise_old_cap();
		add_shortcode( 'ai_workwatch_model_panel', array( __CLASS__, 'shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'route' ) );
		add_action( self::BG_HOOK, array( __CLASS__, 'run_background' ) );
	}

	const BG_HOOK     = 'aiww_panel_run_bg';
	const RUNNING_OPT = 'aiww_panel_running';
	const RESULT_OPT  = 'aiww_panel_result';
	const STALE_AFTER = 1800; // A run marked as running for longer than this is treated as dead.
	const PROGRESS_OPT = 'aiww_panel_progress';
	const STALL_AFTER  = 420; // Seconds with no step moving before a run is reported as stopped.

	/**
	 * Live progress of the current or last run, for the admin progress bar.
	 * $set merges into the stored state; $step appends a finished step.
	 */
	public static function progress( array $set = array(), $step = null ) {
		$p = get_option( self::PROGRESS_OPT, array() );
		$p = is_string( $p ) ? json_decode( $p, true ) : $p;
		$p = is_array( $p ) ? $p : array();
		if ( ! $set && null === $step ) {
			return $p;
		}
		if ( ! empty( $set['reset'] ) ) {
			$p = array( 'state' => 'running', 'started' => time(), 'done' => 0, 'total' => 0, 'now' => '', 'now_since' => time(), 'steps' => array(), 'summary' => '' );
			unset( $set['reset'] );
		}
		$p = array_merge( $p, $set );
		if ( null !== $step ) {
			$step['secs'] = max( 0, time() - (int) ( $p['now_since'] ?? time() ) );
			$p['steps'][] = $step;
			$p['done']    = count( $p['steps'] );
		}
		if ( isset( $set['now'] ) ) {
			$p['now_since'] = time();
		}
		update_option( self::PROGRESS_OPT, wp_json_encode( $p ), false );
		return $p;
	}

	/**
	 * Start a run in the background (WP-Cron), so the admin request returns at once
	 * and never hits a proxy timeout such as Cloudflare's 100 seconds.
	 */
	public static function start_background( $trigger = 'manual' ) {
		$cur = get_option( self::RUNNING_OPT, array() );
		if ( is_array( $cur ) && ! empty( $cur['since'] ) && time() - (int) $cur['since'] < self::STALE_AFTER ) {
			return new WP_Error( 'aiww_panel', 'A model comparison is already running. Refresh this page in a few minutes.' );
		}
		update_option( self::RUNNING_OPT, array( 'since' => time(), 'trigger' => $trigger ), false );
		self::progress( array( 'reset' => true, 'now' => 'Waiting for the background job to start (WP-Cron)' ) );
		wp_clear_scheduled_hook( self::BG_HOOK, array( $trigger ) );
		wp_schedule_single_event( time(), self::BG_HOOK, array( $trigger ) );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		return true;
	}

	public static function run_background( $trigger = 'manual' ) {
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$r = self::run( $trigger );
		delete_option( self::RUNNING_OPT );
		update_option( self::RESULT_OPT, array( 'time' => time(), 'message' => self::summary( $r ) ), false );
		self::progress( array( 'state' => is_wp_error( $r ) ? 'failed' : 'done', 'now' => '', 'summary' => self::summary( $r ), 'finished' => time() ) );
		if ( ! is_wp_error( $r ) && class_exists( 'AIWW_Events' ) ) {
			AIWW_Events::flush_cache();
		}
	}

	/** The inside of the progress box; also sent to the page while it polls. */
	public static function progress_html( array $p ) {
		$state = $p['state'] ?? 'running';
		$total = max( 1, (int) ( $p['total'] ?? 0 ) );
		$done  = min( $total, (int) ( $p['done'] ?? 0 ) );
		$pct   = 'running' === $state ? (int) round( 100 * $done / $total ) : 100;
		$title = array( 'running' => 'Model comparison running', 'done' => 'Model comparison finished', 'failed' => 'Model comparison failed' )[ $state ] ?? 'Model comparison';
		$h     = '<div class="aiww-progress-in is-' . esc_attr( $state ) . '"><strong>' . esc_html( $title ) . '</strong>';
		if ( ! empty( $p['started'] ) ) {
			$h .= ' <span class="description">started ' . esc_html( wp_date( 'g:i:s a', (int) $p['started'] ) ) . ( 'running' === $state ? ', ' . esc_html( human_time_diff( (int) $p['started'] ) ) . ' ago' : '' ) . '</span>';
		}
		$h .= '<div class="aiww-bar" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="width:' . $pct . '%"></span></div>';
		$h .= '<div>' . esc_html( sprintf( 'Step %d of %d', min( $total, $done + ( 'running' === $state ? 1 : 0 ) ), $total ) ) . '</div>';
		if ( 'running' === $state && ! empty( $p['now'] ) ) {
			$h .= '<div class="aiww-now">' . esc_html( $p['now'] ) . '… <span class="description">(' . esc_html( human_time_diff( (int) ( $p['now_since'] ?? time() ) ) ) . ')</span></div>';
		}
		$h .= '<ul class="aiww-steps-log">';
		foreach ( (array) ( $p['steps'] ?? array() ) as $s ) {
			$h .= '<li><span class="' . ( ! empty( $s['ok'] ) ? 'aiww-ok">✓' : 'aiww-bad">✗' ) . '</span> ' . esc_html( $s['label'] ?? '' ) . ( ! empty( $s['detail'] ) ? ': ' . esc_html( $s['detail'] ) : '' ) . ' <span class="description">(' . (int) ( $s['secs'] ?? 0 ) . 's)</span></li>';
		}
		$h .= '</ul>';
		if ( 'running' !== $state && ! empty( $p['summary'] ) ) {
			$h .= '<p class="' . ( 'done' === $state ? 'aiww-ok' : 'aiww-bad' ) . '"><strong>' . esc_html( $p['summary'] ) . '</strong></p>';
		}
		return $h . '</div>';
	}

	/** Percent change from a log difference, signed, one decimal. */
	private static function lpct( $l ) {
		return sprintf( '%+.1f%%', 100 * ( exp( (float) $l ) - 1 ) );
	}

	/** "2026-02" as "February 2026". */
	private static function month( $ym ) {
		return preg_match( '/^(\d{4})-(\d{2})$/', (string) $ym, $m ) ? gmdate( 'F Y', gmmktime( 0, 0, 0, (int) $m[2], 1, (int) $m[1] ) ) : (string) $ym;
	}

	/** "0.4% below" or "1.2% above" from a log difference. */
	private static function updown( $l ) {
		$v = 100 * ( exp( (float) $l ) - 1 );
		return sprintf( $v < 0 ? __( '%s%% below', 'ai-workwatch' ) : __( '%s%% above', 'ai-workwatch' ), number_format( abs( $v ), 1 ) );
	}

	/**
	 * Direction of a 95% interval: 'lower' or 'higher' if it excludes zero, else 'unclear'.
	 * Pure, for the summary wording.
	 */
	public static function direction( array $g ) {
		if ( $g['hi95'] < 0 ) {
			return 'lower';
		}
		return $g['lo95'] > 0 ? 'higher' : 'unclear';
	}

	/**
	 * The main report: a headline and a plain-English summary of what has been found,
	 * what has not been tested yet, and the study's limits. Built in code from the
	 * computed trends and the hypothesis status, so it updates with the data.
	 */
	public static function report( $trends = null ) {
		$trends = null === $trends ? AIWW_Trends::results() : $trends;
		$q      = self::questions();
		$ds     = (array) ( $trends['datasets'] ?? array() );
		$emp    = $ds['employment']['gradient']['deviation_weighted'] ?? null;
		$ads    = $ds['ads']['gradient']['deviation_weighted'] ?? null;
		$de     = $emp ? self::direction( $emp ) : null;
		$da     = $ads ? self::direction( $ads ) : null;
		$tested = count( array_filter( $q['hypotheses'], static function ( $h ) {
			return ! empty( $h['result'] );
		} ) );

		if ( null === $emp && null === $ads ) {
			$head = __( 'The data is loading: no findings yet.', 'ai-workwatch' );
		} elseif ( 'lower' === $de && 'lower' === $da ) {
			$head = __( 'Jobs and job ads are both falling behind in the occupations most exposed to AI.', 'ai-workwatch' );
		} elseif ( 'lower' === $de ) {
			$head = __( 'Employment is falling behind in the occupations most exposed to AI.', 'ai-workwatch' );
		} elseif ( 'lower' === $da ) {
			$head = __( 'Early warning sign: job ads are falling fastest in AI-exposed jobs, but employment shows no AI effect yet.', 'ai-workwatch' );
		} else {
			$head = __( 'No clear AI effect on Australian jobs yet.', 'ai-workwatch' );
		}

		// The formal tests outrank the descriptive figures: while none is Supported,
		// the headline says so, whatever the descriptive intervals show.
		$supported = array_filter( $q['hypotheses'], static function ( $h ) {
			return 'supported' === ( $h['result']['verdict'] ?? '' );
		} );
		if ( $tested > 0 && ! $supported && ( null !== $emp || null !== $ads ) ) {
			$head = 'lower' === $da
				? __( 'No clear AI effect on Australian jobs yet. Job ads have fallen most in the jobs most open to AI, but we cannot yet say AI is the cause.', 'ai-workwatch' )
				: __( 'No clear AI effect on Australian jobs yet: the formal tests are inconclusive.', 'ai-workwatch' );
		}

		$known = (array) ( $q['findings'] ?? array() );
		$first = array(); // Plain figures computed from the loaded data, by outcome.
		$fig   = array(); // The matching technical figures.
		if ( $emp ) {
			$e                   = $ds['employment'];
			$fig['employment'][] = sprintf(
				/* translators: 1: latest period, 2: change per SD, 3: low, 4: high, 5: occupations */
				__( 'Latest data, %1$s: employment stood %2$s its own 2014 to 2019 path for each step up in exposure (95%% range %3$s to %4$s, %5$d occupations). %6$s', 'ai-workwatch' ),
				self::month( $e['latest'] ), self::updown( $emp['slope'] ), self::lpct( $emp['lo95'] ), self::lpct( $emp['hi95'] ), (int) $e['occupations'],
				'unclear' === $de ? __( 'That range includes zero, so there is no measurable AI effect on employment yet.', 'ai-workwatch' ) : ( 'lower' === $de ? __( 'The whole range is below zero.', 'ai-workwatch' ) : __( 'The whole range is above zero.', 'ai-workwatch' ) )
			);
		}
		if ( $ads ) {
			$ln = $trends['lines']['ads'] ?? null;
			if ( ! empty( $ln['most']['index'] ) && ! empty( $ln['least']['index'] ) ) {
				$first['ads'] = sprintf(
					/* translators: 1: base month, 2: latest month, 3: "fell 39.0%" for the most exposed fifth, 4: the same for the least exposed fifth */
					__( 'From %1$s to %2$s, online job ads %3$s in the fifth of jobs most open to AI. In the fifth least open to it, they %4$s.', 'ai-workwatch' ),
					self::month( $ln['base'] ), self::month( $ln['latest'] ),
					self::moved( end( $ln['most']['index'] ) - 100 ), self::moved( end( $ln['least']['index'] ) - 100 )
				);
				$fig['ads'][] = __( 'Each fifth holds a fifth of 2021 employment, ranked by exposure score.', 'ai-workwatch' );
			}
			$fig['ads'][] = sprintf(
				/* translators: 1: latest period, 2: change per SD, 3: low, 4: high */
				__( 'Latest data, %1$s: job ads stood %2$s their own 2014 to 2019 path for each step up in exposure (95%% range %3$s to %4$s). %5$s', 'ai-workwatch' ),
				self::month( $ds['ads']['latest'] ), self::updown( $ads['slope'] ), self::lpct( $ads['lo95'] ), self::lpct( $ads['hi95'] ),
				'unclear' === $da ? __( 'The range includes zero, so this is not yet a measurable effect.', 'ai-workwatch' ) : __( 'That range does not include zero, but this figure only describes the data. It is not one of the formal tests, and job ads have moved this much for other reasons before.', 'ai-workwatch' )
			);
		}

		$h  = '<section class="aiww-report"><p class="aiww-kicker">' . esc_html__( 'Our study: main findings so far', 'ai-workwatch' ) . '</p>';
		$h .= '<h2 class="aiww-headline">' . esc_html( $head ) . '</h2>';
		$h .= '<p class="aiww-lead">' . esc_html__( 'Is AI changing work in Australia? To find out, we compare jobs that AI could do a lot of, such as general clerks, receptionists and accountants, with jobs it could do little of, such as carers, truck drivers and electricians. If AI were already replacing people, the first group should be falling behind the second.', 'ai-workwatch' ) . '</p>';
		$h .= '<p>' . esc_html__( 'The figures are official: employment from the Australian Bureau of Statistics (ABS), and online job ads and AI exposure scores from Jobs and Skills Australia. "Open to AI" or "exposed" means AI could do more of the job\'s tasks. It does not mean AI is doing them.', 'ai-workwatch' ) . '</p>';
		$h .= '<h3>' . esc_html__( 'What we have found', 'ai-workwatch' ) . '</h3>';
		if ( ! $emp && ! $ads && ! $known && empty( $q['leading'] ) ) {
			$h .= '<p class="aiww-empty">' . esc_html__( 'The historical data has not been loaded yet.', 'ai-workwatch' ) . '</p>';
		} else {
			if ( $known ) {
				foreach ( $known as $id => $x ) {
					$h .= self::finding( $x['title'], array_merge( array_filter( array( $first[ $id ] ?? '' ) ), $x['plain'] ), $x['meaning'], array_merge( $x['detail'], $fig[ $id ] ?? array() ) );
				}
			} else { // Feed synced before findings had plain wording.
				$h .= self::finding( '', array_merge( $q['leading'] ?? array(), array_values( $first ) ), '', array_merge( $fig['employment'] ?? array(), $fig['ads'] ?? array() ) );
			}
			$h .= '<p class="aiww-note">' . esc_html__( 'ChatGPT was released publicly on 30 November 2022.', 'ai-workwatch' ) . ' <a href="https://openai.com/index/chatgpt/" target="_blank" rel="noopener">' . esc_html__( 'OpenAI\'s announcement', 'ai-workwatch' ) . '</a></p>';
		}
		$h .= self::tests_summary( $q, $tested ) . self::glossary();
		$h .= '<h3>' . esc_html__( 'Limits of the study', 'ai-workwatch' ) . '</h3><ul class="aiww-limits">';
		foreach ( array(
			__( 'It shows patterns, not proof of cause: other changes since 2022, such as interest rates or the end of the post-COVID hiring boom, may also hit some occupations harder.', 'ai-workwatch' ),
			__( 'Exposure measures what AI could do in a job, not whether employers are actually using it.', 'ai-workwatch' ),
			__( 'Occupation-level employment comes from a survey and is noisy for small jobs; the ABS stopped publishing it at this detail after February 2026.', 'ai-workwatch' ),
			__( 'Job ads measure hiring plans, not jobs, and cover only online ads.', 'ai-workwatch' ),
			__( 'Small effects would usually be missed. The tests can reliably pick up only a difference of about 6.5% in employment, or 15% in job ads, for each step up in exposure, so "inconclusive" is the result to expect while effects are small.', 'ai-workwatch' ),
			__( 'Exposure scores were measured in 2025 and applied to every year, so they assume occupations ranked the same in 2022.', 'ai-workwatch' ),
			__( 'It has less data than the large US studies. Stanford, for example, uses payroll records for millions of workers.', 'ai-workwatch' ),
		) as $l ) {
			$h .= '<li>' . esc_html( $l ) . '</li>';
		}
		$h .= '</ul>';
		if ( ! empty( $trends['time'] ) ) {
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Figures computed in code from the data loaded on %s; they update when new data arrives.', 'ai-workwatch' ), $trends['time'] ) ) . '</p>';
		}
		return $h . '</section>';
	}

	/** "fell 39.0%", "rose 2.1%" or "did not change" from a percent change. */
	private static function moved( $pct ) {
		if ( abs( $pct ) < 0.05 ) {
			return __( 'did not change', 'ai-workwatch' );
		}
		return sprintf( $pct < 0 ? __( 'fell %s%%', 'ai-workwatch' ) : __( 'rose %s%%', 'ai-workwatch' ), number_format( abs( $pct ), 1 ) );
	}

	/** One finding: plain words, what it means, and the technical figures folded beneath. */
	private static function finding( $title, array $plain, $meaning, array $detail ) {
		$h = '<div class="aiww-finding">' . ( $title ? '<h4>' . esc_html( $title ) . '</h4>' : '' );
		foreach ( $plain as $p ) {
			$h .= '<p>' . esc_html( $p ) . '</p>';
		}
		if ( $meaning ) {
			$h .= '<p class="aiww-meaning"><strong>' . esc_html__( 'What this means:', 'ai-workwatch' ) . '</strong> ' . esc_html( $meaning ) . '</p>';
		}
		return $h . self::technical( $detail ) . '</div>';
	}

	/** Technical figures in a closed panel, for research readers. */
	private static function technical( array $lines, $label = '' ) {
		if ( ! $lines ) {
			return '';
		}
		$h = '<details class="aiww-figs aiww-tech"><summary>' . esc_html( $label ? $label : __( 'The figures, for research readers', 'ai-workwatch' ) ) . '</summary><ul>';
		foreach ( $lines as $l ) {
			$h .= '<li>' . esc_html( $l ) . '</li>';
		}
		return $h . '</ul></details>';
	}

	/** The research terms used on the page, each in plain words. */
	private static function glossary() {
		$h = '<details class="aiww-figs aiww-tech"><summary>' . esc_html__( 'What the research terms mean', 'ai-workwatch' ) . '</summary><dl>';
		foreach ( array(
			array( __( 'Exposure', 'ai-workwatch' ), __( 'A score from 0 to 1 by Jobs and Skills Australia for how far AI could do a job\'s tasks. It is not how much AI is used, and not the chance of losing the job.', 'ai-workwatch' ) ),
			array( __( 'One step up in exposure', 'ai-workwatch' ), __( 'One standard deviation, a common measure of how spread out scores are. Here it is about 0.16, roughly the gap between accountants (0.54) and general clerks (0.71).', 'ai-workwatch' ) ),
			array( __( '95% range', 'ai-workwatch' ), __( 'The range of true values that fit the data reasonably well. If it includes zero, no difference at all also fits, so we do not call it an effect. Researchers call it a 95% confidence interval.', 'ai-workwatch' ) ),
			array( __( '2014 to 2019 path', 'ai-workwatch' ), __( 'Where a job would be now if it had kept growing or shrinking as it did in those years. Comparing each job with its own path strips out changes that were already under way before COVID.', 'ai-workwatch' ) ),
			array( __( 'Placebo-date test', 'ai-workwatch' ), __( 'A check on the method. We run the same test on real figures from earlier years, as if AI had arrived then. Generative AI cannot be the cause of anything it finds, so it shows how much the figures move for other reasons.', 'ai-workwatch' ) ),
			array( __( 'Inconclusive', 'ai-workwatch' ), __( 'The data cannot tell a small AI effect from none. It is not a finding of no effect.', 'ai-workwatch' ) ),
		) as $t ) {
			$h .= '<dt>' . esc_html( $t[0] ) . '</dt><dd>' . esc_html( $t[1] ) . '</dd>';
		}
		return $h . '</dl></details>';
	}

	/** The formal tests in plain words: when they were fixed, what they found, and the detail beneath. */
	public static function tests_summary( array $q, $tested ) {
		$n     = count( $q['hypotheses'] );
		$fixed = $q['fixed'] ?? null;
		$when  = $fixed ? sprintf( __( 'The hypotheses and their tests were fixed on %s, before the tests were run, and the record is public in the code history.', 'ai-workwatch' ), self::day( $fixed['date'] ) ) : '';
		if ( 0 === $tested ) {
			return '<p>' . esc_html( trim( sprintf( __( 'These are descriptive patterns. The formal tests (%1$d hypotheses, H1 to H%1$d below) have not been run yet. %2$s Every result will be published, including "no effect".', 'ai-workwatch' ), $n, $when ) ) ) . '</p>';
		}
		$count = array( 'supported' => 0, 'rejected' => 0, 'inconclusive' => 0 );
		$by    = array();
		foreach ( $q['hypotheses'] as $hy ) {
			if ( $hy['result'] ) {
				$count[ $hy['result']['verdict'] ]++;
				$by[ $hy['id'] ] = $hy['result']['verdict'];
			}
		}
		$plain  = array(
			__( 'Before testing, we wrote down our questions (called hypotheses) and the rules for what would count as an answer, so we could not change our minds after seeing the results.', 'ai-workwatch' ),
			sprintf(
				/* translators: 1: tested, 2: total, 3: supported, 4: rejected, 5: inconclusive */
				__( 'We have now tested %1$d of the %2$d: %3$d supported, %4$d rejected (no effect of a size that matters) and %5$d inconclusive.', 'ai-workwatch' ),
				$tested, $n, $count['supported'], $count['rejected'], $count['inconclusive']
			) . ( $count['inconclusive'] > 0 ? ' ' . __( '"Inconclusive" means the data cannot yet tell a small AI effect from none. It is not the same as "no effect".', 'ai-workwatch' ) : '' ),
		);
		$detail = array_filter( array( $when ) );
		if ( $count['inconclusive'] === $tested ) {
			$detail[] = __( 'The check of statistical power, done before the tests, expected inconclusive results for effects this small.', 'ai-workwatch' );
		}
		if ( isset( $by['H6'] ) && 'rejected' !== $by['H6'] ) {
			$plain[]  = __( 'We also tested the method itself, by running it as if AI had arrived in late 2018. It should have found nothing. The figures were too noisy to be sure of that, so under our own rules none of the main results can yet be treated as credible evidence about AI, for or against.', 'ai-workwatch' );
			$detail[] = __( 'That check is the placebo test, H6. Its start date is four years before ChatGPT\'s release on 30 November 2022. It was not passed because the range of its estimate is wider than the smallest effect it had to rule out. Under the rules fixed in advance, none of H1 to H5 can yet be treated as credible evidence about AI, whatever its estimate.', 'ai-workwatch' );
		}
		$title = $count['inconclusive'] === $tested ? __( 'Our formal tests: no clear answer yet', 'ai-workwatch' ) : __( 'Our formal tests', 'ai-workwatch' );
		return self::finding( $title, $plain, '', $detail );
	}

	/** A hypothesis label with a hover (and keyboard-focus) explanation in plain English. */
	public static function hlabel( array $hy ) {
		$tip = ! empty( $hy['plain'] ) ? $hy['plain'] : $hy['statement'];
		return '<span class="aiww-hlabel" tabindex="0" aria-label="' . esc_attr( $hy['id'] . ': ' . $tip ) . '" data-tip="' . esc_attr( $tip ) . '">' . esc_html( $hy['id'] ) . '</span>';
	}

	/** One line on how a run went. */
	public static function summary( $r ) {
		if ( is_wp_error( $r ) ) {
			return $r->get_error_message();
		}
		$ok = count( array_filter( $r['answers'], static function ( $a ) {
			return ! empty( $a['ok'] );
		} ) );
		return sprintf( 'Model comparison run: %d of %d models answered, cost $%.4f.', $ok, count( $r['answers'] ), $r['cost_usd'] );
	}

	/** Running state for the admin page: array( running, since, last ). */
	public static function status() {
		$cur = get_option( self::RUNNING_OPT, array() );
		$run = is_array( $cur ) && ! empty( $cur['since'] ) && time() - (int) $cur['since'] < self::STALE_AFTER;
		$prog = self::progress();
		$idle = time() - (int) ( $prog['now_since'] ?? time() );
		if ( $run && 'running' === ( $prog['state'] ?? '' ) && $idle > self::STALL_AFTER ) {
			// No step has moved for longer than two full attempts at one model: the host stopped the run.
			delete_option( self::RUNNING_OPT );
			$run             = false;
			$prog['state']   = 'failed';
			$prog['summary'] = sprintf( 'No progress for %d minutes while "%s". The web host most likely stopped the background job (a PHP time limit). Try again; if it keeps happening, ask your host to raise max_execution_time for WP-Cron.', (int) round( $idle / 60 ), rtrim( (string) ( $prog['now'] ?? '' ), '.' ) );
			update_option( self::PROGRESS_OPT, wp_json_encode( $prog ), false );
		}
		if ( ! $run && 'running' === ( $prog['state'] ?? '' ) ) {
			$prog['state']   = 'failed';
			$prog['summary'] = 'The run stopped without finishing (the server may have ended it). See the error log below.';
		}
		return array( 'running' => $run, 'since' => $run ? (int) $cur['since'] : 0, 'last' => get_option( self::RESULT_OPT, array() ), 'progress' => $prog );
	}

	/* ------------------------------- Feed ------------------------------- */

	/** Called from AIWW_Feed::sync(). */
	public static function sync( array $report ) {
		$json = AIWW_Feed::fetch_json( 'data/hypotheses.json' );
		if ( is_wp_error( $json ) ) {
			$report['errors'][] = $json->get_error_message();
		} elseif ( is_array( $json ) ) {
			$clean = self::clean( $json );
			AIWW_Feed::save( self::OPT, $clean );
			$report['hypotheses'] = count( $clean['hypotheses'] ) + count( $clean['forecasts'] );
		}
		return class_exists( 'AIWW_Trends' ) ? AIWW_Trends::sync_history( $report ) : $report;
	}

	private static function txt( $v ) {
		return sanitize_textarea_field( (string) $v );
	}

	private static function num( $v ) {
		return is_numeric( $v ) ? (float) $v : null;
	}

	/** The informal date-stamp: when the hypotheses were fixed, and the public commit that shows it. */
	private static function fixed( $f ) {
		if ( ! is_array( $f ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $f['date'] ?? '' ) ) ) {
			return null;
		}
		$url = (string) ( $f['url'] ?? '' );
		return array(
			'date'   => $f['date'],
			'commit' => preg_replace( '/[^A-Za-z0-9._-]/', '', (string) ( $f['tag'] ?? ( $f['commit'] ?? '' ) ) ),
			'url'    => preg_match( '#^https://github\.com/[A-Za-z0-9._/-]+$#', $url ) ? $url : '',
			'note'   => self::txt( $f['note'] ?? '' ),
		);
	}

	/** The main findings: plain words first, the technical figures kept apart. Keyed by outcome. */
	private static function findings( $list ) {
		$texts = static function ( $v ) {
			return array_values( array_filter( array_map( static function ( $x ) { return is_scalar( $x ) ? self::txt( $x ) : ''; }, is_array( $v ) ? $v : array() ), 'strlen' ) );
		};
		$out   = array();
		foreach ( is_array( $list ) ? $list : array() as $x ) {
			$id    = is_array( $x ) ? sanitize_key( (string) ( $x['id'] ?? '' ) ) : '';
			$plain = $id ? $texts( $x['plain'] ?? null ) : array();
			if ( $plain && '' !== trim( (string) ( $x['title'] ?? '' ) ) ) {
				$out[ $id ] = array( 'title' => self::txt( $x['title'] ), 'plain' => $plain, 'meaning' => self::txt( $x['meaning'] ?? '' ), 'detail' => $texts( $x['detail'] ?? null ) );
			}
		}
		return $out;
	}

	/** The hindsight check of the method (docs/BACKTEST.md): what it found and the rules it added. */
	private static function backtest( $b ) {
		if ( ! is_array( $b ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $b['date'] ?? '' ) ) || '' === trim( (string) ( $b['summary'] ?? '' ) ) ) {
			return null;
		}
		$list = static function ( $v ) {
			return array_values( array_filter( array_map( static function ( $x ) { return is_scalar( $x ) ? self::txt( $x ) : ''; }, is_array( $v ) ? $v : array() ), 'strlen' ) );
		};
		$url = (string) ( $b['url'] ?? '' );
		return array(
			'date'       => $b['date'],
			'title'      => sanitize_text_field( (string) ( $b['title'] ?? '' ) ),
			'summary'    => self::txt( $b['summary'] ),
			'findings'   => $list( $b['findings'] ?? null ),
			'rules'      => $list( $b['rules'] ?? null ),
			'rules_note' => self::txt( $b['rules_note'] ?? '' ),
			'url'        => preg_match( '#^https://github\.com/[A-Za-z0-9._/-]+$#', $url ) ? $url : '',
		);
	}

	/** The hindsight check as a short block on the Research page. */
	private static function render_backtest( array $b, $review = false ) {
		$h = '<div class="aiww-backtest"><h4>' . esc_html( $b['title'] ? $b['title'] : ( $review ? __( 'Checks added after the literature review', 'ai-workwatch' ) : __( 'Hindsight check', 'ai-workwatch' ) ) ) . '</h4><p>' . esc_html( $b['summary'] ) . '</p>';
		$h .= '<details class="aiww-figs aiww-tech"><summary>' . esc_html__( 'What the checks found, for research readers', 'ai-workwatch' ) . '</summary>';
		if ( $b['findings'] ) {
			$h .= '<ul>';
			foreach ( $b['findings'] as $f ) {
				$h .= '<li>' . esc_html( $f ) . '</li>';
			}
			$h .= '</ul>';
		}
		if ( $b['rules'] ) {
			$h .= '<p><strong>' . ( $review ? esc_html__( 'Checks added to the method:', 'ai-workwatch' ) : esc_html__( 'Rules added for every test from now on:', 'ai-workwatch' ) ) . '</strong></p><ol>';
			foreach ( $b['rules'] as $r ) {
				$h .= '<li>' . esc_html( $r ) . '</li>';
			}
			$h .= '</ol>';
		}
		$h .= '<p class="aiww-note">' . esc_html( $b['rules_note'] ) . ( $b['url'] ? ' <a href="' . esc_url( $b['url'] ) . '">' . ( $review ? esc_html__( 'The review and full figures', 'ai-workwatch' ) : esc_html__( 'Full back-test and figures', 'ai-workwatch' ) ) . '</a>.' : '' ) . '</p>';
		return $h . '</details></div>';
	}

	/** "20 December 2026" from a Y-m-d date. */
	public static function day( $ymd ) {
		$t = strtotime( $ymd . ' 12:00:00 UTC' );
		return $t ? gmdate( 'j F Y', $t ) : $ymd;
	}

	/** Clean the data file. A forecast without a complete baseline range is dropped. */
	public static function clean( array $d ) {
		$out = array(
			'version'       => sanitize_text_field( (string) ( $d['version'] ?? '' ) ),
			'updated'       => sanitize_text_field( (string) ( $d['updated'] ?? '' ) ),
			'status'        => sanitize_key( (string) ( $d['status'] ?? 'draft' ) ),
			'intro'         => self::txt( $d['intro'] ?? '' ),
			'method'        => self::txt( $d['method'] ?? '' ),
			'verdict_rules' => self::txt( $d['verdict_rules'] ?? '' ),
			'fixed'         => self::fixed( $d['fixed'] ?? null ),
			'backtest'      => self::backtest( $d['backtest'] ?? null ),
			'review'        => self::backtest( $d['review'] ?? null ),
			'amendment'     => self::backtest( $d['amendment'] ?? null ),
			'leading'       => array_values( array_filter( array_map( static function ( $x ) {
				return is_scalar( $x ) ? self::txt( $x ) : '';
			}, is_array( $d['leading'] ?? null ) ? $d['leading'] : array() ), 'strlen' ) ),
			'findings'      => self::findings( $d['findings'] ?? null ),
			'hypotheses'    => array(),
			'forecasts'     => array(),
		);
		foreach ( (array) ( $d['hypotheses'] ?? array() ) as $h ) {
			$id = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $h['id'] ?? '' ) ) );
			if ( '' === $id || '' === trim( (string) ( $h['statement'] ?? '' ) ) ) {
				continue;
			}
			$res = null;
			if ( is_array( $h['result'] ?? null ) && in_array( $h['result']['verdict'] ?? '', self::VERDICTS, true ) ) {
				$res = array(
					'verdict'  => $h['result']['verdict'],
					'plain'    => self::txt( $h['result']['plain'] ?? '' ),
					'estimate' => self::txt( $h['result']['estimate'] ?? '' ),
					'date'     => sanitize_text_field( (string) ( $h['result']['date'] ?? '' ) ),
				);
			}
			$out['hypotheses'][] = array(
				'id'             => $id,
				'statement'      => self::txt( $h['statement'] ),
				'test'           => self::txt( $h['test'] ?? '' ),
				'smallest_effect'=> self::txt( $h['smallest_effect'] ?? '' ),
				'plain'          => self::txt( $h['plain'] ?? '' ),
				'result'         => $res,
			);
		}
		foreach ( (array) ( $d['forecasts'] ?? array() ) as $f ) {
			$id = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $f['id'] ?? '' ) ) );
			$b  = (array) ( $f['baseline'] ?? array() );
			$lo = self::num( $b['lo80'] ?? null );
			$hi = self::num( $b['hi80'] ?? null );
			if ( '' === $id || null === $lo || null === $hi || $lo > $hi || ! preg_match( '/^\d{4}-\d{2}$/', (string) ( $f['target_period'] ?? '' ) ) ) {
				continue;
			}
			$out['forecasts'][] = array(
				'id'            => $id,
				'question'      => self::txt( $f['question'] ?? '' ),
				'dataflow'      => preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $f['dataflow'] ?? '' ) ),
				'key'           => preg_replace( '/[^A-Za-z0-9.+_]/', '', (string) ( $f['key'] ?? '' ) ),
				'target_period' => $f['target_period'],
				'unit'          => sanitize_text_field( (string) ( $f['unit'] ?? '' ) ),
				'baseline'      => array(
					'lo80'     => $lo,
					'hi80'     => $hi,
					'lo95'     => self::num( $b['lo95'] ?? null ),
					'hi95'     => self::num( $b['hi95'] ?? null ),
					'method'   => self::txt( $b['method'] ?? '' ),
					'computed' => sanitize_text_field( (string) ( $b['computed'] ?? '' ) ),
				),
			);
		}
		return $out;
	}

	public static function questions() {
		$q = get_option( self::OPT );
		return is_array( $q ) ? $q : array( 'hypotheses' => array(), 'forecasts' => array() );
	}

	/* ----------------------------- Scoring ------------------------------ */

	/**
	 * Brier score for a probability of "supported" against the verdict. The
	 * event is "Supported"; Rejected and Inconclusive both count as "not
	 * Supported", so every verdict is scored and none is left out by outcome.
	 */
	public static function brier( $p, $verdict ) {
		if ( ! is_numeric( $p ) || ! in_array( $verdict, self::VERDICTS, true ) ) {
			return null;
		}
		$o = 'supported' === $verdict ? 1.0 : 0.0;
		return ( (float) $p - $o ) ** 2;
	}

	/** Interval score (Gneiting and Raftery 2007) for a central (1 - alpha) range. Lower is better. */
	public static function interval_score( $lo, $hi, $y, $alpha = self::ALPHA ) {
		$lo = (float) $lo;
		$hi = (float) $hi;
		$y  = (float) $y;
		$s  = $hi - $lo;
		if ( $y < $lo ) {
			$s += ( 2 / $alpha ) * ( $lo - $y );
		} elseif ( $y > $hi ) {
			$s += ( 2 / $alpha ) * ( $y - $hi );
		}
		return $s;
	}

	/**
	 * Keep only well-formed parts of a model's answer, checked against the
	 * question ids. Returns [clean answer, number of items dropped].
	 */
	public static function validate( array $a, array $q ) {
		$hids    = wp_list_pluck( $q['hypotheses'], 'id' );
		$fids    = wp_list_pluck( $q['forecasts'], 'id' );
		$dropped = 0;
		$out     = array( 'hypotheses' => array(), 'forecasts' => array(), 'trends' => array(), 'method_review' => array(), 'outcome_review' => '' );
		foreach ( (array) ( $a['hypotheses'] ?? array() ) as $h ) {
			$id = strtoupper( (string) ( $h['id'] ?? '' ) );
			$p  = $h['p_supported'] ?? null;
			if ( ! in_array( $id, $hids, true ) || isset( $out['hypotheses'][ $id ] ) || ! in_array( $h['verdict'] ?? '', self::VERDICTS, true ) || ! is_numeric( $p ) || $p < 0 || $p > 1 ) {
				$dropped++;
				continue;
			}
			$out['hypotheses'][ $id ] = array( 'verdict' => $h['verdict'], 'p_supported' => round( (float) $p, 3 ), 'reason' => self::words( $h['reason'] ?? '', 60 ), 'tags' => self::tags( $h['reason_tags'] ?? array(), self::REASON_TAGS ) );
		}
		foreach ( (array) ( $a['forecasts'] ?? array() ) as $f ) {
			$id = strtoupper( (string) ( $f['id'] ?? '' ) );
			$lo = $f['lo80'] ?? null;
			$hi = $f['hi80'] ?? null;
			if ( ! in_array( $id, $fids, true ) || isset( $out['forecasts'][ $id ] ) || ! is_numeric( $lo ) || ! is_numeric( $hi ) || $lo > $hi ) {
				$dropped++;
				continue;
			}
			$out['forecasts'][ $id ] = array( 'lo80' => (float) $lo, 'hi80' => (float) $hi, 'reason' => self::words( $f['reason'] ?? '', 60 ), 'tags' => self::tags( $f['reason_tags'] ?? array(), self::REASON_TAGS ) );
		}
		foreach ( (array) ( $a['trends'] ?? array() ) as $t ) {
			$id = strtoupper( (string) ( $t['id'] ?? '' ) );
			if ( ! in_array( $id, $fids, true ) || isset( $out['trends'][ $id ] ) || ! in_array( $t['direction'] ?? '', self::DIRECTIONS, true ) ) {
				$dropped++;
				continue;
			}
			$out['trends'][ $id ] = array( 'direction' => $t['direction'], 'description' => self::words( $t['description'] ?? '', 60 ) );
		}
		$mr = (array) ( $a['method_review'] ?? array() );
		foreach ( array( 'strengths', 'weaknesses', 'suggestion' ) as $k ) {
			$out['method_review'][ $k ] = self::words( $mr[ $k ] ?? '', 80 );
		}
		$out['method_review']['tags'] = self::tags( $mr['weakness_tags'] ?? array(), self::WEAKNESS_TAGS );
		$out['outcome_review']        = self::words( $a['outcome_review'] ?? '', 80 );
		return array( $out, $dropped );
	}

	/** Up to three known tags, in order, no repeats. */
	private static function tags( $list, array $allowed ) {
		$out = array();
		foreach ( (array) $list as $t ) {
			if ( is_string( $t ) && isset( $allowed[ $t ] ) && ! in_array( $t, $out, true ) ) {
				$out[] = $t;
			}
		}
		return array_slice( $out, 0, 3 );
	}

	private static function median( array $v ) {
		sort( $v );
		$n = count( $v );
		return $n ? ( $n % 2 ? $v[ intdiv( $n, 2 ) ] : ( $v[ $n / 2 - 1 ] + $v[ $n / 2 ] ) / 2 ) : null;
	}

	/**
	 * Synthesis of the models' answers, computed in code (no model writes it).
	 *
	 * Hypotheses: consensus = median probability (robust to one extreme
	 * model); agreement = all agree / majority lean / split; robustness =
	 * the median stays on the same side of 50% whichever single model is
	 * left out, with at least MIN_ROBUST answers. Differences are explained
	 * by the reason categories each side gave, and any model more than
	 * OUTLIER_P from the median is listed with its own reason.
	 *
	 * Forecasts: consensus range = median of the low ends to median of the
	 * high ends (quantile averaging); whether all ranges overlap; models
	 * whose range misses the consensus range; distance from the statistical
	 * baseline. Method reviews: how many models raise each weakness.
	 */
	public static function synthesis( array $answers, array $q ) {
		$ok  = array_filter( $answers, static function ( $a ) {
			return ! empty( $a['ok'] );
		} );
		$out = array( 'models' => count( $ok ), 'hypotheses' => array(), 'forecasts' => array(), 'trends' => array(), 'weaknesses' => array() );
		foreach ( $q['hypotheses'] as $hy ) {
			$id = $hy['id'];
			$ps = array();
			$by = array();
			foreach ( $ok as $prov => $a ) {
				if ( isset( $a['hypotheses'][ $id ] ) ) {
					$ps[ $prov ]                                   = $a['hypotheses'][ $id ]['p_supported'];
					$by[ $a['hypotheses'][ $id ]['verdict'] ][] = $prov;
				}
			}
			if ( count( $ps ) < 2 ) {
				continue;
			}
			$med = self::median( array_values( $ps ) );
			$loo = array();
			foreach ( array_keys( $ps ) as $leave ) {
				$rest  = $ps;
				unset( $rest[ $leave ] );
				$loo[] = self::median( array_values( $rest ) );
			}
			$same_side = $med > 0.5 ? min( $loo ) > 0.5 : ( $med < 0.5 ? max( $loo ) < 0.5 : false );
			uasort( $by, static function ( $x, $y ) {
				return count( $y ) <=> count( $x );
			} );
			$top   = (string) array_key_first( $by );
			$share = count( $by[ $top ] ) / count( $ps );
			$agree = 1 === count( $by ) && max( $ps ) - min( $ps ) <= 0.2 ? 'agree' : ( $share >= 0.6 ? 'lean' : 'split' );
			// Reason categories by verdict: what each side cites that the other does not.
			$tags = array();
			foreach ( $by as $v => $provs ) {
				$tags[ $v ] = array();
				foreach ( $provs as $prov ) {
					foreach ( $ok[ $prov ]['hypotheses'][ $id ]['tags'] ?? array() as $t ) {
						$tags[ $v ][ $t ] = ( $tags[ $v ][ $t ] ?? 0 ) + 1;
					}
				}
				arsort( $tags[ $v ] );
			}
			$distinct = array();
			foreach ( $tags as $v => $counts ) {
				$others = array();
				foreach ( $tags as $v2 => $c2 ) {
					if ( $v2 !== $v ) {
						$others += $c2;
					}
				}
				$distinct[ $v ] = array_values( array_diff( array_keys( $counts ), array_keys( $others ) ) );
			}
			$outliers = array();
			foreach ( $ps as $prov => $p ) {
				if ( abs( $p - $med ) > self::OUTLIER_P ) {
					$x          = $ok[ $prov ]['hypotheses'][ $id ];
					$outliers[] = array( 'provider' => $prov, 'model' => $ok[ $prov ]['model'], 'p_supported' => $p, 'verdict' => $x['verdict'], 'reason' => $x['reason'], 'tags' => $x['tags'] ?? array() );
				}
			}
			$out['hypotheses'][ $id ] = array(
				'n'             => count( $ps ),
				'median_p'      => round( $med, 3 ),
				'p_min'         => min( $ps ),
				'p_max'         => max( $ps ),
				'leave_one_out' => array( round( min( $loo ), 3 ), round( max( $loo ), 3 ) ),
				'verdicts'      => array_map( 'count', $by ),
				'majority'      => $top,
				'agreement'     => $agree,
				'robust'        => count( $ps ) >= self::MIN_ROBUST && 'split' !== $agree && $same_side,
				'tags_by_verdict' => $tags,
				'distinct_tags' => $distinct,
				'outliers'      => $outliers,
			);
		}
		foreach ( $q['forecasts'] as $f ) {
			$id = $f['id'];
			$r  = array();
			foreach ( $ok as $prov => $a ) {
				if ( isset( $a['forecasts'][ $id ] ) ) {
					$r[ $prov ] = $a['forecasts'][ $id ];
				}
			}
			if ( count( $r ) < 2 ) {
				continue;
			}
			$lo   = self::median( wp_list_pluck( $r, 'lo80' ) );
			$hi   = self::median( wp_list_pluck( $r, 'hi80' ) );
			$miss = array();
			foreach ( $r as $prov => $x ) {
				if ( $x['hi80'] < $lo || $x['lo80'] > $hi ) {
					$miss[] = array( 'provider' => $prov, 'model' => $ok[ $prov ]['model'], 'lo80' => $x['lo80'], 'hi80' => $x['hi80'], 'reason' => $x['reason'], 'tags' => $x['tags'] ?? array() );
				}
			}
			$b                       = $f['baseline'];
			$out['forecasts'][ $id ] = array(
				'n'             => count( $r ),
				'lo80'          => round( $lo, 2 ),
				'hi80'          => round( $hi, 2 ),
				'all_overlap'   => max( wp_list_pluck( $r, 'lo80' ) ) <= min( wp_list_pluck( $r, 'hi80' ) ),
				'outside'       => $miss,
				'vs_baseline'   => round( ( $lo + $hi ) / 2 - ( $b['lo80'] + $b['hi80'] ) / 2, 2 ),
				'width_ratio'   => $b['hi80'] > $b['lo80'] ? round( ( $hi - $lo ) / ( $b['hi80'] - $b['lo80'] ), 2 ) : null,
				'robust'        => count( $r ) >= self::MIN_ROBUST && ! $miss,
			);
			$dirs = array();
			foreach ( $ok as $a ) {
				if ( isset( $a['trends'][ $id ] ) ) {
					$dirs[ $a['trends'][ $id ]['direction'] ] = ( $dirs[ $a['trends'][ $id ]['direction'] ] ?? 0 ) + 1;
				}
			}
			arsort( $dirs );
			$out['trends'][ $id ] = $dirs;
		}
		foreach ( $ok as $a ) {
			foreach ( $a['method_review']['tags'] ?? array() as $t ) {
				$out['weaknesses'][ $t ] = ( $out['weaknesses'][ $t ] ?? 0 ) + 1;
			}
		}
		arsort( $out['weaknesses'] );
		return $out;
	}

	/** Plain-language list of tag labels. */
	private static function tag_words( array $tags, array $labels ) {
		return implode( ', ', array_map( static function ( $t ) use ( $labels ) {
			return $labels[ $t ] ?? $t;
		}, $tags ) );
	}

	private static function words( $s, $max ) {
		$w = preg_split( '/\s+/', trim( wp_strip_all_tags( (string) $s ) ) );
		$w = array_filter( (array) $w, 'strlen' );
		return implode( ' ', array_slice( $w, 0, $max ) ) . ( count( $w ) > $max ? '…' : '' );
	}

	/**
	 * Spread across models for one question. Pure; used by the public view
	 * and the endpoint.
	 */
	public static function spread( array $answers, $kind, $id ) {
		if ( 'h' === $kind ) {
			$ps     = array();
			$counts = array_fill_keys( self::VERDICTS, 0 );
			foreach ( $answers as $a ) {
				if ( isset( $a['hypotheses'][ $id ] ) ) {
					$ps[] = $a['hypotheses'][ $id ]['p_supported'];
					$counts[ $a['hypotheses'][ $id ]['verdict'] ]++;
				}
			}
			return $ps ? array( 'n' => count( $ps ), 'p_min' => min( $ps ), 'p_max' => max( $ps ), 'verdicts' => $counts ) : null;
		}
		$lo = array();
		$hi = array();
		$w  = array();
		foreach ( $answers as $a ) {
			if ( isset( $a['forecasts'][ $id ] ) ) {
				$lo[] = $a['forecasts'][ $id ]['lo80'];
				$hi[] = $a['forecasts'][ $id ]['hi80'];
				$w[]  = $a['forecasts'][ $id ]['hi80'] - $a['forecasts'][ $id ]['lo80'];
			}
		}
		return $lo ? array( 'n' => count( $lo ), 'lowest' => min( $lo ), 'highest' => max( $hi ), 'narrowest' => min( $w ), 'widest' => max( $w ) ) : null;
	}

	/* ------------------------------ Models ------------------------------ */

	public static function providers() {
		$list = array_filter( array_map( 'trim', explode( ',', strtolower( (string) AIWW_Settings::get( 'panel_providers' ) ) ) ) );
		return array_values( array_unique( $list ) );
	}

	/** Pinned model ids from Settings, "provider=model/id" one per line or comma. */
	private static function pinned() {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) AIWW_Settings::get( 'panel_models' ) ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && false !== strpos( $line, '/' ) ) {
				$id                                  = trim( preg_replace( '/^[a-z0-9_-]+\s*=\s*/i', '', $line ) );
				$out[ AIWW_Router::provider( $id ) ] = $id;
			}
		}
		return $out;
	}

	/**
	 * One model per provider: the pinned one, else the newest flagship-tier
	 * model that supports JSON output and is under the panel price ceiling.
	 */
	public static function pick_models( $models = null ) {
		$models = null === $models ? AIWW_OpenRouter::models() : $models;
		$models = is_wp_error( $models ) ? array() : (array) $models;
		$pinned = self::pinned();
		$cap    = (float) AIWW_Settings::get( 'panel_max_price' );
		$out    = array();
		foreach ( self::providers() as $p ) {
			if ( isset( $pinned[ $p ] ) ) {
				$out[ $p ] = $pinned[ $p ];
				continue;
			}
			$best = null;
			foreach ( $models as $m ) {
				$price = $m['in'] + $m['out'];
				if ( AIWW_Router::provider( $m['id'] ) !== $p || $price <= 0 || ( $cap > 0 && $price > $cap ) || ! AIWW_Router::suitable( $m ) ) {
					continue;
				}
				$key = array( AIWW_Router::tier( $m['id'] ), (int) ( $m['created'] ?? 0 ) );
				if ( null === $best || $key > $best[0] ) {
					$best = array( $key, $m['id'] );
				}
			}
			$out[ $p ] = $best ? $best[1] : '';
		}
		return $out;
	}

	/* ------------------------------ Cost -------------------------------- */

	const OLD_RUN_CAP = 0.5; // The default before 0.19.1: too low for five flagship models.

	/**
	 * Once: a cost cap still at the old $0.50 default becomes the new default,
	 * since $0.50 skipped the last models of every run. A cap the admin set to
	 * any other value is kept.
	 */
	public static function raise_old_cap() {
		if ( get_option( 'aiww_panel_cap_raised' ) ) {
			return;
		}
		$saved = get_option( AIWW_Settings::OPTION, array() );
		if ( is_array( $saved ) && isset( $saved['panel_run_cap'] ) && abs( (float) $saved['panel_run_cap'] - self::OLD_RUN_CAP ) < 1e-9 ) {
			$saved['panel_run_cap'] = AIWW_Settings::defaults()['panel_run_cap'];
			update_option( AIWW_Settings::OPTION, $saved, false );
		}
		update_option( 'aiww_panel_cap_raised', 1, false );
	}

	/**
	 * Expected cost of one model's answer in USD: the prompt in (about three
	 * characters a token for this JSON-heavy packet) and a full answer out at
	 * the listed prices. Null when the model is not in the price list. Pure.
	 */
	public static function estimate_cost( $model, $chars, $list ) {
		foreach ( is_array( $list ) ? $list : array() as $m ) {
			if ( ( $m['id'] ?? '' ) === $model ) {
				return ( $chars / 3 ) * (float) $m['in'] / 1e6 + self::MAX_TOKENS * (float) $m['out'] / 1e6;
			}
		}
		return null;
	}

	/**
	 * Order to ask the models in: cheapest expected cost first, models with no
	 * estimate last, the Settings order kept among equals. So if the cap is
	 * reached, as many models as possible have answered. Pure.
	 */
	public static function ask_order( array $models, array $est ) {
		$keys = array_keys( $models );
		$pos  = array_flip( $keys );
		usort( $keys, static function ( $a, $b ) use ( $est, $pos ) {
			$ea = $est[ $a ] ?? null;
			$eb = $est[ $b ] ?? null;
			if ( null === $ea || null === $eb ) {
				return ( null === $ea ) <=> ( null === $eb ) ?: $pos[ $a ] <=> $pos[ $b ];
			}
			return $ea <=> $eb ?: $pos[ $a ] <=> $pos[ $b ];
		} );
		$out = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = $models[ $k ];
		}
		return $out;
	}

	/**
	 * Why a model is skipped for the run's cost cap, or '' to ask it. A model
	 * is asked while its expected cost fits in what is left of the cap, so
	 * one expensive model does not stop the cheaper ones after it. Pure.
	 */
	public static function cap_skip( $cap, $spent, $est ) {
		$cap = (float) $cap;
		if ( $cap <= 0 ) {
			return '';
		}
		$left = $cap - (float) $spent;
		if ( $left <= 0 ) {
			return sprintf( 'Skipped: the models before it used the whole $%.2f cost cap for this run. Raise it under Settings, Multi-model comparison.', $cap );
		}
		if ( null !== $est && $est > $left ) {
			return sprintf( 'Skipped: about $%.2f of the $%.2f cost cap was left and this model needs about $%.2f. Raise the cap under Settings, Multi-model comparison.', $left, $cap, $est );
		}
		return '';
	}

	/**
	 * Expected cost per provider for the models the next run would use, from
	 * the last run's packet size (about 130,000 characters before any run).
	 * For the admin screen; the run itself measures its own packet.
	 */
	public static function expected_costs( $models = null, $list = null ) {
		$models = null === $models ? self::pick_models() : $models;
		$list   = null === $list ? AIWW_OpenRouter::models() : $list;
		$runs   = self::runs();
		$packet = ! empty( $runs[0]['packet'] ) ? strlen( wp_json_encode( $runs[0]['packet'] ) ) : 130000;
		$chars  = $packet + strlen( self::system_prompt() ) + strlen( wp_json_encode( self::schema() ) );
		$out    = array();
		foreach ( $models as $p => $m ) {
			$out[ $p ] = '' === $m ? null : self::estimate_cost( $m, $chars, is_wp_error( $list ) ? array() : $list );
		}
		return $out;
	}

	/* ------------------------------ Packet ------------------------------ */

	/** Latest observations for a forecast series, oldest first. */
	private static function series_rows( array $f, $n = 36 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT period, value FROM ' . AIWW_DB::t( 'observations' ) . ' WHERE dataflow = %s AND series_key = %s ORDER BY period DESC LIMIT %d',
			$f['dataflow'], $f['key'], $n
		), ARRAY_A );
		return array_reverse( (array) $rows );
	}

	/** Published ABS figures for forecast target months that have arrived: id => value. */
	public static function actuals( array $q ) {
		$out = array();
		foreach ( $q['forecasts'] as $f ) {
			$v = self::actual( $f );
			if ( null !== $v ) {
				$out[ $f['id'] ] = $v;
			}
		}
		return $out;
	}

	private static function actual( array $f ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare(
			'SELECT value FROM ' . AIWW_DB::t( 'observations' ) . ' WHERE dataflow = %s AND series_key = %s AND period = %s',
			$f['dataflow'], $f['key'], $f['target_period']
		) );
		return null === $v ? null : (float) $v;
	}

	/** Exposure summary, computed from the JSA scores in data/occupations.json. */
	public static function exposure_summary( $occ = null ) {
		$occ = null === $occ ? get_option( 'aiww_occupations' ) : $occ;
		$a   = array();
		$g   = array();
		foreach ( (array) ( $occ['occupations'] ?? array() ) as $o ) {
			if ( preg_match( '/^([0-9.]+)/', (string) ( $o['automation_exposure'] ?? '' ), $m ) ) {
				$a[] = (float) $m[1];
			}
			if ( preg_match( '/^([0-9.]+)/', (string) ( $o['augmentation_exposure'] ?? '' ), $m ) ) {
				$g[] = (float) $m[1];
			}
		}
		$q = static function ( array $v, $p ) {
			sort( $v );
			$i = ( count( $v ) - 1 ) * $p;
			$f = (int) floor( $i );
			return round( $v[ $f ] + ( $v[ min( $f + 1, count( $v ) - 1 ) ] - $v[ $f ] ) * ( $i - $f ), 3 );
		};
		if ( ! $a ) {
			return array( 'occupations' => 0 );
		}
		return array(
			'source'                  => 'Jobs and Skills Australia, Generative AI Capacity Study (ANZSCO unit groups)',
			'occupations'             => count( $a ),
			'automation_quartiles'    => array( $q( $a, 0 ), $q( $a, 0.25 ), $q( $a, 0.5 ), $q( $a, 0.75 ), $q( $a, 1 ) ),
			'automation_high_count'   => count( array_filter( $a, static function ( $x ) {
				return $x >= 0.7;
			} ) ),
			'augmentation_quartiles'  => $g ? array( $q( $g, 0 ), $q( $g, 0.25 ), $q( $g, 0.5 ), $q( $g, 0.75 ), $q( $g, 1 ) ) : array(),
		);
	}

	/** The data packet every model receives. Built once per run. */
	public static function packet( array $q, array $series ) {
		$fc = array();
		foreach ( $q['forecasts'] as $f ) {
			$fc[] = array(
				'id'                 => $f['id'],
				'question'           => $f['question'],
				'unit'               => $f['unit'],
				'target_period'      => $f['target_period'],
				'recent_observations'=> $series[ $f['id'] ] ?? array(),
				'statistical_baseline_80' => array( $f['baseline']['lo80'], $f['baseline']['hi80'] ),
				'statistical_baseline_95' => array( $f['baseline']['lo95'], $f['baseline']['hi95'] ),
				'baseline_method'    => $f['baseline']['method'],
			);
		}
		$hy = array();
		foreach ( $q['hypotheses'] as $h ) {
			$hy[] = array(
				'id'              => $h['id'],
				'statement'       => $h['statement'],
				'test'            => $h['test'],
				'smallest_effect' => $h['smallest_effect'],
				'statistical_result' => $h['result'] ? $h['result'] : 'not yet estimated',
			);
		}
		return array(
			'questions_version' => $q['version'] ?? '',
			'method'            => $q['method'] ?? '',
			'verdict_rules'     => $q['verdict_rules'] ?? '',
			'exposure'          => self::exposure_summary(),
			'historical_trends' => class_exists( 'AIWW_Trends' ) ? AIWW_Trends::results() : array(),
			'hypotheses'        => $hy,
			'forecasts'         => $fc,
		);
	}

	public static function system_prompt() {
		return 'You are one of several AI models asked the same questions about AI and the Australian labour market. '
			. 'Use only the data packet and your general knowledge. Your answers are published as model judgements, beside statistical results computed in code, and are scored when results arrive. '
			. 'For each hypothesis, give the verdict you expect the pre-registered test to reach under the verdict rules, the probability (0 to 1) that it will be "supported", and a reason of at most 60 words. '
			. 'For each forecast, give the low and high ends of a range you believe has an 80% chance of containing the outcome; never a single number. '
			. 'For each forecast series, describe the trend you see in the recent observations and the historical trends (direction and at most 60 words). '
			. 'Then review the method: its main strengths, its main weaknesses and one concrete improvement (at most 80 words each). '
			. 'Then review the outcomes so far: the historical trends, statistical results and baselines in the packet, all computed in code (at most 80 words). '
			. 'With each reason, give one to three reason_tags from the fixed list, and with the method review one to three weakness_tags, so answers can be compared across models. '
			. 'ChatGPT was released publicly on 30 November 2022. Whenever you date anything by ChatGPT or by the arrival of generative AI, give that date in full. '
			. 'Be calibrated: say inconclusive where the evidence will be thin. Do not invent data.';
	}

	public static function schema() {
		$str   = array( 'type' => 'string' );
		$rtags = array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array_keys( self::REASON_TAGS ) ) );
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'hypotheses', 'forecasts', 'trends', 'method_review', 'outcome_review' ),
			'properties'           => array(
				'hypotheses'     => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'verdict', 'p_supported', 'reason', 'reason_tags' ),
					'properties' => array( 'id' => $str, 'verdict' => array( 'type' => 'string', 'enum' => self::VERDICTS ), 'p_supported' => array( 'type' => 'number' ), 'reason' => $str, 'reason_tags' => $rtags ),
				) ),
				'forecasts'      => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'lo80', 'hi80', 'reason', 'reason_tags' ),
					'properties' => array( 'id' => $str, 'lo80' => array( 'type' => 'number' ), 'hi80' => array( 'type' => 'number' ), 'reason' => $str, 'reason_tags' => $rtags ),
				) ),
				'trends'         => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'direction', 'description' ),
					'properties' => array( 'id' => $str, 'direction' => array( 'type' => 'string', 'enum' => self::DIRECTIONS ), 'description' => $str ),
				) ),
				'method_review'  => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'strengths', 'weaknesses', 'suggestion', 'weakness_tags' ),
					'properties' => array( 'strengths' => $str, 'weaknesses' => $str, 'suggestion' => $str, 'weakness_tags' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array_keys( self::WEAKNESS_TAGS ) ) ) ),
				),
				'outcome_review' => $str,
			),
		);
	}

	/* ------------------------------- Run -------------------------------- */

	/**
	 * Run the comparison once: refresh the forecast series from the ABS,
	 * build one packet, ask each provider's model, validate and store.
	 * Admin- or cron-initiated only.
	 */
	public static function run( $trigger = 'manual' ) {
		$q = self::questions();
		if ( ! $q['hypotheses'] && ! $q['forecasts'] ) {
			return new WP_Error( 'aiww_panel', 'No hypotheses loaded. Sync the feed first.' );
		}
		if ( ! AIWW_OpenRouter::connected() ) {
			return new WP_Error( 'aiww_panel', 'OpenRouter is not connected.' );
		}
		if ( 'running' !== ( self::progress()['state'] ?? '' ) ) {
			self::progress( array( 'reset' => true ) );
		}
		$models = self::pick_models();
		self::progress( array( 'total' => count( $models ) + 2, 'now' => 'Loading the latest ABS figures for the forecast questions' ) );
		$series = array();
		foreach ( $q['forecasts'] as $f ) {
			if ( $f['dataflow'] && $f['key'] ) {
				AIWW_ABS::import_series( array( 'label' => 'Forecast ' . $f['id'] . ': ' . $f['question'], 'dataflow' => $f['dataflow'], 'key' => $f['key'], 'unit' => $f['unit'] ) );
			}
			$series[ $f['id'] ] = array_map( static function ( $r ) {
				return array( $r['period'], round( (float) $r['value'], 2 ) );
			}, self::series_rows( $f ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // Five models, up to two minutes each.
		}
		$packet = self::packet( $q, $series );
		$json   = wp_json_encode( $packet );
		self::progress( array(), array( 'label' => 'ABS figures loaded and data packet built', 'ok' => true, 'detail' => sprintf( '%d forecast series, %s KB', count( $series ), number_format( strlen( $json ) / 1024, 0 ) ) ) );
		$run    = array(
			'id'             => gmdate( 'Ymd-His' ),
			'time'           => current_time( 'mysql', true ),
			'trigger'        => $trigger,
			'prompt_version' => self::PROMPT_VERSION,
			'packet_sha1'    => sha1( $json ),
			'packet'         => $packet,
			'cost_usd'       => 0.0,
			'answers'        => array(),
		);
		$cap   = (float) AIWW_Settings::get( 'panel_run_cap' );
		$chars = strlen( $json ) + strlen( self::system_prompt() ) + strlen( wp_json_encode( self::schema() ) );
		$list  = AIWW_OpenRouter::models();
		$est   = array();
		foreach ( $models as $prov => $model ) {
			$est[ $prov ] = '' === $model ? null : self::estimate_cost( $model, $chars, is_wp_error( $list ) ? array() : $list );
		}
		foreach ( self::ask_order( $models, $est ) as $prov => $model ) {
			$name = self::PROVIDER_NAMES[ $prov ] ?? $prov;
			self::progress( array( 'now' => sprintf( 'Asking %s%s', $name, $model ? ' (' . $model . ')' : '' ) ) );
			$row = array( 'provider' => $prov, 'model' => $model, 'ok' => false, 'error' => '', 'dropped' => 0, 'cost_usd' => 0.0 );
			if ( '' === $model ) {
				$row['error'] = 'No suitable model from this provider on OpenRouter (check the price ceiling).';
			} elseif ( '' !== ( $skip = self::cap_skip( $cap, $run['cost_usd'], $est[ $prov ] ) ) ) {
				$row['error'] = $skip;
			} else {
				$asking = sprintf( 'Asking %1$s (%2$s); waiting for its reply, up to %3$d seconds per attempt', $name, $model, AIWW_OpenRouter::MODEL_TIMEOUT );
				self::progress( array( 'now' => $asking ) );
				$res = AIWW_OpenRouter::ask_model( $model, self::system_prompt(), "Data packet (JSON):\n" . $json, self::schema(), 'model_panel', self::PROMPT_VERSION, self::MAX_TOKENS, static function ( $msg ) use ( $name ) {
					self::progress( array( 'now' => $name . ': ' . $msg ) );
				} );
				if ( is_wp_error( $res ) ) {
					$row['error']     = $res->get_error_message();
					$row['cost_usd']  = (float) ( $res->get_error_data()['cost'] ?? 0 );
				} else {
					list( $clean, $dropped ) = self::validate( $res['data'], $q );
					$row = array_merge( $row, $clean, array( 'ok' => true, 'dropped' => $dropped, 'cost_usd' => (float) $res['cost'], 'model' => $res['model'], 'note' => (string) ( $res['note'] ?? '' ) ) );
				}
			}
			$run['cost_usd']          += $row['cost_usd'];
			$run['answers'][ $prov ] = $row;
			self::progress( array(), array( 'label' => $name . ( $row['model'] ? ' (' . $row['model'] . ')' : '' ), 'ok' => ! empty( $row['ok'] ), 'detail' => $row['ok'] ? sprintf( 'answered%s, $%.4f', ! empty( $row['note'] ) ? ' (' . $row['note'] . ')' : '', $row['cost_usd'] ) : $row['error'] ) );
		}
		// Store the answers in the Settings order, whatever order they were asked in.
		$run['answers'] = array_replace( array_intersect_key( $models, $run['answers'] ), $run['answers'] );
		self::progress( array( 'now' => 'Computing the synthesis and saving the run' ) );
		$run['synthesis'] = self::synthesis( $run['answers'], $q );
		$runs = self::runs();
		array_unshift( $runs, $run );
		// Stored as ASCII-only JSON: a serialized PHP array with model text in it can be
		// corrupted by the database character set and then reads back as false.
		update_option( self::RUNS_OPT, wp_json_encode( array_slice( $runs, 0, self::KEEP_RUNS ) ), false );
		update_option( 'aiww_panel_last', time(), false );
		$saved = self::runs();
		if ( ( $saved[0]['id'] ?? '' ) !== $run['id'] ) {
			global $wpdb;
			return new WP_Error( 'aiww_panel', sprintf( 'The run finished (%d models asked, cost $%.4f) but could not be saved.%s', count( $run['answers'] ), $run['cost_usd'], ! empty( $wpdb->last_error ) ? ' Database error: ' . $wpdb->last_error : '' ) );
		}
		self::progress( array( 'now' => '' ), array( 'label' => 'Synthesis computed and run saved', 'ok' => true, 'detail' => $run['id'] ) );
		return $run;
	}

	/** Monthly run from WP-Cron, when switched on in Settings. */
	public static function maybe_run() {
		if ( 'monthly' !== AIWW_Settings::get( 'panel_schedule' ) || ! AIWW_OpenRouter::connected() ) {
			return;
		}
		if ( ! self::due_this_month( (string) get_option( 'aiww_panel_month', '' ), wp_date( 'Y-m' ) ) ) {
			return;
		}
		update_option( 'aiww_panel_month', wp_date( 'Y-m' ), false ); // Once per month; never retry in a loop if the run fails.
		update_option( 'aiww_panel_last', time(), false );
		self::run( 'schedule' );
	}

	/**
	 * The scheduled run fires on the first hourly check of each calendar month
	 * (site time zone), so normally on the 1st. Pure, for testing.
	 */
	public static function due_this_month( $last_month, $this_month ) {
		return $last_month !== $this_month;
	}

	public static function runs() {
		$v = get_option( self::RUNS_OPT, array() );
		if ( is_string( $v ) ) {
			$v = json_decode( $v, true );
		}
		// Drop anything unreadable, such as a run saved by an earlier version that the database corrupted.
		return array_values( array_filter( is_array( $v ) ? $v : array(), static function ( $r ) {
			return is_array( $r ) && isset( $r['id'], $r['answers'] ) && is_array( $r['answers'] );
		} ) );
	}

	/* ------------------------------ Public ------------------------------ */

	public static function route() {
		register_rest_route( 'aiww/v1', '/model-panel/status', array(
			'methods'             => 'GET',
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'callback'            => static function () {
				$st = self::status();
				return array( 'running' => $st['running'], 'progress' => $st['progress'], 'html' => self::progress_html( (array) $st['progress'] ) );
			},
		) );
		register_rest_route( 'aiww/v1', '/model-panel', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				return array(
					'note'      => 'Model judgements, not statistical results. Every model received the same prompt and the data packet whose SHA-1 is shown.',
					'questions' => self::questions(),
					'system_prompt' => self::system_prompt(),
					'runs'      => array_map( static function ( $r ) {
						$r['synthesis'] = $r['synthesis'] ?? self::synthesis( $r['answers'], self::questions() );
						return $r;
					}, self::runs() ),
				);
			},
		) );
	}

	public static function shortcode( $atts = array() ) {
		wp_enqueue_style( 'aiww' );
		return '<div class="aiww">' . self::render() . '</div>';
	}

	private static function pct( $p ) {
		return round( 100 * (float) $p ) . '%';
	}

	private static function rng( $lo, $hi, $unit ) {
		return '<span class="aiww-nowrap">' . esc_html( number_format( (float) $lo, 1 ) . '–' . number_format( (float) $hi, 1 ) . ( '%' === $unit ? '%' : ' ' . $unit ) ) . '</span>';
	}

	/** Sparkline drawn from the ABS observations, with the baseline 80% range at the target. */
	private static function spark( array $rows, array $f ) {
		if ( count( $rows ) < 2 ) {
			return '';
		}
		$vals = array_map( 'floatval', wp_list_pluck( $rows, 'value' ) );
		$lo   = min( min( $vals ), $f['baseline']['lo80'] );
		$hi   = max( max( $vals ), $f['baseline']['hi80'] );
		$span = max( 0.0001, $hi - $lo );
		$w    = 300;
		$ht   = 70;
		$n    = count( $vals );
		$y    = static function ( $v ) use ( $lo, $span, $ht ) {
			return round( $ht - 4 - ( $v - $lo ) / $span * ( $ht - 8 ), 1 );
		};
		$pts = array();
		foreach ( $vals as $i => $v ) {
			$pts[] = round( $i / ( $n ) * ( $w - 20 ), 1 ) . ',' . $y( $v );
		}
		$x = $w - 8;
		return '<svg class="aiww-spark" viewBox="0 0 ' . $w . ' ' . $ht . '" role="img" aria-label="' . esc_attr( sprintf( __( 'ABS series, %1$s to %2$s, with the statistical 80%% range for %3$s', 'ai-workwatch' ), $rows[0]['period'], end( $rows )['period'], $f['target_period'] ) ) . '">'
			. '<polyline fill="none" stroke="currentColor" stroke-width="2" points="' . esc_attr( implode( ' ', $pts ) ) . '"/>'
			. '<line x1="' . $x . '" x2="' . $x . '" y1="' . $y( $f['baseline']['hi80'] ) . '" y2="' . $y( $f['baseline']['lo80'] ) . '" stroke="currentColor" stroke-width="5" opacity=".35"/></svg>';
	}

	/** The research plan: method, verdict rules and the pre-registered hypotheses. */
	public static function plan() {
		$q = self::questions();
		$h = '<section class="aiww-plan"><h3>' . esc_html__( 'How we are testing AI\'s effect on jobs', 'ai-workwatch' ) . '</h3>';
		if ( ! $q['hypotheses'] ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'The research plan has not been loaded yet.', 'ai-workwatch' ) . '</p></section>';
		}
		$h .= ( $q['intro'] ? '<p>' . esc_html( $q['intro'] ) . '</p>' : '' )
			. '<ol class="aiww-steps"><li><strong>' . esc_html__( 'Identify trends.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Compare each occupation with the path it was on from 2014 to 2019, using official employment and job-ad figures.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Test the hypotheses.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Check whether jobs more open to AI have moved differently from other jobs since ChatGPT was released on 30 November 2022, after allowing for the path each was already on, the economy, and changes that hit whole groups of occupations.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Forecast with ranges.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Give the likely range for official figures, not a single number, and check how accurate past ranges were.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Compare AI models.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Five AI models answer the same questions and review the method and results; they are scored when results arrive.', 'ai-workwatch' ) . '</li></ol>'
			. '<p>' . esc_html__( 'Each result is one of three. Supported: the data clearly show the change we predicted, and it is big enough to matter. Rejected: the data show that any change is too small to matter. Inconclusive: the data cannot tell.', 'ai-workwatch' ) . '</p>'
			. self::technical( array_filter( array( $q['method'], $q['verdict_rules'] ? __( 'Verdict rules, fixed in advance:', 'ai-workwatch' ) . ' ' . $q['verdict_rules'] : '' ) ), __( 'The full method and verdict rules, for research readers', 'ai-workwatch' ) )
			. '<table class="aiww-table aiww-hyp"><thead><tr><th>' . esc_html__( 'What we asked', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'What we found', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $q['hypotheses'] as $hy ) {
			$plain = ! empty( $hy['plain'] ) ? $hy['plain'] : $hy['statement'];
			$found = $hy['result'] ? '<strong>' . esc_html( ucfirst( $hy['result']['verdict'] ) ) . '</strong>' . ( ! empty( $hy['result']['plain'] ) ? '<br>' . esc_html( $hy['result']['plain'] ) : '' ) : esc_html__( 'Not yet tested', 'ai-workwatch' );
			$h    .= '<tr><td>' . self::hlabel( $hy ) . ' ' . esc_html( $plain )
				. self::technical( array_filter( array(
					sprintf( __( 'Hypothesis as fixed: %s', 'ai-workwatch' ), $hy['statement'] ),
					$hy['test'] ? sprintf( __( 'Test: %s', 'ai-workwatch' ), $hy['test'] ) : '',
					$hy['smallest_effect'] ? sprintf( __( 'Smallest effect worth detecting: %s', 'ai-workwatch' ), $hy['smallest_effect'] ) : '',
				) ), __( 'Exact wording and test', 'ai-workwatch' ) )
				. '</td><td>' . $found . ( $hy['result'] && $hy['result']['estimate'] ? self::technical( array( $hy['result']['estimate'] ), __( 'The figures', 'ai-workwatch' ) ) : '' ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		if ( ! empty( $q['fixed'] ) ) {
			$f  = $q['fixed'];
			$h .= '<p class="aiww-note aiww-fixed"><strong>' . esc_html( sprintf( __( 'Hypotheses fixed on %s.', 'ai-workwatch' ), self::day( $f['date'] ) ) ) . '</strong> '
				. ( $f['url'] ? '<a href="' . esc_url( $f['url'] ) . '">' . esc_html( sprintf( __( 'See the public record (%s)', 'ai-workwatch' ), $f['commit'] ) ) . '</a>. ' : '' )
				. esc_html( $f['note'] ) . '</p>';
		} elseif ( 'draft' === $q['status'] ) {
			$h .= '<p class="aiww-note">' . esc_html__( 'Draft: the hypotheses and tests will be fixed, with a public date-stamp, before the formal tests are run.', 'ai-workwatch' ) . '</p>';
		}
		if ( ! empty( $q['backtest'] ) ) {
			$h .= self::render_backtest( $q['backtest'] );
		}
		if ( ! empty( $q['review'] ) ) {
			$h .= self::render_backtest( $q['review'], true );
		}
		if ( ! empty( $q['amendment'] ) ) {
			$h .= self::render_backtest( $q['amendment'], true );
		}
		return $h . '</section>';
	}

	/** The computed synthesis: consensus, agreement, robustness and the differences explained. */
	public static function render_synthesis( array $syn, array $q ) {
		$agree = array(
			'agree' => __( 'All agree', 'ai-workwatch' ),
			'lean'  => __( 'Most agree', 'ai-workwatch' ),
			'split' => __( 'Split', 'ai-workwatch' ),
		);
		$pn = static function ( $p ) {
			return self::PROVIDER_NAMES[ $p ] ?? $p;
		};
		$h  = '<div class="aiww-synthesis"><h4>' . esc_html__( 'Synthesis across models (computed in code)', 'ai-workwatch' ) . '</h4>'
			. '<p class="aiww-note">' . esc_html( sprintf( __( 'Consensus is the median of the models\' answers, so one extreme model cannot move it. A finding is marked robust only when at least %d models answered, they do not split, and leaving out any one model does not change which side of 50%% the consensus falls on. Differences are explained from the reasons each model gave.', 'ai-workwatch' ), self::MIN_ROBUST ) ) . '</p>';
		if ( $syn['hypotheses'] ) {
			$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Hypothesis', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Consensus chance supported', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Agreement', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Robust?', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Where they differ, and why', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
			foreach ( $syn['hypotheses'] as $id => $x ) {
				$why = array();
				if ( count( $x['verdicts'] ) > 1 ) {
					foreach ( $x['verdicts'] as $v => $n ) {
						$d     = $x['distinct_tags'][ $v ] ?? array();
						$why[] = sprintf( __( '%1$d of %2$d expect %3$s%4$s', 'ai-workwatch' ), $n, $x['n'], $v, $d ? sprintf( __( ', citing %s', 'ai-workwatch' ), self::tag_words( $d, self::REASON_TAGS ) ) : '' );
					}
				}
				foreach ( $x['outliers'] as $o ) {
					$why[] = sprintf( __( '%1$s is an outlier at %2$s: %3$s', 'ai-workwatch' ), $pn( $o['provider'] ), self::pct( $o['p_supported'] ), $o['reason'] );
				}
				if ( ! $why ) {
					$why[] = __( 'No material difference.', 'ai-workwatch' );
				}
				$h .= '<tr><td><strong>' . esc_html( $id ) . '</strong></td><td>' . esc_html( self::pct( $x['median_p'] ) ) . '<br><span class="aiww-note">' . esc_html( sprintf( __( 'range %1$s–%2$s; %3$d models', 'ai-workwatch' ), self::pct( $x['p_min'] ), self::pct( $x['p_max'] ), $x['n'] ) ) . '</span></td><td>' . esc_html( $agree[ $x['agreement'] ] . ' (' . $x['majority'] . ')' ) . '</td><td>' . esc_html( $x['robust'] ? __( 'Yes', 'ai-workwatch' ) : __( 'No', 'ai-workwatch' ) ) . '</td><td>' . esc_html( implode( '. ', $why ) ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		if ( $syn['forecasts'] ) {
			$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Forecast', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Consensus 80% range', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Against the statistical baseline', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Trend most models see', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Where they differ', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
			foreach ( $q['forecasts'] as $f ) {
				$x = $syn['forecasts'][ $f['id'] ] ?? null;
				if ( ! $x ) {
					continue;
				}
				$why = array();
				foreach ( $x['outside'] as $o ) {
					$why[] = sprintf( __( '%1$s (%2$s) does not overlap the consensus: %3$s', 'ai-workwatch' ), $pn( $o['provider'] ), number_format( $o['lo80'], 1 ) . '–' . number_format( $o['hi80'], 1 ), $o['reason'] );
				}
				if ( ! $why ) {
					$why[] = $x['all_overlap'] ? __( 'All ranges overlap.', 'ai-workwatch' ) : __( 'Ranges differ but each overlaps the consensus.', 'ai-workwatch' );
				}
				$dirs = $syn['trends'][ $f['id'] ] ?? array();
				$h   .= '<tr><td><strong>' . esc_html( $f['id'] ) . '</strong></td><td>' . self::rng( $x['lo80'], $x['hi80'], $f['unit'] ) . ( $x['robust'] ? '' : '<br><span class="aiww-note">' . esc_html__( 'not robust', 'ai-workwatch' ) . '</span>' ) . '</td><td>'
					. esc_html( sprintf( __( 'midpoint %1$+.1f; width %2$s× the baseline', 'ai-workwatch' ), $x['vs_baseline'], null === $x['width_ratio'] ? '–' : number_format( $x['width_ratio'], 1 ) ) ) . '</td><td>'
					. esc_html( $dirs ? sprintf( __( '%1$s (%2$d of %3$d)', 'ai-workwatch' ), ucfirst( (string) array_key_first( $dirs ) ), reset( $dirs ), array_sum( $dirs ) ) : '–' ) . '</td><td>' . esc_html( implode( '. ', $why ) ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		if ( $syn['weaknesses'] ) {
			$list = array();
			foreach ( $syn['weaknesses'] as $t => $n ) {
				$list[] = sprintf( __( '%1$s (%2$d of %3$d)', 'ai-workwatch' ), self::WEAKNESS_TAGS[ $t ] ?? $t, $n, $syn['models'] );
			}
			$h .= '<p><strong>' . esc_html__( 'Method concerns the models raise:', 'ai-workwatch' ) . '</strong> ' . esc_html( implode( '; ', $list ) ) . '.</p>';
		}
		return $h . '</div>';
	}

	public static function render() {
		$q    = self::questions();
		$runs = self::runs();
		$h    = '<section class="aiww-model-panel"><h3>' . esc_html__( 'What AI models predict', 'ai-workwatch' ) . '</h3>'
			. '<p class="aiww-callout"><strong>' . esc_html__( 'Model judgements, not statistical results.', 'ai-workwatch' ) . '</strong> '
			. esc_html__( 'Five AI models (DeepSeek, Claude, ChatGPT, Qwen and Mistral) each received the same prompt and the same data, and answered separately. Their answers are shown so you can see where they agree and differ. They are not used in any statistic; each model is scored against the real results when they arrive.', 'ai-workwatch' ) . '</p>';
		if ( ! $q['hypotheses'] && ! $q['forecasts'] ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'The hypotheses have not been loaded yet.', 'ai-workwatch' ) . '</p></section>';
		}
		$run = $runs[0] ?? null;
		$ans = array();
		if ( $run ) {
			foreach ( $run['answers'] as $p => $a ) {
				if ( ! empty( $a['ok'] ) ) {
					$ans[ $p ] = $a;
				}
			}
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Latest run %1$s (prompt %2$s, data fingerprint %3$s). %4$d of %5$d models answered.', 'ai-workwatch' ), get_date_from_gmt( $run['time'], 'j M Y' ), $run['prompt_version'], substr( $run['packet_sha1'], 0, 12 ), count( $ans ), count( $run['answers'] ) ) ) . '</p>';
		} else {
			$h .= '<p class="aiww-empty">' . esc_html__( 'No model run yet. The questions are listed below.', 'ai-workwatch' ) . '</p>';
		}
		if ( $run && count( $ans ) >= 2 ) {
			$h .= self::render_synthesis( self::synthesis( $run['answers'], $q ), $q );
		}
		$name = static function ( $p, $a ) {
			return '<strong>' . esc_html( self::PROVIDER_NAMES[ $p ] ?? $p ) . '</strong><br><code>' . esc_html( $a['model'] ) . '</code>';
		};

		// Hypotheses.
		$h .= '<h4>' . esc_html__( 'Hypotheses', 'ai-workwatch' ) . '</h4>';
		foreach ( $q['hypotheses'] as $hy ) {
			$res = $hy['result'];
			$h  .= '<article class="aiww-q"><h5>' . self::hlabel( $hy ) . '. ' . esc_html( $hy['statement'] ) . '</h5>'
				. '<p class="aiww-facts"><strong>' . esc_html__( 'Statistical result (computed in code):', 'ai-workwatch' ) . '</strong> '
				. ( $res ? esc_html( ucfirst( $res['verdict'] ) . ( $res['estimate'] ? ' — ' . $res['estimate'] : '' ) ) : esc_html__( 'not yet estimated', 'ai-workwatch' ) ) . '</p>';
			$has = array_filter( $ans, static function ( $a ) use ( $hy ) {
				return isset( $a['hypotheses'][ $hy['id'] ] );
			} );
			if ( $has ) {
				$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Model', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Expects', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Chance supported', 'ai-workwatch' ) . '</th>' . ( $res ? '<th>' . esc_html__( 'Brier score', 'ai-workwatch' ) . '</th>' : '' ) . '<th>' . esc_html__( 'Reason', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
				foreach ( $ans as $p => $a ) {
					$x = $a['hypotheses'][ $hy['id'] ] ?? null;
					if ( ! $x ) {
						continue;
					}
					$b  = $res ? self::brier( $x['p_supported'], $res['verdict'] ) : null;
					$h .= '<tr><td>' . $name( $p, $a ) . '</td><td>' . esc_html( ucfirst( $x['verdict'] ) ) . '</td><td>' . esc_html( self::pct( $x['p_supported'] ) ) . '</td>' . ( $res ? '<td>' . ( null === $b ? '–' : esc_html( number_format( $b, 3 ) ) ) . '</td>' : '' ) . '<td>' . esc_html( $x['reason'] ) . '</td></tr>';
				}
				$h .= '</tbody></table>';
				$s  = self::spread( $ans, 'h', $hy['id'] );
				if ( $s && $s['n'] > 1 ) {
					$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Spread across %1$d models: chance supported %2$s to %3$s; expect supported %4$d, rejected %5$d, inconclusive %6$d.', 'ai-workwatch' ), $s['n'], self::pct( $s['p_min'] ), self::pct( $s['p_max'] ), $s['verdicts']['supported'], $s['verdicts']['rejected'], $s['verdicts']['inconclusive'] ) ) . '</p>';
				}
			}
			$h .= '</article>';
		}

		// Forecasts and trends.
		$h .= '<h4>' . esc_html__( 'Forecasts and trends', 'ai-workwatch' ) . '</h4>';
		foreach ( $q['forecasts'] as $f ) {
			$act  = self::actual( $f );
			$rows = self::series_rows( $f );
			$b    = $f['baseline'];
			$h   .= '<article class="aiww-q"><h5>' . esc_html( $f['id'] . '. ' . $f['question'] ) . '</h5>' . self::spark( $rows, $f )
				. '<p class="aiww-note">' . esc_html__( 'Chart drawn from ABS data; the shaded bar is the statistical 80% range for the target month.', 'ai-workwatch' ) . '</p>'
				. '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Source', 'ai-workwatch' ) . '</th><th>' . esc_html__( '80% range', 'ai-workwatch' ) . '</th>' . ( null !== $act ? '<th>' . esc_html__( 'Hit', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Interval score (lower is better)', 'ai-workwatch' ) . '</th>' : '' ) . '<th>' . esc_html__( 'Trend seen', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Reason', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
			$score = static function ( $lo, $hi ) use ( $act ) {
				return null === $act ? '' : '<td>' . ( $act >= $lo && $act <= $hi ? '✓' : '✗' ) . '</td><td>' . esc_html( number_format( self::interval_score( $lo, $hi, $act ), 2 ) ) . '</td>';
			};
			$h .= '<tr class="aiww-baseline"><td><strong>' . esc_html__( 'Statistical baseline (computed in code)', 'ai-workwatch' ) . '</strong></td><td>' . self::rng( $b['lo80'], $b['hi80'], $f['unit'] ) . '</td>' . $score( $b['lo80'], $b['hi80'] ) . '<td>–</td><td>' . esc_html( $b['method'] ) . '</td></tr>';
			foreach ( $ans as $p => $a ) {
				$x = $a['forecasts'][ $f['id'] ] ?? null;
				$t = $a['trends'][ $f['id'] ] ?? null;
				if ( ! $x ) {
					continue;
				}
				$h .= '<tr><td>' . $name( $p, $a ) . '</td><td>' . self::rng( $x['lo80'], $x['hi80'], $f['unit'] ) . '</td>' . $score( $x['lo80'], $x['hi80'] ) . '<td>' . ( $t ? esc_html( ucfirst( $t['direction'] ) . ': ' . $t['description'] ) : '–' ) . '</td><td>' . esc_html( $x['reason'] ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
			$s  = $ans ? self::spread( $ans, 'f', $f['id'] ) : null;
			if ( $s && $s['n'] > 1 ) {
				$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Spread across %1$d models: lowest low end %2$s, highest high end %3$s; ranges %4$s to %5$s wide.', 'ai-workwatch' ), $s['n'], number_format( $s['lowest'], 1 ), number_format( $s['highest'], 1 ), number_format( $s['narrowest'], 1 ), number_format( $s['widest'], 1 ) ) ) . '</p>';
			}
			$h .= '</article>';
		}

		// Reviews of the method and outcomes.
		if ( $ans ) {
			$h .= '<h4>' . esc_html__( 'How the models review the method and outcomes', 'ai-workwatch' ) . '</h4><div class="aiww-studies">';
			foreach ( $ans as $p => $a ) {
				$m  = $a['method_review'];
				$h .= '<article class="aiww-study"><div class="aiww-meta">' . $name( $p, $a ) . '</div>'
					. '<p><strong>' . esc_html__( 'Strengths:', 'ai-workwatch' ) . '</strong> ' . esc_html( $m['strengths'] ) . '</p>'
					. '<p><strong>' . esc_html__( 'Weaknesses:', 'ai-workwatch' ) . '</strong> ' . esc_html( $m['weaknesses'] ) . '</p>'
					. '<p><strong>' . esc_html__( 'Suggestion:', 'ai-workwatch' ) . '</strong> ' . esc_html( $m['suggestion'] ) . '</p>'
					. '<p><strong>' . esc_html__( 'Outcomes so far:', 'ai-workwatch' ) . '</strong> ' . esc_html( $a['outcome_review'] ) . '</p></article>';
			}
			$h .= '</div>';
		}
		if ( $run ) {
			$fail = array_filter( $run['answers'], static function ( $a ) {
				return empty( $a['ok'] );
			} );
			foreach ( $fail as $p => $a ) {
				$h .= '<p class="aiww-note">' . esc_html( sprintf( __( '%1$s did not answer in this run: %2$s', 'ai-workwatch' ), self::PROVIDER_NAMES[ $p ] ?? $p, $a['error'] ) ) . '</p>';
			}
		}
		$h .= '<p class="aiww-note">' . esc_html__( 'Every run, with the full prompt and data, is published at', 'ai-workwatch' ) . ' <a href="' . esc_url( rest_url( 'aiww/v1/model-panel' ) ) . '">/wp-json/aiww/v1/model-panel</a>.</p>';
		return $h . '</section>';
	}
}
