<?php
/**
 * Model reliability: how far the AI models in the multi-model comparison can be
 * relied on, judged against each other (agreement), against themselves over time
 * (stability) and, once results arrive, against the real outcome (accuracy).
 * Everything is computed in code from the stored runs; no model grades itself.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_ModelCheck {

	/**
	 * Krippendorff's alpha (nominal) for units rated by any number of raters,
	 * missing values allowed. $units is a list of value lists. Null when there
	 * is too little data or every value is the same (alpha is then undefined).
	 */
	public static function alpha_multi( array $units ) {
		$o = array();
		$n = 0;
		foreach ( $units as $vals ) {
			$vals = array_values( array_filter( (array) $vals, static function ( $v ) {
				return null !== $v && '' !== $v;
			} ) );
			$m = count( $vals );
			if ( $m < 2 ) {
				continue;
			}
			for ( $i = 0; $i < $m; $i++ ) {
				for ( $j = 0; $j < $m; $j++ ) {
					if ( $i !== $j ) {
						$a             = (string) $vals[ $i ];
						$b             = (string) $vals[ $j ];
						$o[ $a ][ $b ] = ( $o[ $a ][ $b ] ?? 0 ) + 1 / ( $m - 1 );
					}
				}
			}
			$n += $m;
		}
		if ( $n < 4 ) {
			return null;
		}
		$nc = array();
		foreach ( $o as $c => $row ) {
			$nc[ $c ] = array_sum( $row );
		}
		$dis = 0.0;
		foreach ( $o as $c => $row ) {
			foreach ( $row as $k => $v ) {
				$dis += $c !== $k ? $v : 0;
			}
		}
		$exp = 0.0;
		foreach ( $nc as $c => $vc ) {
			foreach ( $nc as $k => $vk ) {
				$exp += $c !== $k ? $vc * $vk : 0;
			}
		}
		return $exp > 0 ? 1 - ( $n - 1 ) * $dis / $exp : null;
	}

	/** Answers that succeeded in a run, keyed by provider. */
	private static function ok_answers( array $run ) {
		return array_filter( (array) ( $run['answers'] ?? array() ), static function ( $a ) {
			return ! empty( $a['ok'] );
		} );
	}

	/** Whether two 80% ranges overlap. */
	private static function overlap( array $a, array $b ) {
		return $a['lo80'] <= $b['hi80'] && $b['lo80'] <= $a['hi80'];
	}

	/**
	 * Agreement between models within one run: verdict agreement (share of model
	 * pairs giving the same verdict, and Krippendorff's alpha), the average gap in
	 * their probabilities, and how often their forecast ranges overlap. Pure.
	 */
	public static function agreement( array $run ) {
		$ans   = self::ok_answers( $run );
		$provs = array_keys( $ans );
		$out   = array( 'models' => count( $provs ), 'units' => 0, 'pair_agree' => null, 'alpha' => null, 'p_gap' => null, 'range_overlap' => null, 'pairs' => array() );
		if ( count( $provs ) < 2 ) {
			return $out;
		}
		$hids = array();
		foreach ( $ans as $a ) {
			$hids = array_merge( $hids, array_keys( (array) ( $a['hypotheses'] ?? array() ) ) );
		}
		$hids  = array_values( array_unique( $hids ) );
		$units = array();
		foreach ( $hids as $h ) {
			$units[] = array_map( static function ( $a ) use ( $h ) {
				return $a['hypotheses'][ $h ]['verdict'] ?? null;
			}, array_values( $ans ) );
		}
		$out['units'] = count( $hids );
		$out['alpha'] = self::alpha_multi( $units );
		$same = 0;
		$tot  = 0;
		$gap  = array();
		$ov   = 0;
		$ovn  = 0;
		for ( $i = 0; $i < count( $provs ); $i++ ) {
			for ( $j = $i + 1; $j < count( $provs ); $j++ ) {
				$a  = $ans[ $provs[ $i ] ];
				$b  = $ans[ $provs[ $j ] ];
				$ps = 0;
				$pt = 0;
				foreach ( $hids as $h ) {
					$x = $a['hypotheses'][ $h ] ?? null;
					$y = $b['hypotheses'][ $h ] ?? null;
					if ( ! $x || ! $y ) {
						continue;
					}
					$pt++;
					$ps   += $x['verdict'] === $y['verdict'] ? 1 : 0;
					$gap[] = abs( (float) $x['p_supported'] - (float) $y['p_supported'] );
				}
				foreach ( (array) ( $a['forecasts'] ?? array() ) as $fid => $fa ) {
					if ( isset( $b['forecasts'][ $fid ] ) ) {
						$ovn++;
						$ov += self::overlap( $fa, $b['forecasts'][ $fid ] ) ? 1 : 0;
					}
				}
				$same += $ps;
				$tot  += $pt;
				$out['pairs'][ $provs[ $i ] . '|' . $provs[ $j ] ] = $pt ? $ps / $pt : null;
			}
		}
		$out['pair_agree']    = $tot ? $same / $tot : null;
		$out['p_gap']         = $gap ? array_sum( $gap ) / count( $gap ) : null;
		$out['range_overlap'] = $ovn ? $ov / $ovn : null;
		return $out;
	}

	/**
	 * Stability of each model: the same model asked again in a later run (same
	 * model id). Share of hypotheses where it gave the same verdict, average change
	 * in its probability, and average shift in the middle of its forecast ranges. Pure.
	 */
	public static function stability( array $runs ) {
		$runs = array_reverse( array_values( $runs ) ); // Oldest first.
		$out  = array();
		$last = array();
		foreach ( $runs as $run ) {
			foreach ( self::ok_answers( $run ) as $p => $a ) {
				$s = $out[ $p ] ?? array( 'model' => $a['model'] ?? '', 'repeats' => 0, 'same' => 0, 'compared' => 0, 'p_change' => array(), 'mid_shift' => array() );
				if ( isset( $last[ $p ] ) && ( $last[ $p ]['model'] ?? '' ) === ( $a['model'] ?? '' ) ) {
					$s['repeats']++;
					foreach ( (array) ( $a['hypotheses'] ?? array() ) as $h => $x ) {
						$y = $last[ $p ]['hypotheses'][ $h ] ?? null;
						if ( $y ) {
							$s['compared']++;
							$s['same']       += $x['verdict'] === $y['verdict'] ? 1 : 0;
							$s['p_change'][]  = abs( (float) $x['p_supported'] - (float) $y['p_supported'] );
						}
					}
					foreach ( (array) ( $a['forecasts'] ?? array() ) as $f => $x ) {
						$y = $last[ $p ]['forecasts'][ $f ] ?? null;
						if ( $y ) {
							$s['mid_shift'][] = abs( ( $x['lo80'] + $x['hi80'] ) / 2 - ( $y['lo80'] + $y['hi80'] ) / 2 );
						}
					}
				}
				$s['model'] = $a['model'] ?? '';
				$out[ $p ]  = $s;
				$last[ $p ] = $a;
			}
		}
		foreach ( $out as $p => $s ) {
			$out[ $p ] = array(
				'model'      => $s['model'],
				'repeats'    => $s['repeats'],
				'same_share' => $s['compared'] ? $s['same'] / $s['compared'] : null,
				'p_change'   => $s['p_change'] ? array_sum( $s['p_change'] ) / count( $s['p_change'] ) : null,
				'mid_shift'  => $s['mid_shift'] ? array_sum( $s['mid_shift'] ) / count( $s['mid_shift'] ) : null,
			);
		}
		return $out;
	}

	/** How often each model answered, how many items were dropped as invalid, and its average cost. Pure. */
	public static function response( array $runs ) {
		$out = array();
		foreach ( $runs as $run ) {
			foreach ( (array) ( $run['answers'] ?? array() ) as $p => $a ) {
				$s            = $out[ $p ] ?? array( 'asked' => 0, 'answered' => 0, 'dropped' => 0, 'cost' => 0.0, 'errors' => array() );
				$s['asked']++;
				$s['answered'] += empty( $a['ok'] ) ? 0 : 1;
				$s['dropped']  += (int) ( $a['dropped'] ?? 0 );
				$s['cost']     += (float) ( $a['cost_usd'] ?? 0 );
				if ( empty( $a['ok'] ) && ! empty( $a['error'] ) ) {
					$s['errors'][] = $a['error'];
				}
				$out[ $p ] = $s;
			}
		}
		return $out;
	}

	/**
	 * Accuracy against real results: Brier score on hypotheses with a statistical
	 * verdict, and hits and interval scores on forecasts whose ABS figure is out.
	 * $results: hypothesis id => verdict. $actuals: forecast id => value. Pure.
	 */
	public static function accuracy( array $runs, array $results, array $actuals ) {
		$out = array();
		foreach ( $runs as $run ) {
			foreach ( self::ok_answers( $run ) as $p => $a ) {
				$s = $out[ $p ] ?? array( 'brier' => array(), 'hits' => 0, 'ranges' => 0, 'iscore' => array() );
				foreach ( $results as $h => $v ) {
					$x = $a['hypotheses'][ $h ] ?? null;
					$b = $x ? AIWW_Panel::brier( $x['p_supported'], $v ) : null;
					if ( null !== $b ) {
						$s['brier'][] = $b;
					}
				}
				foreach ( $actuals as $f => $y ) {
					$x = $a['forecasts'][ $f ] ?? null;
					if ( $x ) {
						$s['ranges']++;
						$s['hits']    += ( $y >= $x['lo80'] && $y <= $x['hi80'] ) ? 1 : 0;
						$s['iscore'][] = AIWW_Panel::interval_score( $x['lo80'], $x['hi80'], $y );
					}
				}
				$out[ $p ] = $s;
			}
		}
		foreach ( $out as $p => $s ) {
			$out[ $p ] = array(
				'brier'  => $s['brier'] ? array_sum( $s['brier'] ) / count( $s['brier'] ) : null,
				'scored' => count( $s['brier'] ),
				'hit'    => $s['ranges'] ? $s['hits'] / $s['ranges'] : null,
				'ranges' => $s['ranges'],
				'iscore' => $s['iscore'] ? array_sum( $s['iscore'] ) / count( $s['iscore'] ) : null,
			);
		}
		return $out;
	}

	const MIN_UNITS = 10; // Fewer judgements than this: too few to rate reliability.

	/**
	 * Every hypothesis in every run as one unit, with the verdict from each model
	 * that answered: the pooled data for agreement across all runs. $exclude drops
	 * one provider (for the leave-one-out check). Pure.
	 */
	public static function pooled_units( array $runs, $exclude = null ) {
		$units = array();
		foreach ( $runs as $run ) {
			$ans = self::ok_answers( $run );
			unset( $ans[ (string) $exclude ] );
			if ( count( $ans ) < 2 ) {
				continue;
			}
			$hids = array();
			foreach ( $ans as $a ) {
				$hids = array_merge( $hids, array_keys( (array) ( $a['hypotheses'] ?? array() ) ) );
			}
			foreach ( array_unique( $hids ) as $h ) {
				$units[] = array_values( array_map( static function ( $a ) use ( $h ) {
					return $a['hypotheses'][ $h ]['verdict'] ?? null;
				}, $ans ) );
			}
		}
		return $units;
	}

	/** 95% bootstrap interval for alpha, resampling units (seeded, so it repeats). Pure. */
	public static function alpha_ci( array $units, $draws = 500, $seed = 20261220 ) {
		$n = count( $units );
		if ( $n < 2 ) {
			return null;
		}
		mt_srand( (int) $seed );
		$vals = array();
		for ( $d = 0; $d < $draws; $d++ ) {
			$sample = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$sample[] = $units[ mt_rand( 0, $n - 1 ) ];
			}
			$a      = self::alpha_multi( $sample );
			$vals[] = null === $a ? 1.0 : $a; // A resample with no variation agrees perfectly on what it holds.
		}
		mt_srand();
		sort( $vals );
		return array( $vals[ (int) floor( 0.025 * ( $draws - 1 ) ) ], $vals[ (int) ceil( 0.975 * ( $draws - 1 ) ) ] );
	}

	/**
	 * The full evaluation: pooled agreement with its interval, which model departs
	 * most from the rest (alpha without it), each model's test-retest agreement
	 * with intervals, and skill against a coin toss and the statistical baseline.
	 * Returns an overall rating in plain words. Pure given its inputs.
	 */
	public static function evaluate( array $runs, array $q, array $results = array(), array $actuals = array() ) {
		$units = self::pooled_units( $runs );
		$alpha = self::alpha_multi( $units );
		$out   = array(
			'units'     => count( $units ),
			'alpha'     => $alpha,
			'ci'        => count( $units ) >= self::MIN_UNITS ? self::alpha_ci( $units ) : null,
			'enough'    => count( $units ) >= self::MIN_UNITS,
			'influence' => array(),
			'retest'    => array(),
			'skill'     => array(),
		);
		$provs = array();
		foreach ( $runs as $run ) {
			$provs = array_merge( $provs, array_keys( self::ok_answers( $run ) ) );
		}
		foreach ( array_unique( $provs ) as $p ) {
			$a = self::alpha_multi( self::pooled_units( $runs, $p ) );
			if ( null !== $a && null !== $alpha ) {
				$out['influence'][ $p ] = $a - $alpha; // Positive: the others agree more without this model.
			}
		}
		arsort( $out['influence'] );

		// Test-retest: verdict pairs for the same model id in consecutive runs.
		$ordered = array_reverse( array_values( $runs ) );
		$last    = array();
		$pairs   = array();
		foreach ( $ordered as $run ) {
			foreach ( self::ok_answers( $run ) as $p => $a ) {
				if ( isset( $last[ $p ] ) && ( $last[ $p ]['model'] ?? '' ) === ( $a['model'] ?? '' ) ) {
					foreach ( (array) ( $a['hypotheses'] ?? array() ) as $h => $x ) {
						if ( isset( $last[ $p ]['hypotheses'][ $h ] ) ) {
							$pairs[ $p ][] = array( $last[ $p ]['hypotheses'][ $h ]['verdict'], $x['verdict'] );
						}
					}
				}
				$last[ $p ] = $a;
			}
		}
		foreach ( $pairs as $p => $pp ) {
			$ag                   = AIWW_Reliability::agreement( $pp );
			$out['retest'][ $p ] = array(
				'n'     => $ag['n'],
				'same'  => $ag['ci'][0],
				'lo'    => $ag['ci'][1],
				'hi'    => $ag['ci'][2],
				'alpha' => AIWW_Reliability::alpha_nominal( $pp ),
			);
		}

		// Skill: Brier against the base rate (a forecaster who always gives the
		// share of verdicts that came out Supported; no skill score while that
		// share is 0 or 1, because then the base rate is never wrong), interval
		// score against the statistical baseline.
		$sup   = count( array_filter( $results, static function ( $v ) { return 'supported' === $v; } ) );
		$rate  = $results ? $sup / count( $results ) : null;
		$bref  = null === $rate ? null : $rate * ( 1 - $rate );
		$base = array();
		foreach ( $q['forecasts'] as $f ) {
			if ( isset( $actuals[ $f['id'] ] ) ) {
				$base[ $f['id'] ] = AIWW_Panel::interval_score( $f['baseline']['lo80'], $f['baseline']['hi80'], $actuals[ $f['id'] ] );
			}
		}
		$bmean = $base ? array_sum( $base ) / count( $base ) : null;
		foreach ( self::accuracy( $runs, $results, $actuals ) as $p => $s ) {
			$out['skill'][ $p ] = array(
				'brier_skill' => null === $s['brier'] || ! $bref ? null : 1 - $s['brier'] / $bref,
				'range_skill' => null === $s['iscore'] || ! $bmean ? null : 1 - $s['iscore'] / $bmean,
				'scored'      => $s['scored'] + $s['ranges'],
			);
		}

		// Overall rating, in plain words.
		if ( ! $out['enough'] ) {
			$out['rating'] = sprintf( __( 'Too early to rate: %1$d judgements so far, %2$d needed.', 'ai-workwatch' ), count( $units ), self::MIN_UNITS );
		} elseif ( null === $alpha ) {
			$out['rating'] = __( 'The models gave identical verdicts throughout, so agreement beyond chance cannot be measured yet. Identical answers are not proof of accuracy.', 'ai-workwatch' );
		} else {
			$lo            = $out['ci'] ? $out['ci'][0] : $alpha;
			$out['rating'] = sprintf(
				__( 'Across all runs the models show %1$s (alpha %2$s, 95%% interval %3$s to %4$s). %5$s', 'ai-workwatch' ),
				self::band( $alpha ), number_format( $alpha, 2 ), number_format( $out['ci'][0], 2 ), number_format( $out['ci'][1], 2 ),
				$lo >= 0.667 ? __( 'Even the low end of the interval is acceptable, so their shared judgement is consistent enough to report beside the statistics.', 'ai-workwatch' ) : __( 'The low end of the interval is below the 0.667 standard, so treat any one model\'s view with caution and rely on the computed synthesis, not a single model.', 'ai-workwatch' )
			);
		}
		return $out;
	}

	/** Plain words for an agreement statistic (Landis and Koch bands). */
	public static function band( $alpha ) {
		if ( null === $alpha ) {
			return __( 'not measurable (needs some disagreement or more answers)', 'ai-workwatch' );
		}
		if ( $alpha >= 0.8 ) {
			return __( 'strong agreement', 'ai-workwatch' );
		}
		if ( $alpha >= 0.667 ) {
			return __( 'good agreement', 'ai-workwatch' );
		}
		if ( $alpha >= 0.4 ) {
			return __( 'moderate agreement', 'ai-workwatch' );
		}
		return $alpha >= 0.2 ? __( 'weak agreement', 'ai-workwatch' ) : __( 'little or no agreement beyond chance', 'ai-workwatch' );
	}

	private static function pc( $v ) {
		return null === $v ? '–' : round( 100 * $v ) . '%';
	}

	/** The public "Model reliability" tab. */
	public static function render( $runs = null, $q = null, $results = null, $actuals = null ) {
		$runs = null === $runs ? AIWW_Panel::runs() : $runs;
		$q    = null === $q ? AIWW_Panel::questions() : $q;
		if ( null === $results ) {
			$results = array();
			foreach ( $q['hypotheses'] as $hy ) {
				if ( ! empty( $hy['result']['verdict'] ) ) {
					$results[ $hy['id'] ] = $hy['result']['verdict'];
				}
			}
		}
		$actuals = null === $actuals ? AIWW_Panel::actuals( $q ) : $actuals;
		$names   = AIWW_Panel::PROVIDER_NAMES;
		$nm      = static function ( $p ) use ( $names ) {
			return esc_html( $names[ $p ] ?? $p );
		};

		$h  = '<section class="aiww-modelcheck"><h3>' . esc_html__( 'How reliable are the AI models?', 'ai-workwatch' ) . '</h3>';
		$h .= '<p>' . esc_html__( 'The five AI models are a second opinion, not a finding. This tab checks how far they can be trusted, in three ways, all computed in code from the published runs: do they agree with each other, does each give the same answer when asked again, and, once real results arrive, were they right. No model grades itself.', 'ai-workwatch' ) . '</p>';
		if ( ! $runs ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No model comparison has been run yet.', 'ai-workwatch' ) . '</p></section>';
		}

		$ev = self::evaluate( $runs, $q, $results, $actuals );
		$h .= '<div class="aiww-callout"><strong>' . esc_html__( 'Overall:', 'ai-workwatch' ) . '</strong> ' . esc_html( $ev['rating'] ) . '</div>';
		if ( $ev['influence'] && $ev['enough'] ) {
			$top = array_key_first( $ev['influence'] );
			if ( $ev['influence'][ $top ] > 0.05 ) {
				$h .= '<p>' . esc_html( sprintf( __( 'Most different from the rest: %1$s. Without it, the other models\' alpha rises by %2$s, so its answers explain much of the disagreement. Its reasons are shown in the synthesis on the Our study tab.', 'ai-workwatch' ), $names[ $top ] ?? $top, number_format( $ev['influence'][ $top ], 2 ) ) ) . '</p>';
			} else {
				$h .= '<p>' . esc_html__( 'No single model drives the disagreement: leaving any one model out raises the others\' alpha by 0.05 or less.', 'ai-workwatch' ) . '</p>';
			}
		}

		// 1. Agreement in the latest run with two or more answers.
		$latest = null;
		foreach ( $runs as $r ) {
			if ( count( self::ok_answers( $r ) ) >= 2 ) {
				$latest = $r;
				break;
			}
		}
		$h .= '<h4>' . esc_html__( '1. Do the models agree with each other?', 'ai-workwatch' ) . '</h4>';
		if ( ! $latest ) {
			$h .= '<p class="aiww-empty">' . esc_html__( 'Needs a run in which at least two models answered.', 'ai-workwatch' ) . '</p>';
		} else {
			$ag = self::agreement( $latest );
			$h .= '<p>' . esc_html( sprintf(
				/* translators: 1: run date, 2: models, 3: share, 4: units, 5: alpha, 6: band, 7: gap, 8: overlap */
				__( 'In the latest run (%1$s), %2$d models answered. Any two models gave the same verdict on a hypothesis %3$s of the time, across %4$d hypotheses. Krippendorff\'s alpha, which allows for agreement by chance, is %5$s: %6$s. Their chances that a hypothesis is supported differed by %7$s points on average, and their 80%% forecast ranges overlapped in %8$s of pairs.', 'ai-workwatch' ),
				substr( (string) $latest['time'], 0, 10 ), $ag['models'], self::pc( $ag['pair_agree'] ), $ag['units'],
				null === $ag['alpha'] ? '–' : number_format( $ag['alpha'], 2 ), self::band( $ag['alpha'] ),
				null === $ag['p_gap'] ? '–' : round( 100 * $ag['p_gap'] ), self::pc( $ag['range_overlap'] )
			) ) . '</p>';
			if ( null !== $ag['pair_agree'] && null !== $ag['alpha'] && $ag['pair_agree'] >= 0.7 && $ag['alpha'] < 0.4 ) {
				$h .= '<p class="aiww-note">' . esc_html__( 'Why high agreement can still score low: most answers share the same verdict (usually "inconclusive"), so models would often match even by chance. Alpha only credits agreement beyond that, which is why it is the stricter measure.', 'ai-workwatch' ) . '</p>';
			}
			$provs = array_keys( self::ok_answers( $latest ) );
			$h    .= '<table class="aiww-table aiww-matrix"><caption>' . esc_html__( 'Share of hypotheses on which each pair of models gave the same verdict', 'ai-workwatch' ) . '</caption><thead><tr><th></th>';
			foreach ( $provs as $p ) {
				$h .= '<th>' . $nm( $p ) . '</th>';
			}
			$h .= '</tr></thead><tbody>';
			foreach ( $provs as $a ) {
				$h .= '<tr><th>' . $nm( $a ) . '</th>';
				foreach ( $provs as $b ) {
					$v  = $a === $b ? 1.0 : ( $ag['pairs'][ $a . '|' . $b ] ?? $ag['pairs'][ $b . '|' . $a ] ?? null );
					$h .= '<td>' . ( $a === $b ? '–' : esc_html( self::pc( $v ) ) ) . '</td>';
				}
				$h .= '</tr>';
			}
			$h .= '</tbody></table>';
			// Agreement over time.
			$rows = '';
			foreach ( array_slice( $runs, 0, 12 ) as $r ) {
				$g = self::agreement( $r );
				if ( $g['models'] < 2 ) {
					continue;
				}
				$rows .= '<tr><td>' . esc_html( substr( (string) $r['time'], 0, 16 ) ) . '</td><td>' . (int) $g['models'] . '</td><td>' . esc_html( self::pc( $g['pair_agree'] ) ) . '</td><td>' . ( null === $g['alpha'] ? '–' : esc_html( number_format( $g['alpha'], 2 ) ) ) . '</td><td>' . ( null === $g['p_gap'] ? '–' : (int) round( 100 * $g['p_gap'] ) ) . '</td><td>' . esc_html( self::pc( $g['range_overlap'] ) ) . '</td></tr>';
			}
			if ( $rows ) {
				$h .= '<table class="aiww-table"><caption>' . esc_html__( 'Agreement in each run', 'ai-workwatch' ) . '</caption><thead><tr><th>' . esc_html__( 'Run', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Models answering', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Same verdict', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Alpha', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Average gap in chance (points)', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Ranges overlap', 'ai-workwatch' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
			}
		}

		// 2. Stability.
		$st = self::stability( $runs );
		$h .= '<h4>' . esc_html__( '2. Does each model give the same answer when asked again?', 'ai-workwatch' ) . '</h4>';
		$h .= '<p>' . esc_html__( 'Each run asks the same questions with the same instructions. A reliable model should give much the same answer each time unless the data has changed. Only runs with the same model version are compared.', 'ai-workwatch' ) . '</p>';
		$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Model', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Repeat runs compared', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Same verdict as last time (95% interval)', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Average change in chance (points)', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Average shift in forecast range', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $st as $p => $s ) {
			$h .= '<tr><td>' . $nm( $p ) . '<br><code>' . esc_html( $s['model'] ) . '</code></td><td>' . (int) $s['repeats'] . '</td><td>' . esc_html( self::pc( $s['same_share'] ) . ( isset( $ev['retest'][ $p ] ) && $ev['retest'][ $p ]['n'] ? ' (' . self::pc( $ev['retest'][ $p ]['lo'] ) . '–' . self::pc( $ev['retest'][ $p ]['hi'] ) . ', n=' . $ev['retest'][ $p ]['n'] . ')' : '' ) ) . '</td><td>' . ( null === $s['p_change'] ? '–' : (int) round( 100 * $s['p_change'] ) ) . '</td><td>' . ( null === $s['mid_shift'] ? '–' : esc_html( number_format( $s['mid_shift'], 2 ) ) . ' ' . esc_html__( 'points', 'ai-workwatch' ) ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		if ( ! array_filter( wp_list_pluck( $st, 'repeats' ) ) ) {
			$h .= '<p class="aiww-note">' . esc_html__( 'Needs at least two runs with the same model version. With the monthly schedule, the first comparison appears after the next run.', 'ai-workwatch' ) . '</p>';
		}

		// 3. Response reliability.
		$rs = self::response( $runs );
		$h .= '<h4>' . esc_html__( '3. Does each model answer reliably?', 'ai-workwatch' ) . '</h4>';
		$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Model', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Answered', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Items rejected as invalid', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Average cost per run', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Last failure', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $rs as $p => $s ) {
			$h .= '<tr><td>' . $nm( $p ) . '</td><td>' . esc_html( sprintf( __( '%1$d of %2$d runs', 'ai-workwatch' ), $s['answered'], $s['asked'] ) ) . '</td><td>' . (int) $s['dropped'] . '</td><td>$' . esc_html( number_format( $s['cost'] / max( 1, $s['asked'] ), 4 ) ) . '</td><td>' . esc_html( $s['errors'] ? end( $s['errors'] ) : '–' ) . '</td></tr>';
		}
		$h .= '</tbody></table>';

		// 4. Accuracy.
		$ac = self::accuracy( $runs, $results, $actuals );
		$h .= '<h4>' . esc_html__( '4. Were they right?', 'ai-workwatch' ) . '</h4>';
		$any = array_filter( $ac, static function ( $s ) {
			return $s['scored'] || $s['ranges'];
		} );
		if ( ! $any ) {
			$first = '';
			foreach ( $q['forecasts'] as $f ) {
				$first = ( '' === $first || $f['target_period'] < $first ) ? $f['target_period'] : $first;
			}
			$h .= '<p>' . esc_html( sprintf( __( 'Not yet: accuracy can only be scored against real results. Hypotheses are scored once the statistical tests have run, and forecasts once the ABS publishes the figure for the target month (first: %s). Until then, agreement and stability above are the only checks, and agreement is not accuracy: models trained on similar text can agree and all be wrong.', 'ai-workwatch' ), $first ? $first : '–' ) ) . '</p>';
		} else {
			$h .= '<table class="aiww-table"><thead><tr><th>' . esc_html__( 'Model', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Brier score (lower is better)', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Forecast ranges that held', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Interval score (lower is better)', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Skill vs coin toss', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Skill vs statistical baseline', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
			foreach ( $ac as $p => $s ) {
				$sk = $ev['skill'][ $p ] ?? array( 'brier_skill' => null, 'range_skill' => null );
				$h .= '<tr><td>' . $nm( $p ) . '</td><td>' . ( null === $s['brier'] ? '–' : esc_html( number_format( $s['brier'], 3 ) . ' (' . $s['scored'] . ')' ) ) . '</td><td>' . ( null === $s['hit'] ? '–' : esc_html( self::pc( $s['hit'] ) . ' (' . $s['ranges'] . ')' ) ) . '</td><td>' . ( null === $s['iscore'] ? '–' : esc_html( number_format( $s['iscore'], 2 ) ) ) . '</td><td>' . ( null === $sk['brier_skill'] ? '–' : esc_html( sprintf( '%+.0f%%', 100 * $sk['brier_skill'] ) ) ) . '</td><td>' . ( null === $sk['range_skill'] ? '–' : esc_html( sprintf( '%+.0f%%', 100 * $sk['range_skill'] ) ) ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		$h .= '<p class="aiww-note">' . esc_html__( 'How these are measured: verdict agreement is the share of model pairs giving the same verdict; Krippendorff\'s alpha (nominal) corrects that for chance, with 0.8 or more counted as strong and under 0.667 as not reliable. Brier score is the squared gap between a model\'s chance that a hypothesis is Supported and the result (1 if Supported, 0 if Rejected or Inconclusive), so every verdict is scored. Interval score (Gneiting and Raftery 2007, 80% level) penalises both wide ranges and misses. Skill above 0% means better than the comparison: for hypotheses, always giving the share of verdicts that came out Supported (no skill score while none or all were); for forecasts, the code-computed statistical range. With few verdicts, all from one test run, these scores are early and not evidence of forecasting skill. Intervals: alpha by bootstrap over judgements (500 draws, seeded); repeat agreement by the Wilson method. The model that departs most is found by recomputing alpha with each model left out.', 'ai-workwatch' ) . '</p>';
		return $h . '</section>';
	}
}
