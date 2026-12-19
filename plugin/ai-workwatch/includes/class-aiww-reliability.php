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
			'category'    => array( 'alpha' => self::alpha_nominal( $cat ), 'agree' => self::agreement( $cat ) ),
			'attribution' => array( 'alpha' => self::alpha_nominal( $att ), 'agree' => self::agreement( $att ) ),
			'number'      => array( 'alpha' => self::alpha_nominal( $num ), 'agree' => self::agreement( $num ) ),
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
		foreach ( $rows as $r ) {
			$ai = json_decode( (string) $r['ai_original'], true );
			if ( ! is_array( $ai ) ) {
				continue;
			}
			$cat[] = array( $ai['category'] ?? null, $r['category'] );
			if ( isset( $ai['attribution'] ) ) {
				$att[] = array( $ai['attribution'], $r['attribution'] );
			}
			$num[] = array( isset( $ai['au_jobs_min'] ) && null !== $ai['au_jobs_min'] ? (int) $ai['au_jobs_min'] : 'none', null === $r['au_jobs_min'] ? 'none' : (int) $r['au_jobs_min'] );
		}
		return array(
			'relevance'   => array( 'k' => $verified, 'n' => $verified + $rejected, 'ci' => self::wilson( $verified, $verified + $rejected ) ),
			'category'    => array( 'alpha' => self::alpha_nominal( $cat ), 'agree' => self::agreement( $cat ) ),
			'attribution' => array( 'alpha' => self::alpha_nominal( $att ), 'agree' => self::agreement( $att ) ),
			'number'      => array( 'alpha' => self::alpha_nominal( $num ), 'agree' => self::agreement( $num ) ),
		);
	}

	/** Public summary for the methodology page (no event detail). */
	public static function public_summary() {
		$cached = get_transient( 'aiww_reliability' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$r = array( 'second' => self::second_coder_report(), 'ai' => self::ai_report() );
		set_transient( 'aiww_reliability', $r, HOUR_IN_SECONDS );
		return $r;
	}
}
