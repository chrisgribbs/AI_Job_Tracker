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
		'work_redesign'          => 'AI work redesign or reskilling program',
		'adoption_unquantified'  => 'AI adoption without quantified workforce impact',
		'restructuring_mixed'    => 'Restructuring with mixed or uncertain causes',
		'reductions_not_ai'      => 'Job cuts where the employer gave no AI reason',
		'unrelated'              => 'Unrelated employment change',
	);

	/**
	 * Who links the change to AI. Only the first two count in the headline:
	 * a reported reason is evidence of attribution, not proof of cause.
	 */
	const ATTRIBUTION = array(
		'employer_stated'    => 'Employer says AI is the reason',
		'employer_mentioned' => 'Employer names AI among other reasons',
		'reported_inference' => 'Linked to AI by journalists or analysts only',
		'unconfirmed'        => 'AI link not confirmed',
	);
	const COUNTED_ATTRIBUTION = array( 'employer_stated', 'employer_mentioned' );

	/**
	 * Every redundancy round the tracker logs, whatever its cause. This is
	 * the denominator for the share of rounds that cite AI.
	 */
	const ROUND_CATEGORIES = array( 'jobs_eliminated', 'reductions_announced', 'restructuring_mixed', 'reductions_not_ai' );

	/** Fewest verified rounds before the AI share is shown publicly. */
	const MIN_ROUNDS = 20;

	/** What happened to a planned cut when it was followed up. */
	const FOLLOWUP = array(
		''               => 'Not yet followed up',
		'proceeded'      => 'Went ahead as announced',
		'reduced'        => 'Went ahead at a smaller scale',
		'reversed'       => 'Reversed or abandoned',
		'no_information' => 'No further information found',
	);

	/** upper_bound: "up to N" (max only, never counted); lower_bound: "more than N" (min only). */
	const PRECISION   = array( 'exact', 'approximate', 'upper_bound', 'lower_bound', 'unknown' );
	const AI_ROLE     = array( 'primary', 'contributing', 'unconfirmed' );
	const CHANGE      = array( 'occurred', 'planned' );
	const RELIABILITY = array( 'official', 'primary', 'secondary', 'unverified' );
	const REVIEW      = array( 'pending', 'verified', 'rejected', 'merged' );
	/** global: a company-wide or multi-country cut whose Australian share is not stated. */
	const SCOPES      = array( '', 'national', 'NSW', 'VIC', 'QLD', 'WA', 'SA', 'TAS', 'ACT', 'NT', 'global' );
	const SCOPE_LABELS = array( 'national' => 'Australia-wide', 'global' => 'Company-wide or several countries, Australian share not stated' );

	/** Fields that describe an event (used for hashing and revisions). */
	const CONTENT_FIELDS = array(
		'title', 'organisation', 'summary', 'category', 'announcement_date', 'effective_date',
		'au_jobs_min', 'au_jobs_max', 'global_jobs', 'number_precision', 'ai_role', 'attribution', 'other_reasons',
		'change_status', 'scope', 'industry', 'occupations', 'source_url', 'source_name', 'source_reliability', 'evidence',
	);

	/** Editorial fields that change without touching the event's content. */
	const REVIEW_FIELDS = array(
		'review_status', 'review_note', 'merged_into', 'followup_due', 'followup_outcome', 'needs_second',
		'coder2_category', 'coder2_attribution', 'coder2_au_jobs_min', 'coder2_by', 'coder2_at', 'feed_hash',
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
		$out['attribution']        = $enum( $in['attribution'] ?? '', array_keys( self::ATTRIBUTION ), 'unconfirmed' );
		$out['other_reasons']      = $txt( is_array( $in['other_reasons'] ?? null ) ? implode( ', ', $in['other_reasons'] ) : ( $in['other_reasons'] ?? '' ), 500 );
		$out['change_status']      = $enum( $in['change_status'] ?? '', self::CHANGE, 'planned' );
		$out['scope']              = $enum( $in['scope'] ?? '', self::SCOPES, '' );
		$out['industry']           = $txt( $in['industry'] ?? '', 120 );
		$out['occupations']        = $txt( is_array( $in['occupations'] ?? null ) ? implode( ', ', $in['occupations'] ) : ( $in['occupations'] ?? '' ), 1000 );
		$out['source_url']         = esc_url_raw( (string) ( $in['source_url'] ?? '' ) );
		$out['source_name']        = $txt( $in['source_name'] ?? '', 191 );
		$out['source_reliability'] = $enum( $in['source_reliability'] ?? '', self::RELIABILITY, 'secondary' );
		$out['evidence']           = sanitize_textarea_field( (string) ( $in['evidence'] ?? '' ) );
		$out['followup_due']       = $date( $in['followup_due'] ?? '' );
		$out['followup_outcome']   = $enum( $in['followup_outcome'] ?? '', array_keys( self::FOLLOWUP ), '' );

		// Nobody has linked it to AI, so AI cannot be a stated cause.
		if ( 'unconfirmed' === $out['attribution'] ) {
			$out['ai_role'] = 'unconfirmed';
		}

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
		// Bounds and geography can never turn into a counted Australian figure:
		// "up to N" keeps only its ceiling, "more than N" only its floor, and a
		// global cut with no stated Australian share holds no Australian number.
		if ( 'upper_bound' === $out['number_precision'] ) {
			$out['au_jobs_max'] = $out['au_jobs_max'] ?? $out['au_jobs_min'];
			$out['au_jobs_min'] = null;
		} elseif ( 'lower_bound' === $out['number_precision'] ) {
			$out['au_jobs_max'] = null;
		}
		if ( 'global' === $out['scope'] ) {
			$out['au_jobs_min'] = null;
			$out['au_jobs_max'] = null;
		}
		if ( null === $out['au_jobs_min'] && null === $out['au_jobs_max'] ) {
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
			'org_key'         => self::org_key( $clean['organisation'] ),
			'source_domain'   => self::domain( $clean['source_url'] ),
			'created_at'      => $now,
			'updated_at'      => $now,
		), $extra );
		if ( 'verified' === $row['review_status'] ) {
			$row['reviewed_at'] = $now;
			$row                = array_merge( $row, self::on_verify( $row ) );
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
			$row['content_hash']  = self::hash( $row );
			$row['org_key']       = self::org_key( $row['organisation'] );
			$row['source_domain'] = self::domain( $row['source_url'] );
		}
		foreach ( self::REVIEW_FIELDS as $f ) {
			if ( array_key_exists( $f, $changes ) && ! array_key_exists( $f, $row ) ) {
				$row[ $f ] = $changes[ $f ];
			}
		}
		if ( isset( $row['review_status'] ) && $row['review_status'] !== $old['review_status'] ) {
			$row['reviewed_at'] = current_time( 'mysql', true );
			$row['reviewed_by'] = get_current_user_id() ? get_current_user_id() : null;
			if ( 'verified' === $row['review_status'] ) {
				$row = array_merge( $row, self::on_verify( array_merge( $old, $row ) ) );
			}
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$ok = false !== $wpdb->update( AIWW_DB::t( 'events' ), $row, array( 'id' => $id ) );
		self::flush_cache();
		return $ok;
	}

	/**
	 * Set when an event is verified: a follow-up date for planned cuts, and
	 * whether it is drawn for blind second coding (a random share, plus
	 * every large event).
	 */
	private static function on_verify( array $e ) {
		$out = array();
		if ( 'planned' === ( $e['change_status'] ?? '' ) && empty( $e['followup_due'] ) ) {
			$base                = $e['effective_date'] ?? ( $e['announcement_date'] ?? null );
			$base                = $base ? $base : wp_date( 'Y-m-d' );
			$out['followup_due'] = gmdate( 'Y-m-d', strtotime( $base . ' +6 months' ) );
		}
		if ( empty( $e['coder2_at'] ) ) {
			$rate      = (float) AIWW_Settings::get( 'second_coding_rate' );
			$threshold = (int) AIWW_Settings::get( 'second_coding_threshold' );
			$big       = $threshold > 0 && max( (int) ( $e['au_jobs_min'] ?? 0 ), (int) ( $e['au_jobs_max'] ?? 0 ) ) >= $threshold;
			$drawn     = $rate > 0 && wp_rand( 1, 10000 ) <= $rate * 100;
			if ( $big || $drawn ) {
				$out['needs_second'] = 1;
			}
		}
		return $out;
	}

	/** Normalised organisation name, with the owner's alias list applied. */
	public static function org_key( $name ) {
		$norm = static function ( $s ) {
			$s = strtolower( remove_accents( (string) $s ) );
			$s = str_replace( '&', ' and ', $s );
			$s = preg_replace( '/[^a-z0-9 ]+/', ' ', $s );
			$s = preg_replace( '/\b(the|of|limited|ltd|pty|inc|plc|corp|corporation|company|co|group|holdings|australia|australian|aust)\b/', ' ', $s );
			return trim( preg_replace( '/\s+/', ' ', $s ) );
		};
		$key = $norm( $name );
		if ( '' === $key ) {
			return '';
		}
		foreach ( preg_split( '/\r\n|\n/', (string) AIWW_Settings::get( 'org_aliases' ) ) as $line ) {
			$names = array_filter( array_map( $norm, explode( '|', $line ) ) );
			if ( count( $names ) > 1 && in_array( $key, $names, true ) ) {
				return mb_substr( reset( $names ), 0, 191 );
			}
		}
		return mb_substr( $key, 0, 191 );
	}

	public static function domain( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		return mb_substr( preg_replace( '/^www\./', '', $host ), 0, 191 );
	}

	/** Domains in the fixed source panel (Settings), or empty. */
	public static function panel() {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( (string) AIWW_Settings::get( 'source_panel' ) ) ) as $d ) {
			$d = preg_replace( '#^(https?://)?(www\.)?([^/]+).*$#', '$3', trim( $d ) );
			if ( '' !== $d ) {
				$out[] = $d;
			}
		}
		return array_values( array_unique( $out ) );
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

	/**
	 * Possible duplicates: the same organisation (after aliases and legal
	 * suffixes are normalised) within 180 days, since staged programmes are
	 * often re-announced months apart.
	 */
	public static function possible_duplicates( array $event ) {
		global $wpdb;
		$key = self::org_key( (string) $event['organisation'] );
		if ( '' === $key ) {
			return array();
		}
		$d = $event['announcement_date'] ? $event['announcement_date'] : $event['discovered_date'];
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT id, title, organisation, review_status, announcement_date FROM ' . AIWW_DB::t( 'events' ) . "
			 WHERE id <> %d AND org_key = %s AND review_status IN ('pending','verified')
			 AND ABS(DATEDIFF(COALESCE(announcement_date, discovered_date), %s)) <= 180 LIMIT 8",
			$event['id'], $key, $d
		), ARRAY_A );
	}

	/** Verified planned cuts whose follow-up date has passed. */
	public static function followups_due() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . AIWW_DB::t( 'events' ) . "
			 WHERE review_status = 'verified' AND change_status = 'planned' AND followup_outcome IN ('', 'no_information')
			 AND followup_due IS NOT NULL AND followup_due <= %s ORDER BY followup_due ASC LIMIT 100",
			wp_date( 'Y-m-d' )
		), ARRAY_A );
	}

	/**
	 * Which counted total a verified event adds to: 'occurred', 'planned', or
	 * '' when it adds to neither. The same rule as the SQL in stats(), kept in
	 * one place so that labels, lists, the explorer and the download agree. Pure.
	 */
	public static function bucket( array $e ) {
		if ( ! in_array( $e['attribution'] ?? '', self::COUNTED_ATTRIBUTION, true )
			|| ! in_array( $e['ai_role'] ?? '', array( 'primary', 'contributing' ), true )
			|| ! in_array( $e['category'] ?? '', array( 'jobs_eliminated', 'reductions_announced' ), true )
			|| ! isset( $e['au_jobs_min'] ) || '' === (string) $e['au_jobs_min'] ) {
			return '';
		}
		if ( 'planned' === ( $e['change_status'] ?? '' ) ) {
			return 'reversed' === ( $e['followup_outcome'] ?? '' ) ? '' : 'planned';
		}
		return 'occurred';
	}

	/** The verified events behind each counted total, newest first. */
	public static function counted() {
		$out = array( 'occurred' => array(), 'planned' => array() );
		foreach ( self::query( array( 'status' => 'verified', 'limit' => 5000 ) ) as $e ) {
			$b = self::bucket( $e );
			if ( $b ) {
				$out[ $b ][] = $e;
			}
		}
		return $out;
	}

	/**
	 * Public counters. All arithmetic happens here in SQL.
	 *
	 * Counted cuts are verified events where the employer itself links the
	 * change to AI (stated or among other reasons), AI is the primary or a
	 * contributing cause, and a number of Australian jobs was reported; the
	 * lower bound is used. Links made only by journalists are reported
	 * separately and never added in. Dates are the effective date (else the
	 * announcement date), never the date the report was found.
	 */
	public static function stats() {
		$cached = get_transient( 'aiww_stats' );
		if ( is_array( $cached ) && isset( $cached['planned_months'] ) ) {
			return $cached;
		}
		global $wpdb;
		$t     = AIWW_DB::t( 'events' );
		$today = wp_date( 'Y-m-d' );
		$month = wp_date( 'Y-m-01' );
		$year  = wp_date( 'Y-01-01' );
		$attr  = "'" . implode( "','", self::COUNTED_ATTRIBUTION ) . "'";
		$ver   = "FROM $t WHERE review_status = 'verified'";
		$base  = "$ver AND ai_role IN ('primary','contributing') AND attribution IN ($attr)";
		$date  = 'COALESCE(effective_date, announcement_date)';
		$red   = "category IN ('jobs_eliminated','reductions_announced')";
		$num   = 'au_jobs_min IS NOT NULL';
		$rounds = "category IN ('" . implode( "','", self::ROUND_CATEGORIES ) . "')";

		$sum = static function ( $sql ) use ( $wpdb ) {
			return (int) $wpdb->get_var( $sql );
		};

		// Jobs per calendar month, as '2026-11' => 850. Months without any are absent.
		$months = static function ( $from, $by ) use ( $wpdb ) {
			$rows = $wpdb->get_results( "SELECT SUBSTR($by,1,7) AS m, SUM(au_jobs_min) AS n $from GROUP BY SUBSTR($by,1,7)", ARRAY_A );
			return array_map( 'intval', array_column( (array) $rows, 'n', 'm' ) );
		};

		$occ  = "$base AND $red AND change_status = 'occurred' AND $num";
		$plan = "$base AND $red AND change_status = 'planned' AND followup_outcome <> 'reversed' AND $num";
		$s    = array(
			// Kept only so the daily history stays comparable. The site shows months, never a single day.
			'reductions_today'     => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date = %s", $today ) ),
			'reductions_month'     => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date >= %s", $month ) ),
			'reductions_year'      => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND $date >= %s", $year ) ),
			'reductions_total'     => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $occ" ),
			'reductions_events'    => $sum( "SELECT COUNT(*) $occ" ),
			'reductions_other'     => $sum( "SELECT COUNT(*) $occ AND other_reasons <> ''" ),
			// Announced cuts are dated by the announcement; a later effective date must not hide them.
			'planned_month'        => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $plan AND announcement_date >= %s", $month ) ),
			'planned_year'         => $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $plan AND announcement_date >= %s", $year ) ),
			'planned_total'        => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $plan" ),
			'reductions_months'    => $months( $occ, $date ),
			'planned_months'       => $months( $plan, 'announcement_date' ),
			'planned_reversed'     => $sum( "SELECT COUNT(*) $base AND $red AND change_status = 'planned' AND followup_outcome = 'reversed'" ),
			'created_total'        => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $base AND category = 'jobs_created' AND $num" ),
			'inferred_total'       => $sum( "SELECT COALESCE(SUM(au_jobs_min),0) $ver AND attribution = 'reported_inference' AND $red AND $num" ),
			'inferred_events'      => $sum( "SELECT COUNT(*) $ver AND attribution = 'reported_inference' AND $red" ),
			'events_total'         => $sum( "SELECT COUNT(*) $ver" ),
			'events_unknown_num'   => $sum( "SELECT COUNT(*) $base AND $red AND au_jobs_min IS NULL AND au_jobs_max IS NULL" ),
			'events_upper_only'    => $sum( "SELECT COUNT(*) $base AND $red AND au_jobs_min IS NULL AND au_jobs_max IS NOT NULL" ),
			'rounds_total'         => $sum( "SELECT COUNT(*) $ver AND $rounds" ),
			'rounds_ai_employer'   => $sum( "SELECT COUNT(*) $base AND $rounds" ),
			'rounds_ai_reported'   => $sum( "SELECT COUNT(*) $ver AND $rounds AND attribution = 'reported_inference'" ),
			'panel_total'          => null,
			'today'                => $today,
			'since'                => (string) AIWW_Settings::get( 'tracking_start' ),
			'panel_version'        => (string) AIWW_Settings::get( 'panel_version' ),
			'method_version'       => AIWW_METHOD_VERSION,
			'computed_at'          => current_time( 'mysql' ),
		);
		$panel = self::panel();
		if ( $panel ) {
			$in                 = implode( ',', array_fill( 0, count( $panel ), '%s' ) );
			$s['panel_total']   = $sum( $wpdb->prepare( "SELECT COALESCE(SUM(au_jobs_min),0) $occ AND source_domain IN ($in)", $panel ) );
		}
		if ( '' === $s['since'] ) {
			$s['since'] = (string) $wpdb->get_var( "SELECT MIN(DATE(created_at)) FROM $t" );
		}
		set_transient( 'aiww_stats', $s, 60 * max( 1, (int) AIWW_Settings::get( 'cache_minutes' ) ) );
		return $s;
	}

	/**
	 * Share of logged redundancy rounds in which the employer linked the
	 * cuts to AI, with a Wilson 95% interval. Null until MIN_ROUNDS
	 * verified rounds exist, because a share of a handful is noise.
	 */
	public static function ai_share( array $s ) {
		$n = (int) ( $s['rounds_total'] ?? 0 );
		if ( $n < self::MIN_ROUNDS ) {
			return null;
		}
		$k = (int) ( $s['rounds_ai_employer'] ?? 0 );
		$r = (int) ( $s['rounds_ai_reported'] ?? 0 );
		return array( 'n' => $n, 'k' => $k, 'reported' => $r, 'ci' => AIWW_Reliability::wilson( $k, $n ) );
	}

	/** Store today's counter once, exactly as shown. */
	public static function snapshot() {
		global $wpdb;
		self::flush_cache();
		$s = self::stats();
		// Kept daily so a later test can ask whether weaker links come before confirmed ones.
		$s['signals'] = AIWW_Signals::stats();
		$wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . AIWW_DB::t( 'snapshots' ) . ' (snap_date, method_version, stats, created_at) VALUES (%s, %s, %s, %s)',
			$s['today'], AIWW_METHOD_VERSION, wp_json_encode( $s ), current_time( 'mysql', true )
		) );
	}

	public static function snapshots( $limit = 400 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT snap_date, method_version, stats FROM ' . AIWW_DB::t( 'snapshots' ) . ' ORDER BY snap_date DESC LIMIT %d', $limit ), ARRAY_A );
		foreach ( $rows as &$r ) {
			$r['stats'] = json_decode( $r['stats'], true );
		}
		return $rows;
	}

	public static function flush_cache() {
		delete_transient( 'aiww_stats' );
		delete_transient( 'aiww_reliability' );
		delete_transient( 'aiww_signal_stats' );
	}

	private static function actor() {
		$u = wp_get_current_user();
		return $u && $u->exists() ? $u->user_login : 'system';
	}
}
