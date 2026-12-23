<?php
/**
 * Coding reliability: how far two independent coders (or the AI draft and
 * the editor) agree. Krippendorff's alpha for categories, Wilson 95%
 * intervals for proportions. Pure functions first, so they can be tested
 * without WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Reliability {

	/** Conventional thresholds (Krippendorff 2004; Hayes & Krippendorff 2007). */
	const ALPHA_RELIABLE  = 0.800;
	const ALPHA_TENTATIVE = 0.667;

	/**
	 * Fewest double-coded units before alpha is reported publicly. Below
	 * this the interval is too wide to tell reliable from unreliable
	 * coding, so the page says "not yet measured" instead.
	 */
	const MIN_UNITS = 20;

	/**
	 * Krippendorff's alpha, nominal data, two coders, no missing values.
	 * $pairs: list of [value_a, value_b]. Returns null when undefined
	 * (fewer than two units, or every value identical).
	 */
	public static function alpha_nominal( array $pairs ) {
		$o = array();
		$n = 0;
		foreach ( $pairs as $p ) {
			if ( ! is_array( $p ) || count( $p ) !== 2 || null === $p[0] || null === $p[1] ) {
				continue;
			}
			$a = (string) $p[0];
			$b = (string) $p[1];
			// Each unit with two values adds one coincidence each way.
			$o[ $a ][ $b ] = ( $o[ $a ][ $b ] ?? 0 ) + 1;
			$o[ $b ][ $a ] = ( $o[ $b ][ $a ] ?? 0 ) + 1;
			$n += 2;
		}
		if ( $n < 4 ) {
			return null;
		}
		$nc = array();
		foreach ( $o as $c => $row ) {
			$nc[ $c ] = array_sum( $row );
		}
		$disagree = 0;
		foreach ( $o as $c => $row ) {
			foreach ( $row as $k => $v ) {
				if ( $c !== $k ) {
					$disagree += $v;
				}
			}
		}
		$expected = 0;
		foreach ( $nc as $c => $vc ) {
			foreach ( $nc as $k => $vk ) {
				if ( $c !== $k ) {
					$expected += $vc * $vk;
				}
			}
		}
		if ( 0 == $expected ) { // phpcs:ignore -- int/float compare.
			return null;
		}
		return 1 - ( $n - 1 ) * $disagree / $expected;
	}

	/**
	 * Bootstrap 95% interval for nominal alpha: resample units with
	 * replacement (Hayes & Krippendorff 2007). A fixed seed keeps the
	 * published interval reproducible. Returns array( low, high ) or null.
	 */
	public static function alpha_bootstrap( array $pairs, $draws = 1000, $seed = 20261220 ) {
		$units = array_values( array_filter( $pairs, static function ( $p ) {
			return is_array( $p ) && 2 === count( $p ) && null !== $p[0] && null !== $p[1];
		} ) );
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
			$a = self::alpha_nominal( $sample );
			// A resample with no variation has perfect agreement on what it holds.
			$vals[] = null === $a ? 1.0 : $a;
		}
		mt_srand();
		sort( $vals );
		$lo = $vals[ (int) floor( 0.025 * ( $draws - 1 ) ) ];
		$hi = $vals[ (int) ceil( 0.975 * ( $draws - 1 ) ) ];
		return array( $lo, $hi );
	}

	/** Alpha, its bootstrap interval and simple agreement for one field. */
	public static function field( array $pairs ) {
		return array(
			'alpha' => self::alpha_nominal( $pairs ),
			'ci'    => self::alpha_bootstrap( $pairs ),
			'agree' => self::agreement( $pairs ),
		);
	}

	/** Whether enough units were double-coded to publish an alpha. */
	public static function reportable( $units ) {
		return (int) $units >= self::MIN_UNITS;
	}

	/** Wilson score interval for k successes in n trials (95%). */
	public static function wilson( $k, $n, $z = 1.96 ) {
		if ( $n <= 0 ) {
			return array( null, null, null );
		}
		$p      = $k / $n;
		$den    = 1 + $z * $z / $n;
		$centre = ( $p + $z * $z / ( 2 * $n ) ) / $den;
		$half   = $z * sqrt( $p * ( 1 - $p ) / $n + $z * $z / ( 4 * $n * $n ) ) / $den;
		return array( $p, max( 0, $centre - $half ), min( 1, $centre + $half ) );
	}

	/** Share of pairs that match exactly, with its interval. */
	public static function agreement( array $pairs ) {
		$k = 0;
		$n = 0;
		foreach ( $pairs as $p ) {
			if ( null === $p[0] || null === $p[1] ) {
				continue;
			}
			$n++;
			$k += ( (string) $p[0] === (string) $p[1] ) ? 1 : 0;
		}
		return array( 'n' => $n, 'k' => $k, 'ci' => self::wilson( $k, $n ) );
	}

	/**
	 * How often the first coding of a yes/no field misses a real "yes" and
	 * how often it raises a false one, taking the second coding as right.
	 * Agreement alone hides this when one answer is much more common.
	 * $pairs: list of [drafted, final], each true or false.
	 */
	public static function errors( array $pairs ) {
		$c = array( 'hit' => 0, 'false_alarm' => 0, 'miss' => 0, 'clear' => 0 );
		foreach ( $pairs as $p ) {
			$c[ $p[0] ? ( $p[1] ? 'hit' : 'false_alarm' ) : ( $p[1] ? 'miss' : 'clear' ) ]++;
		}
		$den = 2 * $c['hit'] + $c['false_alarm'] + $c['miss'];
		return $c + array(
			'n'                => count( $pairs ),
			'miss_rate'        => self::wilson( $c['miss'], $c['miss'] + $c['hit'] ),
			'false_alarm_rate' => self::wilson( $c['false_alarm'], $c['false_alarm'] + $c['hit'] ),
			'f1'               => $den ? 2 * $c['hit'] / $den : null,
		);
	}

	public static function verdict( $alpha ) {
		if ( null === $alpha ) {
			return 'Not enough data';
		}
		if ( $alpha >= self::ALPHA_RELIABLE ) {
			return 'Reliable';
		}
		if ( $alpha >= self::ALPHA_TENTATIVE ) {
			return 'Tentative';
		}
		return 'Below standard';
	}

	/* --------------------------- From the database --------------------------- */

	/** Editor against a blind second coder. */
	public static function second_coder_report() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT category, attribution, au_jobs_min, coder2_category, coder2_attribution, coder2_au_jobs_min FROM ' . AIWW_DB::t( 'events' ) . ' WHERE coder2_at IS NOT NULL', ARRAY_A );
		$cat  = array();
		$att  = array();
		$num  = array();
		foreach ( $rows as $r ) {
			$cat[] = array( $r['category'], $r['coder2_category'] );
			$att[] = array( $r['attribution'], $r['coder2_attribution'] );
			$num[] = array( null === $r['au_jobs_min'] ? 'none' : (int) $r['au_jobs_min'], null === $r['coder2_au_jobs_min'] ? 'none' : (int) $r['coder2_au_jobs_min'] );
		}
		return array(
			'units'       => count( $rows ),
			'category'    => self::field( $cat ),
			'attribution' => self::field( $att ),
			'number'      => self::field( $num ),
		);
	}

	/** The AI's first draft against the editor's final decision. */
	public static function ai_report() {
		global $wpdb;
		$t        = AIWW_DB::t( 'events' );
		$verified = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE origin = 'ai' AND review_status IN ('verified','merged')" );
		$rejected = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE origin = 'ai' AND review_status = 'rejected'" );
		$rows     = $wpdb->get_results( "SELECT category, attribution, au_jobs_min, ai_original FROM $t WHERE origin = 'ai' AND review_status = 'verified' AND ai_original IS NOT NULL", ARRAY_A );
		$cat      = array();
		$att      = array();
		$num      = array();
		$is_emp   = static function ( $a ) {
			return in_array( $a, array( 'employer_stated', 'employer_mentioned' ), true );
		};
		$e_att    = array();
		$e_num    = array();
		$wrong    = array( 0, 0 );
		foreach ( $rows as $r ) {
			$ai = json_decode( (string) $r['ai_original'], true );
			if ( ! is_array( $ai ) ) {
				continue;
			}
			$cat[] = array( $ai['category'] ?? null, $r['category'] );
			if ( isset( $ai['attribution'] ) ) {
				$att[]   = array( $ai['attribution'], $r['attribution'] );
				$e_att[] = array( $is_emp( $ai['attribution'] ), $is_emp( $r['attribution'] ) );
			}
			$has_ai  = isset( $ai['au_jobs_min'] );
			$has_ed  = null !== $r['au_jobs_min'];
			$e_num[] = array( $has_ai, $has_ed );
			if ( $has_ai && $has_ed ) {
				$wrong[1]++;
				$wrong[0] += (int) $ai['au_jobs_min'] === (int) $r['au_jobs_min'] ? 0 : 1;
			}
			$num[] = array( isset( $ai['au_jobs_min'] ) && null !== $ai['au_jobs_min'] ? (int) $ai['au_jobs_min'] : 'none', null === $r['au_jobs_min'] ? 'none' : (int) $r['au_jobs_min'] );
		}
		return array(
			'relevance'   => array( 'k' => $verified, 'n' => $verified + $rejected, 'ci' => self::wilson( $verified, $verified + $rejected ) ),
			'category'    => array( 'alpha' => self::alpha_nominal( $cat ), 'agree' => self::agreement( $cat ) ),
			'attribution' => array( 'alpha' => self::alpha_nominal( $att ), 'agree' => self::agreement( $att ) ),
			'number'      => array( 'alpha' => self::alpha_nominal( $num ), 'agree' => self::agreement( $num ) ),
			'errors'      => array(
				'attribution' => self::errors( $e_att ),
				'number'      => self::errors( $e_num ) + array( 'wrong' => $wrong[0], 'both' => $wrong[1] ),
			),
		);
	}

	/** Public summary for the methodology page (no event detail). */
	public static function public_summary() {
		$cached = get_transient( 'aiww_reliability' );
		if ( is_array( $cached ) && isset( $cached['ai']['errors'] ) ) {
			return $cached;
		}
		$r = array( 'second' => self::second_coder_report(), 'ai' => self::ai_report() );
		set_transient( 'aiww_reliability', $r, HOUR_IN_SECONDS );
		return $r;
	}
}
