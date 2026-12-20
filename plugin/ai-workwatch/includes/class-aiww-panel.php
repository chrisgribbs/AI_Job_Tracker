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
	const PROMPT_VERSION = 'panel-v1';
	const KEEP_RUNS      = 24;
	const MAX_TOKENS     = 2500;
	const ALPHA          = 0.2; // 80% ranges.
	const VERDICTS       = array( 'supported', 'rejected', 'inconclusive' );
	const DIRECTIONS     = array( 'rising', 'falling', 'flat', 'mixed' );

	/** OpenRouter provider prefix => public name. */
	const PROVIDER_NAMES = array(
		'deepseek'  => 'DeepSeek',
		'anthropic' => 'Claude (Anthropic)',
		'openai'    => 'ChatGPT (OpenAI)',
		'qwen'      => 'Qwen',
		'mistralai' => 'Mistral',
	);

	public static function init() {
		add_shortcode( 'ai_workwatch_model_panel', array( __CLASS__, 'shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'route' ) );
	}

	/* ------------------------------- Feed ------------------------------- */

	/** Called from AIWW_Feed::sync(). */
	public static function sync( array $report ) {
		$json = AIWW_Feed::fetch_json( 'data/hypotheses.json' );
		if ( is_wp_error( $json ) ) {
			$report['errors'][] = $json->get_error_message();
		} elseif ( is_array( $json ) ) {
			$clean = self::clean( $json );
			update_option( self::OPT, $clean, false );
			$report['hypotheses'] = count( $clean['hypotheses'] ) + count( $clean['forecasts'] );
		}
		return $report;
	}

	private static function txt( $v ) {
		return sanitize_textarea_field( (string) $v );
	}

	private static function num( $v ) {
		return is_numeric( $v ) ? (float) $v : null;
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
					'estimate' => self::txt( $h['result']['estimate'] ?? '' ),
					'date'     => sanitize_text_field( (string) ( $h['result']['date'] ?? '' ) ),
				);
			}
			$out['hypotheses'][] = array(
				'id'             => $id,
				'statement'      => self::txt( $h['statement'] ),
				'test'           => self::txt( $h['test'] ?? '' ),
				'smallest_effect'=> self::txt( $h['smallest_effect'] ?? '' ),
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

	/** Brier score for a probability of "supported" against the verdict. Inconclusive is not scored. */
	public static function brier( $p, $verdict ) {
		if ( ! is_numeric( $p ) || ! in_array( $verdict, array( 'supported', 'rejected' ), true ) ) {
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
			$out['hypotheses'][ $id ] = array( 'verdict' => $h['verdict'], 'p_supported' => round( (float) $p, 3 ), 'reason' => self::words( $h['reason'] ?? '', 60 ) );
		}
		foreach ( (array) ( $a['forecasts'] ?? array() ) as $f ) {
			$id = strtoupper( (string) ( $f['id'] ?? '' ) );
			$lo = $f['lo80'] ?? null;
			$hi = $f['hi80'] ?? null;
			if ( ! in_array( $id, $fids, true ) || isset( $out['forecasts'][ $id ] ) || ! is_numeric( $lo ) || ! is_numeric( $hi ) || $lo > $hi ) {
				$dropped++;
				continue;
			}
			$out['forecasts'][ $id ] = array( 'lo80' => (float) $lo, 'hi80' => (float) $hi, 'reason' => self::words( $f['reason'] ?? '', 60 ) );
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
		$out['outcome_review'] = self::words( $a['outcome_review'] ?? '', 80 );
		return array( $out, $dropped );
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
			. 'Be calibrated: say inconclusive where the evidence will be thin. Do not invent data.';
	}

	public static function schema() {
		$str = array( 'type' => 'string' );
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'hypotheses', 'forecasts', 'trends', 'method_review', 'outcome_review' ),
			'properties'           => array(
				'hypotheses'     => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'verdict', 'p_supported', 'reason' ),
					'properties' => array( 'id' => $str, 'verdict' => array( 'type' => 'string', 'enum' => self::VERDICTS ), 'p_supported' => array( 'type' => 'number' ), 'reason' => $str ),
				) ),
				'forecasts'      => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'lo80', 'hi80', 'reason' ),
					'properties' => array( 'id' => $str, 'lo80' => array( 'type' => 'number' ), 'hi80' => array( 'type' => 'number' ), 'reason' => $str ),
				) ),
				'trends'         => array( 'type' => 'array', 'items' => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'id', 'direction', 'description' ),
					'properties' => array( 'id' => $str, 'direction' => array( 'type' => 'string', 'enum' => self::DIRECTIONS ), 'description' => $str ),
				) ),
				'method_review'  => array(
					'type' => 'object', 'additionalProperties' => false, 'required' => array( 'strengths', 'weaknesses', 'suggestion' ),
					'properties' => array( 'strengths' => $str, 'weaknesses' => $str, 'suggestion' => $str ),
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
		$cap = (float) AIWW_Settings::get( 'panel_run_cap' );
		foreach ( self::pick_models() as $prov => $model ) {
			$row = array( 'provider' => $prov, 'model' => $model, 'ok' => false, 'error' => '', 'dropped' => 0, 'cost_usd' => 0.0 );
			if ( '' === $model ) {
				$row['error'] = 'No suitable model from this provider on OpenRouter (check the price ceiling).';
			} elseif ( $cap > 0 && $run['cost_usd'] >= $cap ) {
				$row['error'] = 'Skipped: this run reached its cost cap.';
			} else {
				$res = AIWW_OpenRouter::ask_model( $model, self::system_prompt(), "Data packet (JSON):\n" . $json, self::schema(), 'model_panel', self::PROMPT_VERSION, self::MAX_TOKENS );
				if ( is_wp_error( $res ) ) {
					$row['error']     = $res->get_error_message();
					$row['cost_usd']  = (float) ( $res->get_error_data()['cost'] ?? 0 );
				} else {
					list( $clean, $dropped ) = self::validate( $res['data'], $q );
					$row = array_merge( $row, $clean, array( 'ok' => true, 'dropped' => $dropped, 'cost_usd' => (float) $res['cost'], 'model' => $res['model'] ) );
				}
			}
			$run['cost_usd']          += $row['cost_usd'];
			$run['answers'][ $prov ] = $row;
		}
		$runs = (array) get_option( self::RUNS_OPT, array() );
		array_unshift( $runs, $run );
		update_option( self::RUNS_OPT, array_slice( $runs, 0, self::KEEP_RUNS ), false );
		update_option( 'aiww_panel_last', time(), false );
		return $run;
	}

	/** Monthly run from WP-Cron, when switched on in Settings. */
	public static function maybe_run() {
		if ( 'monthly' !== AIWW_Settings::get( 'panel_schedule' ) || ! AIWW_OpenRouter::connected() ) {
			return;
		}
		if ( time() - (int) get_option( 'aiww_panel_last', 0 ) < 30 * DAY_IN_SECONDS ) {
			return;
		}
		update_option( 'aiww_panel_last', time(), false ); // Never retry in a loop if the run fails.
		self::run( 'schedule' );
	}

	public static function runs() {
		return (array) get_option( self::RUNS_OPT, array() );
	}

	/* ------------------------------ Public ------------------------------ */

	public static function route() {
		register_rest_route( 'aiww/v1', '/model-panel', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				return array(
					'note'      => 'Model judgements, not statistical results. Every model received the same prompt and the data packet whose SHA-1 is shown.',
					'questions' => self::questions(),
					'system_prompt' => self::system_prompt(),
					'runs'      => self::runs(),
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
			. '<ol class="aiww-steps"><li><strong>' . esc_html__( 'Identify trends.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Compare each occupation with its own pre-2020 path in historical ABS and job-ad data (below).', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Test the hypotheses.', 'ai-workwatch' ) . '</strong> ' . esc_html( $q['method'] ) . '</li>'
			. '<li><strong>' . esc_html__( 'Forecast with ranges.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Official series are projected as 80% and 95% ranges, checked against past accuracy.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Compare AI models.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Five AI models answer the same questions and review the method and results; they are scored when results arrive.', 'ai-workwatch' ) . '</li></ol>'
			. ( $q['verdict_rules'] ? '<p class="aiww-facts"><strong>' . esc_html__( 'Verdict rules, fixed in advance:', 'ai-workwatch' ) . '</strong> ' . esc_html( $q['verdict_rules'] ) . '</p>' : '' )
			. '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Hypothesis', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Test', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Smallest effect worth detecting', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Result', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $q['hypotheses'] as $hy ) {
			$h .= '<tr><td><strong>' . esc_html( $hy['id'] ) . '</strong> ' . esc_html( $hy['statement'] ) . '</td><td>' . esc_html( $hy['test'] ) . '</td><td>' . esc_html( $hy['smallest_effect'] ) . '</td><td>' . esc_html( $hy['result'] ? ucfirst( $hy['result']['verdict'] ) : __( 'Not yet tested', 'ai-workwatch' ) ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		if ( 'draft' === $q['status'] ) {
			$h .= '<p class="aiww-note">' . esc_html__( 'Draft: the specification will be frozen and registered publicly before post-2022 occupation data are analysed.', 'ai-workwatch' ) . '</p>';
		}
		return $h . '</section>';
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
		$name = static function ( $p, $a ) {
			return '<strong>' . esc_html( self::PROVIDER_NAMES[ $p ] ?? $p ) . '</strong><br><code>' . esc_html( $a['model'] ) . '</code>';
		};

		// Hypotheses.
		$h .= '<h4>' . esc_html__( 'Hypotheses', 'ai-workwatch' ) . '</h4>';
		foreach ( $q['hypotheses'] as $hy ) {
			$res = $hy['result'];
			$h  .= '<article class="aiww-q"><h5>' . esc_html( $hy['id'] . '. ' . $hy['statement'] ) . '</h5>'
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
