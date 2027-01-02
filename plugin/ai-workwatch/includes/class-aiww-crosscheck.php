<?php
/**
 * Multi-AI cross-check for report commentary (WorkWatch Pro).
 *
 * Four passes, each by a different model through the site's OpenRouter
 * sign-in, run one at a time so the reader can watch each one:
 *
 *   1. Claude drafts plain-English commentary as short claims, each tied to
 *      the report figures (facts) it rests on.
 *   2. ChatGPT checks every claim against the facts: numbers, sources,
 *      overreach, underreach, assumptions and caveats. It tests the
 *      assumptions, recommends changes and rewrites the claims.
 *   3. Gemini checks the revised claims the same way, and also checks
 *      whether ChatGPT's recommendations were right.
 *   4. Claude resolves every open issue and writes the final commentary.
 *
 * After every pass, code (not a model) checks each claim against the
 * facts: every number must appear in a fact the claim cites, every cited
 * fact must exist, nothing may be stated without a source, and wording that
 * predicts job losses is flagged. Claims that fail the code check after the
 * last pass are blocked from the final commentary and shown as blocked. One
 * model agreeing with another is never treated as validation; the facts are
 * the reference, and the code check has the last word.
 *
 * No model computes anything. Every figure is computed in PHP by the
 * employer tools and passed in as a fact. Only aggregate figures, official
 * ANZSCO occupation names and the research library go to the models: never
 * the employer's own role titles, team names or anything else they entered.
 * A run is kept for an hour (so the page can step through it) and then
 * discarded; nothing is stored after that.
 *
 * Access: everyone, after a short sign-up (first and last name, email,
 * organisation, and an optional, unticked "you may contact me" box), one run
 * per email address and a few per visitor address a day, inside a daily
 * spend cap of its own (Settings, default US$5). Sign-ups are stored in
 * their own table (aiww_signups), never next to any workforce data, which is
 * not stored at all. Admins can see, export and delete them under
 * WorkWatch, then Cross-check.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_CrossCheck {

	const PROMPT_VERSION = 'crosscheck-2';
	const RUN_TTL        = 3600;
	const MAX_FACTS      = 80;
	const MAX_CLAIMS     = 14;

	/** Readiness addendum, section 12, worded as AIWW_Planner::caveat(): shown beside the cross-check and in its printed result. */
	public static function caveat() {
		return __( 'Experimental decision-support tool: indicative results only. WorkWatch assesses potential AI opportunities, organisational readiness and conditional workforce outcomes using published research, your information and stated assumptions. The readiness diagnostic is not a validated forecast, certification or percentage of benefits achievable. Actual outcomes depend on your systems, data, workforce capability, task mix, business demand, service obligations, governance and implementation. AI exposure does not establish actual automation, productivity, job losses or savings. Validate assumptions with measured workplace evidence and relevant expert advice before making significant workforce, financial or technology decisions.', 'ai-workwatch' );
	}

	/** Addendum section 11: agreement between models is not evidence. Said wherever the result is shown. */
	public static function consensus_note() {
		return __( 'Agreement between the AI models is not proof that a claim is true. The figures are the evidence: every figure is computed in code from official data, the AI only writes and checks the wording, and code checks every number it writes. Cross-checking reduces errors but cannot remove them all, and no person has reviewed this commentary. Treat it as a draft narrative to test, not as a finding.', 'ai-workwatch' );
	}
	const TABLE_VERSION  = '2';
	const COOKIE         = 'aiww_cc_signup';

	/** The six things every check pass looks at, in the order shown. */
	public static function dimensions() {
		return array(
			'numbers'     => array(
				'label' => __( 'Numbers match the report', 'ai-workwatch' ),
				'text'  => __( 'Every figure in the text is the same as the figure the report computed.', 'ai-workwatch' ),
			),
			'sources'     => array(
				'label' => __( 'Nothing made up', 'ai-workwatch' ),
				'text'  => __( 'Every claim traces to a report figure or a study in the research library. No invented facts, studies or occupations.', 'ai-workwatch' ),
			),
			'overreach'   => array(
				'label' => __( 'No overreach', 'ai-workwatch' ),
				'text'  => __( 'No claim goes further than the evidence: no job-loss predictions, no cause and effect from correlation, no treating exposure as adoption.', 'ai-workwatch' ),
			),
			'underreach'  => array(
				'label' => __( 'No underreach', 'ai-workwatch' ),
				'text'  => __( 'Important findings are not left out, played down or hedged until they are no use to a decision-maker.', 'ai-workwatch' ),
			),
			'assumptions' => array(
				'label' => __( 'Assumptions tested', 'ai-workwatch' ),
				'text'  => __( 'Each assumption behind a claim is named and tested against the facts. Unstated assumptions are surfaced.', 'ai-workwatch' ),
			),
			'caveats'     => array(
				'label' => __( 'Caveats in place', 'ai-workwatch' ),
				'text'  => __( 'Exposure is potential, not job loss; job ads are demand, not employment; coverage gaps are said.', 'ai-workwatch' ),
			),
		);
	}

	/**
	 * The four passes. Models come from Settings; the final pass uses the
	 * drafting model unless another is set, so Claude starts and finishes.
	 */
	public static function stages() {
		$draft = self::setting_model( 'crosscheck_model_draft', 'anthropic/claude-sonnet-5.5' );
		$final = trim( (string) AIWW_Settings::get( 'crosscheck_model_final' ) );
		return array(
			'draft'   => array(
				'n'      => 1,
				'model'  => $draft,
				'role'   => 'draft',
				'title'  => __( 'Draft', 'ai-workwatch' ),
				'does'   => __( 'Writes the commentary as short claims, each tied to the report figures it rests on.', 'ai-workwatch' ),
				'checks' => array( 'numbers', 'sources', 'caveats' ),
			),
			'review1' => array(
				'n'      => 2,
				'model'  => self::setting_model( 'crosscheck_model_review1', 'openai/gpt-6.2-sol' ),
				'role'   => 'review',
				'title'  => __( 'Check and recommend', 'ai-workwatch' ),
				'does'   => __( 'Checks every claim against the figures, tests each assumption, recommends changes and rewrites what fails.', 'ai-workwatch' ),
				'checks' => array_keys( self::dimensions() ),
			),
			'review2' => array(
				'n'      => 3,
				'model'  => self::setting_model( 'crosscheck_model_review2', 'google/gemini-4-neon' ),
				'role'   => 'review',
				'title'  => __( 'Check again', 'ai-workwatch' ),
				'does'   => __( 'Checks the revised claims from scratch, and checks whether the previous recommendations were right.', 'ai-workwatch' ),
				'checks' => array_keys( self::dimensions() ),
			),
			'final'   => array(
				'n'      => 4,
				'model'  => '' !== $final ? $final : $draft,
				'role'   => 'final',
				'title'  => __( 'Final evaluation', 'ai-workwatch' ),
				'does'   => __( 'Resolves every open issue, keeps only what the figures support and writes the final commentary.', 'ai-workwatch' ),
				'checks' => array_keys( self::dimensions() ),
			),
		);
	}

	private static function setting_model( $key, $default ) {
		$v = trim( (string) AIWW_Settings::get( $key ) );
		return '' !== $v ? $v : $default;
	}

	/** "anthropic/claude-sonnet-5.5" => "Claude". The name readers know, from the provider. */
	public static function vendor( $model ) {
		$p = strtolower( strtok( (string) $model, '/' ) );
		$names = array(
			'anthropic' => 'Claude',
			'openai'    => 'ChatGPT',
			'google'    => 'Gemini',
			'deepseek'  => 'DeepSeek',
			'mistralai' => 'Mistral',
			'qwen'      => 'Qwen',
			'x-ai'      => 'Grok',
			'meta-llama'=> 'Llama',
		);
		return $names[ $p ] ?? ucfirst( $p );
	}

	/* ------------------------------ Facts ------------------------------ */

	/**
	 * The report figures a workforce analysis computed, as a flat list of
	 * facts: id, group, label, value. Only aggregates, ANZSCO occupation
	 * names and the research library; never the employer's role titles,
	 * team names or other entries. $a is AIWW_Employer::analyse() output.
	 */
	public static function facts_from_workforce( array $a, $ads = null ) {
		$occ  = AIWW_Employer::occupations();
		$pt   = AIWW_Employer::patterns();
		$pc   = static function ( $v ) {
			return round( 100 * $v ) . '%';
		};
		$num  = static function ( $v ) {
			return number_format( (float) $v, fmod( (float) $v, 1.0 ) ? 1 : 0 );
		};
		$out  = array();
		$add  = static function ( $group, $label, $value ) use ( &$out ) {
			$out[] = array( 'id' => 'F' . ( count( $out ) + 1 ), 'group' => $group, 'label' => $label, 'value' => (string) $value );
		};
		$m    = (float) $a['matched'];
		$add( 'workforce', 'People in the list', $num( $a['headcount'] ) );
		$add( 'workforce', 'Distinct roles in the list', $num( $a['roles'] ) );
		$add( 'workforce', 'Share of headcount matched to an ANZSCO occupation', $a['headcount'] ? $pc( $m / $a['headcount'] ) : 'none' );
		$add( 'workforce', 'People in roles that could not be matched (left out of every figure below)', $num( array_sum( array_column( $a['unmatched'], 'count' ) ) ) );
		if ( $a['unmatched'] && $a['headcount'] ) {
			$add( 'workforce', 'What the figures below cover', 'Only ' . $num( $m ) . ' of ' . $num( $a['headcount'] ) . ' people. Shares below are of matched people, not of the whole organisation, and must be described that way.' );
		}
		if ( null !== $a['auto'] ) {
			$add( 'exposure', 'Headcount-weighted average JSA automation exposure (0 to 1)', number_format( $a['auto'], 2 ) . ' (' . AIWW_Employer::band( $a['auto'] ) . ')' );
			$add( 'exposure', 'Headcount-weighted average JSA augmentation exposure (0 to 1)', number_format( $a['aug'], 2 ) . ' (' . AIWW_Employer::band( $a['aug'] ) . ')' );
		}
		if ( $m ) {
			foreach ( $pt as $k => $p ) {
				$add( 'patterns', 'Share of matched headcount in the ' . $p['label'] . ' pattern', $pc( $a['patterns'][ $k ] / $m ) . ' (' . $num( $a['patterns'][ $k ] ) . ' people)' );
			}
		}
		if ( $a['range'] ) {
			$add( 'patterns', 'Redesign share if the automation cut-off were 0.55 instead of 0.5, and if it were 0.45', $pc( $a['range'][0] ) . ' and ' . $pc( $a['range'][1] ) );
		}
		$add( 'flags', 'People in roles flagged for the junior pipeline (entry-heavy job ads and automation exposure of 0.5 or more)', $num( array_sum( array_column( array_filter( $a['rows'], static function ( $r ) {
			return $r['junior'];
		} ), 'count' ) ) ) );
		$add( 'flags', 'People in roles with fast skill change (top quarter of occupations, rate 5.0 or more)', $num( array_sum( array_column( array_filter( $a['rows'], static function ( $r ) {
			return $r['fast'];
		} ), 'count' ) ) ) );
		if ( $ads ) {
			$add( 'flags', 'People in roles where national online job ads fell 10% or more', $num( array_sum( array_column( array_filter( $a['rows'], static function ( $r ) {
				return null !== $r['ads'] && $r['ads'] <= -0.1;
			} ), 'count' ) ) ) );
		} else {
			$add( 'flags', 'Job-ad trends', 'not loaded, so no role is assessed for cooling hiring' );
		}
		// Largest occupations, by headcount.
		$i = 0;
		foreach ( $a['occupations'] as $code => $n ) {
			if ( ++$i > 12 || ! isset( $occ[ $code ] ) ) {
				break;
			}
			$o = $occ[ $code ];
			$add( 'occupation', $o['name'] . ' (ANZSCO ' . $code . ')', implode( '; ', array_merge( array( $num( $n ) . ' people (' . $pc( $m ? $n / $m : 0 ) . ' of matched headcount)' ), self::occupation_bits( $o, $ads ) ) ) );
		}
		// The research library entries that cover the workforce.
		foreach ( array_slice( AIWW_Employer::workforce_studies( $a['occupations'] ), 0, 6 ) as $w ) {
			$s = $w['study'];
			$add( 'research', '[' . $s['id'] . '] ' . $s['title'] . ' (' . $s['year'] . ', ' . str_replace( '_', ' ', (string) $s['evidence'] ) . ', ' . $s['design'] . ')', 'Covers ' . $num( $w['headcount'] ) . ' people in the list. Finding: ' . $s['finding'] . ' Limits: ' . $s['limits'] );
		}
		foreach ( array_slice( AIWW_Employer::studies_for( '0000' )['wide'], 0, 3 ) as $s ) {
			$add( 'research', '[' . $s['id'] . '] ' . $s['title'] . ' (' . $s['year'] . ', economy-wide, ' . str_replace( '_', ' ', (string) $s['evidence'] ) . ')', 'Finding: ' . $s['finding'] . ' Limits: ' . $s['limits'] );
		}
		self::common_facts( $add, $ads );
		return array_slice( $out, 0, self::MAX_FACTS );
	}

	/** What the JSA data says about one occupation, as text with every figure computed here. */
	private static function occupation_bits( array $o, $ads ) {
		$pt   = AIWW_Employer::patterns();
		$bits = array(
			'automation ' . number_format( $o['auto'], 2 ) . ' (' . $o['auto_band'] . ')',
			'augmentation ' . number_format( $o['aug'], 2 ) . ' (' . $o['aug_band'] . ')',
			'pattern ' . $pt[ AIWW_Employer::pattern( $o ) ]['label'],
		);
		$bits[] = null !== $o['skills'] ? 'rate of skill change ' . number_format( $o['skills'], 1 ) . ( $o['skills'] >= AIWW_Employer::FAST_SKILLS ? ' (fast: top quarter of occupations)' : '' ) : 'rate of skill change: not available';
		$bits[] = null !== $o['entry'] ? 'entry-level share of job ads ' . number_format( $o['entry'], fmod( $o['entry'], 1.0 ) ? 1 : 0 ) . '%' . ( $o['entry'] >= AIWW_Employer::ENTRY_HEAVY ? ' (entry-heavy: top quarter)' : '' ) : 'entry-level share of job ads: not available';
		$chg    = $ads['change'][ $o['code'] ] ?? null;
		$bits[] = null !== $chg ? 'online job ads ' . ( $chg >= 0 ? '+' : '' ) . round( 100 * $chg ) . '% from ' . self::period( $ads['base'] ?? '' ) . ' to ' . self::period( $ads['latest'] ?? '' ) : 'online job ads: no trend data';
		return $bits;
	}

	/**
	 * Figures from the quick role check: each matched occupation with its
	 * JSA scores, and the research that covers it. Only official ANZSCO
	 * names and codes; the titles the visitor typed are never included.
	 * $codes: the matched ANZSCO codes, in the order shown; $unmatched: how
	 * many entered titles matched nothing.
	 */
	public static function facts_from_roles( array $codes, $unmatched = 0, $ads = null ) {
		$occ   = AIWW_Employer::occupations();
		$codes = array_values( array_unique( array_filter( array_map( 'strval', $codes ), static function ( $c ) use ( $occ ) {
			return isset( $occ[ $c ] );
		} ) ) );
		$out = array();
		$add = static function ( $group, $label, $value ) use ( &$out ) {
			$out[] = array( 'id' => 'F' . ( count( $out ) + 1 ), 'group' => $group, 'label' => $label, 'value' => (string) $value );
		};
		$add( 'roles', 'Occupations in this role check', (string) count( $codes ) );
		$add( 'roles', 'Entered roles that matched no occupation (left out of every figure below)', (string) (int) $unmatched );
		foreach ( $codes as $code ) {
			$add( 'occupation', $occ[ $code ]['name'] . ' (ANZSCO ' . $code . ')', implode( '; ', self::occupation_bits( $occ[ $code ], $ads ) ) );
		}
		$seen = array();
		foreach ( $codes as $code ) {
			foreach ( array_slice( AIWW_Employer::studies_for( $code )['role'], 0, 3 ) as $s ) {
				if ( isset( $seen[ $s['id'] ] ) || count( $seen ) >= 8 ) {
					continue;
				}
				$seen[ $s['id'] ] = true;
				$add( 'research', '[' . $s['id'] . '] ' . $s['title'] . ' (' . $s['year'] . ', ' . str_replace( '_', ' ', (string) $s['evidence'] ) . ', ' . $s['design'] . ')', 'Covers ' . $occ[ $code ]['name'] . '. Finding: ' . $s['finding'] . ' Limits: ' . $s['limits'] );
			}
		}
		foreach ( array_slice( AIWW_Employer::studies_for( '0000' )['wide'], 0, 3 ) as $s ) {
			$add( 'research', '[' . $s['id'] . '] ' . $s['title'] . ' (' . $s['year'] . ', economy-wide, ' . str_replace( '_', ' ', (string) $s['evidence'] ) . ')', 'Finding: ' . $s['finding'] . ' Limits: ' . $s['limits'] );
		}
		self::common_facts( $add, $ads );
		return array_slice( $out, 0, self::MAX_FACTS );
	}

	/** Definitions and data vintages every packet carries. */
	private static function common_facts( callable $add, $ads ) {
		$add( 'definitions', 'What JSA exposure measures', 'A rating from 0 to 1, averaged over an occupation\'s tasks, of how well generative AI could potentially automate or augment them with current technology. It is not a share of tasks or of working hours, not adoption, and not a probability of job loss.' );
		$add( 'definitions', 'JSA exposure bands', '0.7 and above High; 0.5 to 0.7 Medium; 0.25 to 0.5 Low; below 0.25 Very low' );
		$add( 'definitions', 'Planning patterns (a WorkWatch planning aid, not a JSA category)', 'Redesign: automation 0.5 or more. Augment: automation below 0.5 and augmentation 0.5 or more. Human-centred: both below 0.5.' );
		$add( 'definitions', 'What online job ads measure', 'National demand for new hires across the whole economy, not this employer\'s staffing and not employment.' );
		// The tracker's own tests, so commentary cannot claim more than they show.
		foreach ( AIWW_Evidence::tests() as $t ) {
			$add( 'research', '[' . $t['id'] . '] WorkWatch\'s own Australian test: ' . $t['ask'], 'Verdict: ' . $t['label'] . '. For planning: ' . $t['means'] . ( '' !== $t['estimate'] ? ' Figures: ' . $t['estimate'] : '' ) );
		}
		foreach ( AIWW_Employer::vintages( $ads ) as $v ) {
			$add( 'sources', 'Data vintage', $v );
		}
	}

	private static function period( $p ) {
		return class_exists( 'AIWW_Public' ) ? AIWW_Public::period( $p ) : (string) $p;
	}

	/** Signature that ties a facts packet to this site, so the endpoint only ever sends facts this site computed. */
	public static function sign( $json ) {
		return hash_hmac( 'sha256', (string) $json, wp_salt( 'auth' ) . '|aiww-crosscheck' );
	}

	/* --------------------------- Code checks --------------------------- */

	/** Numbers written in a text: "1,234", "42%", "0.62", "-15%". Years and codes count too. */
	public static function numbers( $text ) {
		preg_match_all( '/(?<![\w.])[-+−]?\d[\d,]*(?:\.\d+)?/u', (string) $text, $m );
		$out = array();
		foreach ( $m[0] as $n ) {
			$n = str_replace( array( ',', '+', '−' ), array( '', '', '-' ), $n );
			if ( '' !== $n && is_numeric( $n ) ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/** Whether $n from a claim matches a number in the facts, allowing it to be rounded to fewer decimals. */
	public static function number_in( $n, array $pool ) {
		$dec = false !== strpos( $n, '.' ) ? strlen( substr( strrchr( $n, '.' ), 1 ) ) : 0;
		foreach ( $pool as $p ) {
			if ( abs( (float) $p ) === abs( (float) $n ) ) {
				return true;
			}
			$pd = false !== strpos( $p, '.' ) ? strlen( substr( strrchr( $p, '.' ), 1 ) ) : 0;
			if ( $pd > $dec && abs( round( abs( (float) $p ), $dec ) - abs( (float) $n ) ) < 1e-9 ) {
				return true;
			}
		}
		return false;
	}

	/** Words before an overreach phrase that turn it into a caveat: "does not mean roles will be replaced". */
	const NEGATION = '/\b(?:not|no|never|nor|without|cannot|rather\s+than|instead\s+of)\b[^.;]{0,50}$|n[\'’]t\b[^.;]{0,50}$/i';

	/** Numbers any claim may use without a source: the year in "Fair Work Act 2009". */
	const ALWAYS_OK = array( '2009' );

	/** ChatGPT's release date beside its name (rule 11): a dated reference point, not a report figure. */
	const RELEASE_DATE = '/(ChatGPT[^.;]{0,40}?)\b30 November 2022\b/u';

	/** Wording that predicts or overstates job losses. Applies to every pass. */
	const OVERREACH = array(
		'/\bwill\s+(?:be\s+)?(?:lose|lost|replace[ds]?|eliminate[ds]?|cut|automate[ds]?|disappear|made\s+redundant)\b/i',
		'/\b(?:jobs?|roles?|positions?|staff|workers|people)\s+(?:will|are\s+going\s+to)\s+(?:be\s+)?(?:lost|cut|replaced|eliminated|automated|redundant)/i',
		'/\b(?:probability|likelihood|chance)\s+of\s+(?:job\s+loss|losing|redundanc|being\s+replaced)/i',
		'/\b(?:guarantee[sd]?|certainly|definitely|inevitabl[ey])\b/i',
		'/\b(?:can|could|should)\s+(?:safely\s+)?(?:cut|reduce|shed)\s+(?:headcount|staff|jobs|roles|positions)\b/i',
		'/\d+\s*%?\s+of\s+(?:your\s+)?(?:staff|jobs|workers|people|workforce)\s+(?:will|could|can)\s+be\s+(?:replaced|automated|cut|made\s+redundant)/i',
	);

	/** A caveat that says exposure is potential, not a forecast of job loss. */
	const CAVEAT = '/\b(?:potential|not\s+(?:a\s+)?(?:prediction|forecast|probability)|does\s+not\s+(?:predict|forecast|mean))\b/i';

	/**
	 * Code check of a set of claims against the facts. Returns per-claim
	 * results and counts by dimension. No model is involved.
	 */
	public static function verify( array $claims, array $facts ) {
		$by = array();
		foreach ( $facts as $f ) {
			$by[ $f['id'] ] = $f;
		}
		$dims    = array_fill_keys( array_keys( self::dimensions() ), 0 );
		$res     = array();
		$checked = 0;
		$caveat  = false;
		foreach ( $claims as $c ) {
			$issues = array();
			$srcs   = array_values( array_unique( array_map( 'strval', (array) ( $c['sources'] ?? array() ) ) ) );
			$known  = array_values( array_filter( $srcs, static function ( $s ) use ( $by ) {
				return isset( $by[ $s ] );
			} ) );
			foreach ( array_diff( $srcs, $known ) as $s ) {
				$issues[] = array( 'dimension' => 'sources', 'note' => sprintf( __( 'Cites %s, which is not a report figure.', 'ai-workwatch' ), $s ) );
			}
			if ( ! $srcs && 'caveat' !== ( $c['kind'] ?? '' ) ) {
				$issues[] = array( 'dimension' => 'sources', 'note' => __( 'States something without citing any report figure.', 'ai-workwatch' ) );
			}
			$pool = array();
			foreach ( $known as $s ) {
				$pool = array_merge( $pool, self::numbers( $by[ $s ]['label'] . ' ' . $by[ $s ]['value'] ) );
			}
			$nums     = array_values( array_diff( self::numbers( preg_replace( self::RELEASE_DATE, '$1', (string) ( $c['text'] ?? '' ) ) ), self::ALWAYS_OK ) );
			$checked += count( $nums );
			$added    = array();
			$notes    = array();
			foreach ( $nums as $n ) {
				if ( self::number_in( $n, $pool ) ) {
					continue;
				}
				// The figure is in the report but the claim cited the wrong fact: code adds the right one, and says so.
				$found = '';
				foreach ( $facts as $f ) {
					$fp = self::numbers( $f['label'] . ' ' . $f['value'] );
					if ( self::number_in( $n, $fp ) ) {
						$found = $f['id'];
						break;
					}
				}
				if ( '' !== $found ) {
					if ( ! in_array( $found, $added, true ) ) {
						$added[] = $found;
					}
					$notes[] = sprintf( __( '%1$s is in %2$s, which the claim did not cite; code added %2$s as its source.', 'ai-workwatch' ), $n, $found );
					$pool    = array_merge( $pool, self::numbers( $by[ $found ]['label'] . ' ' . $by[ $found ]['value'] ) );
				} else {
					$issues[] = array( 'dimension' => 'numbers', 'note' => sprintf( __( '%s does not appear in any report figure.', 'ai-workwatch' ), $n ) );
				}
			}
			foreach ( self::OVERREACH as $re ) {
				$txt = (string) ( $c['text'] ?? '' );
				if ( preg_match( $re, $txt, $hit, PREG_OFFSET_CAPTURE ) && ! preg_match( self::NEGATION, substr( $txt, 0, $hit[0][1] ) ) ) {
					$issues[] = array( 'dimension' => 'overreach', 'note' => sprintf( __( '"%s" goes further than exposure data can.', 'ai-workwatch' ), trim( $hit[0][0] ) ) );
					break;
				}
			}
			if ( preg_match( self::CAVEAT, (string) ( $c['text'] ?? '' ) ) ) {
				$caveat = true;
			}
			foreach ( $issues as $i ) {
				++$dims[ $i['dimension'] ];
			}
			$res[] = array( 'id' => (string) ( $c['id'] ?? '' ), 'ok' => ! $issues, 'issues' => $issues, 'numbers' => count( $nums ), 'added' => $added, 'repairs' => $notes );
		}
		if ( $claims && ! $caveat ) {
			++$dims['caveats'];
		}
		return array(
			'claims'   => $res,
			'dims'     => $dims,
			'numbers'  => $checked,
			'caveat'   => $caveat,
			'passed'   => count( array_filter( $res, static function ( $r ) {
				return $r['ok'];
			} ) ),
			'failed'   => count( array_filter( $res, static function ( $r ) {
				return ! $r['ok'];
			} ) ),
		);
	}

	/* ----------------------------- Prompts ----------------------------- */

	const RULES = "Rules that apply to every pass:\n"
		. "1. The FACTS list is the only source of truth. Use no outside knowledge, no other studies and no other numbers.\n"
		. "2. Copy every number exactly as it appears in a fact you cite. Do not calculate, add, convert or round new numbers.\n"
		. "3. Every claim cites the fact ids it rests on in sources. A caveat may cite none.\n"
		. "4. Exposure is the potential for AI to automate or assist tasks. It is an average rating from 0 to 1, not a share or percentage of tasks, work or hours, so never write a score as a percentage. It is not adoption, not a forecast and not a probability of job loss. Never say jobs will be lost, cut or replaced.\n"
		. "5. Online job ads are national demand for new hires, not this employer's staffing and not employment.\n"
		. "6. Do not claim cause and effect the facts do not show. Say what the figures show and what they cannot show.\n"
		. "7. Do not understate either: if a large share of the workforce is in the Redesign pattern, or a study found a large effect, say so plainly.\n"
		. "8. Say when coverage is incomplete (unmatched people, missing job-ad data). Unknown is unknown: never treat missing data as zero, low or high.\n"
		. "9. Plain Australian English for an HR director or board. Each claim is one or two sentences. Any change to roles is subject to the Fair Work Act and consultation; give no legal advice.\n"
		. "10. Another model agreeing with a claim is not evidence for it. Only the FACTS are evidence. Do not keep a claim because a previous pass accepted it.\n"
		. "11. ChatGPT was released publicly on 30 November 2022. If a claim dates something by ChatGPT, write the date in full, as in \"after ChatGPT's release on 30 November 2022\". This date needs no source.";

	private static function facts_text( array $facts ) {
		$l = array();
		foreach ( $facts as $f ) {
			$l[] = $f['id'] . ' [' . $f['group'] . '] ' . $f['label'] . ': ' . $f['value'];
		}
		return "FACTS (computed in code from official data; the only source of truth):\n" . implode( "\n", $l );
	}

	private static function claims_text( array $claims ) {
		return wp_json_encode( array_values( $claims ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** System prompt, user prompt and JSON schema for a stage. Pure. */
	public static function prompt( $key, array $run ) {
		$st     = self::stages()[ $key ];
		$facts  = self::facts_text( $run['facts'] );
		$claims = self::current_claims( $run, $key );
		$code   = self::last_verify( $run, $key );
		$claim  = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'kind', 'text', 'sources' ),
			'properties'           => array(
				'id'      => array( 'type' => 'string', 'description' => 'C1, C2 ... Keep an id when you revise a claim; use a new id for a new claim.' ),
				'kind'    => array( 'type' => 'string', 'enum' => array( 'finding', 'implication', 'caveat' ) ),
				'text'    => array( 'type' => 'string' ),
				'sources' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Fact ids, such as F3.' ),
			),
		);
		$claims_schema = array( 'type' => 'array', 'items' => $claim );
		$dims          = array_keys( self::dimensions() );
		if ( 'draft' === $st['role'] ) {
			$sys = 'You are pass 1 of 4 in a cross-checked workforce report. Write commentary on an employer\'s AI exposure analysis for its leadership. Three other models will check your work against the facts, and code will check every number, so be exact.' . "\n\n" . self::RULES;
			$usr = $facts . "\n\nWrite 4 to 10 claims: the main findings, what they may mean for workforce planning, and the caveats a leadership team must hear. Include at least one caveat that exposure is potential, not a prediction of job losses.";
			return array( $sys, $usr, array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'claims' ),
				'properties'           => array( 'claims' => $claims_schema ),
			) );
		}
		$verdicts = array( 'supported', 'wrong_number', 'unsupported', 'overreach', 'underreach', 'unstated_assumption', 'missing_caveat' );
		$check    = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'claim_id', 'verdict', 'issues' ),
			'properties'           => array(
				'claim_id' => array( 'type' => 'string' ),
				'verdict'  => array( 'type' => 'string', 'enum' => $verdicts ),
				'issues'   => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'dimension', 'note' ),
						'properties'           => array(
							'dimension' => array( 'type' => 'string', 'enum' => $dims ),
							'note'      => array( 'type' => 'string', 'description' => 'What is wrong and which fact shows it. Empty list when supported.' ),
						),
					),
				),
			),
		);
		$code_note = $code ? "\n\nCODE CHECK of these claims (done by code, not a model; treat failures as real problems unless the facts show the code is wrong):\n" . self::verify_text( $code ) : '';
		if ( 'review' === $st['role'] ) {
			$prev = '';
			if ( 'review2' === $key && ! empty( $run['stages']['review1']['output'] ) ) {
				$r1   = $run['stages']['review1']['output'];
				$prev = "\n\nTHE PREVIOUS CHECKER'S FINDINGS AND RECOMMENDATIONS (another model; it can be wrong, so check its recommendations against the facts too and say where you disagree):\n"
					. wp_json_encode( array( 'checks' => $r1['checks'] ?? array(), 'assumptions' => $r1['assumptions'] ?? array(), 'recommendations' => $r1['recommendations'] ?? array() ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			$sys = sprintf( 'You are pass %d of 4: an independent checker of a cross-checked workforce report. Agreeing with the previous pass is not checking. For every claim, check it against the facts on six dimensions: numbers (each figure matches the cited fact exactly), sources (the cited facts really say this; nothing invented), overreach (stronger than the evidence, predictions, causation, exposure treated as adoption), underreach (important facts left out or played down), assumptions (what the claim takes for granted, and whether the facts support it), caveats (the needed caveats are there). Then fix every problem in a revised set of claims.', $st['n'] ) . "\n\n" . self::RULES;
			$usr = $facts . "\n\nCLAIMS TO CHECK:\n" . self::claims_text( $claims ) . $code_note . $prev
				. "\n\nReturn: checks (one per claim); assumptions (every assumption you found, whether it was stated, and the result of testing it against the facts); missing (facts the claims should use but do not, with why); recommendations (short, specific); claims (the full revised set, fixing every problem, keeping ids where a claim survives).";
			return array( $sys, $usr, array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'checks', 'assumptions', 'missing', 'recommendations', 'claims' ),
				'properties'           => array(
					'checks'          => array( 'type' => 'array', 'items' => $check ),
					'assumptions'     => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'claim_id', 'assumption', 'status', 'test' ),
							'properties'           => array(
								'claim_id'   => array( 'type' => 'string' ),
								'assumption' => array( 'type' => 'string' ),
								'status'     => array( 'type' => 'string', 'enum' => array( 'supported', 'not_supported', 'untestable' ) ),
								'test'       => array( 'type' => 'string', 'description' => 'How you tested it, citing fact ids.' ),
							),
						),
					),
					'missing'         => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'fact_id', 'why' ),
							'properties'           => array(
								'fact_id' => array( 'type' => 'string' ),
								'why'     => array( 'type' => 'string' ),
							),
						),
					),
					'recommendations' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'claims'          => $claims_schema,
				),
			) );
		}
		// Final.
		$hist = array();
		foreach ( array( 'review1', 'review2' ) as $k ) {
			$o = $run['stages'][ $k ]['output'] ?? null;
			if ( $o ) {
				$hist[ $k ] = array( 'model' => $run['stages'][ $k ]['model'], 'checks' => $o['checks'] ?? array(), 'assumptions' => $o['assumptions'] ?? array(), 'missing' => $o['missing'] ?? array(), 'recommendations' => $o['recommendations'] ?? array() );
			}
		}
		$sys = 'You are pass 4 of 4, the final evaluation of a cross-checked workforce report. Two independent checkers have reviewed the claims. Weigh their findings against the facts (they can be wrong or disagree), resolve every open issue, and write the final claims. Keep only what the facts support. Code will check every number again and block any claim that fails.' . "\n\n" . self::RULES;
		$usr = $facts . "\n\nCLAIMS AFTER PASS 3:\n" . self::claims_text( $claims ) . $code_note
			. "\n\nCHECKERS' FINDINGS:\n" . wp_json_encode( $hist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			. "\n\nReturn: claims (final set); resolutions (one per issue the checkers or the code raised: what it was, whether you fixed it, removed the claim, kept it or added a claim, and why, citing facts); summary (two sentences on how confident a reader can be in this commentary and why).";
		return array( $sys, $usr, array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'claims', 'resolutions', 'summary' ),
			'properties'           => array(
				'claims'      => $claims_schema,
				'resolutions' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'claim_id', 'issue', 'action', 'reason' ),
						'properties'           => array(
							'claim_id' => array( 'type' => 'string' ),
							'issue'    => array( 'type' => 'string' ),
							'action'   => array( 'type' => 'string', 'enum' => array( 'fixed', 'removed', 'kept', 'added' ) ),
							'reason'   => array( 'type' => 'string' ),
						),
					),
				),
				'summary'     => array( 'type' => 'string' ),
			),
		) );
	}

	private static function verify_text( array $v ) {
		$l = array();
		foreach ( $v['claims'] as $c ) {
			$l[] = $c['id'] . ': ' . ( $c['ok'] ? 'passed' : 'FAILED - ' . implode( ' ', array_column( $c['issues'], 'note' ) ) );
		}
		if ( ! $v['caveat'] ) {
			$l[] = 'No claim says that exposure is potential rather than a prediction of job losses.';
		}
		return implode( "\n", $l );
	}

	/** The claims a stage works on: the latest claims from an earlier pass. */
	public static function current_claims( array $run, $key ) {
		$claims = array();
		foreach ( array_keys( self::stages() ) as $k ) {
			if ( $k === $key ) {
				break;
			}
			if ( ! empty( $run['stages'][ $k ]['output']['claims'] ) ) {
				$claims = $run['stages'][ $k ]['output']['claims'];
			}
		}
		return $claims;
	}

	private static function last_verify( array $run, $key ) {
		$v = null;
		foreach ( array_keys( self::stages() ) as $k ) {
			if ( $k === $key ) {
				break;
			}
			if ( ! empty( $run['stages'][ $k ]['verify'] ) ) {
				$v = $run['stages'][ $k ]['verify'];
			}
		}
		return $v;
	}

	/* ------------------------------ Runs ------------------------------ */

	public static function new_run( array $facts ) {
		$stages = array();
		foreach ( self::stages() as $k => $s ) {
			$stages[ $k ] = array( 'model' => $s['model'], 'status' => 'waiting', 'output' => null, 'verify' => null, 'cost' => 0.0, 'seconds' => null, 'error' => '' );
		}
		return array(
			'id'      => strtolower( wp_generate_password( 24, false, false ) ),
			'created' => time(),
			'version' => self::PROMPT_VERSION,
			'facts'   => $facts,
			'stages'  => $stages,
			'final'   => null,
		);
	}

	public static function next_stage( array $run ) {
		foreach ( $run['stages'] as $k => $s ) {
			if ( 'done' !== $s['status'] ) {
				return 'failed' === $s['status'] ? null : $k;
			}
		}
		return null;
	}

	/**
	 * Run the next pass of $run, with $ask( $model, $system, $user, $schema )
	 * returning array( data, model, cost ) or WP_Error. Then code-checks the
	 * claims it returned. Returns the updated run.
	 */
	public static function advance( array $run, callable $ask ) {
		$key = self::next_stage( $run );
		if ( null === $key ) {
			return $run;
		}
		$st                 = $run['stages'][ $key ];
		list( $sys, $usr, $schema ) = self::prompt( $key, $run );
		$t0  = microtime( true );
		$res = call_user_func( $ask, $st['model'], $sys, $usr, $schema );
		$st['seconds'] = round( microtime( true ) - $t0, 1 );
		if ( is_wp_error( $res ) ) {
			$st['status'] = 'failed';
			$st['error']  = $res->get_error_message();
			$st['cost']   = (float) ( $res->get_error_data()['cost'] ?? 0 );
			$run['stages'][ $key ] = $st;
			return $run;
		}
		$out           = self::clean( (array) $res['data'], $key );
		$st['status']  = 'done';
		$st['output']  = $out;
		$st['answered_by'] = (string) ( $res['model'] ?? $st['model'] );
		$st['cost']    = (float) ( $res['cost'] ?? 0 );
		$st['verify']  = self::verify( $out['claims'], $run['facts'] );
		foreach ( $st['verify']['claims'] as $i => $v ) {
			if ( ! empty( $v['added'] ) ) {
				$out['claims'][ $i ]['sources'] = array_values( array_unique( array_merge( $out['claims'][ $i ]['sources'], $v['added'] ) ) );
			}
		}
		$st['output']  = $out;
		$run['stages'][ $key ] = $st;
		if ( 'final' === $key ) {
			$run['final'] = self::finalise( $run );
		}
		return $run;
	}

	/** Keep a model's answer to the expected shape, so the page never shows anything it should not. */
	public static function clean( array $d, $key ) {
		$str    = static function ( $v, $max = 600 ) {
			return mb_substr( trim( wp_strip_all_tags( (string) $v ) ), 0, $max );
		};
		$claims = array();
		foreach ( array_slice( (array) ( $d['claims'] ?? array() ), 0, self::MAX_CLAIMS ) as $i => $c ) {
			$c        = (array) $c;
			$claims[] = array(
				'id'      => $str( $c['id'] ?? ( 'C' . ( $i + 1 ) ), 12 ),
				'kind'    => in_array( $c['kind'] ?? '', array( 'finding', 'implication', 'caveat' ), true ) ? $c['kind'] : 'finding',
				'text'    => $str( $c['text'] ?? '' ),
				'sources' => array_slice( array_map( static function ( $s ) use ( $str ) {
					return $str( $s, 12 );
				}, (array) ( $c['sources'] ?? array() ) ), 0, 12 ),
			);
		}
		$out = array( 'claims' => $claims );
		if ( 'draft' === $key ) {
			return $out;
		}
		$dims = array_keys( self::dimensions() );
		if ( 'final' !== $key ) {
			$out['checks'] = array_map( static function ( $c ) use ( $str, $dims ) {
				$c = (array) $c;
				return array(
					'claim_id' => $str( $c['claim_id'] ?? '', 12 ),
					'verdict'  => $str( $c['verdict'] ?? 'supported', 24 ),
					'issues'   => array_values( array_filter( array_map( static function ( $i ) use ( $str, $dims ) {
						$i = (array) $i;
						return in_array( $i['dimension'] ?? '', $dims, true ) ? array( 'dimension' => $i['dimension'], 'note' => $str( $i['note'] ?? '', 400 ) ) : null;
					}, (array) ( $c['issues'] ?? array() ) ) ) ),
				);
			}, array_slice( (array) ( $d['checks'] ?? array() ), 0, 30 ) );
			$out['assumptions'] = array_map( static function ( $a ) use ( $str ) {
				$a = (array) $a;
				return array( 'claim_id' => $str( $a['claim_id'] ?? '', 12 ), 'assumption' => $str( $a['assumption'] ?? '', 300 ), 'status' => $str( $a['status'] ?? 'untestable', 16 ), 'test' => $str( $a['test'] ?? '', 400 ) );
			}, array_slice( (array) ( $d['assumptions'] ?? array() ), 0, 30 ) );
			$out['missing'] = array_map( static function ( $m ) use ( $str ) {
				$m = (array) $m;
				return array( 'fact_id' => $str( $m['fact_id'] ?? '', 12 ), 'why' => $str( $m['why'] ?? '', 300 ) );
			}, array_slice( (array) ( $d['missing'] ?? array() ), 0, 20 ) );
			$out['recommendations'] = array_map( static function ( $r ) use ( $str ) {
				return $str( $r, 300 );
			}, array_slice( (array) ( $d['recommendations'] ?? array() ), 0, 15 ) );
			return $out;
		}
		$out['resolutions'] = array_map( static function ( $r ) use ( $str ) {
			$r = (array) $r;
			return array( 'claim_id' => $str( $r['claim_id'] ?? '', 12 ), 'issue' => $str( $r['issue'] ?? '', 300 ), 'action' => $str( $r['action'] ?? 'kept', 10 ), 'reason' => $str( $r['reason'] ?? '', 400 ) );
		}, array_slice( (array) ( $d['resolutions'] ?? array() ), 0, 40 ) );
		$out['summary'] = $str( $d['summary'] ?? '', 600 );
		return $out;
	}

	/** Final commentary: the last pass's claims that passed the code check; the rest are blocked. */
	public static function finalise( array $run ) {
		$f = $run['stages']['final'];
		$ok = array();
		$blocked = array();
		foreach ( $f['output']['claims'] as $i => $c ) {
			$v = $f['verify']['claims'][ $i ];
			if ( $v['ok'] ) {
				$ok[] = $c;
			} else {
				$blocked[] = $c + array( 'issues' => $v['issues'] );
			}
		}
		$issues = 0;
		foreach ( array( 'review1', 'review2' ) as $k ) {
			foreach ( (array) ( $run['stages'][ $k ]['output']['checks'] ?? array() ) as $c ) {
				$issues += count( $c['issues'] );
			}
		}
		return array(
			'claims'   => $ok,
			'blocked'  => $blocked,
			'summary'  => $f['output']['summary'],
			'caveat'   => $f['verify']['caveat'],
			'issues'   => $issues,
			'cost'     => array_sum( array_column( $run['stages'], 'cost' ) ),
			'checked'  => array_sum( array_map( static function ( $s ) {
				return (int) ( $s['verify']['numbers'] ?? 0 );
			}, $run['stages'] ) ),
		);
	}

	/** What the page gets about a run: never the prompts, only the passes' results. */
	public static function public_run( array $run ) {
		$st  = self::stages();
		$out = array( 'id' => $run['id'], 'next' => self::next_stage( $run ), 'stages' => array(), 'final' => $run['final'] );
		foreach ( $run['stages'] as $k => $s ) {
			$out['stages'][ $k ] = array(
				'status'  => $s['status'],
				'model'   => $s['answered_by'] ?? $s['model'],
				'vendor'  => self::vendor( $s['answered_by'] ?? $s['model'] ),
				'output'  => $s['output'],
				'verify'  => $s['verify'],
				'cost'    => round( (float) $s['cost'], 4 ),
				'seconds' => $s['seconds'],
				'error'   => $s['error'],
				'title'   => $st[ $k ]['title'],
			);
		}
		return $out;
	}

	/* ------------------------------ Access ------------------------------ */

	/** Who may run it: off | admins | members (admins and people with a plan) | everyone. "Everyone" means people with a plan once the free and paid split is on. */
	private static function mode() {
		$mode = (string) AIWW_Settings::get( 'crosscheck_access' );
		return 'everyone' === $mode && ! AIWW_Employer::access( 'crosscheck' ) ? 'members' : $mode;
	}

	/** Admins and people with a plan run it without the free sign-up or its limit per person. The daily limits still apply. */
	private static function unmetered() {
		return current_user_can( 'manage_options' ) || AIWW_Employer::has_plan( get_current_user_id() );
	}

	public static function allowed() {
		$mode  = self::mode();
		if ( 'off' === $mode ) {
			$ok = false;
		} elseif ( 'admins' === $mode ) {
			$ok = current_user_can( 'manage_options' );
		} elseif ( 'everyone' === $mode ) {
			$ok = true;
		} else {
			$ok = self::unmetered();
		}
		return (bool) apply_filters( 'aiww_crosscheck_allowed', $ok );
	}

	/** Why it cannot run here, or '' when it can. */
	public static function unavailable() {
		if ( ! class_exists( 'AIWW_OpenRouter' ) || ! AIWW_OpenRouter::connected() ) {
			return __( 'The AI cross-check is not set up on this site yet.', 'ai-workwatch' );
		}
		if ( 'off' === AIWW_Settings::get( 'crosscheck_access' ) ) {
			return __( 'The AI cross-check is switched off.', 'ai-workwatch' );
		}
		if ( ! self::allowed() ) {
			$p = AIWW_Employer::paid_plan();
			return 'members' !== self::mode()
				? __( 'The AI cross-check is in testing and open to site administrators only.', 'ai-workwatch' )
				: sprintf( __( 'The AI cross-check comes with the %1$s (%2$s). Everything above is free.', 'ai-workwatch' ), $p['name'], $p['price'] );
		}
		return '';
	}

	/* ------------------------------ REST ------------------------------ */

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'maybe_install' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 20 );
			add_action( 'admin_post_aiww_cc_settings', array( __CLASS__, 'do_settings' ) );
			add_action( 'admin_post_aiww_cc_export', array( __CLASS__, 'do_export' ) );
			add_action( 'admin_post_aiww_cc_delete', array( __CLASS__, 'do_delete' ) );
		}
	}

	/* ----------------------------- Sign-ups ----------------------------- */

	public static function table() {
		return AIWW_DB::t( 'signups' );
	}

	/** Sign-ups live in their own table, apart from everything else; runs in another. */
	public static function maybe_install( $force = false ) {
		if ( ! $force && get_option( 'aiww_cc_table' ) === self::TABLE_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			organisation varchar(191) NOT NULL DEFAULT '',
			contact_ok tinyint(1) NOT NULL DEFAULT 0,
			runs int(11) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			last_run_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email)
		) " . $wpdb->get_charset_collate() . ';' );
		$r = self::runs_table();
		dbDelta( "CREATE TABLE $r (
			id varchar(32) NOT NULL,
			created int(10) unsigned NOT NULL DEFAULT 0,
			lock_at int(10) unsigned NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY created (created)
		) " . $wpdb->get_charset_collate() . ';' );
		// Runs left behind as options by v0.29.2.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'aiww\\_ccrun\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'aiww_cc_table', self::TABLE_VERSION );
	}

	/**
	 * Checks a sign-up form. Returns the clean fields, or a WP_Error naming
	 * the first problem. Pure apart from is_email.
	 */
	public static function validate_signup( array $in ) {
		$f = array(
			'first_name'   => mb_substr( sanitize_text_field( (string) ( $in['first_name'] ?? '' ) ), 0, 100 ),
			'last_name'    => mb_substr( sanitize_text_field( (string) ( $in['last_name'] ?? '' ) ), 0, 100 ),
			'email'        => strtolower( trim( sanitize_text_field( (string) ( $in['email'] ?? '' ) ) ) ),
			'organisation' => mb_substr( sanitize_text_field( (string) ( $in['organisation'] ?? '' ) ), 0, 191 ),
			'contact_ok'   => ! empty( $in['contact_ok'] ) && 'false' !== $in['contact_ok'] ? 1 : 0,
		);
		foreach ( array( 'first_name' => __( 'your first name', 'ai-workwatch' ), 'last_name' => __( 'your last name', 'ai-workwatch' ), 'organisation' => __( 'your organisation', 'ai-workwatch' ) ) as $k => $l ) {
			if ( '' === $f[ $k ] ) {
				return new WP_Error( 'aiww_cc', sprintf( __( 'Please enter %s.', 'ai-workwatch' ), $l ), array( 'status' => 400 ) );
			}
		}
		if ( strlen( $f['email'] ) > 191 || ! is_email( $f['email'] ) ) {
			return new WP_Error( 'aiww_cc', __( 'Please enter a valid email address.', 'ai-workwatch' ), array( 'status' => 400 ) );
		}
		return $f;
	}

	/** Token the page keeps after signing up: the sign-up id, signed. */
	public static function token( $id ) {
		$id = (int) $id;
		return $id . '.' . substr( hash_hmac( 'sha256', 'signup|' . $id, wp_salt( 'auth' ) . '|aiww-crosscheck' ), 0, 32 );
	}

	/** Sign-up id from a token, or 0. */
	public static function token_id( $token ) {
		$p = explode( '.', (string) $token );
		return 2 === count( $p ) && ctype_digit( $p[0] ) && hash_equals( self::token( (int) $p[0] ), (string) $token ) ? (int) $p[0] : 0;
	}

	public static function signup_row( $id ) {
		global $wpdb;
		$t = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function runs_left( $row ) {
		if ( self::unmetered() ) {
			return 99;
		}
		return max( 0, max( 1, (int) AIWW_Settings::get( 'crosscheck_runs_per_person' ) ) - (int) ( $row['runs'] ?? 0 ) );
	}

	public static function rest_signup( $req ) {
		$f = self::validate_signup( (array) $req->get_params() );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE email = %s", $f['email'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $row ) {
			// Same person again: keep their details current; a later "yes" to contact sticks, a later blank box does not undo it silently.
			$wpdb->update( $t, array(
				'first_name'   => $f['first_name'],
				'last_name'    => $f['last_name'],
				'organisation' => $f['organisation'],
				'contact_ok'   => max( (int) $row['contact_ok'], $f['contact_ok'] ),
			), array( 'id' => $row['id'] ) );
			$id = (int) $row['id'];
		} else {
			$wpdb->insert( $t, $f + array( 'created_at' => current_time( 'mysql', true ) ) );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) {
				return new WP_Error( 'aiww_cc', __( 'Your details could not be saved. Please try again.', 'ai-workwatch' ), array( 'status' => 500 ) );
			}
		}
		$row = self::signup_row( $id );
		return array( 'token' => self::token( $id ), 'first_name' => $row['first_name'], 'runs_left' => self::runs_left( $row ) );
	}

	public static function routes() {
		register_rest_route( 'aiww/v1', '/crosscheck/start', array(
			'methods'             => 'POST',
			'permission_callback' => array( __CLASS__, 'allowed' ),
			'callback'            => array( __CLASS__, 'rest_start' ),
		) );
		register_rest_route( 'aiww/v1', '/crosscheck/signup', array(
			'methods'             => 'POST',
			'permission_callback' => array( __CLASS__, 'allowed' ),
			'callback'            => array( __CLASS__, 'rest_signup' ),
		) );
		register_rest_route( 'aiww/v1', '/crosscheck/cancel', array(
			'methods'             => 'POST',
			'permission_callback' => array( __CLASS__, 'allowed' ),
			'callback'            => array( __CLASS__, 'rest_cancel' ),
		) );
		register_rest_route( 'aiww/v1', '/crosscheck/step', array(
			'methods'             => 'POST',
			'permission_callback' => array( __CLASS__, 'allowed' ),
			'callback'            => array( __CLASS__, 'rest_step' ),
		) );
	}

	public static function rest_start( $req ) {
		$json = (string) $req->get_param( 'facts' );
		$sig  = (string) $req->get_param( 'sig' );
		if ( '' === $json || ! hash_equals( self::sign( $json ), $sig ) ) {
			return new WP_Error( 'aiww_cc', __( 'These report figures could not be verified. Run the analysis again.', 'ai-workwatch' ), array( 'status' => 400 ) );
		}
		$why = self::unavailable();
		if ( '' !== $why ) {
			return new WP_Error( 'aiww_cc', $why, array( 'status' => 403 ) );
		}
		$sid    = self::token_id( (string) $req->get_param( 'token' ) );
		$signup = $sid ? self::signup_row( $sid ) : null;
		if ( ! $signup && ! self::unmetered() ) {
			return new WP_Error( 'aiww_cc_signup', __( 'Please fill in your details first.', 'ai-workwatch' ), array( 'status' => 401 ) );
		}
		if ( $signup && ! self::runs_left( $signup ) ) {
			return new WP_Error( 'aiww_cc', __( 'You have used your free cross-check. To run more, get in touch about WorkWatch Pro.', 'ai-workwatch' ), array( 'status' => 429 ) );
		}
		if ( ! AIWW_OpenRouter::budget_ok( 'crosscheck' ) ) {
			return new WP_Error( 'aiww_cc', __( 'Today\'s cross-checks are all used up. Please come back tomorrow.', 'ai-workwatch' ), array( 'status' => 429 ) );
		}
		$facts = json_decode( $json, true );
		if ( ! is_array( $facts ) || ! $facts ) {
			return new WP_Error( 'aiww_cc', __( 'No report figures were sent.', 'ai-workwatch' ), array( 'status' => 400 ) );
		}
		if ( AIWW_Employer::limited( 'crosscheck', max( 1, (int) AIWW_Settings::get( 'crosscheck_per_day' ) ) ) ) {
			return new WP_Error( 'aiww_cc', __( 'This connection has reached today\'s limit of cross-checks. Please try again tomorrow.', 'ai-workwatch' ), array( 'status' => 429 ) );
		}
		self::count_run();
		$run           = self::new_run( $facts );
		$run['signup'] = $signup ? (int) $signup['id'] : 0;
		if ( ! self::save_run( $run ) ) {
			return new WP_Error( 'aiww_cc', __( 'The cross-check could not be saved on the server. Please try again.', 'ai-workwatch' ), array( 'status' => 500 ) );
		}
		return self::public_run( $run );
	}

	public static function rest_step( $req ) {
		$id  = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $req->get_param( 'run' ) ) );
		$run = self::load_run( $id );
		if ( ! $run ) {
			return new WP_Error( 'aiww_cc_gone', __( 'This cross-check could not be found on the server (it may have been cancelled or left for over an hour). Start it again: an unfinished run is not counted.', 'ai-workwatch' ), array( 'status' => 404 ) );
		}
		// One pass at a time per run, even if the page sends the request twice.
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'aiww_cc', __( 'This pass is still running.', 'ai-workwatch' ), array( 'status' => 409 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 330 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$run = self::advance( $run, static function ( $model, $sys, $usr, $schema ) {
			return AIWW_OpenRouter::ask_model( $model, $sys, $usr, $schema, 'crosscheck', self::PROMPT_VERSION, 4000 );
		} );
		if ( null === self::next_stage( $run ) ) {
			self::record( $run );
			if ( null !== $run['final'] ) {
				self::charge( (int) ( $run['signup'] ?? 0 ) );
			}
		}
		if ( self::load_run( $id ) ) { // Not cancelled while this pass ran.
			self::save_run( $run );
		}
		self::unlock( $id );
		return self::public_run( $run );
	}

	/** Stop a run: the page's Cancel button. Nothing is charged for an unfinished run. */
	public static function rest_cancel( $req ) {
		$id = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $req->get_param( 'run' ) ) );
		if ( '' !== $id ) {
			self::drop_run( $id );
		}
		return array( 'cancelled' => true );
	}

	/** A finished run uses up one of the person's free runs. Failed or cancelled runs do not. */
	private static function charge( $signup_id ) {
		if ( $signup_id <= 0 ) {
			return;
		}
		global $wpdb;
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET runs = runs + 1, last_run_at = %s WHERE id = %d", current_time( 'mysql', true ), $signup_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/*
	 * Runs live in their own table, read and written with direct queries. They
	 * were transients (to v0.29.1) and then options (v0.29.2): on this site both
	 * went through an object cache that did not hand the run back to the next
	 * request, so every run ended with "expired" or "not found" on pass 1. The
	 * sign-up table, read the same direct way, always worked. Rows older than
	 * RUN_TTL are cleared when a new run starts.
	 */
	public static function runs_table() {
		return AIWW_DB::t( 'ccruns' );
	}

	public static function save_run( array $run ) {
		global $wpdb;
		$t    = self::runs_table();
		$id   = (string) $run['id'];
		$json = wp_json_encode( $run );
		if ( ! is_string( $json ) || '' === $id ) {
			return false;
		}
		for ( $try = 0; $try < 2; $try++ ) {
			$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO $t (id, created, lock_at, data) VALUES (%s, %d, 0, %s) ON DUPLICATE KEY UPDATE data = VALUES(data)", $id, (int) ( $run['created'] ?? time() ), $json ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( false !== $ok ) {
				break;
			}
			self::maybe_install( true ); // The table is missing: create it and try once more.
		}
		if ( false === $ok ) {
			return false;
		}
		if ( 0 === wp_rand( 0, 9 ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE created < %d", time() - self::RUN_TTL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$back = self::load_run( $id );
		return is_array( $back ) && ( $back['id'] ?? '' ) === $id;
	}

	public static function load_run( $id ) {
		global $wpdb;
		$id = (string) $id;
		if ( '' === $id ) {
			return null;
		}
		$t   = self::runs_table();
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM $t WHERE id = %s AND created >= %d", $id, time() - self::RUN_TTL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$run = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $run ) ? $run : null;
	}

	public static function drop_run( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::runs_table() . ' WHERE id = %s', (string) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** One atomic UPDATE takes the lock, so only one pass runs at a time. A lock older than 330s (a crashed request) can be taken over. */
	private static function lock( $id ) {
		global $wpdb;
		$now = time();
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::runs_table() . ' SET lock_at = %d WHERE id = %s AND lock_at < %d', $now, (string) $id, $now - 330 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function unlock( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::runs_table() . ' SET lock_at = 0 WHERE id = %s', (string) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Runs started each day, for the admin page (last 30 days kept). */
	private static function count_run() {
		$c = (array) get_option( 'aiww_cc_runs', array() );
		$d = gmdate( 'Y-m-d' );
		$c[ $d ] = (int) ( $c[ $d ] ?? 0 ) + 1;
		krsort( $c );
		update_option( 'aiww_cc_runs', array_slice( $c, 0, 30, true ), false );
	}

	/**
	 * Per-day validation figures for the admin page (addendum section 11):
	 * finished and failed runs, claims published and blocked by code, issues
	 * the AI checkers raised and claims the code check failed at any pass.
	 */
	public static function tally( array $run, array $day = array() ) {
		$day += array( 'done' => 0, 'failed' => 0, 'published' => 0, 'blocked' => 0, 'ai_issues' => 0, 'code_fails' => 0, 'numbers' => 0 );
		if ( $run['final'] ) {
			++$day['done'];
			$day['published'] += count( $run['final']['claims'] );
			$day['blocked']   += count( $run['final']['blocked'] );
			$day['ai_issues'] += $run['final']['issues'];
		} else {
			++$day['failed'];
		}
		foreach ( $run['stages'] as $st ) {
			$day['code_fails'] += (int) ( $st['verify']['failed'] ?? 0 );
			$day['numbers']    += (int) ( $st['verify']['numbers'] ?? 0 );
		}
		return $day;
	}

	private static function record( array $run ) {
		$all = (array) get_option( 'aiww_cc_stats', array() );
		$d   = gmdate( 'Y-m-d' );
		$all[ $d ] = self::tally( $run, (array) ( $all[ $d ] ?? array() ) );
		krsort( $all );
		update_option( 'aiww_cc_stats', array_slice( $all, 0, 90, true ), false );
	}

	/* ------------------------------ Admin ------------------------------ */

	public static function admin_menu() {
		add_submenu_page( 'aiww', 'AI cross-check', 'Cross-check', 'manage_options', 'aiww-crosscheck', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$t     = self::table();
		$s     = AIWW_Settings::all();
		$day   = AIWW_OpenRouter::spend( gmdate( 'Y-m-d 00:00:00' ), 'crosscheck' );
		$month = AIWW_OpenRouter::spend( gmdate( 'Y-m-01 00:00:00' ), 'crosscheck' );
		$runs  = (array) get_option( 'aiww_cc_runs', array() );
		$cap   = (float) $s['crosscheck_daily_budget'];
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE contact_ok = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT * FROM $t ORDER BY id DESC LIMIT 200", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo '<div class="wrap"><h1>AI cross-check</h1>';
		if ( isset( $_GET['aiww_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['aiww_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		echo '<p>Report commentary written by one model, checked by two others and finalised, with a code check after every pass. Runs on the workforce analysis in the For employers section.</p>';
		echo '<h2>Today</h2><p style="font-size:1.1em">Spent <strong>US$' . esc_html( number_format( $day, 2 ) ) . '</strong> of US$' . esc_html( number_format( $cap, 2 ) ) . ' · '
			. esc_html( (string) ( $runs[ gmdate( 'Y-m-d' ) ] ?? 0 ) ) . ' runs started · this month US$' . esc_html( number_format( $month, 2 ) )
			. ( $day >= $cap ? ' · <strong style="color:#b32d2e">Cap reached: no more runs today</strong>' : '' ) . '</p>';
		echo '<progress max="' . esc_attr( (string) max( 0.01, $cap ) ) . '" value="' . esc_attr( (string) min( $day, $cap ) ) . '" style="width:320px"></progress>';
		echo '<p class="description">Days run on UTC, like the AI engine\'s budget, so the day resets at 10am Brisbane time. This pot is separate from the AI engine\'s budget. '
			. ( AIWW_OpenRouter::connected() ? 'OpenRouter is connected.' : '<strong>OpenRouter is not connected, so nobody can run a cross-check.</strong>' ) . '</p>';
		if ( $runs ) {
			echo '<p>Runs by day (UTC): ' . esc_html( implode( ' · ', array_map( static function ( $d, $n ) {
				return $d . ': ' . $n;
			}, array_keys( array_slice( $runs, 0, 14, true ) ), array_slice( $runs, 0, 14, true ) ) ) ) . '</p>';
		}

		$stats = (array) get_option( 'aiww_cc_stats', array() );
		if ( $stats ) {
			$sum = array();
			foreach ( $stats as $r ) {
				foreach ( $r as $k => $v ) {
					$sum[ $k ] = ( $sum[ $k ] ?? 0 ) + $v;
				}
			}
			$claims = $sum['published'] + $sum['blocked'];
			echo '<h2>How the checks are performing</h2><p>Last ' . count( $stats ) . ' days with runs: ' . esc_html( (string) $sum['done'] ) . ' finished, ' . esc_html( (string) $sum['failed'] ) . ' stopped early. Of ' . esc_html( (string) $claims ) . ' final claims, ' . esc_html( (string) $sum['blocked'] ) . ' (' . esc_html( $claims ? (string) round( 100 * $sum['blocked'] / $claims ) : '0' ) . '%) were blocked by the code check. The AI checkers raised ' . esc_html( (string) $sum['ai_issues'] ) . ' issues; the code check failed ' . esc_html( (string) $sum['code_fails'] ) . ' claims across all passes and traced ' . esc_html( (string) $sum['numbers'] ) . ' numbers.</p>';
			echo '<p class="description">These count what the checks caught, not how accurate the commentary is: that needs claims checked by a person against the sources. A high blocked rate means the models are writing numbers the report does not contain.</p>';
			echo '<table class="widefat striped" style="max-width:820px"><thead><tr><th>Day (UTC)</th><th>Finished</th><th>Stopped</th><th>Claims published</th><th>Blocked by code</th><th>AI issues raised</th><th>Code failures (all passes)</th></tr></thead><tbody>';
			foreach ( array_slice( $stats, 0, 14, true ) as $d => $r ) {
				echo '<tr><td>' . esc_html( $d ) . '</td><td>' . esc_html( (string) $r['done'] ) . '</td><td>' . esc_html( (string) $r['failed'] ) . '</td><td>' . esc_html( (string) $r['published'] ) . '</td><td>' . esc_html( (string) $r['blocked'] ) . '</td><td>' . esc_html( (string) $r['ai_issues'] ) . '</td><td>' . esc_html( (string) $r['code_fails'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'aiww_cc_settings' );
		echo '<input type="hidden" name="action" value="aiww_cc_settings"><table class="form-table">';
		echo '<tr><th>Who can run it</th><td><select name="cc[crosscheck_access]">';
		foreach ( array( 'everyone' => 'Everyone, after signing up (people with a plan, once the free and paid split is on)', 'members' => 'Admins and people with a plan', 'admins' => 'Admins only (testing)', 'off' => 'Off (hidden)' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['crosscheck_access'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		$num = static function ( $k, $label, $help, $step = '1' ) use ( $s ) {
			echo '<tr><th><label for="cc-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input id="cc-' . esc_attr( $k ) . '" class="small-text" type="number" min="0" step="' . esc_attr( $step ) . '" name="cc[' . esc_attr( $k ) . ']" value="' . esc_attr( (string) $s[ $k ] ) . '"><p class="description">' . esc_html( $help ) . '</p></td></tr>';
		};
		$txt = static function ( $k, $label, $help ) use ( $s ) {
			echo '<tr><th><label for="cc-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input id="cc-' . esc_attr( $k ) . '" class="regular-text" type="text" name="cc[' . esc_attr( $k ) . ']" value="' . esc_attr( (string) $s[ $k ] ) . '"><p class="description">' . esc_html( $help ) . '</p></td></tr>';
		};
		$num( 'crosscheck_daily_budget', 'Daily spend cap (USD)', 'Across everyone. Once reached, no new runs start until the next day.', '0.5' );
		$num( 'crosscheck_runs_per_person', 'Runs per person', 'Per email address. Admins have no limit.' );
		$num( 'crosscheck_per_day', 'Runs per connection a day', 'A backstop against made-up email addresses: runs from one IP address a day (only a salted hash is kept, for a day).' );
		$txt( 'crosscheck_contact_name', 'Contact name', 'Shown in the opt-in: "I am happy for … to contact me".' );
		$txt( 'crosscheck_model_draft', 'Pass 1 and 4 model (Claude)', 'OpenRouter model id. Blank: anthropic/claude-sonnet-5.5.' );
		$txt( 'crosscheck_model_review1', 'Pass 2 model (ChatGPT)', 'Blank: openai/gpt-6.2-sol.' );
		$txt( 'crosscheck_model_review2', 'Pass 3 model (Gemini)', 'Blank: google/gemini-4-neon.' );
		$txt( 'crosscheck_model_final', 'Pass 4 model, if different', 'Blank: the same model as pass 1.' );
		echo '</table>';
		submit_button( 'Save cross-check settings' );
		echo '</form>';

		echo '<h2>Sign-ups</h2><p>' . esc_html( sprintf( '%d people have signed up; %d said you may contact them.', $total, $ok ) ) . ' Only contact people who ticked the box. These details are kept apart from everything else and are never sent to the AI models.</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiww_cc_export' ), 'aiww_cc_export' ) ) . '">Download all sign-ups (CSV)</a></p>';
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>Organisation</th><th>May contact</th><th>Runs</th><th>Signed up (UTC)</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( $r['first_name'] . ' ' . $r['last_name'] ) . '</td><td>' . esc_html( $r['email'] ) . '</td><td>' . esc_html( $r['organisation'] ) . '</td><td>' . ( $r['contact_ok'] ? '<strong>Yes</strong>' : 'No' ) . '</td><td>' . esc_html( $r['runs'] ) . '</td><td>' . esc_html( $r['created_at'] ) . '</td>'
					. '<td><a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiww_cc_delete&id=' . (int) $r['id'] ), 'aiww_cc_delete' ) ) . '" onclick="return confirm(\'Delete this person\\\'s details?\')">Delete</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	private static function admin_guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	private static function admin_back( $msg ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'aiww-crosscheck', 'aiww_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Clean cross-check settings from the admin form. Pure apart from sanitize_text_field. */
	public static function clean_settings( array $in ) {
		$out = array();
		if ( isset( $in['crosscheck_access'] ) ) {
			$out['crosscheck_access'] = in_array( $in['crosscheck_access'], array( 'off', 'admins', 'members', 'everyone' ), true ) ? $in['crosscheck_access'] : 'everyone';
		}
		foreach ( array( 'crosscheck_daily_budget' => 'float', 'crosscheck_runs_per_person' => 'int', 'crosscheck_per_day' => 'int' ) as $k => $type ) {
			if ( isset( $in[ $k ] ) && is_numeric( $in[ $k ] ) ) {
				$out[ $k ] = 'int' === $type ? max( 1, (int) $in[ $k ] ) : max( 0.0, round( (float) $in[ $k ], 2 ) );
			}
		}
		foreach ( array( 'crosscheck_model_draft', 'crosscheck_model_review1', 'crosscheck_model_review2', 'crosscheck_model_final' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$v         = trim( sanitize_text_field( (string) $in[ $k ] ) );
				$out[ $k ] = preg_match( '#^[a-z0-9._-]+/[a-z0-9._:-]+$#i', $v ) ? $v : '';
			}
		}
		if ( isset( $in['crosscheck_contact_name'] ) ) {
			$out['crosscheck_contact_name'] = mb_substr( sanitize_text_field( (string) $in['crosscheck_contact_name'] ), 0, 80 );
		}
		return $out;
	}

	public static function do_settings() {
		self::admin_guard( 'aiww_cc_settings' );
		AIWW_Settings::update( self::clean_settings( (array) wp_unslash( $_POST['cc'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		self::admin_back( 'Cross-check settings saved.' );
	}

	public static function do_delete() {
		self::admin_guard( 'aiww_cc_delete' );
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) ( $_GET['id'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		self::admin_back( 'Sign-up deleted.' );
	}

	public static function do_export() {
		self::admin_guard( 'aiww_cc_export' );
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT first_name, last_name, email, organisation, contact_ok, runs, created_at, last_run_at FROM $t ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="crosscheck-signups-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$f = fopen( 'php://output', 'w' );
		fwrite( $f, "\xEF\xBB\xBF" );
		fputcsv( $f, array( 'First name', 'Last name', 'Email', 'Organisation', 'May contact', 'Runs', 'Signed up (UTC)', 'Last run (UTC)' ), ',', '"', '\\' );
		foreach ( $rows as $r ) {
			$r['contact_ok'] = $r['contact_ok'] ? 'Yes' : 'No';
			// A cell starting with = + - @ is kept as text in spreadsheets.
			fputcsv( $f, array_map( static function ( $v ) {
				return preg_match( '/^[=+\-@]/', (string) $v ) ? "'" . $v : $v;
			}, $r ), ',', '"', '\\' );
		}
		fclose( $f );
		exit;
	}

	/* ------------------------------ Display ------------------------------ */

	/** A link at the top of the results to the cross-check further down. */
	public static function jump() {
		return '<div class="aiww-cc-jump"><p><strong>' . esc_html__( 'Want this checked by four AIs?', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Claude writes a plain-English reading, ChatGPT and Gemini check it, and Claude finalises it. You watch every step.', 'ai-workwatch' ) . '</p><a class="aiww-btn" href="#aiww-cc">' . esc_html__( 'Go to the cross-check', 'ai-workwatch' ) . '</a></div>';
	}

	/** Sign-up form shown before a visitor's first run. The contact box is never ticked for them. */
	public static function signup_form() {
		$who  = trim( (string) AIWW_Settings::get( 'crosscheck_contact_name' ) );
		$who  = '' !== $who ? $who : __( 'the WorkWatch team', 'ai-workwatch' );
		$per  = max( 1, (int) AIWW_Settings::get( 'crosscheck_runs_per_person' ) );
		$pp   = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		$f    = static function ( $name, $label, $type, $auto ) {
			return '<label class="aiww-cc-field"><span>' . esc_html( $label ) . '</span><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" autocomplete="' . esc_attr( $auto ) . '" required maxlength="' . ( 'email' === $type ? 191 : 100 ) . '" class="aiww-search"></label>';
		};
		$h  = '<form class="aiww-cc-signup" novalidate><h4>' . esc_html( sprintf( _n( 'Sign up for your free cross-check (%d run)', 'Sign up for your free cross-check (%d runs)', $per, 'ai-workwatch' ), $per ) ) . '</h4><div class="aiww-cc-fields">';
		$h .= $f( 'first_name', __( 'First name', 'ai-workwatch' ), 'text', 'given-name' );
		$h .= $f( 'last_name', __( 'Last name', 'ai-workwatch' ), 'text', 'family-name' );
		$h .= $f( 'email', __( 'Work email', 'ai-workwatch' ), 'email', 'email' );
		$h .= $f( 'organisation', __( 'Organisation', 'ai-workwatch' ), 'text', 'organization' );
		$h .= '</div><label class="aiww-cc-optin"><input type="checkbox" name="contact_ok" value="1"> ' . esc_html( sprintf( __( 'I am happy for %s to contact me about WorkWatch Pro. (Optional. Leave it unticked and we will not contact you.)', 'ai-workwatch' ), $who ) ) . '</label>';
		$h .= '<p class="aiww-note aiww-cc-privacy"><strong>' . esc_html__( 'Privacy:', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'We collect your name, email and organisation to give you your free cross-check and to stop it being used more than allowed, and, only if you tick the box, so we can contact you. They are stored on this website, kept apart from the workforce figures (which are not stored at all), never sent to the AI models, and not sold or shared. You can ask us at any time to see, correct or delete them.', 'ai-workwatch' )
			. ( $pp ? ' <a href="' . esc_url( $pp ) . '">' . esc_html__( 'Privacy policy', 'ai-workwatch' ) . '</a>' : '' ) . '</p>';
		$h .= '<p><button type="submit" class="aiww-btn">' . AIWW_Icons::line( 'exposure' ) . esc_html__( 'Sign up and run the cross-check', 'ai-workwatch' ) . '</button> <span class="aiww-cc-formmsg" role="alert"></span></p></form>';
		return $h;
	}

	/**
	 * The cross-check panel for a report: the four passes and six checks
	 * laid out before anything runs, a start button, and the facts packet
	 * (signed) for the page script. $facts from facts_from_workforce().
	 *
	 * With $example (a finished run from AIWW_Examples) the page script shows
	 * that result in full instead: no sign-up, no run and no model call.
	 */
	public static function panel( array $facts, $kind = 'workforce', $example = null ) {
		if ( ! class_exists( 'AIWW_OpenRouter' ) || 'off' === AIWW_Settings::get( 'crosscheck_access' ) ) {
			return '';
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'aiww-crosscheck', AIWW_URL . 'assets/aiww-crosscheck.js', array(), AIWW_VERSION, true );
		}
		$json   = wp_json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$why    = null === $example ? self::unavailable() : '';
		$stages = self::stages();
		$dims   = self::dimensions();
		$meta   = array(
			'stages' => array_map( static function ( $s ) {
				return array( 'n' => $s['n'], 'title' => $s['title'], 'does' => $s['does'], 'model' => $s['model'], 'vendor' => self::vendor( $s['model'] ), 'checks' => $s['checks'] );
			}, $stages ),
			'dims'   => $dims,
			'note'   => self::consensus_note(),
			'caveat' => self::caveat(),
			'report' => ( function_exists( 'esc_url_raw' ) ? esc_url_raw( (string) AIWW_Settings::get( 'employer_contact_url' ) ) : '' ),
		);
		if ( null !== $example ) {
			$h  = '<section class="aiww-panel aiww-cc is-example" id="aiww-cc" data-facts="' . esc_attr( $json ) . '" data-meta="' . esc_attr( wp_json_encode( $meta ) ) . '" data-example="' . esc_attr( wp_json_encode( self::public_run( $example ) ) ) . '">';
			$h .= '<div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'research' ) . esc_html__( 'AI-written commentary, cross-checked', 'ai-workwatch' ) . '</h3></div>';
			$h .= '<div class="aiww-ex-label" role="note"><strong>' . esc_html__( 'Illustrative example.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'This shows the full result of a cross-check, laid out as you would get it. It is not a saved run: the wording of all four passes was written for this example with Claude, and ChatGPT and Gemini took no part. The report figures and the code check of every number are real.', 'ai-workwatch' ) . '</div>';
			$h .= self::pipe( $stages, $dims ) . '<div class="aiww-cc-live"></div><noscript><p class="aiww-note">' . esc_html__( 'The cross-check needs JavaScript.', 'ai-workwatch' ) . '</p></noscript>';
			return $h . '</section>';
		}
		$h  = '<section class="aiww-panel aiww-cc" id="aiww-cc" data-admin="' . ( current_user_can( 'manage_options' ) ? '1' : '0' ) . '" data-facts="' . esc_attr( $json ) . '" data-sig="' . esc_attr( self::sign( $json ) ) . '" data-meta="' . esc_attr( wp_json_encode( $meta ) ) . '"'
			. ' data-api="' . esc_url( function_exists( 'rest_url' ) ? rest_url( 'aiww/v1/crosscheck/' ) : '/wp-json/aiww/v1/crosscheck/' ) . '" data-nonce="' . esc_attr( function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '' ) . '">';
		$h .= '<div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'research' ) . esc_html__( 'AI-written commentary, cross-checked', 'ai-workwatch' ) . '</h3></div>';
		$h .= 'roles' === $kind ? '<p>' . esc_html__( 'Every figure on the role cards above is computed in code. This adds a plain-English reading of these roles, written by one AI and checked by two others, then finalised, with code checking every number after each pass. You can watch each pass as it works and see exactly what it checked and what it changed.', 'ai-workwatch' ) . '</p>' : '';
		$h .= 'roles' === $kind ? '' : '<p>' . esc_html__( 'Every figure above is computed in code. This adds a plain-English commentary, written by one AI and checked by two others, then finalised, with code checking every number after each pass. You can watch each pass as it works and see exactly what it checked and what it changed.', 'ai-workwatch' ) . '</p>';
		$cv = self::caveat();
		$at = strpos( $cv, '. ' );
		$h .= ( class_exists( 'AIWW_Planner' ) && method_exists( 'AIWW_Planner', 'caveat' ) ) ? AIWW_Planner::caveat() : '<p class="aiww-cc-caveat"><strong>' . esc_html( false !== $at ? substr( $cv, 0, $at + 1 ) : $cv ) . '</strong>' . esc_html( false !== $at ? substr( $cv, $at + 1 ) : '' ) . '</p>';
		$h .= '<p class="aiww-cc-consensus">' . esc_html( self::consensus_note() ) . '</p>';
		$h .= self::pipe( $stages, $dims );
		$h .= '<div class="aiww-cc-live" aria-live="polite"></div>';
		if ( '' !== $why ) {
			$h .= '<p class="aiww-note">' . esc_html( $why ) . '</p>';
			if ( AIWW_OpenRouter::connected() && ! self::allowed() && 'members' === self::mode() ) {
				$h .= AIWW_Employer::offer_links( AIWW_Examples::url( (string) array_key_first( AIWW_Examples::orgs() ) ) . '#aiww-cc' );
			}
		} else {
			$h .= self::unmetered() ? '' : self::signup_form();
			$h .= '<p class="aiww-cc-gowrap"' . ( self::unmetered() ? '' : ' hidden' ) . '><button type="button" class="aiww-btn aiww-cc-go">' . AIWW_Icons::line( 'exposure' ) . esc_html__( 'Run the cross-check', 'ai-workwatch' ) . '</button> <span class="aiww-cc-hello"></span></p>';
			$h .= '<noscript><p class="aiww-note">' . esc_html__( 'The cross-check needs JavaScript.', 'ai-workwatch' ) . '</p></noscript>';
		}
		$sent = 'roles' === $kind
			? __( 'Only when you press the button, the official ANZSCO names and JSA figures of the matched occupations and the research summaries go to Anthropic, OpenAI and Google through OpenRouter. The job titles you typed are never sent. The run is kept for an hour so this page can follow it, then discarded. Agreement between models is not proof: the figures on the role cards, not the commentary, are the record.', 'ai-workwatch' )
			: '';
		$h .= '<p class="aiww-note"><strong>' . esc_html__( 'What is sent:', 'ai-workwatch' ) . '</strong> ' . ( '' !== $sent ? esc_html( $sent ) : esc_html__( 'Only when you press the button, the summary figures above, the official ANZSCO names of your largest occupations and the research summaries go to Anthropic, OpenAI and Google through OpenRouter. Your own role titles, team names and anything else you entered are never sent. The run is kept for an hour so this page can follow it, then discarded. Agreement between models is not proof: the figures in the report, not the commentary, are the record.', 'ai-workwatch' ) ) . '</p>';
		return $h . '</section>';
	}

	/** The four passes, and what each one checks. */
	private static function pipe( array $stages, array $dims ) {
		$h = '<ol class="aiww-cc-pipe">';
		foreach ( $stages as $k => $s ) {
			$v  = self::vendor( $s['model'] );
			$h .= '<li class="aiww-cc-stage" data-stage="' . esc_attr( $k ) . '" data-status="waiting"><span class="aiww-cc-node aiww-cc-v-' . esc_attr( strtolower( $v ) ) . '">' . esc_html( (string) $s['n'] ) . '</span>'
				. '<span class="aiww-cc-who"><strong>' . esc_html( $v ) . '</strong> · ' . esc_html( $s['title'] ) . '</span>'
				. '<span class="aiww-cc-does">' . esc_html( $s['does'] ) . '</span>'
				. '<span class="aiww-cc-model">' . esc_html( $s['model'] ) . '</span>'
				. '<span class="aiww-cc-state">' . esc_html__( 'Waiting', 'ai-workwatch' ) . '</span></li>';
		}
		$h .= '</ol>';
		$h .= '<details class="aiww-cc-what"><summary>' . esc_html__( 'What every pass checks', 'ai-workwatch' ) . '</summary><dl>';
		foreach ( $dims as $d ) {
			$h .= '<dt>' . esc_html( $d['label'] ) . '</dt><dd>' . esc_html( $d['text'] ) . '</dd>';
		}
		$h .= '<dt>' . esc_html__( 'Code check after every pass', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'Code, not an AI, checks every number against the report figures the claim cites, rejects citations to figures that do not exist, and flags wording that predicts job losses. Claims that still fail after the final pass are blocked and shown to you as blocked.', 'ai-workwatch' ) . '</dd></dl></details>';
		return $h;
	}
}
