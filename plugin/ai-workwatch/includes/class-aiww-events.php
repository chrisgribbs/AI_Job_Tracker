<?php
/**
 * Employment events: storage, revisions, review and verified counters.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Events {

	const CATEGORIES = array(
		'jobs_eliminated'        => 'AI-related jobs eliminated',
		'reductions_announced'   => 'AI-related job reductions announced',
		'jobs_created'           => 'AI-related jobs created',
		'recruitment_expansion'  => 'AI-related recruitment expansion',
		'recruitment_slowdown'   => 'AI-related recruitment slowdown',
		'transformation'         => 'AI-related job transformation',
		'adoption_unquantified'  => 'AI adoption without quantified workforce impact',
		'restructuring_mixed'    => 'Restructuring with mixed or uncertain causes',
		'unrelated'              => 'Unrelated employment change',
	);

	const PRECISION   = array( 'exact', 'approximate', 'unknown' );
	const AI_ROLE     = array( 'primary', 'contributing', 'unconfirmed' );
	const CHANGE      = array( 'occurred', 'planned' );
	const RELIABILITY = array( 'official', 'primary', 'secondary', 'unverified' );
	const REVIEW      = array( 'pending', 'verified', 'rejected', 'merged' );
	const SCOPES      = array( '', 'national', 'NSW', 'VIC', 'QLD', 'WA', 'SA', 'TAS', 'ACT', 'NT' );

	/** Fields that describe an event (used for hashing and revisions). */
	const CONTENT_FIELDS = array(
		'title', 'organisation', 'summary', 'category', 'announcement_date', 'effective_date',
		'au_jobs_min', 'au_jobs_max', 'global_jobs', 'number_precision', 'ai_role', 'change_status',
		'scope', 'industry', 'occupations', 'source_url', 'source_name', 'source_reliability', 'evidence',
	);

	/** Clean any incoming event array (feed, AI or admin form). */
	public static function sanitize( array $in ) {
		$out = array();
		$txt = static function ( $v, $len = 255 ) {
			return mb_substr( sanitize_text_field( (string) $v ), 0, $len );
		};
		$int = static function ( $v ) {
			if ( null === $v || '' === $v || ! is_numeric( $v ) ) {
				return null;
			}
			$n = (int) $v;
			return $n >= 0 ? $n : null;
		};
		$date = static function ( $v ) {
			$v = trim( (string) $v );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;
		};
		$enum = static function ( $v, $allowed, $default ) {
			return in_array( $v, $allowed, true ) ? $v : $default;
		};

		$out['title']              = $txt( $in['title'] ?? '' );
		$out['organisation']       = $txt( $in['organisation'] ?? '', 191 );
		$out['summary']            = sanitize_textarea_field( (string) ( $in['summary'] ?? '' ) );
		$out['category']           = $enum( $in['category'] ?? '', array_keys( self::CATEGORIES ), 'adoption_unquantified' );
		$out['announcement_date']  = $date( $in['announcement_date'] ?? '' );
		$out['effective_date']     = $date( $in['effective_date'] ?? '' );
		$out['au_jobs_min']        = $int( $in['au_jobs_min'] ?? null );
		$out['au_jobs_max']        = $int( $in['au_jobs_max'] ?? null );
		$out['global_jobs']        = $int( $in['global_jobs'] ?? null );
		$out['number_precision']   = $enum( $in['number_precision'] ?? '', self::PRECISION, 'unknown' );
		$out['ai_role']            = $enum( $in['ai_role'] ?? '', self::AI_ROLE, 'unconfirmed' );
		$out['change_status']      = $enum( $in['change_status'] ?? '', self::CHANGE, 'planned' );
		$out['scope']              = $enum( $in['scope'] ?? '', self::SCOPES, '' );
		$out['industry']           = $txt( $in['industry'] ?? '', 120 );
		$out['occupations']        = $txt( is_array( $in['occupations'] ?? null ) ? implode( ', ', $in['occupations'] ) : ( $in['occupations'] ?? '' ), 1000 );
		$out['source_url']         = esc_url_raw( (string) ( $in['source_url'] ?? '' ) );
		$out['source_name']        = $txt( $in['source_name'] ?? '', 191 );
		$out['source_reliability'] = $enum( $in['source_reliability'] ?? '', self::RELIABILITY, 'secondary' );
		$out['evidence']           = sanitize_textarea_field( (string) ( $in['evidence'] ?? '' ) );

		// Integrity rules: unknown means no numbers; numbers mean not unknown.
		if ( null === $out['au_jobs_min'] && null !== $out['au_jobs_max'] ) {
			$out['au_jobs_min'] = $out['au_jobs_max'];
		}
		if ( null !== $out['au_jobs_min'] && null !== $out['au_jobs_max'] && $out['au_jobs_max'] < $out['au_jobs_min'] ) {
			$out['au_jobs_max'] = $out['au_jobs_min'];
		}
		if ( 'unknown' === $out['number_precision'] ) {
			$out['au_jobs_min'] = null;
			$out['au_jobs_max'] = null;
		} elseif ( null === $out['au_jobs_min'] ) {
			$out['number_precision'] = 'unknown';
		}
		return $out;
	}

	public static function hash( array $clean ) {
		$parts = array();
		foreach ( self::CONTENT_FIELDS as $f ) {
			$parts[] = (string) ( $clean[ $f ] ?? '' );
		}
		return sha1( implode( '|', $parts ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . AIWW_DB::t( 'events' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	public static function get_by_key( $key ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . AIWW_DB::t( 'events' ) . ' WHERE event_key = %s', $key ), ARRAY_A );
	}

	/** Insert a new event. Returns id or 0. */
	public static function create( array $data, $origin, $key = '', $review_status = 'pending', $extra = array() ) {
		global $wpdb;
		$clean = self::sanitize( $data );
		$now   = current_time( 'mysql', true );
		$row   = array_merge( $clean, array(
			'event_key'       => $key ? mb_substr( sanitize_text_field( $key ), 0, 191 ) : $origin . '-' . wp_generate_uuid4(),
			'origin'          => $origin,
			'review_status'   => in_array( $review_status, self::REVIEW, true ) ? $review_status : 'pending',
			'discovered_date' => wp_date( 'Y-m-d' ),
			'content_hash'    => self::hash( $clean ),
			'created_at'      => $now,
			'updated_at'      => $now,
		), $extra );
		if ( 'verified' === $row['review_status'] ) {
			$row['reviewed_at'] = $now;
		}
		$ok = $wpdb->insert( AIWW_DB::t( 'events' ), $row );
		self::flush_cache();
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update an event, saving the previous version as a revision first.
	 * $changes may contain content fields and/or review fields.
	 */
	public static function update( $id, array $changes, $reason, $by = '' ) {
		global $wpdb;
		$old = self::get( $id );
		if ( ! $old ) {
			return false;
		}
		$wpdb->insert( AIWW_DB::t( 'event_revisions' ), array(
			'event_id'   => $id,
			'snapshot'   => wp_json_encode( $old ),
			'reason'     => mb_substr( sanitize_text_field( $reason ), 0, 255 ),
			'changed_by' => $by ? $by : self::actor(),
			'created_at' => current_time( 'mysql', true ),
		) );

		$row = array();
		if ( array_intersect( array_keys( $changes ), self::CONTENT_FIELDS ) ) {
			$merged = array_merge( $old, $changes );
			$row    = self::sanitize( $merged );
			$row['content_hash'] = self::hash( $row );
		}
		foreach ( array( 'review_status', 'review_note', 'merged_into' ) as $f ) {
			if ( array_key_exists( $f, $changes ) ) {
				$row[ $f ] = $changes[ $f ];
			}
		}
		if ( isset( $row['review_status'] ) && $row['review_status'] !== $old['review_status'] ) {
			$row['reviewed_at'] = current_time( 'mysql', true );
			$row['reviewed_by'] = get_current_user_id() ? get_current_user_id() : null;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$ok = false !== $wpdb->update( AIWW_DB::t( 'events' ), $row, array( 'id' => $id ) );
		self::flush_cache();
		return $ok;
	}

	public static function revisions( $id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . AIWW_DB::t( 'event_revisions' ) . ' WHERE event_id = %d ORDER BY id DESC', $id ), ARRAY_A );
	}

	public static function query( $args = array() ) {
		global $wpdb;
		$args  = wp_parse_args( $args, array( 'status' => 'verified', 'category' => '', 'scope' => '', 'limit' => 20, 'offset' => 0, 'search' => '' ) );
		$where = array( '1=1' );
		$vals  = array();
		if ( $args['status'] ) {
			$where[] = 'review_status = %s';
			$vals[]  = $args['status'];
		}
		if ( $args['category'] ) {
			$where[] = 'category = %s';
			$vals[]  = $args['category'];
		}
		if ( $args['scope'] ) {
			$where[] = 'scope = %s';
			$vals[]  = $args['scope'];
		}
		if ( $args['search'] ) {
			$where[] = '(title LIKE %s OR organisation LIKE %s)';
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$vals[]  = $like;
			$vals[]  = $like;
		}
		$sql    = 'SELECT * FROM ' . AIWW_DB::t( 'events' ) . ' WHERE ' . implode( ' AND ', $where )
			. ' ORDER BY COALESCE(effective_date, announcement_date, discovered_date) DESC, id DESC LIMIT %d OFFSET %d';
		$vals[] = (int) $args['limit'];
		$vals[] = (int) $args['offset'];
		return $wpdb->get_results( $wpdb->prepare( $sql, $vals ), ARRAY_A );
	}

	public static function count_by_status() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT review_status, COUNT(*) n FROM ' . AIWW_DB::t( 'events' ) . ' GROUP BY review_status', ARRAY_A );
		$out  = array_fill_keys( self::REVIEW, 0 );
		foreach ( $rows as $r ) {
			$out[ $r['review_status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** Possible duplicates: same organisation within 60 days of each other. */
	public static function possible_duplicates( array $event ) {
		global $wpdb;
		if ( '' === $event['organisation'] ) {
			return array();
		}
		$d = $event['announcement_date'] ? $event['announcement_date'] : $event['discovered_date'];
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT id, title, review_status, announcement_date FROM ' . AIWW_DB::t( 'events' ) . "
			 WHERE id <> %d AND organisation = %s AND review_status IN ('pending','verified')
			 AND ABS(DATEDIFF(COALESCE(announcement_date, discovered_date), %s)) <= 60 LIMIT 5",
			$event['id'], $event['organisation'], $d
		), ARRAY_A );
	}

	/**
	 * Verified counters. All arithmetic happens here in SQL.
	 * Reductions count only verified events where AI is the primary or a
	 * contributing cause and a number was reported; the lower bound is used.
	 * Dates are the event's effective date (else announcement date), never
	 * the date it was discovered.
	 */
	public static function stats() {
		$cached = get_transient( 'aiww_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$t     = AIWW_DB::t( 'events' );
		$today = wp_date( 'Y-m-d' );
		$month = wp_date( 'Y-m-01' );
		$year  = wp_date( 'Y-01-01' );
		$base  = "FROM $t WHERE review_status = 'verified' AND ai_role IN ('primary','contributing')";
		$date  = 'COALESCE(effective_date, announcement_date)';
		$red   = "category IN ('jobs_eliminated','reductions_announced')";

		$sum = static function ( $sql ) use ( $wpdb ) {
			return (int) $wpdb->get_var( $sql );
		};

		$occ = "$base AND $red AND change_status = 'occurred' AND au_jobs_min IS NOT NULL";
		$s   = array(
			'reductions_today'   => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date = %s", $today ) ),
			'reductions_month'   => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date >= %s", $month ) ),
			'reductions_year'    => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date >= %s", $year ) ),
			'reductions_total'   => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $occ" ),
			'planned_total'      => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $base AND $red AND change_status = 'planned' AND au_jobs_min IS NOT NULL" ),
			'created_total'      => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $base AND category = 'jobs_created' AND au_jobs_min IS NOT NULL" ),
			'events_total'       => $sum( "SELECT COUNT(*) FROM $t WHERE review_status = 'verified'" ),
			'events_unknown_num' => $sum( "SELECT COUNT(*) $base AND $red AND au_jobs_min IS NULL" ),
			'today'              => $today,
			'since'              => (string) AIWW_Settings::get( 'tracking_start' ),
			'computed_at'        => current_time( 'mysql' ),
		);
		if ( '' === $s['since'] ) {
			$s['since'] = (string) $wpdb->get_var( "SELECT MIN(DATE(created_at)) FROM $t" );
		}
		set_transient( 'aiww_stats', $s, 60 * max( 1, (int) AIWW_Settings::get( 'cache_minutes' ) ) );
		return $s;
	}

	public static function flush_cache() {
		delete_transient( 'aiww_stats' );
	}

	private static function actor() {
		$u = wp_get_current_user();
		return $u && $u->exists() ? $u->user_login : 'system';
	}
}
