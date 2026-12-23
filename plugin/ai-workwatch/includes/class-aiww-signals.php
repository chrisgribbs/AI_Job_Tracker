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

	/** Why a grade is shown at all, in one sentence. */
	public static function why( $grade ) {
		$l = array(
			'stated'   => __( 'it is the employer\'s own word. Only this level is in the formal count.', 'ai-workwatch' ),
			'reported' => __( 'employers do not always name AI, and others may see it first. It is an early signal, not proof.', 'ai-workwatch' ),
			'possible' => __( 'it is the weakest signal, kept so that a pattern can be seen early.', 'ai-workwatch' ),
			'disputed' => __( 'leaving it out would hide the disagreement. You can see both sides and judge.', 'ai-workwatch' ),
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
		$out = array( 'grades' => array(), 'washing' => array( 'rounds' => 0, 'checked' => 0, 'flagged' => 0, 'flagged_jobs' => 0, 'signs' => array() ) );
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
			$before  = $t['occurred'] + $t['planned'];
			$known   = isset( $e['au_jobs_min'] ) && '' !== (string) $e['au_jobs_min'];
			$planned = 'planned' === ( $e['change_status'] ?? '' );
			if ( $planned && 'reversed' === ( $e['followup_outcome'] ?? '' ) ) {
				$t['reversed']++;
			} elseif ( ! $known ) {
				$t[ empty( $e['au_jobs_max'] ) ? 'no_number' : 'ceilings' ]++;
			} elseif ( 'stated' !== $g || in_array( $e['category'], array( 'jobs_eliminated', 'reductions_announced' ), true ) ) {
				$t[ $planned ? 'planned' : 'occurred' ] += (int) $e['au_jobs_min'];
			}
			$added = $t['occurred'] + $t['planned'] - $before;
			unset( $t );
			if ( 'stated' === $g ) {
				$out['washing']['rounds']++;
				if ( null !== $s['washing'] ) {
					$out['washing']['checked']++;
					$out['washing']['flagged']      += $s['washing'] ? 1 : 0;
					$out['washing']['flagged_jobs'] += $s['washing'] ? $added : 0;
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

	/** The neutral name for the opposite of AI washing. */
	public static function unstated_definition() {
		return __( 'Unstated AI means AI plays a part in job cuts, but the employer does not say so.', 'ai-workwatch' );
	}

	/**
	 * The levels side by side, at the top of the counter. Each has its own
	 * number and its own reason for being there. They are never added up,
	 * and a round without an Australian number still shows as a round.
	 */
	public static function levels( $t = null ) {
		$g = ( $t ?? self::stats() )['grades'];
		if ( ! array_sum( array_column( $g, 'rounds' ) ) ) {
			return '';
		}
		$n = static function ( $v ) {
			return number_format_i18n( (int) $v );
		};
		$h = '<div class="aiww-levels" role="list">';
		foreach ( self::GRADES as $k ) {
			$x    = $g[ $k ];
			$jobs = $x['occurred'] + $x['planned'];
			$gaps = array();
			if ( $x['no_number'] ) {
				/* translators: %s rounds of cuts */
				$gaps[] = sprintf( _n( '%s gave no Australian number', '%s gave no Australian number', $x['no_number'], 'ai-workwatch' ), $n( $x['no_number'] ) );
			}
			if ( $x['ceilings'] ) {
				$gaps[] = sprintf( _n( '%s gave only an "up to" figure', '%s gave only an "up to" figure', $x['ceilings'], 'ai-workwatch' ), $n( $x['ceilings'] ) );
			}
			if ( $x['reversed'] ) {
				$gaps[] = sprintf( _n( '%s was reversed', '%s were reversed', $x['reversed'], 'ai-workwatch' ), $n( $x['reversed'] ) );
			}
			$h .= '<div class="aiww-level is-' . esc_attr( $k ) . '" role="listitem"><a class="aiww-sig is-' . esc_attr( $k ) . '" href="' . esc_url( AIWW_App::url( 'events', array( 'aiww_signal' => $k ) ) ) . '">' . esc_html( self::label( $k ) ) . '</a>'
				. '<p class="aiww-level-n"><span class="aiww-num">' . esc_html( $n( $jobs ) ) . '</span> ' . esc_html__( 'Australian jobs', 'ai-workwatch' ) . '</p>'
				. '<p class="aiww-level-s">' . esc_html( sprintf( __( '%1$s already cut, %2$s announced', 'ai-workwatch' ), $n( $x['occurred'] ), $n( $x['planned'] ) ) ) . '</p>'
				. '<p class="aiww-level-s"><strong>' . esc_html( sprintf( _n( '%s round of cuts', '%s rounds of cuts', $x['rounds'], 'ai-workwatch' ), $n( $x['rounds'] ) ) ) . '</strong>'
				. ( $gaps ? ': ' . esc_html( implode( ', ', $gaps ) ) : '' ) . '</p>'
				. '<p class="aiww-level-d">' . esc_html( self::meaning( $k ) ) . '</p>'
				. '<p class="aiww-level-w"><strong>' . esc_html__( 'Why it is here:', 'ai-workwatch' ) . '</strong> ' . esc_html( self::why( $k ) ) . '</p></div>';
		}
		return $h . '</div><details class="aiww-howcount"><summary>' . esc_html__( 'How the levels work', 'ai-workwatch' ) . '</summary><p class="aiww-note">' . esc_html__( 'Every reported round of cuts that raises AI goes in one level only, by who made the link. If an employer later gives AI as a reason, the round moves to the top level. A round with no Australian number, only an "up to" figure, or a later reversal still shows as a round but adds no jobs. The levels are not added together, because they are not equally certain. AI may be only one reason for a round, so these are jobs in rounds linked to AI, not jobs shown to have been replaced by AI.', 'ai-workwatch' ) . '</p></details>';
	}

	/**
	 * The panel under the counter: how the stated reason could mislead in
	 * either direction, and how far that could move the numbers. It reports
	 * what was said; it never guesses at an employer's motive.
	 */
	public static function panel( $t = null ) {
		$t = $t ?? self::stats();
		$n = static function ( $v ) {
			return number_format_i18n( (int) $v );
		};
		$g = $t['grades'];
		if ( ! array_sum( array_column( $g, 'rounds' ) ) ) {
			return '';
		}
		$sum = static function ( $k ) use ( $g ) {
			return $g[ $k ]['occurred'] + $g[ $k ]['planned'];
		};
		$w   = $t['washing'];
		$h   = '<section class="aiww-panel aiww-links"><div class="aiww-panel-head"><h3>' . esc_html__( 'Is the stated reason the whole story?', 'ai-workwatch' ) . '</h3></div>';
		$h  .= '<p>' . esc_html__( 'Perhaps not. An employer may give AI too much of the credit, or leave it out. The two errors push the numbers in opposite directions, so both are shown.', 'ai-workwatch' ) . '</p><div class="aiww-ways">';

		$h .= '<div class="aiww-way"><h4>' . esc_html__( 'AI blamed too much: "AI washing"', 'ai-workwatch' ) . '</h4><p>' . esc_html( self::washing_definition() ) . '</p><p><strong>' . esc_html__( 'Effect:', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'the "stated by the employer" figure would be too high.', 'ai-workwatch' ) . '</p>';
		if ( $w['checked'] ) {
			$h .= '<p>' . esc_html( sprintf(
				/* translators: 1 rounds with signs, 2 rounds checked, 3 jobs in flagged rounds, 4 all stated jobs */
				__( 'Rounds with at least one warning sign: %1$s of the %2$s checked. They hold %3$s of the %4$s jobs employers have linked to AI.', 'ai-workwatch' ),
				$n( $w['flagged'] ), $n( $w['checked'] ), $n( $w['flagged_jobs'] ), $n( $sum( 'stated' ) )
			) ) . '</p>';
			if ( $w['signs'] ) {
				$h .= '<details class="aiww-howcount"><summary>' . esc_html__( 'The warning signs, and how often each appears', 'ai-workwatch' ) . '</summary><ul class="aiww-signs">';
				foreach ( $w['signs'] as $k => $c ) {
					$h .= '<li>' . esc_html( self::sign_label( $k ) ) . ' <strong>(' . esc_html( $n( $c ) ) . ')</strong></li>';
				}
				$h .= '</ul></details>';
			}
			if ( $w['rounds'] > $w['checked'] ) {
				$h .= '<p class="aiww-note">' . esc_html( sprintf( _n( '%s more round has not been checked yet.', '%s more rounds have not been checked yet.', $w['rounds'] - $w['checked'], 'ai-workwatch' ), $n( $w['rounds'] - $w['checked'] ) ) ) . '</p>';
			}
		}
		$h .= '</div><div class="aiww-way"><h4>' . esc_html__( 'AI left out: "unstated AI"', 'ai-workwatch' ) . '</h4><p>' . esc_html( self::unstated_definition() ) . '</p><p><strong>' . esc_html__( 'Effect:', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'the "stated by the employer" figure would be too low.', 'ai-workwatch' ) . '</p><p>' . esc_html( sprintf(
			/* translators: 1 reported jobs, 2 possible jobs, 3 disputed jobs */
			__( 'The other levels are where this could show: %1$s jobs in reported links, %2$s in possible links and %3$s in disputed links. If AI is never mentioned by anyone, the tracker cannot see it at all.', 'ai-workwatch' ),
			$n( $sum( 'reported' ) ), $n( $sum( 'possible' ) ), $n( $sum( 'disputed' ) )
		) ) . '</p></div></div>';

		return $h . '<p class="aiww-note">' . esc_html__( 'What this cannot tell you: why an employer chose its words. Public sources show what was said, not the motive, and our searches found no Australian study that measures how often either error happens. A warning sign or a disputed link is a reason to look closer. It does not show that an employer misled anyone, and it does not change the count.', 'ai-workwatch' ) . '</p>'
			. '<p class="aiww-note">' . esc_html__( 'Levels and warning signs were first coded by AI from the source articles. A second person has not yet checked them.', 'ai-workwatch' ) . '</p></section>';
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
