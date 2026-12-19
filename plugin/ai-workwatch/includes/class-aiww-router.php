<?php
/**
 * Automatic model routing. Each AI task gets the model that fits it best,
 * chosen from OpenRouter's live model list (never hard-coded ids):
 *
 *   triage  – "is this article worth a full read?"  Tiny output, runs on
 *             every candidate article, so the cheapest capable model wins.
 *   extract – full structured extraction of the event. Accuracy matters most,
 *             so a stronger model within a price ceiling.
 *   verify  – an independent second reading of important events, always by
 *             a different provider than the one that extracted it.
 *
 * Scores combine price, context size, preferred providers and what this site
 * has learned: valid-JSON rate from the AI log, and (for extract) how often
 * editors approved a model's events unchanged. A small share of calls tries
 * the runner-up so new or cheaper models get a fair trial.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Router {

	/** Task profiles. Prices are USD per million tokens (input + output). */
	const TASKS = array(
		'triage'  => array(
			'label'       => 'Triage (is the article relevant?)',
			'min_context' => 16000,
			'max_price'   => 1.0,
			'prefer'      => 'cheap',
			'max_tokens'  => 80,
		),
		'extract' => array(
			'label'       => 'Extraction (structured event)',
			'min_context' => 32000,
			'max_price'   => 4.0,
			'prefer'      => 'quality',
			'max_tokens'  => 700,
		),
		'verify'  => array(
			'label'       => 'Second opinion (different provider)',
			'min_context' => 32000,
			'max_price'   => 6.0,
			'prefer'      => 'quality',
			'max_tokens'  => 700,
		),
	);

	const EXPLORE_EVERY = 10; // 1 call in 10 tries the runner-up.

	public static function provider( $model_id ) {
		return strtok( (string) $model_id, '/' );
	}

	/**
	 * Ordered list of model ids for a task: best first, then fallbacks from
	 * other providers. A manual override in Settings always comes first.
	 */
	public static function models_for( $task, $exclude_provider = '' ) {
		$ranked   = self::rank( $task, $exclude_provider );
		$override = trim( (string) AIWW_Settings::get( 'ai_model_' . $task ) );
		if ( '' === $override && 'extract' === $task ) {
			$override = trim( (string) AIWW_Settings::get( 'ai_model' ) ); // Model chosen before v0.4.
		}
		$ids      = wp_list_pluck( $ranked, 'id' );
		if ( $override && ( ! $exclude_provider || self::provider( $override ) !== $exclude_provider ) ) {
			array_unshift( $ids, $override );
			$ids = array_values( array_unique( $ids ) );
		} elseif ( count( $ids ) > 1 && self::explore_turn( $task ) ) {
			// Give the runner-up a turn now and then, so routing keeps learning.
			$runner = $ids[1];
			$ids[1] = $ids[0];
			$ids[0] = $runner;
		}
		// Best model, then up to two fallbacks from different providers.
		$out  = array();
		$seen = array();
		foreach ( $ids as $id ) {
			$p = self::provider( $id );
			if ( ! $out || ! isset( $seen[ $p ] ) ) {
				$out[]      = $id;
				$seen[ $p ] = true;
			}
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	private static function explore_turn( $task ) {
		$n = (int) get_option( 'aiww_route_n_' . $task, 0 ) + 1;
		update_option( 'aiww_route_n_' . $task, $n, false );
		return 0 === $n % self::EXPLORE_EVERY;
	}

	/** All eligible models for a task with their score, best first. */
	public static function rank( $task, $exclude_provider = '' ) {
		$profile = self::TASKS[ $task ] ?? self::TASKS['extract'];
		$models  = AIWW_OpenRouter::models();
		if ( is_wp_error( $models ) || ! $models ) {
			return array();
		}
		$prefer = array_filter( array_map( 'trim', explode( ',', strtolower( (string) AIWW_Settings::get( 'ai_preferred_providers' ) ) ) ) );
		$stats  = self::stats( $task );
		$out    = array();
		foreach ( $models as $m ) {
			$price = $m['in'] + $m['out'];
			if ( empty( $m['structured'] ) || $price <= 0 || $price > $profile['max_price'] ) {
				continue; // Needs strict JSON; free tiers are rate-limited and unreliable.
			}
			if ( ( $m['context'] ?? 0 ) && $m['context'] < $profile['min_context'] ) {
				continue;
			}
			$prov = self::provider( $m['id'] );
			if ( $exclude_provider && $prov === $exclude_provider ) {
				continue;
			}
			$s = self::score( $profile, $price, in_array( $prov, $prefer, true ), $stats[ $m['id'] ] ?? array() );
			if ( $s <= 0 ) {
				continue;
			}
			$out[] = $m + array( 'price' => $price, 'score' => $s, 'stats' => $stats[ $m['id'] ] ?? array() );
		}
		usort( $out, static function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		return $out;
	}

	/**
	 * Score in (0, ~2]. Pure function so it can be unit tested.
	 * - cheap tasks: lower price scores higher.
	 * - quality tasks: within the ceiling, price is a rough proxy for
	 *   capability, with diminishing returns (log scale).
	 * - learned reliability and editor acceptance multiply the score.
	 */
	public static function score( array $profile, $price, $preferred, array $st ) {
		$ceiling = max( 0.01, (float) $profile['max_price'] );
		if ( 'cheap' === $profile['prefer'] ) {
			$base = 1 - min( 1, $price / $ceiling ) * 0.8;
		} else {
			$base = 0.4 + 0.6 * log( 1 + 9 * min( 1, $price / $ceiling ) ) / log( 10 );
		}
		if ( $preferred ) {
			$base *= 1.15;
		}
		// Laplace-smoothed rates, so a model with no history starts neutral.
		$calls   = (int) ( $st['calls'] ?? 0 );
		$ok      = (int) ( $st['ok'] ?? 0 );
		$valid   = ( $ok + 4 ) / ( $calls + 4 );
		$judged  = (int) ( $st['judged'] ?? 0 );
		$good    = (float) ( $st['good'] ?? 0 );
		$accept  = ( $good + 2 ) / ( $judged + 2 );
		// A model that keeps failing drops out.
		if ( $calls >= 10 && $ok / $calls < 0.5 ) {
			return 0;
		}
		return $base * $valid * ( 0.5 + 0.5 * $accept );
	}

	/** Learned per-model stats for a task, from the last 90 days. */
	public static function stats( $task ) {
		$cached = get_transient( 'aiww_route_stats_' . $task );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
		$out   = array();
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT model, COUNT(*) calls, SUM(ok) ok, AVG(cost_usd) cost FROM ' . AIWW_DB::t( 'ai_log' ) . ' WHERE purpose = %s AND created_at >= %s GROUP BY model',
			$task, $since
		), ARRAY_A );
		foreach ( $rows as $r ) {
			$out[ $r['model'] ] = array( 'calls' => (int) $r['calls'], 'ok' => (int) $r['ok'], 'avg_cost' => (float) $r['cost'], 'judged' => 0, 'good' => 0 );
		}
		if ( 'extract' === $task ) {
			// Editor outcome for AI-drafted events: approved unchanged = 1,
			// approved after edits = 0.5, rejected = 0.
			$ev   = AIWW_DB::t( 'events' );
			$rv   = AIWW_DB::t( 'event_revisions' );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT e.ai_model model, e.review_status st,
				 (SELECT COUNT(*) FROM $rv r WHERE r.event_id = e.id AND r.reason LIKE 'Edited:%%') edits
				 FROM $ev e WHERE e.origin = 'ai' AND e.ai_model <> '' AND e.review_status IN ('verified','rejected') AND e.created_at >= %s",
				$since
			), ARRAY_A );
			foreach ( $rows as $r ) {
				$m = $r['model'];
				if ( ! isset( $out[ $m ] ) ) {
					$out[ $m ] = array( 'calls' => 0, 'ok' => 0, 'avg_cost' => 0, 'judged' => 0, 'good' => 0 );
				}
				$out[ $m ]['judged']++;
				$out[ $m ]['good'] += 'rejected' === $r['st'] ? 0 : ( (int) $r['edits'] ? 0.5 : 1 );
			}
		}
		set_transient( 'aiww_route_stats_' . $task, $out, HOUR_IN_SECONDS );
		return $out;
	}

	public static function flush() {
		foreach ( array_keys( self::TASKS ) as $t ) {
			delete_transient( 'aiww_route_stats_' . $t );
		}
	}
}
