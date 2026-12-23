<?php
/**
 * How strong the link to AI is, for every logged redundancy round, and the
 * AI-washing check for rounds the employer itself linked to AI.
 *
 * The coding lives in data/signals.json, keyed by event_key, and not in the
 * events table: adding it to an event would change the event's hash and send
 * every approved event back to review. Nothing here feeds the counter. The
 * top grade comes only from the counting rule's own attribution test, so a
 * coding in the file can never promote an event to "stated".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Signals {

	const OPT = 'aiww_signals';

	/** Strongest first. "none" is a comparison round and is not listed. */
	const GRADES = array( 'stated', 'reported', 'possible', 'disputed' );

	const LINKED_BY  = array( 'journalist', 'union', 'staff', 'commentator', 'official_review', 'employer_general' );
	const TECHNOLOGY = array( 'ai', 'automation', 'technology' );
	const RESPONSE   = array( 'denied', 'not_confirmed', 'other_reasons', 'not_quoted' );

	/** Coded by hand; "other_reasons" is a fifth sign, read from the event itself. */
	const WASHING_SIGNS = array( 'no_ai_use_described', 'work_moved', 'future_ai', 'mixed_message' );

	public static function label( $grade ) {
		$l = array(
			'stated' => __( 'Stated by the employer', 'ai-workwatch' ),
			'reported'  => __( 'Reported link', 'ai-workwatch' ),
			'possible'  => __( 'Possible link', 'ai-workwatch' ),
			'disputed'  => __( 'Disputed link', 'ai-workwatch' ),
		);
		return $l[ $grade ] ?? '';
	}

	public static function meaning( $grade ) {
		$l = array(
			'stated' => __( 'The employer itself gave AI as the reason, or one of the reasons.', 'ai-workwatch' ),
			'reported'  => __( 'A journalist, union, staff member, analyst or official review said AI is a reason. The employer has not confirmed or denied it.', 'ai-workwatch' ),
			'possible'  => __( 'AI, automation or "technological change" comes up, but no one says AI caused these cuts.', 'ai-workwatch' ),
			'disputed'  => __( 'Others raised AI, and the employer said it was not the reason.', 'ai-workwatch' ),
		);
		return $l[ $grade ] ?? '';
	}

	public static function sign_label( $sign ) {
		$l = array(
			'no_ai_use_described' => __( 'The source does not record the employer saying what work AI now does', 'ai-workwatch' ),
			'work_moved'          => __( 'The work is moving to other people, through outsourcing or offshoring', 'ai-workwatch' ),
			'future_ai'           => __( 'AI is a future plan or investment, not something already doing the work', 'ai-workwatch' ),
			'mixed_message'       => __( 'The employer also says AI is not replacing people', 'ai-workwatch' ),
			'other_reasons'       => __( 'The employer gives other reasons too', 'ai-workwatch' ),
		);
		return $l[ $sign ] ?? '';
	}

	/** Clean data/signals.json. Unknown codes are dropped, never guessed. */
	public static function clean( array $data ) {
		$out  = array( 'updated' => sanitize_text_field( $data['updated'] ?? '' ), 'signals' => array() );
		$pick = static function ( $v, array $allowed ) {
			return array_values( array_intersect( $allowed, array_map( 'strval', (array) $v ) ) );
		};
		foreach ( (array) ( $data['signals'] ?? array() ) as $key => $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			// "stated" is deliberately not accepted from the file.
			$grade = in_array( $s['signal'] ?? '', array( 'reported', 'possible', 'disputed' ), true ) ? $s['signal'] : '';
			$out['signals'][ sanitize_text_field( (string) $key ) ] = array(
				'signal'            => $grade,
				'linked_by'         => $pick( $s['linked_by'] ?? array(), self::LINKED_BY ),
				'technology'        => $pick( $s['technology'] ?? '', self::TECHNOLOGY )[0] ?? '',
				'employer_response' => $pick( $s['employer_response'] ?? '', self::RESPONSE )[0] ?? '',
				'washing_signs'     => isset( $s['washing_signs'] ) ? $pick( $s['washing_signs'], self::WASHING_SIGNS ) : null,
				'note'              => sanitize_text_field( $s['note'] ?? '' ),
			);
		}
		return $out;
	}

	private static function coding( array $e ) {
		$all = get_option( self::OPT );
		$key = preg_replace( '/^feed-/', '', (string) ( $e['event_key'] ?? '' ) );
		return is_array( $all ) ? (array) ( $all['signals'][ $key ] ?? array() ) : array();
	}

	/**
	 * Strength of the AI link for one event, plus its coding. Without a
	 * coding, a link made by others is "reported" only when the event's AI
	 * role says so, and otherwise "possible": the weaker grade is the default.
	 */
	public static function of( array $e ) {
		$out = array( 'grade' => 'none', 'linked_by' => array(), 'technology' => '', 'employer_response' => '', 'washing' => null, 'note' => '' );
		if ( ! in_array( $e['category'] ?? '', AIWW_Events::ROUND_CATEGORIES, true ) ) {
			return $out;
		}
		$c           = self::coding( $e );
		$attr        = (string) ( $e['attribution'] ?? '' );
		$role        = in_array( $e['ai_role'] ?? '', array( 'primary', 'contributing' ), true );
		$out['note'] = (string) ( $c['note'] ?? '' );
		if ( $role && in_array( $attr, AIWW_Events::COUNTED_ATTRIBUTION, true ) ) {
			$out['grade'] = 'stated';
			// Null means not checked yet, which is not the same as no signs.
			if ( isset( $c['washing_signs'] ) && is_array( $c['washing_signs'] ) ) {
				$out['washing'] = $c['washing_signs'];
				if ( '' !== (string) ( $e['other_reasons'] ?? '' ) ) {
					$out['washing'][] = 'other_reasons';
				}
			}
			return $out;
		}
		if ( ! empty( $c['signal'] ) ) {
			$out['grade'] = $c['signal'];
		} elseif ( 'reported_inference' === $attr ) {
			$out['grade'] = $role ? 'reported' : 'possible';
		}
		foreach ( array( 'linked_by', 'technology', 'employer_response' ) as $f ) {
			$out[ $f ] = $c[ $f ] ?? $out[ $f ];
		}
		return $out;
	}

	/**
	 * Rounds and Australian jobs at each strength. Jobs already cut and jobs
	 * announced stay apart; reversed cuts, ceilings and unknown numbers are
	 * counted as rounds but add no jobs. For "stated" the jobs are exactly
	 * the counter's, because the same categories and tests apply.
	 */
	public static function tally( array $rows ) {
		$out = array( 'grades' => array(), 'washing' => array( 'rounds' => 0, 'checked' => 0, 'flagged' => 0, 'signs' => array() ) );
		foreach ( self::GRADES as $g ) {
			$out['grades'][ $g ] = array( 'rounds' => 0, 'occurred' => 0, 'planned' => 0, 'no_number' => 0, 'ceilings' => 0, 'reversed' => 0 );
		}
		foreach ( $rows as $e ) {
			$s = self::of( $e );
			$g = $s['grade'];
			if ( ! isset( $out['grades'][ $g ] ) ) {
				continue;
			}
			$t = &$out['grades'][ $g ];
			$t['rounds']++;
			$known   = isset( $e['au_jobs_min'] ) && '' !== (string) $e['au_jobs_min'];
			$planned = 'planned' === ( $e['change_status'] ?? '' );
			if ( $planned && 'reversed' === ( $e['followup_outcome'] ?? '' ) ) {
				$t['reversed']++;
			} elseif ( ! $known ) {
				$t[ empty( $e['au_jobs_max'] ) ? 'no_number' : 'ceilings' ]++;
			} elseif ( 'stated' !== $g || in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true ) ) {
				$t[ $planned ? 'planned' : 'occurred' ] += (int) $e['au_jobs_min'];
			}
			unset( $t );
			if ( 'stated' === $g ) {
				$out['washing']['rounds']++;
				if ( null !== $s['washing'] ) {
					$out['washing']['checked']++;
					$out['washing']['flagged'] += $s['washing'] ? 1 : 0;
					foreach ( $s['washing'] as $w ) {
						$out['washing']['signs'][ $w ] = ( $out['washing']['signs'][ $w ] ?? 0 ) + 1;
					}
				}
			}
		}
		arsort( $out['washing']['signs'] );
		return $out;
	}

	public static function stats() {
		$c = get_transient( 'aiww_signal_stats' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$t = self::tally( AIWW_Events::query( array( 'status' => 'verified', 'limit' => 5000 ) ) );
		set_transient( 'aiww_signal_stats', $t, 60 * max( 1, (int) AIWW_Settings::get( 'cache_minutes' ) ) );
		return $t;
	}

	/** Rounds where AI was raised but the employer has not given it as a reason. */
	public static function unconfirmed_rounds() {
		$g = self::stats()['grades'];
		return $g['reported']['rounds'] + $g['possible']['rounds'] + $g['disputed']['rounds'];
	}

	/** The definition used everywhere, so the site, codebook and data agree. */
	public static function washing_definition() {
		return __( 'AI washing, for job cuts, means giving AI as a reason for cutting jobs when AI played no real part, or a much smaller part than stated.', 'ai-workwatch' );
	}

	/** "How strong is the link to AI?": the panel under the counter. */
	public static function panel( $t = null ) {
		$t = $t ?? self::stats();
		$n = static function ( $v ) {
			return number_format_i18n( (int) $v );
		};
		$g = $t['grades'];
		if ( ! array_sum( array_column( $g, 'rounds' ) ) ) {
			return '';
		}
		$h  = '<section class="aiww-panel aiww-links"><div class="aiww-panel-head"><h3>' . esc_html__( 'How strong is the link to AI?', 'ai-workwatch' ) . '</h3></div>';
		$h .= '<p>' . esc_html__( 'Employers do not always say when AI is behind a job cut, and some may say so when it is not. So every reported round of cuts that raises AI is graded by who made the link. Only the first row is in the counter.', 'ai-workwatch' ) . '</p>';
		$th = array( __( 'Rounds of cuts', 'ai-workwatch' ), __( 'Jobs already cut', 'ai-workwatch' ), __( 'Jobs announced', 'ai-workwatch' ) );
		$h .= '<div class="aiww-scroll"><table class="aiww-table aiww-ind"><thead><tr><th scope="col">' . esc_html__( 'Link to AI', 'ai-workwatch' ) . '</th>';
		foreach ( $th as $x ) {
			$h .= '<th scope="col" class="num">' . esc_html( $x ) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		foreach ( self::GRADES as $k ) {
			$h .= '<tr><th scope="row"><a class="aiww-sig is-' . esc_attr( $k ) . '" href="' . esc_url( AIWW_App::url( 'events', array( 'aiww_signal' => $k ) ) ) . '">' . esc_html( self::label( $k ) ) . '</a><span class="aiww-sig-d">' . esc_html( self::meaning( $k ) ) . '</span></th>';
			foreach ( array( 'rounds', 'occurred', 'planned' ) as $i => $f ) {
				$h .= '<td class="num" data-label="' . esc_attr( $th[ $i ] ) . '">' . esc_html( $n( $g[ $k ][ $f ] ) ) . '</td>';
			}
			$h .= '</tr>';
		}
		$h .= '</tbody></table></div>';

		$sum  = static function ( $k ) use ( $g ) {
			return $g[ $k ]['occurred'] + $g[ $k ]['planned'];
		};
		$low  = $sum( 'stated' );
		$high = $low + $sum( 'reported' ) + $sum( 'possible' );
		$h   .= '<p>' . esc_html( sprintf(
			/* translators: 1 confirmed jobs, 2 jobs if weaker links are right */
			__( 'Cut or announced, employers have linked %1$s Australian jobs to AI. If every reported and possible link also proved right, it would be %2$s. Neither figure is a forecast or an upper limit, because many cuts are never reported. Disputed cuts are left out of both.', 'ai-workwatch' ),
			$n( $low ), $n( $high )
		) ) . '</p>';
		$blank = array_sum( array_column( $g, 'no_number' ) );
		$ceil  = array_sum( array_column( $g, 'ceilings' ) );
		$rev   = array_sum( array_column( $g, 'reversed' ) );
		$bits  = array();
		if ( $blank ) {
			$bits[] = sprintf( _n( '%s round gives no Australian number, so it adds no jobs.', '%s rounds give no Australian number, so they add no jobs.', $blank, 'ai-workwatch' ), $n( $blank ) );
		}
		if ( $ceil ) {
			$bits[] = sprintf( _n( '%s gives only an "up to" figure, which is not added.', '%s give only an "up to" figure, which is not added.', $ceil, 'ai-workwatch' ), $n( $ceil ) );
		}
		if ( $rev ) {
			$bits[] = sprintf( _n( '%s was later reversed.', '%s were later reversed.', $rev, 'ai-workwatch' ), $n( $rev ) );
		}
		if ( $bits ) {
			$h .= '<p class="aiww-note">' . esc_html( implode( ' ', $bits ) ) . '</p>';
		}

		$w = $t['washing'];
		if ( $w['checked'] ) {
			$h .= '<h4>' . esc_html__( 'Could it be AI washing?', 'ai-workwatch' ) . '</h4><p>' . esc_html( self::washing_definition() ) . ' ' . esc_html( sprintf(
				/* translators: 1 rounds with signs, 2 rounds checked */
				_n( 'Of the %2$s employer-stated round checked, %1$s shows at least one warning sign:', 'Of the %2$s employer-stated rounds checked, %1$s show at least one warning sign:', $w['checked'], 'ai-workwatch' ),
				$n( $w['flagged'] ), $n( $w['checked'] )
			) ) . '</p><ul class="aiww-signs">';
			foreach ( $w['signs'] as $k => $c ) {
				$h .= '<li>' . esc_html( self::sign_label( $k ) ) . ' <strong>(' . esc_html( $n( $c ) ) . ')</strong></li>';
			}
			$h .= '</ul><p class="aiww-note">' . esc_html__( 'A warning sign is a reason to look closer. It does not show that an employer misled anyone, and it does not change the count.', 'ai-workwatch' )
				. ( $w['rounds'] > $w['checked'] ? ' ' . esc_html( sprintf( _n( '%s more round has not been checked yet.', '%s more rounds have not been checked yet.', $w['rounds'] - $w['checked'], 'ai-workwatch' ), $n( $w['rounds'] - $w['checked'] ) ) ) : '' ) . '</p>';
		}
		return $h . '<p class="aiww-note">' . esc_html__( 'Grades and warning signs were first coded by AI from the source articles. A second person has not yet checked them.', 'ai-workwatch' ) . '</p></section>';
	}

	/** Chip and explanation for one event in a list. */
	public static function chip( array $s ) {
		return 'none' === $s['grade'] ? '' : '<span class="aiww-sig is-' . esc_attr( $s['grade'] ) . '">' . esc_html( self::label( $s['grade'] ) ) . '</span>';
	}

	public static function detail( array $s ) {
		$h = '' !== $s['note'] ? '<div class="aiww-facts">' . esc_html( $s['note'] ) . '</div>' : '';
		if ( $s['washing'] ) {
			$h .= '<div class="aiww-facts">' . esc_html( sprintf( __( 'AI-washing warning signs: %s.', 'ai-workwatch' ), implode( '; ', array_map( array( __CLASS__, 'sign_label' ), $s['washing'] ) ) ) ) . '</div>';
		}
		return $h;
	}
}
