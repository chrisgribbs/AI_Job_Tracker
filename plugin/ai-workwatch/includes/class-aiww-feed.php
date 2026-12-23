<?php
/**
 * Claude-driven data feed. Claude curates JSON files in the GitHub repo
 * (data/events.json, data/occupations.json, data/briefings.json,
 * data/research.json, data/context.json) and this
 * class pulls them into WordPress. Feed events enter the review queue unless
 * the owner has chosen to trust the feed's own review status.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Feed {

	/**
	 * Options filled from the feed. Each is stored as ASCII-only JSON. A
	 * serialized PHP array holding characters such as "−" or "→" is
	 * corrupted when the database character set cannot hold them, and then
	 * reads back as false: the page says the data "has not been loaded yet"
	 * although the sync reported no error. JSON escapes those characters as
	 * \uXXXX, so it survives any character set. Model runs already do this.
	 */
	const STORED = array( 'aiww_occupations', 'aiww_briefings', 'aiww_research', 'aiww_context', 'aiww_recall', 'aiww_guidance', 'aiww_creation', 'aiww_hypotheses', 'aiww_trends', 'aiww_signals' );

	/** Reads decode the JSON, so every get_option() caller still gets an array. */
	public static function init() {
		foreach ( self::STORED as $name ) {
			add_filter( 'option_' . $name, array( __CLASS__, 'decode_option' ) );
		}
	}

	/**
	 * Save one of the STORED options as ASCII-only JSON. Written directly,
	 * not through a pre_update_option filter, because WordPress skips that
	 * filter when the option is new or currently unreadable (add_option).
	 */
	public static function save( $name, array $value ) {
		$json = wp_json_encode( $value );
		return update_option( $name, is_string( $json ) ? $json : $value, false );
	}

	/** JSON read back as an array; older serialized arrays pass through unchanged. */
	public static function decode_option( $value ) {
		if ( is_string( $value ) && '' !== $value && ( '{' === $value[0] || '[' === $value[0] ) ) {
			$d = json_decode( $value, true );
			return is_array( $d ) ? $d : $value;
		}
		return $value;
	}

	/** Raw text of a file in the repo (CSV), or null if not published, or WP_Error. */
	public static function fetch_raw( $path, $timeout = 60 ) {
		$repo   = trim( (string) AIWW_Settings::get( 'github_repo' ) );
		$branch = trim( (string) AIWW_Settings::get( 'github_branch' ) );
		if ( ! preg_match( '#^[\w.-]+/[\w.-]+$#', $repo ) || ! preg_match( '#^data/[\w./-]+$#', $path ) || false !== strpos( $path, '..' ) ) {
			return new WP_Error( 'aiww_repo', 'Bad repository or path.' );
		}
		$token = AIWW_Settings::get_secret( 'github_token' );
		$args  = array( 'timeout' => $timeout );
		if ( $token ) {
			$url             = "https://api.github.com/repos/$repo/contents/" . $path . '?ref=' . rawurlencode( $branch );
			$args['headers'] = array( 'Accept' => 'application/vnd.github.raw', 'Authorization' => 'Bearer ' . $token );
		} else {
			$url = "https://raw.githubusercontent.com/$repo/" . rawurlencode( $branch ) . '/' . $path;
		}
		$res = wp_remote_get( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 404 === $code ) {
			return null;
		}
		return 200 === $code ? (string) wp_remote_retrieve_body( $res ) : new WP_Error( 'aiww_http', "GitHub returned HTTP $code for $path" );
	}

	public static function fetch_json( $path ) {
		$repo   = trim( (string) AIWW_Settings::get( 'github_repo' ) );
		$branch = trim( (string) AIWW_Settings::get( 'github_branch' ) );
		if ( ! preg_match( '#^[\w.-]+/[\w.-]+$#', $repo ) ) {
			return new WP_Error( 'aiww_repo', 'GitHub repository is not set (owner/name).' );
		}
		$token = AIWW_Settings::get_secret( 'github_token' );
		if ( $token ) {
			$url  = "https://api.github.com/repos/$repo/contents/" . $path . '?ref=' . rawurlencode( $branch );
			$args = array( 'headers' => array( 'Accept' => 'application/vnd.github.raw', 'Authorization' => 'Bearer ' . $token ) );
		} else {
			$url  = "https://raw.githubusercontent.com/$repo/" . rawurlencode( $branch ) . '/' . $path;
			$args = array();
		}
		$args['timeout'] = 20;
		$res = wp_remote_get( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 404 === $code ) {
			return null; // File not published yet.
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'aiww_http', "GitHub returned HTTP $code for $path" );
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'aiww_json', "$path is not valid JSON" );
		}
		return $json;
	}

	/** Pull all feed files. Returns a summary array. */
	public static function sync() {
		$report = array( 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'occupations' => 0, 'briefings' => 0, 'studies' => 0, 'context' => 0, 'errors' => array() );

		$events = self::fetch_json( 'data/events.json' );
		if ( is_wp_error( $events ) ) {
			$report['errors'][] = $events->get_error_message();
		} elseif ( is_array( $events ) ) {
			foreach ( (array) ( $events['events'] ?? array() ) as $e ) {
				if ( ! is_array( $e ) || empty( $e['event_key'] ) ) {
					continue;
				}
				$r = self::upsert_event( $e );
				$report[ $r ]++;
			}
		}

		$occ = self::fetch_json( 'data/occupations.json' );
		if ( is_wp_error( $occ ) ) {
			$report['errors'][] = $occ->get_error_message();
		} elseif ( is_array( $occ ) ) {
			$clean = self::clean_occupations( $occ );
			self::save( 'aiww_occupations', $clean );
			$report['occupations'] = count( $clean['occupations'] );
		}

		$brief = self::fetch_json( 'data/briefings.json' );
		if ( is_wp_error( $brief ) ) {
			$report['errors'][] = $brief->get_error_message();
		} elseif ( is_array( $brief ) ) {
			$list = array();
			foreach ( array_slice( (array) ( $brief['briefings'] ?? array() ), 0, 60 ) as $b ) {
				if ( empty( $b['date'] ) || empty( $b['body'] ) ) {
					continue;
				}
				$list[] = array(
					'date'    => sanitize_text_field( $b['date'] ),
					'title'   => sanitize_text_field( $b['title'] ?? '' ),
					'body'    => wp_kses_post( $b['body'] ),
					'sources' => array_values( array_filter( array_map( 'esc_url_raw', (array) ( $b['sources'] ?? array() ) ) ) ),
				);
			}
			self::save( 'aiww_briefings', $list );
			$report['briefings'] = count( $list );
		}

		$research = self::fetch_json( 'data/research.json' );
		if ( is_wp_error( $research ) ) {
			$report['errors'][] = $research->get_error_message();
		} elseif ( is_array( $research ) ) {
			$clean = self::clean_research( $research );
			self::save( 'aiww_research', $clean );
			$report['studies'] = count( $clean['studies'] );
		}

		$context = self::fetch_json( 'data/context.json' );
		if ( is_wp_error( $context ) ) {
			$report['errors'][] = $context->get_error_message();
		} elseif ( is_array( $context ) ) {
			$clean = self::clean_context( $context );
			self::save( 'aiww_context', $clean );
			$report['context'] = count( $clean );
		}

		$recall = self::fetch_json( 'data/recall_audit.json' );
		if ( is_wp_error( $recall ) ) {
			$report['errors'][] = $recall->get_error_message();
		} elseif ( is_array( $recall ) ) {
			$clean = self::clean_recall( $recall );
			self::save( 'aiww_recall', $clean );
			$report['recall'] = count( $clean['items'] );
		}

		$signals = self::fetch_json( 'data/signals.json' );
		if ( is_wp_error( $signals ) ) {
			$report['errors'][] = $signals->get_error_message();
		} elseif ( is_array( $signals ) ) {
			$clean = AIWW_Signals::clean( $signals );
			self::save( AIWW_Signals::OPT, $clean );
			$report['signals'] = count( $clean['signals'] );
		}

		if ( class_exists( 'AIWW_Guidance' ) ) {
			$report = AIWW_Guidance::sync( $report ); // data/guidance.json and data/creation.json
		}
		if ( class_exists( 'AIWW_Panel' ) ) {
			$report = AIWW_Panel::sync( $report ); // data/hypotheses.json
		}

		update_option( 'aiww_feed_last', array(
			'time'   => current_time( 'mysql' ),
			'ok'     => empty( $report['errors'] ),
			'report' => $report,
		), false );
		AIWW_Events::flush_cache();
		return $report;
	}

	private static function upsert_event( array $e ) {
		if ( empty( $e['source_url'] ) || ! preg_match( '#^https?://#i', (string) $e['source_url'] ) ) {
			return 'unchanged'; // No source link: never imported.
		}
		$key     = 'feed-' . sanitize_text_field( $e['event_key'] );
		$trust   = (int) AIWW_Settings::get( 'feed_trust_status' );
		$status  = ( $trust && in_array( $e['review_status'] ?? '', array( 'verified', 'rejected' ), true ) ) ? $e['review_status'] : 'pending';
		$current = AIWW_Events::get_by_key( $key );

		$clean   = AIWW_Events::sanitize( $e );
		$hash    = AIWW_Events::hash( $clean );

		if ( ! $current ) {
			AIWW_Events::create( $e, 'feed', $key, $status, array( 'feed_hash' => $hash ) );
			return 'created';
		}
		// Compare with what the feed last said, not with the current row, so
		// an editor's correction here is not undone by the next sync.
		$seen = $current['feed_hash'] ? $current['feed_hash'] : $current['content_hash'];
		if ( $hash === $seen ) {
			return 'unchanged';
		}
		// Content changed upstream: keep the old version, and send it back
		// for review unless the feed is trusted. Editorial follow-up fields
		// recorded here are kept.
		$changes                     = array_diff_key( $clean, array_flip( array( 'followup_due', 'followup_outcome' ) ) );
		$changes['review_status']    = $trust ? $status : 'pending';
		$changes['feed_hash']        = $hash;
		if ( ! empty( $e['followup_outcome'] ) ) {
			$changes['followup_outcome'] = $clean['followup_outcome'];
		}
		AIWW_Events::update( (int) $current['id'], $changes, 'Updated from Claude feed', 'feed' );
		return 'updated';
	}

	private static function clean_occupations( array $data ) {
		$out = array(
			'source'      => sanitize_text_field( $data['source'] ?? '' ),
			'source_url'  => esc_url_raw( $data['source_url'] ?? '' ),
			'notes'       => sanitize_textarea_field( $data['notes'] ?? '' ),
			'updated'     => sanitize_text_field( $data['updated'] ?? '' ),
			'occupations' => array(),
		);
		$num = static function ( $v ) {
			return is_numeric( $v ) ? (float) $v : null;
		};
		foreach ( (array) ( $data['occupations'] ?? array() ) as $o ) {
			if ( empty( $o['name'] ) ) {
				continue;
			}
			$out['occupations'][] = array(
				'slug'                  => sanitize_title( $o['slug'] ?? $o['name'] ),
				'name'                  => sanitize_text_field( $o['name'] ),
				'classification'        => sanitize_text_field( $o['classification'] ?? '' ),
				'code'                  => sanitize_text_field( $o['code'] ?? '' ),
				'group'                 => sanitize_text_field( $o['group'] ?? '' ),
				'aliases'               => sanitize_text_field( is_array( $o['aliases'] ?? null ) ? implode( ', ', $o['aliases'] ) : ( $o['aliases'] ?? '' ) ),
				'employment'            => $num( $o['employment'] ?? null ),
				'employment_period'     => sanitize_text_field( $o['employment_period'] ?? '' ),
				'automation_exposure'   => sanitize_text_field( $o['automation_exposure'] ?? '' ),
				'augmentation_exposure' => sanitize_text_field( $o['augmentation_exposure'] ?? '' ),
				'notes'                 => sanitize_text_field( $o['notes'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Published studies for the "What the research says" panel. Each entry
	 * must carry a source link; findings are shown as written.
	 */
	private static function clean_research( array $data ) {
		$types = array( 'causal', 'descriptive', 'scenario', 'exposure', 'adoption', 'attribution', 'foresight' );
		$out   = array(
			'updated' => sanitize_text_field( $data['updated'] ?? '' ),
			'intro'   => sanitize_textarea_field( $data['intro'] ?? '' ),
			'studies' => array(),
		);
		foreach ( array_slice( (array) ( $data['studies'] ?? array() ), 0, 60 ) as $r ) {
			$url = esc_url_raw( $r['url'] ?? '' );
			if ( empty( $r['title'] ) || '' === $url ) {
				continue;
			}
			$out['studies'][] = array(
				'title'       => sanitize_text_field( $r['title'] ),
				'authors'     => sanitize_text_field( $r['authors'] ?? '' ),
				'published'   => sanitize_text_field( $r['published'] ?? '' ),
				'country'     => sanitize_text_field( $r['country'] ?? '' ),
				'type'        => in_array( $r['type'] ?? '', $types, true ) ? $r['type'] : 'descriptive',
				'data'        => sanitize_text_field( $r['data'] ?? '' ),
				'method'      => sanitize_text_field( $r['method'] ?? '' ),
				'finding'     => sanitize_textarea_field( $r['finding'] ?? '' ),
				'limitations' => sanitize_textarea_field( $r['limitations'] ?? '' ),
				'compare'     => sanitize_textarea_field( $r['compare'] ?? '' ),
				'evidence'    => in_array( $r['evidence'] ?? '', array( 'peer_reviewed', 'working_paper', 'report', 'news' ), true ) ? $r['evidence'] : '',
				'url'         => $url,
			);
		}
		return $out;
	}

	/**
	 * Official reference figures used as denominators next to the counter,
	 * keyed by id (for example "employed"). Each needs a value and a source.
	 */
	/** Recall audit against other trackers (data/recall_audit.json). */
	public static function clean_recall( array $data ) {
		$out = array(
			'audit_date'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $data['audit_date'] ?? '' ) ) ? $data['audit_date'] : '',
			'method'        => sanitize_text_field( $data['method'] ?? '' ),
			'compared_with' => array(),
			'items'         => array(),
		);
		foreach ( (array) ( $data['compared_with'] ?? array() ) as $t ) {
			if ( ! empty( $t['name'] ) && ! empty( $t['url'] ) && preg_match( '#^https?://#i', (string) $t['url'] ) ) {
				$out['compared_with'][] = array( 'name' => sanitize_text_field( $t['name'] ), 'url' => esc_url_raw( $t['url'] ) );
			}
		}
		foreach ( (array) ( $data['items'] ?? array() ) as $i ) {
			$status = (string) ( $i['status'] ?? '' );
			if ( empty( $i['organisation'] ) || ! in_array( $status, array( 'in_tracker', 'excluded', 'missing' ), true ) ) {
				continue;
			}
			$out['items'][] = array(
				'organisation' => sanitize_text_field( $i['organisation'] ),
				'period'       => sanitize_text_field( $i['period'] ?? '' ),
				'status'       => $status,
				'event_key'    => sanitize_text_field( $i['event_key'] ?? '' ),
				'note'         => sanitize_text_field( $i['note'] ?? '' ),
			);
		}
		return $out;
	}

	private static function clean_context( array $data ) {
		$out = array();
		foreach ( (array) ( $data['figures'] ?? array() ) as $f ) {
			$id = sanitize_key( $f['id'] ?? '' );
			if ( '' === $id || ! isset( $f['value'] ) || ! is_numeric( $f['value'] ) || empty( $f['source_url'] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'label'      => sanitize_text_field( $f['label'] ?? $id ),
				'value'      => (float) $f['value'],
				'period'     => sanitize_text_field( $f['period'] ?? '' ),
				'source'     => sanitize_text_field( $f['source'] ?? '' ),
				'source_url' => esc_url_raw( $f['source_url'] ),
				'note'       => sanitize_text_field( $f['note'] ?? '' ),
			);
		}
		return $out;
	}
}
