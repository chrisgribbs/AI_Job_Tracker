<?php
/**
 * Matches an employer's job title to an ANZSCO unit group, or says that it
 * can't and offers choices. A wrong match brings the wrong tasks and pay with
 * it, so a title is matched only when it is:
 *
 *  1. a known title, as typed or without seniority and contract words;
 *  2. the same words as a known title in another order ("Manager, payroll");
 *  3. a known title followed by a detail ("Payroll officer - Brisbane"); or
 *  4. a more specific form of a kind of job that nearly always sits in one
 *     occupation ("hospital receptionist").
 *
 * Sharing a word such as "manager" or "officer" is never enough. A title used
 * for several occupations ("case manager") is matched to none: the choices are
 * shown and the person picks.
 *
 * Known titles come from data/official-titles.json (the ABS's own indexes,
 * built by analysis/job_titles.py) and data/role-titles.json (ours, which wins).
 *
 * The planner matches in the browser, so
 * assets/aiww-titles.js follows this file rule for rule; tests/titles.php
 * checks that both give the same answers.
 *
 * @package AI_WorkWatch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Titles {

	/** Words about seniority, contract or place that don't change the occupation. */
	const QUALIFIERS = array( 'senior', 'snr', 'sr', 'junior', 'jnr', 'jr', 'graduate', 'grad', 'trainee', 'cadet', 'lead', 'leading', 'associate', 'principal', 'deputy', 'casual', 'part', 'time', 'full', 'temporary', 'temp', 'contract', 'contractor', 'fixed', 'term', 'acting', 'interim', 'level', 'i', 'ii', 'iii', 'iv', 'v', '1', '2', '3', '4', '5', 'a', 'b', 'c', 'apac', 'anz', 'australia', 'national', 'state', 'regional', 'remote', 'hybrid', 'ft', 'pt', 'fte' );

	/** Words left out when the words of two titles are compared. */
	const SMALL = array( 'and', 'or', 'of', 'the', 'in', 'to', 'for', 'at', 'with', 'nec', 'other' );

	/**
	 * Rule 4: this many known titles must end the same way (fewer when the
	 * ending is itself a known title of two words or more), and this share of
	 * them sit in one occupation. Chosen by taking each known title out in turn
	 * and matching it with the rest: 93% of the matches this rule then made
	 * were right.
	 */
	const MIN_TITLES = 5;
	const MIN_LONG   = 2;
	const MIN_SHARE  = 0.9;

	/** Most choices offered. */
	const CHOICES = 5;

	/** A word in more known titles than this ("manager", "worker") brings up no suggestions by itself. */
	const COMMON = 40;

	/** Words about a level, not a kind of work: they bring up suggestions only when nothing else in the title does. */
	const LEVELS = array( 'team', 'leader', 'head', 'manager', 'supervisor', 'officer', 'assistant', 'coordinator', 'administrator', 'advisor', 'adviser', 'specialist', 'support', 'consultant', 'director', 'clerk', 'worker' );

	private $known = array();
	private $order = array();
	private $ends  = array();
	private $words = array();
	private $names = array();
	private $lines = array();
	private $total = 0;

	/**
	 * $titles: title => code, list of codes, or '' where JSA has no score.
	 * $occ: code => occupation name. Codes outside $occ are ignored.
	 */
	public function __construct( array $titles, array $occ ) {
		foreach ( $titles as $t => $c ) {
			$t    = (string) $t;
			$list = array_values( array_filter( array_map( 'strval', (array) $c ), static function ( $x ) use ( $occ ) {
				return isset( $occ[ $x ] );
			} ) );
			if ( ! $list && '' !== $c ) {
				continue;
			}
			$this->known[ $t ] = $list;
			$k = self::key( $t );
			$this->order[ $k ] = isset( $this->order[ $k ] ) ? array_values( array_unique( array_merge( $this->order[ $k ], $list ) ) ) : $list;
			$w = explode( ' ', $t );
			foreach ( array_keys( $w ) as $i ) {
				$end = self::stems( array_slice( $w, $i ) );
				$this->ends[ $end ][''] = ( $this->ends[ $end ][''] ?? 0 ) + 1;
				foreach ( 1 === count( $list ) ? $list : array() as $x ) {
					$this->ends[ $end ][ $x ] = ( $this->ends[ $end ][ $x ] ?? 0 ) + 1;
				}
			}
		}
		foreach ( $occ as $c => $n ) {
			$this->names[ (string) $c ] = self::norm( $n );
		}
		// Every known title and occupation name as words, and where each word is used, for the suggestions.
		foreach ( $this->known as $t => $codes ) {
			$this->line( (string) $t, $codes );
		}
		foreach ( $this->names as $c => $n ) {
			$this->line( $n, array( (string) $c ) );
		}
		$this->total = count( $this->lines );
	}

	private function line( $norm, array $codes ) {
		$w = self::tokens( $norm );
		foreach ( $w as $x ) {
			$this->words[ $x ][] = count( $this->lines );
		}
		$this->lines[] = array( $w, $codes );
	}

	/** How telling a word is: rare words weigh more. */
	private function weight( $w ) {
		return log( $this->total / max( 1, count( $this->words[ $w ] ?? array() ) ) );
	}

	/* ------------------------------ Words ------------------------------ */

	public static function norm( $s ) {
		$s = strtolower( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
		$s = str_replace( array( '&', '+', '/' ), array( ' and ', ' and ', ' ' ), $s );
		$s = preg_replace( '/\([^)]*\)/', ' ', $s );
		$s = preg_replace( '/[^a-z0-9 ]+/', ' ', $s );
		return trim( preg_replace( '/\s+/', ' ', $s ) );
	}

	/** The title without seniority, contract and location words. */
	public static function core( $norm ) {
		$w = array_values( array_diff( explode( ' ', $norm ), self::QUALIFIERS ) );
		return $w ? implode( ' ', $w ) : $norm;
	}

	private static function stem( $w ) {
		if ( strlen( $w ) > 4 && substr( $w, -3 ) === 'ies' ) {
			return substr( $w, 0, -3 ) . 'y';
		}
		if ( strlen( $w ) > 3 && substr( $w, -1 ) === 's' && substr( $w, -2 ) !== 'ss' ) {
			return substr( $w, 0, -1 );
		}
		return $w;
	}

	private static function stems( array $words ) {
		return implode( ' ', array_map( array( __CLASS__, 'stem' ), $words ) );
	}

	private static function tokens( $norm ) {
		$out = array();
		foreach ( explode( ' ', $norm ) as $w ) {
			if ( '' !== $w && ! in_array( $w, self::SMALL, true ) ) {
				$out[ self::stem( $w ) ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** The title's words in a fixed order. */
	private static function key( $norm ) {
		$t = self::tokens( $norm );
		sort( $t, SORT_STRING );
		return implode( ' ', $t );
	}

	/* ----------------------------- Matching ---------------------------- */

	/** The codes of a known title: null when it isn't known, empty when JSA has no score for it. */
	private function find( $s ) {
		$n = self::norm( $s );
		$c = self::core( $n );
		foreach ( array( self::norm( str_replace( array( '(', ')' ), ' ', (string) $s ) ), $n, $c, self::stems( explode( ' ', $c ) ) ) as $t ) {
			if ( isset( $this->known[ $t ] ) ) {
				return array( $this->known[ $t ], 'exact' );
			}
		}
		foreach ( array( $n, $c ) as $t ) {
			$k = self::key( $t );
			if ( '' !== $k && isset( $this->order[ $k ] ) ) {
				return array( $this->order[ $k ], 'likely' );
			}
		}
		return null;
	}

	/**
	 * array( code, how, confidence, alternatives ). code is '' when nothing is
	 * certain enough; how is then 'several' (used for several occupations),
	 * 'unscored' (an official title JSA has no score for) or ''. alternatives
	 * are array( code ) entries, best first.
	 */
	public function match( $title ) {
		$raw = trim( html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === self::norm( $raw ) ) {
			return self::result( '', '', 'none', array() );
		}
		$hit = $this->find( $raw );
		if ( ! $hit ) {
			// Two jobs in one: "Receptionist / bookkeeper".
			$two = preg_split( '/\s*(?:\/|&|\+|\band\b)\s*/i', preg_replace( '/\([^)]*\)/', ' ', $raw ) );
			if ( 2 === count( $two ) ) {
				$a = $this->find( $two[0] );
				$b = $this->find( $two[1] );
				if ( $a && $b && $a[0] && $b[0] ) {
					$hit = array( array_values( array_unique( array_merge( $a[0], $b[0] ) ) ), 'likely' );
				}
			}
		}
		if ( ! $hit ) {
			// A detail after the title: "Payroll officer - Brisbane", "Manager, payroll".
			$part = preg_split( '/\s+[-\x{2013}\x{2014}|]+\s+|\s*[,;:|\x{2013}\x{2014}]\s*|\s+(?:to|for|at)\s+/iu', preg_replace( '/\([^)]*\)/', ' ', $raw ), 2 );
			if ( $part && 2 === count( $part ) && '' !== self::norm( $part[0] ) ) {
				$hit = $this->find( $part[1] . ' ' . $part[0] );
				$hit = $hit ? $hit : $this->find( $part[0] );
				if ( $hit ) {
					$hit[1] = 'likely';
				}
			}
		}
		if ( $hit ) {
			if ( 1 === count( $hit[0] ) ) {
				return self::result( $hit[0][0], 'title', $hit[1], $this->near( $raw, $hit[0][0], 3 ) );
			}
			return $hit[0] ? self::result( '', 'several', 'none', $hit[0] ) : self::result( '', 'unscored', 'none', $this->near( $raw ) );
		}
		// A more specific form of a known kind of job: the longest ending that known titles share decides.
		$w = explode( ' ', self::core( self::norm( $raw ) ) );
		for ( $i = 1, $n = count( $w ); $i < $n; $i++ ) {
			$rest = array_slice( $w, $i );
			$end  = self::stems( $rest );
			$own  = $this->known[ implode( ' ', $rest ) ] ?? $this->known[ $end ] ?? array();
			if ( count( $own ) > 1 ) {
				return self::result( '', 'several', 'none', array_values( array_unique( array_merge( array_intersect( array_slice( $this->near( $raw ), 0, 1 ), $own ), $own ) ) ) );
			}
			if ( ! isset( $this->ends[ $end ] ) ) {
				continue;
			}
			$by  = $this->ends[ $end ];
			$all = $by[''];
			unset( $by[''] );
			if ( ! $by ) {
				break;
			}
			$top  = max( $by );
			$code = (string) array_search( $top, $by, true );
			if ( $all >= ( count( $own ) && count( $rest ) > 1 ? self::MIN_LONG : self::MIN_TITLES ) && $top / $all >= self::MIN_SHARE ) {
				return self::result( $code, 'kind', 'possible', $this->near( $raw, $code, 3 ) );
			}
			break;
		}
		return self::result( '', '', 'none', $this->near( $raw ) );
	}

	private static function result( $code, $how, $conf, array $alts ) {
		return array( 'code' => (string) $code, 'how' => $how, 'confidence' => $conf, 'alternatives' => array_slice( array_map( 'strval', $alts ), 0, self::CHOICES ) );
	}

	/**
	 * Occupations to offer, best first: those with a known title or a name
	 * sharing the title's words. A rare word ("payroll") counts for more than
	 * a common one ("manager"), and a level word never decides while another
	 * word can.
	 */
	public function near( $title, $skip = '', $limit = self::CHOICES ) {
		$mine = array_flip( self::tokens( self::core( self::norm( $title ) ) ) );
		$sum  = 0.0;
		$rows = array( array(), array(), array() );
		foreach ( $mine as $w => $x ) {
			$sum += $this->weight( (string) $w );
			$in   = $this->words[ $w ] ?? array();
			$lvl  = in_array( (string) $w, self::LEVELS, true );
			if ( count( $in ) <= self::COMMON ) {
				$rows[ $lvl ? 1 : 0 ] += array_flip( $in );
			} elseif ( ! $lvl ) {
				$rows[2] += array_flip( $in );
			}
		}
		// Telling words decide first, then a common kind of work such as "sales", then level words.
		$rows = $rows[0] ?: ( $rows[2] ?: $rows[1] );
		$out = array();
		foreach ( $rows as $i => $x ) {
			$hit = 0.0;
			$its = 0.0;
			foreach ( $this->lines[ $i ][0] as $w ) {
				$v    = $this->weight( $w );
				$its += $v;
				$hit += isset( $mine[ $w ] ) ? $v : 0;
			}
			foreach ( $this->lines[ $i ][1] as $c ) {
				if ( $c !== (string) $skip ) {
					$out[ $c ][] = $hit / ( $sum + $its - $hit );
				}
			}
		}
		$rank = array();
		foreach ( $out as $c => $s ) {
			rsort( $s );
			// The best title counts most; others that also fit add a little.
			$v = $s[0] + 0.2 * ( $s[1] ?? 0 ) + 0.1 * ( $s[2] ?? 0 );
			if ( $v >= 0.2 ) {
				$rank[] = array( (string) $c, round( $v, 6 ) );
			}
		}
		usort( $rank, static function ( $a, $b ) {
			return $b[1] <=> $a[1] ?: strcmp( $a[0], $b[0] );
		} );
		return array_slice( array_column( $rank, 0 ), 0, $limit );
	}
}
