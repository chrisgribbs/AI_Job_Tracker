<?php
/**
 * Employer tools: the "For employers" section of the tracker.
 *
 *  - Quick role check: up to five job titles, each matched to an ANZSCO
 *    occupation and shown with its JSA automation and augmentation
 *    exposure in plain English, what it may mean for hiring and training,
 *    and the rigorous research that covers that kind of work.
 *  - Workforce analysis: an employer pastes or uploads a list of roles
 *    (title, headcount, team) and gets the same reading for the whole
 *    workforce, weighted by headcount, with priorities and a CSV export.
 *
 * Nothing an employer enters is stored: the list is read, analysed and
 * shown in the same request, and only job titles, headcounts, team names
 * and codes are read from it. No AI or outside service is called (except
 * the optional cross-check, AIWW_CrossCheck, when the visitor starts it); every
 * figure comes from the JSA data already on the site and is computed here.
 *
 * Everything is free until Employer access is set to "split" in Settings.
 * ("members", from before v0.35, is ignored, so an update never turns it on.)
 * That turns on the split: every tool stays free on screen, and the planner's
 * full report, its results file and the AI cross-check need an account with an
 * active plan (user meta aiww_employer_until, set on the user's profile page or
 * by a future payment webhook through grant()). access() is the single gate,
 * included() the list people are shown, and the aiww_employer_allowed filter
 * can override the decision.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Employer {

	const QUICK_MAX      = 5;      // Roles in one quick check.
	const ROSTER_MAX     = 2000;   // Rows in one workforce analysis.
	const ROSTER_BYTES   = 524288; // 512 KB of pasted or uploaded text.
	const QUICK_PER_DAY  = 60;     // Per visitor, to stop scraping.
	const ROSTER_PER_DAY = 30;
	const FIX_PER_DAY    = 200;    // Updates after picking occupations; each is the same list again.
	const FIX_MAX        = 100;    // Titles offered at a time in each half of the picker, to stay under PHP's limit on form fields.
	const LEFT_OUT       = '0000'; // In the code column of a list sent back by the picker: none of the occupations fits.
	const META_UNTIL     = 'aiww_employer_until';

	// Thresholds. Exposure bands follow JSA; "fast" skill change and
	// "entry-heavy" are the top quarter of occupations in the JSA data
	// (rate of skill change 5.0 and above; 32% or more of job ads entry level).
	const HIGH           = 0.5;
	const FAST_SKILLS    = 5.0;
	const ENTRY_HEAVY    = 32;

	private static $titles   = null;
	private static $evidence = null;
	private static $occ      = null;

	/* ------------------------------ Data ------------------------------ */

	private static function json( $file ) {
		$path = AIWW_DIR . 'data/' . $file;
		$raw  = is_readable( $path ) ? file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$d    = $raw ? json_decode( $raw, true ) : null;
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Known job titles => ANZSCO code, a list of codes where a title is used for
	 * several occupations, or '' where JSA has no score. The ABS's own titles
	 * (data/official-titles.json) with our additions (data/role-titles.json).
	 */
	public static function titles() {
		if ( null === self::$titles ) {
			$d            = self::json( 'role-titles.json' );
			self::$titles = (array) ( $d['ask'] ?? array() ) + (array) ( $d['titles'] ?? array() ) + (array) ( self::json( 'official-titles.json' )['titles'] ?? array() );
		}
		return self::$titles;
	}

	private static $matcher = null;

	private static function matcher() {
		if ( null === self::$matcher ) {
			self::$matcher = new AIWW_Titles( self::titles(), array_map( static function ( $o ) {
				return $o['name'];
			}, self::occupations() ) );
		}
		return self::$matcher;
	}

	private static $osca = null;

	/** The ABS's OSCA 2024 v1.0 occupations and their links to ANZSCO, from data/osca.json (analysis/osca_codes.py). */
	private static function osca_data() {
		if ( null === self::$osca ) {
			self::$osca = self::json( 'osca.json' );
		}
		return self::$osca;
	}

	/** One six-digit OSCA occupation with its description, or null. */
	public static function osca( $code ) {
		$o = self::osca_data()['occ'][ $code ] ?? null;
		return $o ? array( 'code' => (string) $code, 'title' => $o[0], 'lead' => $o[2], 'tasks' => $o[3] ) : null;
	}

	/** Titles and links only, for the planner page. */
	public static function osca_index() {
		$d = self::osca_data();
		return array(
			'source' => $d['source'] ?? '',
			'occ'    => (object) array_map( static function ( $o ) {
				return array( $o[0], $o[1] );
			}, $d['occ'] ?? array() ),
			'map'    => (object) ( $d['map'] ?? array() ),
		);
	}

	private static $role_skills = null;

	/** Skills and software by occupation, from the US O*NET database (data/role-skills.json, built by analysis/role_skills.py). */
	private static function skills_data() {
		if ( null === self::$role_skills ) {
			self::$role_skills = self::json( 'role-skills.json' );
		}
		return self::$role_skills;
	}

	/** Who made the skills data, for the credit its licence asks for. */
	public static function skills_source() {
		$d = self::skills_data();
		return array( 'source' => $d['source'] ?? '', 'url' => $d['source_url'] ?? '', 'licence' => $d['licence'] ?? '', 'licenceUrl' => $d['licence_url'] ?? '' );
	}

	/**
	 * The skills an occupation leans on. fit 'none' means the occupation mixes jobs
	 * too unlike each other to list. Null for an unknown code.
	 */
	public static function skills_for( $code ) {
		$d = self::skills_data();
		if ( ! isset( self::occupations()[ $code ] ) || ! $d ) {
			return null;
		}
		$o    = $d['occ'][ $code ] ?? array( 'none', array(), array(), array(), array(), 0 );
		$name = static function ( $i ) use ( $d ) {
			return $d['skills'][ $i ];
		};
		return array( 'fit' => $o[0], 'jobs' => $o[1], 'core' => array_map( $name, $o[2] ), 'more' => array_map( $name, $o[3] ), 'soft' => $o[4], 'low' => $o[5] < 2 );
	}

	/** The same list for the quick role check. */
	public static function role_skills_html( $code ) {
		$k = self::skills_for( $code );
		if ( ! $k || 'none' === $k['fit'] ) {
			return '';
		}
		$src  = self::skills_source();
		$list = static function ( $title, $rows ) {
			$h = '<p><strong>' . esc_html( $title ) . '</strong></p><ul class="aiww-emp-list">';
			foreach ( $rows as $r ) {
				$h .= '<li><strong>' . esc_html( $r[0] ) . '.</strong> ' . esc_html( $r[1] ) . '.</li>';
			}
			return $h . '</ul>';
		};
		$h = '<section class="aiww-emp-skills"><h4>' . esc_html__( 'Skills this job leans on', 'ai-workwatch' ) . '</h4>' . $list( __( 'Matter most', 'ai-workwatch' ), $k['core'] );
		if ( $k['more'] ) {
			$h .= $list( __( 'Matter more here than in most jobs', 'ai-workwatch' ), $k['more'] );
		}
		if ( $k['low'] ) {
			$h .= '<p>' . esc_html__( 'None of these general skills stands out strongly for this job. Its tasks tell you more.', 'ai-workwatch' ) . '</p>';
		}
		if ( $k['soft'] ) {
			$h .= '<p><strong>' . esc_html__( 'Software often asked for in US job ads:', 'ai-workwatch' ) . '</strong> ' . esc_html( implode( ', ', $k['soft'] ) ) . '.</p>';
		}
		/* translators: 1: US job titles. */
		$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'A starting point from US data, for: %1$s. Check it against your own job.', 'ai-workwatch' ), implode( '; ', $k['jobs'] ) ) . ( 'part' === $k['fit'] ? ' ' . __( 'This is only a loose match.', 'ai-workwatch' ) : '' ) )
			. ' ' . esc_html__( 'Adapted from the', 'ai-workwatch' ) . ' <a href="' . esc_url( $src['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $src['source'] ) . '</a>, <a href="' . esc_url( $src['licenceUrl'] ) . '" target="_blank" rel="noopener">' . esc_html( $src['licence'] ) . '</a>. ' . esc_html__( 'USDOL/ETA has not approved, endorsed or tested our changes.', 'ai-workwatch' ) . '</p>';
		return $h . '</section>';
	}

	/** OSCA occupations an ANZSCO unit group moved to: code => title. */
	public static function osca_for( $anzsco ) {
		$d   = self::osca_data();
		$out = array();
		foreach ( $d['map'][ $anzsco ] ?? array() as $c ) {
			$out[ (string) $c ] = $d['occ'][ $c ][0];
		}
		return $out;
	}

	/** The ANZSCO unit group for an OSCA code, or '' where it draws on more than one. */
	public static function anzsco_for( $osca ) {
		$hit = array_keys( array_filter( self::osca_data()['map'] ?? array(), static function ( $l ) use ( $osca ) {
			return in_array( (string) $osca, $l, true );
		} ) );
		return 1 === count( $hit ) ? (string) $hit[0] : '';
	}

	/** Studies with the occupations they cover, from data/role-evidence.json. */
	public static function evidence() {
		if ( null === self::$evidence ) {
			$d              = self::json( 'role-evidence.json' );
			self::$evidence = (array) ( $d['studies'] ?? array() );
		}
		return self::$evidence;
	}

	/** Measured results a plan's figures are compared with, from the same file (see AIWW_Evidence::benchmarks()). */
	public static function benchmark_data() {
		return (array) ( self::json( 'role-evidence.json' )['benchmarks'] ?? array() );
	}

	/** Test hook: use these instead of the files and the stored option. */
	public static function set_data( $occ = null, $titles = null, $evidence = null ) {
		self::$occ      = $occ;
		self::$titles   = $titles;
		self::$matcher  = null;
		self::$evidence = $evidence;
	}

	/**
	 * JSA occupations keyed by ANZSCO code, with the scores parsed:
	 * auto, aug (0 to 1), their JSA labels, rate of skill change and the
	 * entry-level share of job ads where JSA publishes them.
	 */
	public static function occupations() {
		if ( null !== self::$occ ) {
			return self::$occ;
		}
		$src = get_option( 'aiww_occupations' );
		return self::$occ = self::parse_occupations( (array) ( $src['occupations'] ?? array() ) );
	}

	public static function parse_occupations( array $list ) {
		$out = array();
		foreach ( $list as $o ) {
			$code = (string) ( $o['code'] ?? '' );
			if ( ! preg_match( '/^\d{4}$/', $code ) ) {
				continue;
			}
			$a = self::score( $o['automation_exposure'] ?? '' );
			$g = self::score( $o['augmentation_exposure'] ?? '' );
			if ( null === $a[0] || null === $g[0] ) {
				continue;
			}
			$notes        = (string) ( $o['notes'] ?? '' );
			$out[ $code ] = array(
				'code'      => $code,
				'name'      => (string) ( $o['name'] ?? '' ),
				'group'     => (string) ( $o['group'] ?? '' ),
				'aliases'   => (string) ( is_array( $o['aliases'] ?? null ) ? implode( ', ', $o['aliases'] ) : ( $o['aliases'] ?? '' ) ),
				'auto'      => $a[0],
				'auto_band' => $a[1],
				'aug'       => $g[0],
				'aug_band'  => $g[1],
				'skills'    => preg_match( '/skill change[^:]*:\s*([0-9.]+)/i', $notes, $m ) ? (float) $m[1] : null,
				'entry'     => preg_match( '/entry-level share[^:]*:\s*([0-9.]+)%/i', $notes, $m ) ? (float) $m[1] : null,
			);
		}
		return $out;
	}

	/** "0.62 (Medium)" => [0.62, 'Medium']. The label is derived from JSA's cut-offs when missing. */
	public static function score( $s ) {
		if ( ! preg_match( '/^\s*([0-9]*\.?[0-9]+)\s*(?:\(([^)]+)\))?/', (string) $s, $m ) ) {
			return array( null, '' );
		}
		$v = (float) $m[1];
		return array( $v, ! empty( $m[2] ) ? trim( $m[2] ) : self::band( $v ) );
	}

	public static function band( $v ) {
		return $v >= 0.7 ? 'High' : ( $v >= 0.5 ? 'Medium' : ( $v >= 0.25 ? 'Low' : 'Very low' ) );
	}

	/* ----------------------------- Matching ----------------------------- */

	/**
	 * Matches an employer's job title to an ANZSCO unit group.
	 * Returns code ('' when nothing is certain enough), how it was found, a
	 * confidence (exact, likely, possible, none) and other occupations to
	 * offer. The rules are in AIWW_Titles. A four-digit ANZSCO code, alone or
	 * after the title, always wins.
	 */
	public static function match( $title, $code = '' ) {
		$occ  = self::occupations();
		$raw  = trim( (string) $title );
		$code = trim( (string) $code );
		if ( '' === $code && preg_match( '/(?:^|\D)(\d{4})(?:\D|$)/', $raw, $m ) && isset( $occ[ $m[1] ] ) ) {
			$code = $m[1];
		}
		if ( '' !== $code ) {
			$code = substr( preg_replace( '/\D/', '', $code ), 0, 4 );
			if ( self::LEFT_OUT === $code ) {
				return array( 'code' => '', 'how' => 'left', 'confidence' => 'none', 'alternatives' => array() );
			}
			if ( isset( $occ[ $code ] ) ) {
				return array( 'code' => $code, 'how' => 'code', 'confidence' => 'exact', 'alternatives' => array() );
			}
		}
		$m                 = self::matcher()->match( $raw );
		$m['alternatives'] = array_map( static function ( $c ) {
			return array( 'code' => $c );
		}, $m['alternatives'] );
		return $m;
	}

	/** Why a title has no match, in one sentence. */
	private static function why_not( $how ) {
		if ( 'several' === $how ) {
			return __( 'This title is used for different jobs, so we have not guessed. Pick the one closest to the work.', 'ai-workwatch' );
		}
		return 'unscored' === $how
			? __( 'This is an official job title, but Jobs and Skills Australia has not published AI exposure scores for it.', 'ai-workwatch' )
			: __( 'We could not tell which occupation this is, so we have not guessed. Try a fuller title, or add its four-digit ANZSCO code after it (for example "Platform engineer 2613").', 'ai-workwatch' );
	}

	/* ----------------------------- Reading ----------------------------- */

	/**
	 * How a role's work may change, from its JSA scores:
	 *  redesign – automation exposure 0.5 or more: on average its tasks
	 *             rate as ones AI could do with little human input;
	 *  augment  – lower automation but augmentation 0.5 or more: AI is more
	 *             likely to assist the person than to take tasks over;
	 *  human    – both below 0.5: mostly hands-on or face-to-face work.
	 */
	public static function pattern( array $o ) {
		if ( $o['auto'] >= self::HIGH ) {
			return 'redesign';
		}
		return $o['aug'] >= self::HIGH ? 'augment' : 'human';
	}

	public static function patterns() {
		return array(
			'redesign' => array(
				'label' => __( 'Redesign', 'ai-workwatch' ),
				'short' => __( 'Its tasks rate as more open to automation', 'ai-workwatch' ),
				'text'  => __( 'Jobs and Skills Australia rates this role\'s tasks, on average, as ones generative AI could potentially do with little human input. The rating does not say how much working time that is. The job is likely to change shape: some tasks shrink, review and judgement grow. Plan the redesign before you backfill or restructure.', 'ai-workwatch' ),
			),
			'augment'  => array(
				'label' => __( 'Augment', 'ai-workwatch' ),
				'short' => __( 'AI is more likely to assist than to take over', 'ai-workwatch' ),
				'text'  => __( 'AI is more likely to help people in this role work faster or better than to do the work itself. The value comes from the right tools, training and workflow changes, not from fewer people.', 'ai-workwatch' ),
			),
			'human'    => array(
				'label' => __( 'Human-centred', 'ai-workwatch' ),
				'short' => __( 'Mostly hands-on or face-to-face work', 'ai-workwatch' ),
				'text'  => __( 'Most tasks are physical, relational or done on site, so AI is likely to touch this role mainly through paperwork, scheduling and information rather than the core work.', 'ai-workwatch' ),
			),
		);
	}

	/** The JSA scores in plain words. */
	public static function explain( $kind, $v ) {
		$band = self::band( $v );
		if ( 'auto' === $kind ) {
			$t = array(
				'High'     => __( 'On average, this job\'s tasks rate highly for what AI could potentially do on its own with current technology.', 'ai-workwatch' ),
				'Medium'   => __( 'On average, this job\'s tasks get a middling rating for what AI could do on its own. Many still need a person.', 'ai-workwatch' ),
				'Low'      => __( 'AI could do some tasks on its own, but most of the job still needs a person\'s judgement, contact or physical work.', 'ai-workwatch' ),
				'Very low' => __( 'Very few of this job\'s tasks could be done by AI on its own.', 'ai-workwatch' ),
			);
		} else {
			$t = array(
				'High'     => __( 'On average, this job\'s tasks rate highly for how well AI could help a person do them.', 'ai-workwatch' ),
				'Medium'   => __( 'On average, this job\'s tasks get a middling rating for AI help, such as drafting, searching, summarising or checking.', 'ai-workwatch' ),
				'Low'      => __( 'AI could help with some tasks, mostly paperwork and information, but not the core of the job.', 'ai-workwatch' ),
				'Very low' => __( 'AI offers little help with this job\'s main tasks.', 'ai-workwatch' ),
			);
		}
		return $t[ $band ];
	}

	/** Change in online job ads for each code since the base month, from the trends data. */
	public static function ads() {
		if ( ! class_exists( 'AIWW_Trends' ) ) {
			return null;
		}
		$l = AIWW_Trends::overview_lines();
		return ! empty( $l['ads']['change'] ) ? $l['ads'] : null;
	}

	/**
	 * What a role's scores suggest for workforce planning. Each point says
	 * what it rests on; none is a prediction of job losses.
	 */
	public static function implications( array $o, $ads = null ) {
		$p   = self::pattern( $o );
		$out = array();
		if ( 'redesign' === $p ) {
			$out[] = __( 'Map the role\'s tasks and pilot AI on the ones it handles well, measuring time and quality, before changing headcount. Experiments find large gains inside AI\'s capability and worse results outside it.', 'ai-workwatch' );
			$out[] = trim( __( 'When someone leaves, review the role before backfilling it like for like. In US payroll data and online freelance work, hiring for exposed work slowed first.', 'ai-workwatch' ) . ' ' . AIWW_Evidence::line( 'H4' ) );
			$out[] = __( 'Plan reskilling and redeployment paths for people whose task mix shrinks, towards review, client and judgement work.', 'ai-workwatch' );
		} elseif ( 'augment' === $p ) {
			$out[] = __( 'Budget for tools and training rather than fewer people: in trials, assisted workers did more and better work, and less experienced staff often gained most.', 'ai-workwatch' );
			$out[] = __( 'Measure the gains. Averages hide big differences between tasks and people, and some experienced staff were slower with AI in one trial.', 'ai-workwatch' );
			$out[] = __( 'Update role descriptions and hiring criteria to include working well with AI tools.', 'ai-workwatch' );
		} else {
			$out[] = __( 'Little direct change to the core work is likely. Look for gains in rostering, records and reporting that free time for the hands-on work.', 'ai-workwatch' );
			$out[] = __( 'Demand for this work depends more on the economy and your business than on AI.', 'ai-workwatch' );
		}
		if ( null !== $o['entry'] && $o['entry'] >= self::ENTRY_HEAVY && $o['auto'] >= self::HIGH ) {
			/* translators: %s: share of job ads that are entry level */
			$out[] = trim( sprintf( __( 'Protect your junior pipeline: %s of job ads for this occupation are entry level, and US payroll data suggests early-career hiring in exposed jobs fell first. Keep a way in for new starters so you still have experienced people later.', 'ai-workwatch' ), round( $o['entry'] ) . '%' ) . ' ' . AIWW_Evidence::line( 'H2' ) );
		}
		if ( null !== $o['skills'] && $o['skills'] >= self::FAST_SKILLS ) {
			/* translators: %s: JSA rate of skill change */
			$out[] = sprintf( __( 'Make training a priority: the skills asked for in this occupation changed faster than in three-quarters of occupations from 2012 to 2024 (JSA rate %s).', 'ai-workwatch' ), number_format( $o['skills'], 1 ) );
		}
		if ( $ads && isset( $ads['change'][ $o['code'] ] ) ) {
			$c = (float) $ads['change'][ $o['code'] ];
			if ( abs( $c ) >= 0.05 ) {
				/* translators: 1: percentage change, 2: start month, 3: latest month */
				$out[] = sprintf( __( 'Online job ads for this occupation changed by %1$s from %2$s to %3$s, which reflects the whole economy, not only AI. Use it to judge how easy hiring will be.', 'ai-workwatch' ), sprintf( '%+d%%', round( 100 * $c ) ), self::period( $ads['base'] ), self::period( $ads['latest'] ) );
			}
		}
		return $out;
	}

	/** What the tools' suggestions are and are not. The one source for the tools, the report and the exports. */
	public static function general_notice() {
		// Only true while everything is free: the paid split drops these words.
		$free = self::split() ? '' : __( 'Provided free, for general interest and education.', 'ai-workwatch' ) . ' ';
		return array(
			'title' => __( 'General information, not individual advice.', 'ai-workwatch' ),
			'text'  => $free . __( 'Suggestions, including where to focus, come from a standard calculation on the figures entered, published averages and stated assumptions. They do not take all of your circumstances into account and are not legal, financial, tax, employment or other professional advice. Check them, and get your own advice, before you act on them. What you decide to do is your responsibility. As far as the law allows, we accept no liability for loss from relying on this information. Nothing here excludes, restricts or changes any right or remedy you have under the Australian Consumer Law, or any other law, that cannot be excluded.', 'ai-workwatch' ),
			'short' => __( 'General information, not individual advice.', 'ai-workwatch' ) . ' ' . $free . __( 'As far as the law allows, we accept no liability for loss from relying on it. Your rights under the Australian Consumer Law are not affected.', 'ai-workwatch' ),
		);
	}

	/** Workplace-law and general-information notices shown wherever the tools suggest changes to roles. */
	public static function fair_work() {
		return '<p class="aiww-emp-legal"><strong>' . esc_html__( 'Fair Work obligations apply.', 'ai-workwatch' ) . '</strong> '
			. esc_html__( 'Any change to staff roles, duties, hours or headcount is subject to the Fair Work Act 2009, modern awards and enterprise agreements, including the duty to consult employees about major workplace change, and to work health and safety law. This tool is general information for planning, not legal or employment advice. Get your own Fair Work or employment-law advice before making changes.', 'ai-workwatch' ) . '</p>'
			. '<p class="aiww-emp-legal"><strong>' . esc_html( self::general_notice()['title'] ) . '</strong> ' . esc_html( self::general_notice()['text'] ) . '</p>';
	}

	private static function period( $p ) {
		return class_exists( 'AIWW_Public' ) ? AIWW_Public::period( $p ) : (string) $p;
	}

	/** Studies about this occupation first, then economy-wide ones. Strongest evidence first within each. */
	public static function studies_for( $code ) {
		$own  = array();
		$wide = array();
		foreach ( self::evidence() as $s ) {
			foreach ( (array) ( $s['applies'] ?? array() ) as $p ) {
				if ( '*' === $p ) {
					$wide[] = $s;
					break;
				}
				if ( '' !== $p && 0 === strpos( (string) $code, (string) $p ) ) {
					$own[] = $s;
					break;
				}
			}
		}
		$rank = static function ( $a, $b ) {
			$r = array( 'peer_reviewed' => 0, 'report' => 1, 'working_paper' => 2 );
			return ( $r[ $a['evidence'] ] ?? 3 ) <=> ( $r[ $b['evidence'] ] ?? 3 ) ?: strcmp( (string) $b['year'], (string) $a['year'] );
		};
		usort( $own, $rank );
		usort( $wide, $rank );
		return array( 'role' => $own, 'wide' => $wide );
	}

	/* --------------------------- Workforce list --------------------------- */

	/**
	 * Reads a pasted or uploaded list of roles. A header row is optional;
	 * recognised columns are role/title/position, headcount/count/fte/staff,
	 * team/department/unit and code/anzsco. Every other column (names,
	 * emails, salaries) is dropped without being read further. Without a
	 * header the columns are role, headcount, team. Rows with the same
	 * role, team and code are added together.
	 */
	public static function parse_roster( $text ) {
		$text = (string) $text;
		$out  = array( 'rows' => array(), 'skipped' => 0, 'ignored' => array(), 'truncated' => false );
		if ( strlen( $text ) > self::ROSTER_BYTES ) {
			$text             = substr( $text, 0, self::ROSTER_BYTES );
			$out['truncated'] = true;
		}
		$text  = preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$lines = array_values( array_filter( $lines, static function ( $l ) {
			return '' !== trim( $l );
		} ) );
		if ( ! $lines ) {
			return $out;
		}
		$delim = substr_count( $lines[0], "\t" ) > 0 ? "\t" : ( substr_count( $lines[0], ';' ) > substr_count( $lines[0], ',' ) ? ';' : ',' );
		$cols  = array( 'role' => 0, 'count' => 1, 'team' => 2, 'code' => -1, 'osca' => -1 );
		$first = array_map( 'trim', str_getcsv( $lines[0], $delim, '"', '\\' ) );
		$found = array();
		$keys  = array(
			'role'  => '/^(job ?title|title|role|role ?title|position|position ?title|occupation|job)$/',
			'count' => '/^(headcount|head ?count|count|number|no\.?|fte|staff|employees|people|qty|quantity|n)$/',
			'team'  => '/^(team|department|dept|unit|business ?unit|division|function|group|area|location|site)$/',
			'code'  => '/^(code|anzsco|anzsco ?code|occupation ?code)$/',
			'osca'  => '/^(osca|osca ?code)$/',
		);
		// Payroll files hold both "Title" (Mr, Ms) and "JobTitle": a fuller heading wins over a bare "title".
		if ( preg_grep( '/^(job ?title|role ?title|position ?title)$/i', $first ) ) {
			$keys['role'] = '/^(job ?title|role ?title|position ?title)$/';
		}
		foreach ( $first as $i => $h ) {
			$h = strtolower( trim( $h ) );
			foreach ( $keys as $k => $re ) {
				if ( ! isset( $found[ $k ] ) && preg_match( $re, $h ) ) {
					$found[ $k ] = $i;
					continue 2;
				}
			}
			if ( '' !== $h ) {
				$out['ignored'][] = $h;
			}
		}
		if ( isset( $found['role'] ) ) {
			$cols = array( 'role' => $found['role'], 'count' => $found['count'] ?? -1, 'team' => $found['team'] ?? -1, 'code' => $found['code'] ?? -1, 'osca' => $found['osca'] ?? -1 );
			array_shift( $lines );
		} else {
			$out['ignored'] = array();
		}
		$agg = array();
		foreach ( $lines as $line ) {
			$c    = array_map( 'trim', str_getcsv( $line, $delim, '"', '\\' ) );
			$role = sanitize_text_field( $c[ $cols['role'] ] ?? '' );
			if ( '' === $role || strlen( $role ) > 150 ) {
				$out['skipped']++;
				continue;
			}
			$n = $cols['count'] >= 0 ? str_replace( ',', '', (string) ( $c[ $cols['count'] ] ?? '' ) ) : '';
			$n = is_numeric( $n ) ? (float) $n : 1.0;
			if ( $n <= 0 ) {
				$out['skipped']++;
				continue;
			}
			$team = $cols['team'] >= 0 ? sanitize_text_field( $c[ $cols['team'] ] ?? '' ) : '';
			$code = $cols['code'] >= 0 ? preg_replace( '/\D/', '', (string) ( $c[ $cols['code'] ] ?? '' ) ) : '';
			if ( '' === $code && $cols['osca'] >= 0 ) {
				$code = self::anzsco_for( preg_replace( '/\D/', '', (string) ( $c[ $cols['osca'] ] ?? '' ) ) );
			}
			$key  = strtolower( $role ) . '|' . strtolower( $team ) . '|' . $code;
			if ( ! isset( $agg[ $key ] ) ) {
				if ( count( $agg ) >= self::ROSTER_MAX ) {
					$out['truncated'] = true;
					break;
				}
				$agg[ $key ] = array( 'role' => $role, 'team' => $team, 'code' => substr( $code, 0, 4 ), 'count' => 0.0 );
			}
			$agg[ $key ]['count'] += min( $n, 1000000 );
		}
		$out['rows'] = array_values( $agg );
		return $out;
	}

	/**
	 * The workforce reading. Every average is weighted by headcount and
	 * covers matched roles only; unmatched roles are listed, not guessed.
	 */
	public static function analyse( array $rows, $ads = null ) {
		$occ     = self::occupations();
		$cache   = array();
		$res     = array();
		$teams   = array();
		$pat     = array( 'redesign' => 0.0, 'augment' => 0.0, 'human' => 0.0 );
		$tot     = 0.0;
		$matched = 0.0;
		$sa      = 0.0;
		$sg      = 0.0;
		$unmatch = array();
		foreach ( $rows as $r ) {
			$k = strtolower( $r['role'] ) . '|' . $r['code'];
			if ( ! isset( $cache[ $k ] ) ) {
				$cache[ $k ] = self::match( $r['role'], $r['code'] );
			}
			$m    = $cache[ $k ];
			$n    = (float) $r['count'];
			$tot += $n;
			$team = '' !== $r['team'] ? $r['team'] : __( '(no team given)', 'ai-workwatch' );
			if ( ! isset( $teams[ $team ] ) ) {
				$teams[ $team ] = array( 'team' => $team, 'headcount' => 0.0, 'matched' => 0.0, 'sa' => 0.0, 'sg' => 0.0, 'redesign' => 0.0 );
			}
			$teams[ $team ]['headcount'] += $n;
			if ( '' === $m['code'] ) {
				$unmatch[] = array( 'role' => $r['role'], 'team' => $r['team'], 'count' => $n, 'suggest' => $m['alternatives'], 'how' => $m['how'] );
				continue;
			}
			$o        = $occ[ $m['code'] ];
			$p        = self::pattern( $o );
			$matched += $n;
			$sa      += $n * $o['auto'];
			$sg      += $n * $o['aug'];
			$pat[ $p ] += $n;
			$teams[ $team ]['matched']  += $n;
			$teams[ $team ]['sa']       += $n * $o['auto'];
			$teams[ $team ]['sg']       += $n * $o['aug'];
			$teams[ $team ]['redesign'] += 'redesign' === $p ? $n : 0;
			$res[] = array(
				'role'       => $r['role'],
				'team'       => $r['team'],
				'count'      => $n,
				'code'       => $m['code'],
				'confidence' => $m['confidence'],
				'how'        => $m['how'],
				'alts'       => $m['alternatives'],
				'pattern'    => $p,
				'junior'     => null !== $o['entry'] && $o['entry'] >= self::ENTRY_HEAVY && $o['auto'] >= self::HIGH,
				'fast'       => null !== $o['skills'] && $o['skills'] >= self::FAST_SKILLS,
				'ads'        => $ads['change'][ $m['code'] ] ?? null,
			);
		}
		usort( $res, static function ( $a, $b ) use ( $occ ) {
			return $b['count'] * $occ[ $b['code'] ]['auto'] <=> $a['count'] * $occ[ $a['code'] ]['auto'] ?: strcmp( $a['role'], $b['role'] );
		} );
		foreach ( $teams as &$t ) {
			$t['auto']     = $t['matched'] ? $t['sa'] / $t['matched'] : null;
			$t['aug']      = $t['matched'] ? $t['sg'] / $t['matched'] : null;
			$t['redesign'] = $t['matched'] ? $t['redesign'] / $t['matched'] : null;
		}
		unset( $t );
		uasort( $teams, static function ( $a, $b ) {
			return $b['headcount'] <=> $a['headcount'];
		} );
		// Occupations in the workforce, by headcount, for the detail and the evidence list.
		$by = array();
		foreach ( $res as $r ) {
			$by[ $r['code'] ] = ( $by[ $r['code'] ] ?? 0 ) + $r['count'];
		}
		arsort( $by );
		$pick = static function ( $f ) use ( $res ) {
			return array_values( array_filter( $res, $f ) );
		};
		// Sensitivity: the share in Redesign roles if the cut-off were 0.45 or 0.55 instead of 0.5.
		$range = array( 0.0, 0.0 );
		foreach ( $res as $r ) {
			$v         = $occ[ $r['code'] ]['auto'];
			$range[0] += $v >= 0.55 ? $r['count'] : 0;
			$range[1] += $v >= 0.45 ? $r['count'] : 0;
		}
		$cool = $pick( static function ( $r ) {
			return null !== $r['ads'] && $r['ads'] <= -0.1;
		} );
		usort( $cool, static function ( $a, $b ) {
			return $a['ads'] <=> $b['ads'];
		} );
		$steady = $pick( static function ( $r ) {
			return 'human' === $r['pattern'];
		} );
		usort( $steady, static function ( $a, $b ) {
			return $b['count'] <=> $a['count'];
		} );
		return array(
			'headcount'  => $tot,
			'matched'    => $matched,
			'roles'      => count( $rows ),
			'auto'       => $matched ? $sa / $matched : null,
			'aug'        => $matched ? $sg / $matched : null,
			'patterns'   => $pat,
			'rows'       => $res,
			'teams'      => array_values( $teams ),
			'unmatched'  => $unmatch,
			'occupations'=> $by,
			'redesign'   => array_slice( $pick( static function ( $r ) {
				return 'redesign' === $r['pattern'];
			} ), 0, 8 ),
			'junior'     => array_slice( $pick( static function ( $r ) {
				return $r['junior'];
			} ), 0, 8 ),
			'training'   => array_slice( $pick( static function ( $r ) {
				return $r['fast'];
			} ), 0, 8 ),
			'cooling'    => array_slice( $cool, 0, 8 ),
			'resilient'  => array_slice( $steady, 0, 8 ),
			'range'      => $matched ? array( $range[0] / $matched, $range[1] / $matched ) : null,
		);
	}

	/** Studies that cover any occupation in the workforce, each with the headcount it covers. */
	public static function workforce_studies( array $by ) {
		$out = array();
		foreach ( $by as $code => $n ) {
			foreach ( self::studies_for( $code )['role'] as $s ) {
				if ( ! isset( $out[ $s['id'] ] ) ) {
					$out[ $s['id'] ] = array( 'study' => $s, 'headcount' => 0, 'codes' => array() );
				}
				$out[ $s['id'] ]['headcount'] += $n;
				$out[ $s['id'] ]['codes'][]    = $code;
			}
		}
		uasort( $out, static function ( $a, $b ) {
			return $b['headcount'] <=> $a['headcount'];
		} );
		return array_values( $out );
	}

	/** The current OSCA codes this ANZSCO group moved to, for a person to choose from. */
	public static function osca_note( $anzsco ) {
		$list = array();
		foreach ( self::osca_for( $anzsco ) as $c => $t ) {
			$list[] = $c . ' ' . $t;
		}
		if ( ! $list ) {
			return '';
		}
		return '<p class="aiww-note">' . esc_html( ( 1 === count( $list ) ? __( 'OSCA 2024 occupation:', 'ai-workwatch' ) : __( 'OSCA 2024 occupations to choose from:', 'ai-workwatch' ) ) . ' ' . implode( '; ', $list ) . '. ' . __( 'The JSA scores are for the wider ANZSCO group.', 'ai-workwatch' ) ) . '</p>';
	}

	/** CSV of the role-by-role reading, for download. */
	public static function csv( array $a ) {
		$occ = self::occupations();
		$pt  = self::patterns();
		$f   = fopen( 'php://temp', 'r+' );
		fputcsv( $f, array( 'Role', 'Team', 'Headcount', 'ANZSCO code', 'Matched occupation', 'Match', 'Automation exposure', 'Automation band', 'Augmentation exposure', 'Augmentation band', 'Pattern', 'Rate of skill change', 'Entry-level share of ads (%)', 'Junior pipeline flag', 'Training priority flag', 'Possible OSCA 2024 codes' ), ',', '"', '\\' );
		foreach ( $a['rows'] as $r ) {
			$o = $occ[ $r['code'] ];
			fputcsv( $f, array_map( array( __CLASS__, 'csv_cell' ), array( $r['role'], $r['team'], $r['count'], $r['code'], $o['name'], 'code' === $r['how'] ? 'your code or choice' : $r['confidence'], $o['auto'], $o['auto_band'], $o['aug'], $o['aug_band'], $pt[ $r['pattern'] ]['label'], $o['skills'], $o['entry'], $r['junior'] ? 'yes' : '', $r['fast'] ? 'yes' : '', implode( '; ', array_keys( self::osca_for( $r['code'] ) ) ) ) ), ',', '"', '\\' );
		}
		foreach ( $a['unmatched'] as $r ) {
			fputcsv( $f, array_map( array( __CLASS__, 'csv_cell' ), array( $r['role'], $r['team'], $r['count'], '', '', 'left' === $r['how'] ? 'left out by you' : 'not matched', '', '', '', '', '', '', '', '', '', '' ) ), ',', '"', '\\' );
		}
		rewind( $f );
		$csv = stream_get_contents( $f );
		fclose( $f );
		return $csv;
	}

	/** Stops a cell being read as a formula when the CSV is opened in a spreadsheet. */
	public static function csv_cell( $v ) {
		$v = (string) $v;
		return '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $v ) ? "'" . $v : $v;
	}

	/* ------------------------------ Access ------------------------------ */

	/** What a plan pays for once the split is on. Everything else is always free. */
	const PAID = array( 'report', 'crosscheck' );

	/** Whether the free and paid split is switched on. */
	public static function split() {
		return 'split' === AIWW_Settings::get( 'employer_access' );
	}

	/** Whether the visitor can use a feature. */
	public static function access( $feature ) {
		$ok = ! self::split() || ! in_array( $feature, self::PAID, true ) || current_user_can( 'manage_options' ) || self::has_plan( get_current_user_id() );
		return (bool) apply_filters( 'aiww_employer_allowed', $ok, $feature );
	}

	/** Last day of someone's plan (YYYY-MM-DD), or ''. */
	public static function plan_until( $user_id ) {
		return $user_id ? (string) get_user_meta( $user_id, self::META_UNTIL, true ) : '';
	}

	/** Active up to and including the last day, by the site's own clock. */
	public static function has_plan( $user_id ) {
		$until = self::plan_until( $user_id );
		return '' !== $until && $until >= wp_date( 'Y-m-d' );
	}

	/**
	 * What people get, and whether it is free or needs a plan: a list of
	 * name, detail, free. One list, so every page says the same thing and
	 * says it before anyone starts.
	 */
	public static function included() {
		$cc  = class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' );
		$out = array(
			array( __( 'Quick role check', 'ai-workwatch' ), __( 'Up to five job titles at a time, with the research behind each.', 'ai-workwatch' ), true ),
			array( __( 'Quick workforce analysis', 'ai-workwatch' ), __( 'Your whole role list, with its short PDF and CSV.', 'ai-workwatch' ), true ),
			array( __( 'Detailed workplace planner, on screen', 'ai-workwatch' ), __( 'Every step and every result: tasks, skills, time, costs, AI readiness and the roadmap. You can download your answers and open them again.', 'ai-workwatch' ), true ),
			array( __( 'Full planner report', 'ai-workwatch' ), __( 'The one-page summary and every section behind it as a PDF to share, plus the results as a spreadsheet file.', 'ai-workwatch' ), false ),
			array( __( 'Re-runs for 12 months', 'ai-workwatch' ), __( 'Make the full report again whenever your plans, the data or the method change.', 'ai-workwatch' ), false ),
		);
		if ( $cc ) {
			$out[] = array( __( 'AI cross-check', 'ai-workwatch' ), __( 'Commentary on your Quick role check or Quick workforce analysis, written by one AI, checked by two others and checked by code. It does not cover the planner report.', 'ai-workwatch' ), false );
		}
		return $out;
	}

	/** The plan on sale: the first in Settings with a price in figures. */
	public static function paid_plan() {
		foreach ( self::plans() as $p ) {
			if ( preg_match( '/\d/', $p['price'] ) ) {
				return $p;
			}
		}
		return array( 'name' => __( 'Workforce Diagnostic', 'ai-workwatch' ), 'price' => __( 'A$750 one-off', 'ai-workwatch' ), 'text' => '' );
	}

	/** Where to buy: label and url. The url is '' while neither a checkout nor a contact link is set. */
	public static function buy_link() {
		$p   = self::paid_plan();
		$url = trim( (string) AIWW_Settings::get( 'employer_checkout_url' ) );
		if ( '' !== $url ) {
			return array( 'label' => sprintf( __( 'Get the %s', 'ai-workwatch' ), $p['name'] ), 'url' => $url );
		}
		return array( 'label' => sprintf( __( 'Ask about the %s', 'ai-workwatch' ), $p['name'] ), 'url' => trim( (string) AIWW_Settings::get( 'employer_contact_url' ) ) );
	}

	/** What the planner's script needs to offer or hold back the report. */
	public static function offer() {
		$p     = self::paid_plan();
		$buy   = self::buy_link();
		$until = self::plan_until( get_current_user_id() );
		return array(
			'split'   => self::split(),
			'report'  => self::access( 'report' ),
			'name'    => $p['name'],
			'price'   => $p['price'],
			'ended'   => '' !== $until && ! self::has_plan( get_current_user_id() ) ? wp_date( 'j F Y', strtotime( $until . ' 12:00' ) ) : '',
			'buy'     => $buy['url'],
			'buyText' => $buy['label'],
			'example' => self::tool_url( 'examples' ) . '#aiww-ex-report',
			'login'   => is_user_logged_in() || AIWW_Settings::get( 'planner_accounts' ) ? '' : wp_login_url( self::tool_url( 'planner' ) ),
		);
	}

	/** One line above the tool: what is free, what is not, and where the list is. '' while everything is free. */
	private static function split_line() {
		if ( ! self::split() ) {
			return '';
		}
		$id = get_current_user_id();
		if ( self::has_plan( $id ) ) {
			return '<p class="aiww-emp-paid">' . esc_html( sprintf( __( 'Your %1$s is active until %2$s.', 'ai-workwatch' ), self::paid_plan()['name'], wp_date( 'j F Y', strtotime( self::plan_until( $id ) . ' 12:00' ) ) ) ) . ' <a href="#aiww-emp-pricing">' . esc_html__( 'See what\'s included', 'ai-workwatch' ) . '</a></p>';
		}
		$p    = self::paid_plan();
		$cc   = class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' );
		$text = $cc ? __( 'The tools are free on screen. The full planner report, re-runs and AI cross-check come with the %1$s (%2$s).', 'ai-workwatch' ) : __( 'The tools are free on screen. The full planner report and re-runs come with the %1$s (%2$s).', 'ai-workwatch' );
		return '<p class="aiww-emp-paid">' . esc_html( sprintf( $text, $p['name'], $p['price'] ) ) . ' <a href="#aiww-emp-pricing">' . esc_html__( 'See what\'s included', 'ai-workwatch' ) . '</a></p>';
	}

	/** The free and paid list as a table. */
	private static function included_table() {
		$p = self::paid_plan();
		$h = '<table class="aiww-table aiww-emp-incl"><thead><tr><th scope="col">' . esc_html__( 'What you get', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'Free', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html( $p['name'] ) . '<br><small>' . esc_html( $p['price'] ) . '</small></th></tr></thead><tbody>';
		foreach ( self::included() as $r ) {
			$h .= '<tr><th scope="row">' . esc_html( $r[0] ) . '<small>' . esc_html( $r[1] ) . '</small></th><td>' . ( $r[2] ? esc_html__( 'Yes', 'ai-workwatch' ) : esc_html__( 'No', 'ai-workwatch' ) ) . '</td><td>' . esc_html__( 'Yes', 'ai-workwatch' ) . '</td></tr>';
		}
		return $h . '</tbody></table>';
	}

	/** Example and buying links, for the places something paid is held back. */
	public static function offer_links( $example ) {
		$buy = self::buy_link();
		$h   = '<p class="aiww-emp-offer">';
		if ( '' !== $buy['url'] ) {
			$h .= '<a class="aiww-btn" href="' . esc_url( $buy['url'] ) . '">' . esc_html( $buy['label'] ) . '</a> ';
		}
		$h .= '<a class="aiww-btn aiww-btn-quiet" href="' . esc_url( $example ) . '">' . esc_html__( 'See a finished example', 'ai-workwatch' ) . '</a>';
		if ( ! is_user_logged_in() ) {
			$h .= ' <a href="' . esc_url( AIWW_Settings::get( 'planner_accounts' ) ? self::tool_url( 'planner' ) : wp_login_url( self::tool_url( self::tab() ) ) ) . '">' . esc_html__( 'Already have it? Sign in', 'ai-workwatch' ) . '</a>';
		}
		return $h . '</p>' . ( '' === $buy['url'] ? '<p class="aiww-note">' . esc_html__( 'It is not on sale yet.', 'ai-workwatch' ) . '</p>' : '' );
	}

	/** For a payment webhook or an admin: give a user access until a date (YYYY-MM-DD). */
	public static function grant( $user_id, $until ) {
		return update_user_meta( (int) $user_id, self::META_UNTIL, gmdate( 'Y-m-d', strtotime( $until ) ) );
	}

	public static function revoke( $user_id ) {
		return delete_user_meta( (int) $user_id, self::META_UNTIL );
	}

	/** Plans from Settings, one per line: Name | price | what is included. */
	public static function plans() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) AIWW_Settings::get( 'employer_plans' ) ) as $l ) {
			$p = array_map( 'trim', explode( '|', $l ) );
			if ( count( $p ) >= 2 && '' !== $p[0] ) {
				$out[] = array( 'name' => $p[0], 'price' => $p[1], 'text' => $p[2] ?? '' );
			}
		}
		return $out;
	}

	/** Light per-visitor daily limit. Stores only a salted hash of the address, for one day. */
	public static function limited( $bucket, $max ) {
		if ( current_user_can( 'manage_options' ) ) {
			return false;
		}
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'aiww_emp_' . $bucket . '_' . substr( hash_hmac( 'sha256', $ip . gmdate( 'Y-m-d' ), wp_salt( 'nonce' ) ), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, DAY_IN_SECONDS );
		return false;
	}

	/* ------------------------------ Display ------------------------------ */

	private static function pc( $v ) {
		return round( 100 * $v ) . '%';
	}

	/** A share that is never rounded up to everyone or down to no one. */
	private static function share( $v ) {
		if ( $v > 0 && $v < 1 && in_array( (int) round( 100 * $v ), array( 0, 100 ), true ) ) {
			return $v < 0.5 ? __( 'under 1%', 'ai-workwatch' ) : __( 'over 99%', 'ai-workwatch' );
		}
		return self::pc( $v );
	}

	private static function num( $v ) {
		return number_format_i18n( (float) $v, floor( $v ) == $v ? 0 : 1 ); // phpcs:ignore Universal.Operators.StrictComparisons
	}

	/** One score as a bar. $text replaces the line under it, which is otherwise about one job. */
	private static function meter( $kind, $v, $band, $text = '' ) {
		$lbl = 'auto' === $kind ? __( 'Automation exposure', 'ai-workwatch' ) : __( 'Augmentation exposure', 'ai-workwatch' );
		return '<div class="aiww-emp-meter is-' . esc_attr( $kind ) . '"><div class="aiww-emp-meter-h"><span>' . esc_html( $lbl ) . '</span><strong>' . esc_html( number_format( $v, 2 ) ) . ' <small>' . esc_html( $band ) . '</small></strong></div>'
			. '<span class="aiww-emp-bar" role="img" aria-label="' . esc_attr( sprintf( '%s %s of 1', $lbl, number_format( $v, 2 ) ) ) . '"><i style="width:' . esc_attr( max( 2, round( 100 * $v ) ) ) . '%"></i><b style="left:50%"></b><b style="left:70%"></b></span>'
			. '<p>' . esc_html( '' !== $text ? $text : self::explain( $kind, $v ) ) . '</p></div>';
	}

	private static function badge( $pattern ) {
		$p = self::patterns()[ $pattern ];
		return '<span class="aiww-emp-pat is-' . esc_attr( $pattern ) . '">' . esc_html( $p['label'] ) . '</span>';
	}

	private static function conf( $m ) {
		$t = array(
			'exact'    => __( 'Exact match', 'ai-workwatch' ),
			'likely'   => __( 'Likely match', 'ai-workwatch' ),
			'possible' => __( 'Possible match, please check', 'ai-workwatch' ),
		);
		return isset( $t[ $m ] ) ? '<span class="aiww-emp-conf is-' . esc_attr( $m ) . '">' . esc_html( $t[ $m ] ) . '</span>' : '';
	}

	private static function evidence_label( $e ) {
		$t = array(
			'peer_reviewed' => __( 'Peer-reviewed', 'ai-workwatch' ),
			'working_paper' => __( 'Working paper', 'ai-workwatch' ),
			'report'        => __( 'Official or independent report', 'ai-workwatch' ),
		);
		return $t[ $e ] ?? $e;
	}

	public static function study( array $s ) {
		return '<li class="aiww-emp-study"><div class="aiww-emp-study-h"><span class="aiww-tag is-' . esc_attr( $s['evidence'] ) . '">' . esc_html( self::evidence_label( $s['evidence'] ) ) . '</span> <span class="aiww-tag">' . esc_html( $s['design'] ) . '</span></div>'
			. '<a href="' . esc_url( $s['url'] ) . '" target="_blank" rel="noopener"><strong>' . esc_html( $s['title'] ) . '</strong></a>'
			. '<small>' . esc_html( $s['authors'] . ' · ' . $s['venue'] . ' · ' . $s['year'] ) . '</small>'
			. '<p>' . esc_html( $s['finding'] ) . '</p><p class="aiww-note"><strong>' . esc_html__( 'Limits:', 'ai-workwatch' ) . '</strong> ' . esc_html( $s['limits'] ) . '</p></li>';
	}

	/** One role's full reading: scores in plain words, what it may mean, and the research. */
	public static function role_card( $entered, array $m, $ads = null, $alt_url = null, $research = true ) {
		$occ = self::occupations();
		$h   = '<article class="aiww-emp-card">';
		$h  .= '<header><span class="aiww-lbl">' . esc_html__( 'You entered', 'ai-workwatch' ) . '</span> <strong class="aiww-emp-entered">' . esc_html( $entered ) . '</strong></header>';
		if ( '' === $m['code'] ) {
			$h .= '<p class="aiww-empty">' . esc_html( self::why_not( $m['how'] ) ) . '</p>';
			$h .= self::alternatives( $entered, $m['alternatives'], $alt_url, 'several' === $m['how'] ? __( 'Which is closest?', 'ai-workwatch' ) : __( 'Perhaps:', 'ai-workwatch' ) );
			return $h . '</article>';
		}
		$o  = $occ[ $m['code'] ];
		$p  = self::pattern( $o );
		$pt = self::patterns()[ $p ];
		$h .= '<h3 class="aiww-emp-occ"><span>' . esc_html( $o['name'] ) . '</span> <small>ANZSCO ' . esc_html( $o['code'] ) . '</small></h3>' . self::osca_note( $o['code'] );
		$h .= '<p class="aiww-emp-tags">' . self::conf( $m['confidence'] ) . self::badge( $p ) . '<span class="aiww-emp-short">' . esc_html( $pt['short'] ) . '</span></p>';
		$h .= self::alternatives( $entered, $m['alternatives'], $alt_url );
		$h .= '<div class="aiww-emp-meters">' . self::meter( 'auto', $o['auto'], $o['auto_band'] ) . self::meter( 'aug', $o['aug'], $o['aug_band'] ) . '</div>';
		$facts = array();
		if ( null !== $o['skills'] ) {
			$facts[] = array( number_format( $o['skills'], 1 ), __( 'Rate of skill change, 2012 to 2024', 'ai-workwatch' ) . ( $o['skills'] >= self::FAST_SKILLS ? ' · ' . __( 'top quarter', 'ai-workwatch' ) : '' ) );
		}
		if ( null !== $o['entry'] ) {
			$facts[] = array( round( $o['entry'] ) . '%', __( 'Of job ads are entry level', 'ai-workwatch' ) );
		}
		if ( $ads && isset( $ads['change'][ $o['code'] ] ) ) {
			$facts[] = array( sprintf( '%+d%%', round( 100 * $ads['change'][ $o['code'] ] ) ), sprintf( __( 'Online job ads, %1$s to %2$s', 'ai-workwatch' ), self::period( $ads['base'] ), self::period( $ads['latest'] ) ) );
		}
		if ( $facts ) {
			$h .= '<dl class="aiww-emp-facts">';
			foreach ( $facts as $f ) {
				$h .= '<div><dt>' . esc_html( $f[1] ) . '</dt><dd>' . esc_html( $f[0] ) . '</dd></div>';
			}
			$h .= '</dl>';
		}
		$h .= '<section><h4>' . esc_html__( 'What this may mean for your workforce', 'ai-workwatch' ) . '</h4><p>' . esc_html( $pt['text'] ) . '</p><ul class="aiww-emp-list">';
		foreach ( self::implications( $o, $ads ) as $i ) {
			$h .= '<li>' . esc_html( $i ) . '</li>';
		}
		$h .= '</ul>' . self::fair_work() . '</section>' . self::role_skills_html( $o['code'] );
		return $h . ( $research ? self::role_research( $o['code'] ) : '' ) . '</article>';
	}

	/**
	 * The research on one occupation, as a section. With $wide false the
	 * economy-wide studies are left out (the quick check lists them once).
	 */
	public static function role_research( $code, $wide = true, $title = '' ) {
		$st = self::studies_for( $code );
		$h  = '<section class="aiww-emp-res"><h4>' . esc_html( '' !== $title ? $title : __( 'Research on this kind of work', 'ai-workwatch' ) ) . '</h4>';
		if ( $st['role'] ) {
			$h .= '<ul class="aiww-emp-studies">';
			foreach ( $st['role'] as $s ) {
				$h .= self::study( $s );
			}
			$h .= '</ul>';
		} else {
			$h .= '<p class="aiww-note">' . esc_html__( 'No randomised trial or administrative-data study has yet looked at this occupation on its own. The economy-wide studies below apply.', 'ai-workwatch' ) . '</p>';
		}
		if ( $wide ) {
			$h .= self::wide_research();
		}
		return $h . '</section>';
	}

	/** Economy-wide studies, folded. */
	public static function wide_research() {
		$wide = self::studies_for( '0000' )['wide'];
		$h    = '<details class="aiww-emp-wide"><summary>' . esc_html( sprintf( __( 'Economy-wide evidence (%d studies)', 'ai-workwatch' ), count( $wide ) ) ) . '</summary><ul class="aiww-emp-studies">';
		foreach ( $wide as $s ) {
			$h .= self::study( $s );
		}
		return $h . '</ul></details>';
	}

	private static function alternatives( $entered, array $alts, $alt_url, $label = '' ) {
		if ( ! $alts || ! $alt_url ) {
			return '';
		}
		$occ = self::occupations();
		$h   = '<p class="aiww-emp-alts">' . esc_html( '' !== $label ? $label : __( 'Not the right occupation? Try:', 'ai-workwatch' ) ) . ' ';
		$l   = array();
		foreach ( $alts as $a ) {
			if ( isset( $occ[ $a['code'] ] ) ) {
				$l[] = '<a href="' . esc_url( call_user_func( $alt_url, $entered, $a['code'] ) ) . '">' . esc_html( $occ[ $a['code'] ]['name'] ) . '</a>';
			}
		}
		return $l ? $h . implode( ' · ', $l ) . '</p>' : '';
	}

	/**
	 * The WorkWatch Pro tools, in the order they are offered. Each has a
	 * label, a one-line description for the tool menu, and the features it
	 * includes, so tools that live inside another (readiness in the planner,
	 * the AI cross-check under the workforce report) can still be found.
	 */
	public static function tools() {
		$t = array(
			'examples'  => array(
				'label'    => __( 'Examples', 'ai-workwatch' ),
				'desc'     => __( 'See finished reports for made-up organisations before you start your own', 'ai-workwatch' ),
				'icon'     => 'briefings',
				'includes' => array(),
			),
			'quick'     => array(
				'label'    => __( 'Quick role check', 'ai-workwatch' ),
				'desc'     => __( 'Look up to five job titles, one by one', 'ai-workwatch' ),
				'icon'     => 'search',
				'includes' => array(),
			),
			'workforce' => array(
				'label'    => __( 'Quick workforce analysis', 'ai-workwatch' ),
				'desc'     => __( 'Upload your role list for a basic automation and augmentation split', 'ai-workwatch' ),
				'icon'     => 'users',
				'includes' => array(),
			),
			'planner'   => array(
				'label'    => __( 'Detailed workplace planner', 'ai-workwatch' ),
				'desc'     => __( 'Build a full plan: tasks, time, costs and AI readiness', 'ai-workwatch' ),
				'icon'     => 'growth',
				'includes' => array(),
			),
		);
		if ( class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' ) ) {
			// Offered under a finished report, so there is no page of its own to link to.
			$paid = self::split() ? ' ' . __( '(paid)', 'ai-workwatch' ) : '';
			$t['quick']['includes'][]     = array( 'label' => __( 'Optional AI cross-check of the results', 'ai-workwatch' ) . $paid, 'anchor' => '' );
			$t['workforce']['includes'][] = array( 'label' => __( 'Optional AI cross-check of the report', 'ai-workwatch' ) . $paid, 'anchor' => '' );
		}
		if ( class_exists( 'AIWW_Planner' ) && method_exists( 'AIWW_Planner', 'readiness' ) ) {
			$t['planner']['includes'][] = array( 'label' => __( 'AI readiness assessment', 'ai-workwatch' ), 'anchor' => 'aiww-step-ready' );
		}
		return $t;
	}

	/** The tool being shown: from ?aiww_tab, or the workforce analysis when a role list was just sent. */
	public static function tab() {
		$tab = isset( $_GET['aiww_tab'] ) && is_string( $_GET['aiww_tab'] ) && in_array( $_GET['aiww_tab'], array( 'workforce', 'planner', 'examples' ), true ) ? (string) $_GET['aiww_tab'] : 'quick'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['aiww_roster_go'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$tab = 'workforce';
		} elseif ( class_exists( 'AIWW_Examples' ) && '' !== AIWW_Examples::routed() ) {
			$tab = 'examples';
		}
		return $tab;
	}

	/** URL of one of the tools. */
	public static function tool_url( $tab = 'quick' ) {
		if ( 'examples' === $tab && class_exists( 'AIWW_Examples' ) ) {
			return AIWW_Examples::url();
		}
		$base = AIWW_App::url( 'employers' );
		return 'quick' === $tab ? $base : add_query_arg( 'aiww_tab', $tab, $base );
	}

	/**
	 * Compact tool switcher for narrow screens, where the section bar that
	 * lists the same tools is folded into the Menu button. Hidden on wide
	 * screens, so the tools are only ever listed once.
	 */
	public static function tools_nav( $tab ) {
		$h = '<nav class="aiww-pro-nav" aria-label="' . esc_attr( sprintf( __( '%s tools', 'ai-workwatch' ), self::brand() ) ) . '"><ul class="aiww-pro-tools">';
		foreach ( self::tools() as $k => $t ) {
			$h .= '<li><a class="aiww-pro-tool" href="' . esc_url( self::tool_url( $k ) ) . '"' . ( $k === $tab ? ' aria-current="page"' : '' ) . '>'
				. AIWW_Icons::line( $t['icon'] ) . '<span>' . esc_html( $t['label'] ) . '</span></a></li>';
		}
		return $h . '</ul></nav>';
	}

	/** Heading and one-line lead for the open tool. An empty heading keeps the page's own H1. */
	public static function lead( $tab ) {
		if ( 'examples' === $tab ) {
			$c = AIWW_Examples::copy( AIWW_Examples::current() );
			return array( $c['h1'], $c['intro'] );
		}
		$t = array(
			'quick'     => array( '', __( 'Type up to five job titles to see how AI could change the work and what the research says. It is not a prediction of job losses.', 'ai-workwatch' ) ),
			'workforce' => array( __( 'Quick workforce analysis', 'ai-workwatch' ), __( 'Add your role list to see, in one short report, how exposed their tasks are to AI automation and AI assistance. The scores are ratings, not shares of working hours or predicted job losses.', 'ai-workwatch' ) ),
			'planner'   => array( __( 'Detailed workplace planner', 'ai-workwatch' ), __( 'Work through your roles, tasks, costs and AI readiness and get a full plan. Each step can be simple or detailed, and there is help along the way.', 'ai-workwatch' ) ),
		);
		return $t[ $tab ] ?? $t['quick'];
	}

	/** The "For employers" section. */
	public static function view() {
		if ( ! self::occupations() ) {
			return '<div class="aiww-panel"><p class="aiww-empty">' . esc_html__( 'The occupation data has not loaded yet. Sync the feed in WorkWatch › Data sources.', 'ai-workwatch' ) . '</p></div>';
		}
		$ads  = self::ads();
		$tab  = self::tab();
		$post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['aiww_roster_go'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$h    = self::print_head( $tab ) . self::tools_nav( $tab ) . self::split_line();
		$h   .= '<div class="aiww-pro-body" id="aiww-pro-tool">';
		if ( 'planner' === $tab ) {
			$h .= AIWW_Planner::view();
		} elseif ( 'examples' === $tab ) {
			$h .= AIWW_Examples::view();
		} else {
			$h .= 'workforce' === $tab ? self::view_workforce( $post, $ads ) : self::view_quick( $ads );
		}
		$h .= '</div>';
		$h .= self::cta_panel();
		$h .= self::method_panel();
		$h .= self::pricing_panel();
		return $h;
	}

	/**
	 * Link to the planner: hands the analysed roles (titles, teams, counts
	 * and matched codes only) to the planner through this browser's storage.
	 */
	private static function planner_link( array $a ) {
		$rows = array();
		foreach ( $a['rows'] as $r ) {
			$rows[] = array( 'role' => $r['role'], 'team' => $r['team'], 'count' => (float) $r['count'], 'code' => (string) $r['code'], 'conf' => $r['confidence'], 'picked' => 'code' === $r['how'] );
		}
		foreach ( $a['unmatched'] as $r ) {
			$rows[] = array( 'role' => $r['role'], 'team' => $r['team'], 'count' => (float) $r['count'], 'code' => '', 'conf' => 'none' );
		}
		$json = wp_json_encode( array_slice( $rows, 0, 2000 ), JSON_UNESCAPED_UNICODE );
		return '<a class="aiww-btn aiww-emp-toplan" href="' . esc_url( add_query_arg( 'aiww_tab', 'planner', AIWW_App::url( 'employers' ) ) ) . '" data-rows="' . esc_attr( $json ) . '" onclick="try{localStorage.setItem(\'aiww-planner-import\',this.getAttribute(\'data-rows\'))}catch(e){}">'
			. AIWW_Icons::line( 'growth' ) . esc_html__( 'Open these roles in the Detailed workplace planner', 'ai-workwatch' ) . '</a>';
	}

	/** Product name for the employer tools, kept visibly separate from the research tracker. */
	public static function brand() {
		$b = trim( (string) AIWW_Settings::get( 'employer_brand' ) );
		return '' !== $b ? $b : 'WorkWatch Pro';
	}

	/** Which data the readings rest on, and how current each source is. */
	public static function vintages( $ads = null ) {
		$occ = get_option( 'aiww_occupations' );
		$ev  = self::json( 'role-evidence.json' );
		$out = array(
			sprintf( __( 'AI exposure: JSA Generative AI Capacity Study, data pack of %s', 'ai-workwatch' ), (string) ( $occ['updated'] ?? '3 Sep 2025' ) ),
		);
		if ( $ads ) {
			$out[] = sprintf( __( 'Job ads: JSA Internet Vacancy Index to %s', 'ai-workwatch' ), self::period( $ads['latest'] ) );
		}
		if ( ! empty( $ev['checked'] ) ) {
			$out[] = sprintf( __( 'Research library checked %s', 'ai-workwatch' ), wp_date( 'j M Y', strtotime( $ev['checked'] ) ) );
		}
		if ( '' !== AIWW_Evidence::updated() ) {
			$out[] = sprintf( __( 'Our own hypothesis tests: latest result %s', 'ai-workwatch' ), wp_date( 'j M Y', strtotime( AIWW_Evidence::updated() ) ) );
		}
		return $out;
	}

	/** What the tools are and which data they rest on. Shown inside the folded "How this works" panel. */
	private static function about() {
		$h = '<p><strong>' . esc_html( self::brand() ) . '</strong> <span class="aiww-tag">' . esc_html__( 'Preview', 'ai-workwatch' ) . '</span> '
			. esc_html__( 'A workforce planning tool for employers, built on the open data behind this tracker. It reads official exposure measures and rigorous research for your roles; it does not predict job losses. The independent research tracker and its method are unchanged by it.', 'ai-workwatch' ) . '</p><ul class="aiww-emp-vint">';
		foreach ( self::vintages( self::ads() ) as $v ) {
			$h .= '<li>' . esc_html( $v ) . '</li>';
		}
		return $h . '</ul>';
	}

	/** Pilot or briefing call to action, when a link is set in Settings. */
	private static function cta_panel() {
		$url = trim( (string) AIWW_Settings::get( 'employer_contact_url' ) );
		if ( '' === $url ) {
			return '';
		}
		return '<section class="aiww-panel aiww-emp-cta"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'employer' ) . esc_html__( 'Planning a workforce change?', 'ai-workwatch' ) . '</h3></div>'
			. '<p>' . esc_html( (string) AIWW_Settings::get( 'employer_contact_text' ) ) . '</p><p><a class="aiww-btn" href="' . esc_url( $url ) . '">' . esc_html__( 'Get in touch', 'ai-workwatch' ) . '</a></p></section>';
	}

	/* ------------------------------ PDF output ------------------------------ */

	/**
	 * Page size, running header and footer for the PDFs (assets/aiww-rep.css
	 * and aiww-report.css hold the rest). Here because the header carries the product name. Also
	 * fetches the report font early, so it is ready when the visitor prints.
	 */
	private static function print_head( $tab ) {
		$titles = array(
			'quick'     => __( 'Role exposure check', 'ai-workwatch' ),
			'workforce' => __( 'Quick workforce analysis', 'ai-workwatch' ),
			'planner'   => __( 'AI workforce transformation assessment', 'ai-workwatch' ),
			'examples'  => __( 'Fictional example', 'ai-workwatch' ),
		);
		$css = static function ( $t ) {
			return '"' . preg_replace( '/["\\\\<>\r\n]/', '', (string) $t ) . '"';
		};
		$f = 'pt "WorkWatch Report",Manrope,"Segoe UI",sans-serif;color:';
		return '<style media="print">@page{size:A4;margin:16mm 15mm 15mm;'
			. '@top-left{content:' . $css( self::brand() ) . ';font:700 8' . $f . '#1f3a5f}'
			. '@top-right{content:' . $css( $titles[ $tab ] ) . ';font:500 8' . $f . '#566176}'
			. '@bottom-left{content:' . $css( __( 'Experimental decision-support tool. Indicative results only.', 'ai-workwatch' ) ) . ';font:500 7.5' . $f . '#566176}'
			. '@bottom-right{content:"Page " counter(page) " of " counter(pages);font:600 7.5' . $f . '#1f3a5f}}'
			// After the general rule: Chrome applies the later of the two, not the more specific.
			. '@page cover{margin:0;@top-left{content:none}@top-right{content:none}@bottom-left{content:none}@bottom-right{content:none}}</style>'
			. '<script>if(document.fonts&&document.fonts.load){document.fonts.load(\'500 12px "WorkWatch Report"\')}</script>';
	}

	/**
	 * Front page for a printed result: title panel, headline figures and a
	 * body. $kpis is a list of label, value, unit, note; $body is safe HTML.
	 */
	private static function print_cover( $sub, $title, array $meta, array $kpis, $body ) {
		$h = '<div class="aiww-rep aiww-emp-print-only"><div class="r-cover r-short"><div class="r-hero"><div class="r-brand"><svg viewBox="0 0 40 40" aria-hidden="true"><rect x="1" y="1" width="38" height="38" rx="9"/><path d="M7 22h7l3-9 5 16 4-11 2 4h5"/></svg>'
			. esc_html( self::brand() ) . '<span>' . esc_html( function_exists( 'home_url' ) ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : '' ) . '</span></div><p class="r-sub">' . esc_html( $sub ) . '</p><h1>' . esc_html( $title ) . '</h1><dl>';
		foreach ( $meta as $k => $v ) {
			$h .= '<div><dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . '</dd></div>';
		}
		$h .= '</dl></div><div class="r-cbody"><h2>' . esc_html__( 'At a glance', 'ai-workwatch' ) . '</h2><div class="r-kpis">';
		foreach ( $kpis as $k ) {
			$h .= '<div class="r-kpi"><div class="l">' . esc_html( $k[0] ) . '</div><b>' . esc_html( $k[1] ) . ( '' !== $k[2] ? ' <small>' . esc_html( $k[2] ) . '</small>' : '' ) . '</b><div class="n">' . esc_html( $k[3] ) . '</div></div>';
		}
		$h .= '</div>' . $body . '<div class="r-legal">';
		if ( class_exists( 'AIWW_Planner' ) ) {
			$cv = explode( '. ', AIWW_Planner::caveat_text(), 2 );
			$h .= '<strong>' . esc_html( $cv[0] ) . '.</strong> ' . esc_html( $cv[1] ?? '' ) . '<br>';
		}
		return $h . esc_html( implode( ' · ', self::vintages( self::ads() ) ) ) . '</div></div></div></div>';
	}

	/**
	 * Printed chart: automation and augmentation exposure for each name, on
	 * one 0 to 1 scale. $rows is a list of name, automation, augmentation.
	 */
	private static function print_chart( $title, $sub, array $rows ) {
		if ( ! $rows ) {
			return '';
		}
		$x    = static function ( $v ) {
			return round( 196 + 294 * $v, 1 );
		};
		$text = static function ( $x, $y, $s, $cls = '', $anchor = 'start' ) {
			return '<text x="' . $x . '" y="' . $y . '" class="' . $cls . '" text-anchor="' . $anchor . '">' . esc_html( $s ) . '</text>';
		};
		$gap = array_filter( $rows, static function ( $r ) {
			return strlen( $r[0] ) > 34;
		} ) ? 26 : 21;
		$bot = 6 + $gap * count( $rows );
		$b   = '';
		foreach ( array( '0' => 0, '0.25' => 0.25, '0.50' => 0.5, '0.75' => 0.75, '1' => 1 ) as $l => $v ) {
			$b .= '<line x1="' . $x( $v ) . '" y1="6" x2="' . $x( $v ) . '" y2="' . $bot . '" stroke="#dfe5ee" stroke-width=".7"/>' . $text( $x( $v ), $bot + 11, (string) $l, 'm', 'middle' );
		}
		foreach ( array_values( $rows ) as $i => $r ) {
			$y    = 6 + $gap * ( $i + 0.5 );
			$name = explode( "\n", wordwrap( $r[0], 34, "\n", true ) );
			if ( count( $name ) > 2 ) {
				$name = array( $name[0], $name[1] . '…' );
			}
			$b .= isset( $name[1] ) ? $text( 0, $y - 2, $name[0] ) . $text( 0, $y + 8, $name[1] ) : $text( 0, $y + 3, $name[0] );
			$b .= '<line x1="' . $x( $r[1] ) . '" y1="' . $y . '" x2="' . $x( $r[2] ) . '" y2="' . $y . '" stroke="#b9c6d8" stroke-width="1.6"/>';
			$d  = $r[1] <= $r[2] ? -1 : 1;
			foreach ( array( array( $r[2], '#1f5fae', -$d ), array( $r[1], '#14a898', $d ) ) as $p ) {
				$b .= '<circle cx="' . $x( $p[0] ) . '" cy="' . $y . '" r="4.6" fill="' . $p[1] . '" stroke="#fff" stroke-width="1.5"/>' . $text( $x( $p[0] ) + 8 * $p[2], $y + 3, number_format( $p[0], 2 ), 'b', $p[2] < 0 ? 'end' : 'start' );
			}
		}
		return '<div class="r-fig"><h3>' . esc_html( $title ) . '</h3><p class="s">' . esc_html( $sub ) . '</p><div class="r-key"><span><i class="d" style="background:#14a898"></i>' . esc_html__( 'Automation', 'ai-workwatch' ) . '</span><span><i class="d" style="background:#1f5fae"></i>' . esc_html__( 'Augmentation', 'ai-workwatch' ) . '</span></div>'
			. '<svg viewBox="0 0 520 ' . ( $bot + 14 ) . '" role="img" aria-label="' . esc_attr( $title ) . '">' . $b . '</svg></div>';
	}

	/** Printed front page for the quick check: the roles side by side. */
	private static function print_quick( array $read, $miss ) {
		$occ  = self::occupations();
		$pt   = self::patterns();
		$rows = '';
		$pts  = array();
		$n    = array( 'redesign' => 0, 'augment' => 0, 'human' => 0 );
		foreach ( $read as $r ) {
			$o = $occ[ $r[1] ];
			$p = self::pattern( $o );
			++$n[ $p ];
			$pts[] = array( $r[0], $o['auto'], $o['aug'] );
			$rows .= '<tr><td><strong>' . esc_html( $r[0] ) . '</strong></td><td>' . esc_html( $o['name'] . ' ' . $o['code'] ) . '</td><td class="r-num">' . esc_html( number_format( $o['auto'], 2 ) ) . '</td><td class="r-num">' . esc_html( number_format( $o['aug'], 2 ) ) . '</td><td><span class="r-tag r-pat-' . esc_attr( $p ) . '">' . esc_html( $pt[ $p ]['label'] ) . '</span></td></tr>';
		}
		$body = self::print_chart( __( 'Automation and augmentation exposure by role', 'ai-workwatch' ), __( 'JSA score from 0 to 1 for the matched occupation', 'ai-workwatch' ), $pts )
			. '<table><thead><tr><th>' . esc_html__( 'Role', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Matched occupation (ANZSCO)', 'ai-workwatch' ) . '</th><th class="r-num">' . esc_html__( 'Automation', 'ai-workwatch' ) . '</th><th class="r-num">' . esc_html__( 'Augmentation', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Pattern', 'ai-workwatch' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<p class="r-note">' . esc_html__( 'Exposure rates, from 0 to 1, how strongly AI could affect the tasks in a role with current technology. It is not a share of working hours or the chance that a job will be lost.', 'ai-workwatch' ) . '</p>';
		$kpis = array( array( __( 'Roles checked', 'ai-workwatch' ), number_format_i18n( count( $read ) + $miss ), '', $miss ? sprintf( __( '%s not matched to an occupation', 'ai-workwatch' ), number_format_i18n( $miss ) ) : __( 'All matched to an occupation', 'ai-workwatch' ) ) );
		foreach ( $pt as $k => $p ) {
			$kpis[] = array( $p['label'], number_format_i18n( $n[ $k ] ), 1 === $n[ $k ] ? __( 'role', 'ai-workwatch' ) : __( 'roles', 'ai-workwatch' ), $p['short'] );
		}
		return self::print_cover( __( 'AI workforce planning for employers', 'ai-workwatch' ), __( 'Role exposure check', 'ai-workwatch' ), array( __( 'Prepared', 'ai-workwatch' ) => wp_date( 'j F Y' ) ), $kpis, $body );
	}

	/** Printed front page for the workforce analysis: headline figures and the split by pattern. */
	private static function print_workforce( array $a, $cover ) {
		$pt   = self::patterns();
		$kpis = array(
			array( __( 'Workforce', 'ai-workwatch' ), self::num( $a['headcount'] ), __( 'people', 'ai-workwatch' ), sprintf( __( 'In %s roles', 'ai-workwatch' ), number_format_i18n( $a['roles'] ) ) ),
			array( __( 'People covered', 'ai-workwatch' ), self::share( $cover ), '', $a['unmatched'] ? sprintf( __( '%1$s of %2$s people. The rest are not assessed.', 'ai-workwatch' ), self::num( $a['matched'] ), self::num( $a['headcount'] ) ) : __( 'Everyone is matched to an occupation', 'ai-workwatch' ) ),
		);
		$body = $a['unmatched'] ? '<p class="r-partial"><strong>' . esc_html( self::coverage_head( $a ) ) . '</strong> ' . esc_html( self::coverage_text( $a ) ) . '</p>' : '';
		if ( null !== $a['auto'] ) {
			$kpis[] = array( __( 'Automation exposure', 'ai-workwatch' ), number_format( $a['auto'], 2 ), __( 'of 1', 'ai-workwatch' ), sprintf( __( 'Average, %s', 'ai-workwatch' ), self::band( $a['auto'] ) ) );
			$kpis[] = array( __( 'Augmentation exposure', 'ai-workwatch' ), number_format( $a['aug'], 2 ), __( 'of 1', 'ai-workwatch' ), sprintf( __( 'Average, %s', 'ai-workwatch' ), self::band( $a['aug'] ) ) );
		}
		if ( $a['matched'] ) {
			$bar  = '';
			$rows = '';
			foreach ( $pt as $k => $p ) {
				$s     = $a['patterns'][ $k ] / $a['headcount'];
				$bar  .= $s > 0 ? '<i class="r-pat-' . esc_attr( $k ) . '" style="flex:' . esc_attr( round( $s, 4 ) ) . '">' . ( $s >= 0.08 ? esc_html( self::pc( $s ) ) : '' ) . '</i>' : '';
				$rows .= '<tr><td><span class="r-tag r-pat-' . esc_attr( $k ) . '">' . esc_html( $p['label'] ) . '</span></td><td class="r-num">' . esc_html( self::num( $a['patterns'][ $k ] ) ) . '</td><td class="r-num">' . esc_html( self::pc( $s ) ) . '</td><td>' . esc_html( $p['short'] ) . '</td></tr>';
			}
			if ( $cover < 1 ) {
				$bar  .= '<i class="r-pat-none" style="flex:' . esc_attr( round( 1 - $cover, 4 ) ) . '">' . ( 1 - $cover >= 0.2 ? esc_html( sprintf( __( '%s not assessed', 'ai-workwatch' ), self::share( 1 - $cover ) ) ) : '' ) . '</i>';
				$rows .= '<tr><td><span class="r-tag r-pat-none">' . esc_html__( 'Not assessed', 'ai-workwatch' ) . '</span></td><td class="r-num">' . esc_html( self::num( $a['headcount'] - $a['matched'] ) ) . '</td><td class="r-num">' . esc_html( self::share( 1 - $cover ) ) . '</td><td>' . esc_html__( 'Not matched to an occupation, so nothing is known about them', 'ai-workwatch' ) . '</td></tr>';
			}
			$body .= '<div class="r-fig"><h3>' . esc_html__( 'How the work is likely to change', 'ai-workwatch' ) . '</h3><p class="s">' . esc_html__( 'Share of everyone on the list, by exposure pattern', 'ai-workwatch' ) . '</p><div class="r-split">' . $bar . '</div>'
				. '<table class="r-plain-head"><thead><tr><th>' . esc_html__( 'Pattern', 'ai-workwatch' ) . '</th><th class="r-num">' . esc_html__( 'People', 'ai-workwatch' ) . '</th><th class="r-num">' . esc_html__( 'Share', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'What it means', 'ai-workwatch' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
			if ( $a['range'] ) {
				$body .= '<p class="r-note">' . esc_html( self::range_note( $a['range'], $cover ) ) . '</p>';
			}
		}
		$body .= '<p class="r-note">' . esc_html( self::average_note() ) . '</p>';
		return self::print_cover( __( 'AI workforce planning for employers', 'ai-workwatch' ), __( 'Quick workforce analysis', 'ai-workwatch' ), array( __( 'Prepared', 'ai-workwatch' ) => wp_date( 'j F Y' ) ), $kpis, $body );
	}

	/** $range is a share of matched people; the report shows shares of everyone, so it is scaled by $cover. */
	private static function range_note( array $range, $cover = 1 ) {
		/* translators: 1: share at cut-off 0.55, 2: share at cut-off 0.45 */
		return sprintf( __( 'Range: %1$s to %2$s of everyone on the list are in Redesign roles if the automation cut-off is moved from 0.5 to 0.55 or 0.45. Treat the split as indicative, not exact.', 'ai-workwatch' ), self::pc( $range[0] * $cover ), self::pc( $range[1] * $cover ) );
	}

	private static function average_note() {
		return __( 'Averages are weighted by headcount and cover matched roles only. Exposure rates, from 0 to 1, how strongly AI could affect the tasks in a role with current technology. It is not a share of working hours or the chance that a job will be lost, and many highly exposed roles are also highly augmented.', 'ai-workwatch' );
	}

	private static function view_quick( $ads ) {
		$base  = AIWW_App::url( 'employers' );
		$raw   = isset( $_GET['aiww_roles'] ) ? sanitize_textarea_field( wp_unslash( $_GET['aiww_roles'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$force = isset( $_GET['aiww_code'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_GET['aiww_code'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$roles = array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[\r\n;]+|,(?!\d)/', $raw ) ) ) ) );
		$more  = count( $roles ) > self::QUICK_MAX;
		$roles = array_slice( $roles, 0, self::QUICK_MAX );
		$h     = '<section class="aiww-panel aiww-emp-form">';
		$h    .= '<form method="get" action="' . esc_url( $base ) . '">';
		if ( ! get_option( 'permalink_structure' ) ) {
			$h .= '<input type="hidden" name="' . esc_attr( AIWW_App::QUERY_VAR ) . '" value="employers">';
		}
		$h .= '<label for="aiww-roles">' . esc_html__( 'Job titles as you use them, one per line or separated by commas', 'ai-workwatch' ) . '</label>'
			. '<textarea id="aiww-roles" name="aiww_roles" rows="3" class="aiww-search" placeholder="' . esc_attr__( "Software developer\nPayroll officer\nCustomer service team leader", 'ai-workwatch' ) . '">' . esc_textarea( $force ? '' : $raw ) . '</textarea>'
			. '<button type="submit" class="aiww-btn">' . AIWW_Icons::line( 'search' ) . esc_html__( 'Check roles', 'ai-workwatch' ) . '</button></form>';
		$h .= '<p class="aiww-note">' . esc_html__( 'Free. Nothing you type is saved.', 'ai-workwatch' ) . '</p></section>';
		if ( ! $roles ) {
			return $h . self::examples( $base );
		}
		if ( self::limited( 'quick', self::QUICK_PER_DAY ) ) {
			return $h . '<p class="aiww-stale">' . esc_html__( 'You have reached today\'s limit of free checks. Please try again tomorrow, or use the quick workforce analysis.', 'ai-workwatch' ) . '</p>';
		}
		if ( $more ) {
			$h .= '<p class="aiww-stale">' . esc_html( sprintf( __( 'Only the first %d roles were checked. For more, use the quick workforce analysis.', 'ai-workwatch' ), self::QUICK_MAX ) ) . '</p>';
		}
		$alt = static function ( $title, $code ) use ( $base, $roles ) {
			if ( count( $roles ) > 1 ) {
				// Keep the other titles: the code goes after the one being changed.
				$list = array_map( static function ( $r ) use ( $title, $code ) {
					return $r === $title ? trim( preg_replace( '/\s*\b\d{4}$/', '', $r ) ) . ' ' . $code : $r;
				}, $roles );
				return add_query_arg( 'aiww_roles', rawurlencode( implode( "\n", $list ) ), $base ) . '#aiww-emp-results';
			}
			return add_query_arg( array( 'aiww_roles' => rawurlencode( $title ), 'aiww_code' => $code ), $base ) . '#aiww-emp-results';
		};
		$h    .= '<div id="aiww-emp-results" class="aiww-emp-results">';
		$codes = array();
		$read  = array();
		$miss  = 0;
		$cards = '';
		$cc_on = class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' );
		foreach ( $roles as $r ) {
			$m      = self::match( $r, 1 === count( $roles ) ? $force : '' );
			$cards .= self::role_card( $r, $m, $ads, $alt, ! $cc_on );
			if ( '' === $m['code'] ) {
				++$miss;
			} else {
				$codes[] = $m['code'];
				$read[]  = array( $r, $m['code'] );
			}
		}
		// Optional AI-written reading of these roles, cross-checked by four models; sends only official occupation data, and only when asked.
		$cc = $codes && class_exists( 'AIWW_CrossCheck' ) ? AIWW_CrossCheck::panel( AIWW_CrossCheck::facts_from_roles( $codes, $miss, $ads ), 'roles' ) : '';
		if ( '' !== $cc && count( $codes ) > 1 ) {
			$h .= AIWW_CrossCheck::jump();
		}
		// Order: the role cards, then the cross-checked commentary, then the research behind them, which supports the reading and comes last.
		$research = '';
		if ( $cc_on && $codes ) {
			$occ      = self::occupations();
			$research = '<section class="aiww-panel aiww-emp-research"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'research' ) . esc_html__( 'The research behind this reading', 'ai-workwatch' ) . '</h3></div>';
			foreach ( array_values( array_unique( $codes ) ) as $c ) {
				$research .= self::role_research( $c, false, sprintf( __( 'Research on %s', 'ai-workwatch' ), $occ[ $c ]['name'] ) );
			}
			$research .= self::wide_research() . '</section>';
		}
		return $h . ( $read ? self::print_quick( $read, $miss ) : '' ) . $cards . $cc . ( $read ? AIWW_Evidence::panel() : '' ) . $research . '</div>';
	}

	private static function examples( $base ) {
		$h = '<p class="aiww-emp-try">' . esc_html__( 'Try:', 'ai-workwatch' ) . ' ';
		$l = array();
		foreach ( array( 'Software developer', 'Payroll officer', 'Customer service officer', 'Registered nurse', 'Solicitor', 'Electrician' ) as $t ) {
			$l[] = '<a href="' . esc_url( add_query_arg( 'aiww_roles', rawurlencode( $t ), $base ) ) . '#aiww-emp-results">' . esc_html( $t ) . '</a>';
		}
		return $h . implode( ' · ', $l ) . '</p>';
	}

	private static function view_workforce( $post, $ads ) {
		$base = AIWW_App::url( 'employers' );
		$h  = '<section class="aiww-panel aiww-emp-form"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'employer' ) . esc_html__( 'Add your role list', 'ai-workwatch' ) . '</h3></div>';
		$h .= '<form method="post" enctype="multipart/form-data" action="' . esc_url( add_query_arg( 'aiww_tab', 'workforce', $base ) ) . '#aiww-emp-results"><div class="aiww-emp-in">';
		$h .= '<div class="aiww-emp-way"><label for="aiww-roster-file">' . esc_html__( 'Upload a CSV file', 'ai-workwatch' ) . '</label><input id="aiww-roster-file" type="file" name="aiww_roster_file" accept=".csv,.txt,text/csv,text/plain" aria-describedby="aiww-roster-file-h">'
			. '<p class="aiww-note" id="aiww-roster-file-h">' . esc_html__( 'In Excel or Google Sheets, save or download the sheet as CSV.', 'ai-workwatch' ) . ' <a href="#aiww-payroll">' . esc_html__( 'Get a list from your payroll system', 'ai-workwatch' ) . '</a></p><p class="aiww-note" id="aiww-roster-said" role="status"></p></div>';
		$h .= '<div class="aiww-emp-way"><div class="aiww-emp-way-h"><label for="aiww-roster">' . esc_html__( 'Or paste your list', 'ai-workwatch' ) . '</label>'
			. '<button type="button" class="aiww-linkbtn" data-aiww-expand="aiww-roster" aria-controls="aiww-roster" aria-expanded="false" data-less="' . esc_attr__( 'Make smaller', 'ai-workwatch' ) . '" hidden>' . esc_html__( 'Make bigger', 'ai-workwatch' ) . '</button></div>'
			. '<textarea id="aiww-roster" name="aiww_roster" rows="3" class="aiww-search" placeholder="' . esc_attr__( "role,headcount,team\nSoftware developer,14,Technology", 'ai-workwatch' ) . '"></textarea></div></div>';
		$h .= '<p><button type="submit" name="aiww_roster_go" value="1" class="aiww-btn">' . AIWW_Icons::line( 'exposure' ) . esc_html__( 'Analyse workforce', 'ai-workwatch' ) . '</button></p></form>';
		$h .= self::example_file();
		$h .= '<p class="aiww-note"><strong>' . esc_html__( 'Privacy:', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Leave out names and personal details. Your list goes to this site to be analysed, and is not saved, logged or passed on. If you upload a file, your browser first cuts it down to roles, headcount and team. The optional AI cross-check sends only summary figures, and only if you start it.', 'ai-workwatch' ) . '</p></section>';
		if ( class_exists( 'AIWW_Payroll' ) ) {
			if ( function_exists( 'wp_enqueue_script' ) ) {
				wp_enqueue_script( 'aiww-roster', AIWW_URL . 'assets/aiww-roster.js', array(), AIWW_VERSION, true );
			}
			$h .= AIWW_Payroll::panel( true );
		}
		if ( ! $post ) {
			return $h;
		}
		$text = isset( $_POST['aiww_roster'] ) ? (string) wp_unslash( $_POST['aiww_roster'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		$file = $_FILES['aiww_roster_file'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification
		if ( is_array( $file ) && UPLOAD_ERR_OK === (int) $file['error'] && is_uploaded_file( $file['tmp_name'] ) ) {
			if ( (int) $file['size'] > self::ROSTER_BYTES ) {
				return $h . '<p class="aiww-stale">' . esc_html__( 'That file is larger than 512 KB. Remove unneeded columns or split it.', 'ai-workwatch' ) . '</p>';
			}
			$text = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! preg_match( '//u', $text ) && function_exists( 'mb_convert_encoding' ) ) {
				$text = mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
			}
		}
		$fix = isset( $_POST['aiww_fix'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::limited( $fix ? 'fix' : 'roster', $fix ? self::FIX_PER_DAY : self::ROSTER_PER_DAY ) ) {
			return $h . '<p class="aiww-stale">' . esc_html__( 'You have reached today\'s limit of workforce analyses. Please try again tomorrow.', 'ai-workwatch' ) . '</p>';
		}
		$parsed = self::parse_roster( $text );
		unset( $text );
		if ( ! $parsed['rows'] ) {
			return $h . '<p class="aiww-stale">' . esc_html__( 'No roles were found. Put one role per line, or use a CSV with a "role" column.', 'ai-workwatch' ) . '</p>';
		}
		$done = null;
		if ( $fix ) {
			$done                = self::apply_picks( $parsed['rows'], wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification
			$parsed['rows']      = $done['rows'];
			$parsed['truncated'] = $parsed['truncated'] || ! empty( $_POST['aiww_cut'] ); // phpcs:ignore WordPress.Security.NonceVerification
		} else {
			// Only the picker may say "left out": in someone's own file 0000 is an empty code.
			foreach ( $parsed['rows'] as &$row ) {
				$row['code'] = self::LEFT_OUT === $row['code'] ? '' : $row['code'];
			}
			unset( $row );
		}
		// The list stays in the box, so nobody has to paste it again to change it.
		return str_replace( '</textarea>', esc_textarea( self::roster_csv( $parsed['rows'] ) ) . '</textarea>', $h ) . self::workforce_report( $parsed, self::analyse( $parsed['rows'], $ads ), $ads, null, $done );
	}

	/** Rows of the example role list: the header, then fictional roles. */
	public static function example_rows() {
		return array(
			array( 'role', 'headcount', 'team', 'anzsco' ),
			array( 'Software developer', '14', 'Technology', '2613' ),
			array( 'Accounts payable officer', '6', 'Finance', '' ),
			array( 'Customer service officer', '40', 'Service centre', '' ),
			array( 'Registered nurse', '12', 'Clinical', '' ),
		);
	}

	/** The file format, shown as the spreadsheet it would be, with the same rows to download. */
	private static function example_file() {
		$rows = self::example_rows();
		$csv  = implode( "\r\n", array_map( static function ( $r ) {
			return implode( ',', $r );
		}, $rows ) ) . "\r\n";
		$h = '<div class="aiww-emp-eg"><div class="aiww-emp-way-h"><h4>' . esc_html__( 'Example file', 'ai-workwatch' ) . '</h4><a class="aiww-emp-dl" download="workforce-example.csv" href="data:text/csv;charset=utf-8;base64,' . esc_attr( base64_encode( $csv ) ) . '">' . AIWW_Icons::line( 'table' ) . esc_html__( 'Download example CSV', 'ai-workwatch' ) . '</a></div><table class="aiww-table"><thead><tr>';
		foreach ( $rows[0] as $c ) {
			$h .= '<th scope="col">' . esc_html( $c ) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 1 ) as $r ) {
			$h .= '<tr><td>' . implode( '</td><td>', array_map( 'esc_html', $r ) ) . '</td></tr>';
		}
		return $h . '</tbody></table><p class="aiww-note">' . esc_html( sprintf( __( 'Only the role column is required. Without a headcount, each row counts as one person. Team and anzsco (the four-digit occupation code) are optional, and any other column is ignored. Up to %s roles.', 'ai-workwatch' ), number_format_i18n( self::ROSTER_MAX ) ) ) . '</p></div>';
	}

	/**
	 * The report is kept to the automation and augmentation split and the
	 * role list behind it. Anything deeper belongs to the planner. $example is
	 * the finished cross-check to show for a fictional organisation on the
	 * Examples tab, in place of the link to the planner and the live one.
	 */
	public static function workforce_report( array $parsed, array $a, $ads, $example = null, $done = null ) {
		$occ = self::occupations();
		$pt  = self::patterns();
		$cover = $a['headcount'] ? $a['matched'] / $a['headcount'] : 0;
		$h     = '<div id="aiww-emp-results" class="aiww-emp-results">' . self::print_workforce( $a, $cover );
		$part  = (bool) $a['unmatched'];
		if ( null === $example || $part ) {
			$h .= self::coverage_panel( $a, $done );
		}
		if ( null === $example ) {
			$h .= self::fix_panel( $a, $parsed );
		}
		if ( $part ) {
			$h .= self::unmatched_print( $a );
		}
		if ( $parsed['truncated'] ) {
			$h .= '<p class="aiww-stale">' . esc_html( sprintf( __( 'Only the first %s roles were read.', 'ai-workwatch' ), number_format_i18n( self::ROSTER_MAX ) ) ) . '</p>';
		}
		if ( $parsed['ignored'] ) {
			$h .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Columns ignored and not read: %s.', 'ai-workwatch' ), implode( ', ', $parsed['ignored'] ) ) ) . '</p>';
		}
		$h    .= '<section class="aiww-panel aiww-panel-hero" id="aiww-emp-glance"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'overview' ) . ( $part && $a['matched'] ? esc_html( sprintf( __( 'Matched people only: %1$s of %2$s', 'ai-workwatch' ), self::num( $a['matched'] ), self::num( $a['headcount'] ) ) ) : esc_html__( 'Your workforce at a glance', 'ai-workwatch' ) ) . '</h3>'
			. '<span class="aiww-emp-actions"><button type="button" class="aiww-linkbtn" onclick="window.print()">' . AIWW_Icons::line( 'briefings' ) . esc_html__( 'Print or save as PDF', 'ai-workwatch' ) . '</button> <a download="workforce-ai-exposure.csv" href="data:text/csv;charset=utf-8;base64,' . esc_attr( base64_encode( "\xEF\xBB\xBF" . self::csv( $a ) ) ) . '">' . AIWW_Icons::line( 'table' ) . esc_html__( 'Download CSV', 'ai-workwatch' ) . '</a></span></div>';
		$h .= '<p>' . esc_html( sprintf( __( '%1$s people in %2$s roles. %3$s of them are in roles matched to an occupation.', 'ai-workwatch' ), self::num( $a['headcount'] ), number_format_i18n( $a['roles'] ), self::share( $cover ) ) ) . '</p>';
		if ( null !== $a['auto'] ) {
			$who = $part ? sprintf( __( 'averaged across only the %1$s of %2$s people matched so far', 'ai-workwatch' ), self::num( $a['matched'] ), self::num( $a['headcount'] ) ) : __( 'averaged across your people', 'ai-workwatch' );
			$h  .= '<div class="aiww-emp-meters">'
				. self::meter( 'auto', $a['auto'], self::band( $a['auto'] ), sprintf( __( 'How well AI could potentially do the tasks on its own, rated 0 to 1 and %s. Not a share of hours.', 'ai-workwatch' ), $who ) )
				. self::meter( 'aug', $a['aug'], self::band( $a['aug'] ), sprintf( __( 'How well AI could help your people with their tasks, rated 0 to 1 and %s. Not a share of hours.', 'ai-workwatch' ), $who ) ) . '</div>';
		}
		if ( $a['matched'] ) {
			// Shares of everyone on the list, so people who are not matched take up their own room.
			$parts = array();
			foreach ( $pt as $k => $p ) {
				$parts[ $k ] = array( $p['label'], $a['patterns'][ $k ], self::badge( $k ), $p['short'] );
			}
			if ( $part ) {
				$parts['none'] = array( __( 'Not assessed', 'ai-workwatch' ), $a['headcount'] - $a['matched'], '<span class="aiww-emp-pat is-none">' . esc_html__( 'Not assessed', 'ai-workwatch' ) . '</span>', __( 'Not matched to an occupation, so nothing is known about them', 'ai-workwatch' ) );
			}
			$h .= '<div class="aiww-emp-split" role="img" aria-label="' . esc_attr( implode( ', ', array_map( static function ( $x ) use ( $a ) {
				return $x[0] . ' ' . self::share( $x[1] / $a['headcount'] );
			}, $parts ) ) ) . '">';
			foreach ( $parts as $k => $x ) {
				if ( $x[1] > 0 ) {
					$h .= '<i class="is-' . esc_attr( $k ) . '" style="width:' . esc_attr( round( 100 * $x[1] / $a['headcount'], 1 ) ) . '%"></i>';
				}
			}
			$h .= '</div><ul class="aiww-emp-key">';
			foreach ( $parts as $x ) {
				$h .= '<li>' . $x[2] . ' <strong>' . esc_html( self::share( $x[1] / $a['headcount'] ) ) . '</strong> ' . esc_html( sprintf( 1.0 === (float) $x[1] ? __( '(%s person)', 'ai-workwatch' ) : __( '(%s people)', 'ai-workwatch' ), self::num( $x[1] ) ) ) . ' · ' . esc_html( $x[3] ) . '</li>';
			}
			$h .= '</ul>';
			if ( $a['range'] ) {
				$h .= '<p class="aiww-note">' . esc_html( self::range_note( $a['range'], $cover ) ) . '</p>';
			}
		}
		$h .= '<p class="aiww-note">' . esc_html( self::average_note() ) . '</p>' . self::fair_work() . '</section>';

		// The detail lives in the planner, so the report says where to go next.
		$h .= null !== $example ? '' : '<section class="aiww-panel aiww-emp-next"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'growth' ) . esc_html__( 'Want the detail?', 'ai-workwatch' ) . '</h3></div><p>'
			. esc_html__( 'This is the basic picture. The Detailed workplace planner takes the same roles and works through tasks, time, costs, savings and AI readiness.', 'ai-workwatch' ) . '</p><p>' . self::planner_link( $a ) . '</p></section>';

		// Every role.
		$h .= '<section class="aiww-panel"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'table' ) . esc_html( $part ? __( 'Every matched role', 'ai-workwatch' ) : __( 'Every role', 'ai-workwatch' ) ) . '</h3></div>'
			. '<div class="aiww-tablectl"><input type="search" class="aiww-search" data-aiww-filter placeholder="' . esc_attr__( 'Search roles, teams or occupations…', 'ai-workwatch' ) . '" aria-label="' . esc_attr__( 'Search roles', 'ai-workwatch' ) . '"></div>'
			. '<div class="aiww-scroll"><table class="aiww-table" data-aiww-table data-page="25"><thead><tr>'
			. '<th scope="col"><button type="button" data-sort="text">' . esc_html__( 'Role', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col"><button type="button" data-sort="text">' . esc_html__( 'Matched occupation', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col" class="num"><button type="button" data-sort="num">' . esc_html__( 'People', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col" class="num"><button type="button" data-sort="num">' . esc_html__( 'Automation', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col" class="num"><button type="button" data-sort="num">' . esc_html__( 'Augmentation', 'ai-workwatch' ) . '</button></th>'
			. '<th scope="col"><button type="button" data-sort="text">' . esc_html__( 'Pattern', 'ai-workwatch' ) . '</button></th></tr></thead><tbody>';
		foreach ( $a['rows'] as $r ) {
			$o  = $occ[ $r['code'] ];
			$h .= '<tr><td><strong>' . esc_html( $r['role'] ) . '</strong>' . ( '' !== $r['team'] ? '<br><small>' . esc_html( $r['team'] ) . '</small>' : '' ) . '</td>'
				. '<td>' . esc_html( $o['name'] ) . ' <small>' . esc_html( $o['code'] ) . '</small>' . ( 'possible' === $r['confidence'] ? ' ' . self::conf( 'possible' ) : '' ) . ( 'code' === $r['how'] && null === $example ? ' <span class="aiww-emp-conf">' . esc_html__( 'Your choice', 'ai-workwatch' ) . '</span>' : '' ) . '</td>'
				. '<td class="num" data-v="' . esc_attr( $r['count'] ) . '">' . esc_html( self::num( $r['count'] ) ) . '</td>'
				. '<td class="num" data-v="' . esc_attr( $o['auto'] ) . '">' . esc_html( number_format( $o['auto'], 2 ) ) . '</td>'
				. '<td class="num" data-v="' . esc_attr( $o['aug'] ) . '">' . esc_html( number_format( $o['aug'], 2 ) ) . '</td>'
				. '<td>' . self::badge( $r['pattern'] ) . '</td></tr>';
		}
		$h .= '</tbody></table></div><p class="aiww-note" data-aiww-count></p><button type="button" class="aiww-btn" data-aiww-more hidden></button>'
			. '<p class="aiww-note">' . ( null === $example ? esc_html__( 'Matches marked "please check" come from similar titles, not an exact one.', 'ai-workwatch' ) . ' <a class="aiww-fix-link" href="#aiww-fix-done">' . esc_html__( 'Change a match', 'ai-workwatch' ) . '</a>' : esc_html__( 'Matches marked "please check" come from similar titles, not an exact one.', 'ai-workwatch' ) ) . '</p></section>';

		// Optional AI-written commentary, cross-checked by four models; sends only aggregate figures, and only when asked.
		if ( null !== $example ) {
			return $h . $example . '</div>';
		}
		$cc = class_exists( 'AIWW_CrossCheck' ) && $a['matched'] ? AIWW_CrossCheck::panel( AIWW_CrossCheck::facts_from_workforce( $a, $ads ) ) : '';
		if ( '' !== $cc && $part ) {
			$cc = '<p class="aiww-stale aiww-fix-first">' . esc_html( sprintf( __( 'Match your other roles before you run the cross-check below. It can only comment on the %1$s of %2$s people matched so far, and the number of runs is limited.', 'ai-workwatch' ), self::num( $a['matched'] ), self::num( $a['headcount'] ) ) ) . ' <a class="aiww-fix-link" href="#aiww-fix">' . esc_html__( 'Match roles', 'ai-workwatch' ) . '</a></p>' . $cc;
		}
		return $h . $cc . '</div>';
	}

	/* ------------------- Coverage and the occupation picker ------------------- */

	/** "These results cover 3 of your 15 people (20%)." */
	private static function coverage_head( array $a ) {
		if ( ! $a['matched'] ) {
			return __( 'None of your people are matched to an occupation yet, so there are no results to show.', 'ai-workwatch' );
		}
		/* translators: 1: people matched, 2: everyone on the list, 3: percentage */
		return sprintf( __( 'These results cover %1$s of your %2$s people (%3$s).', 'ai-workwatch' ), self::num( $a['matched'] ), self::num( $a['headcount'] ), self::share( $a['matched'] / $a['headcount'] ) );
	}

	private static function coverage_text( array $a ) {
		$left = $a['headcount'] - $a['matched'];
		$n    = count( self::by_title( $a['unmatched'] ) );
		/* translators: 1: number of people, 2: number of job titles */
		return sprintf( __( 'This is not an assessment of your whole organisation. %1$s with %2$s not matched to an occupation, and left out of every exposure score.', 'ai-workwatch' ), 1.0 === $left ? __( '1 person', 'ai-workwatch' ) : sprintf( __( '%s people', 'ai-workwatch' ), self::num( $left ) ), 1 === $n ? __( '1 job title is', 'ai-workwatch' ) : sprintf( __( '%s job titles are', 'ai-workwatch' ), number_format_i18n( $n ) ) );
	}

	/** Who the results cover, first thing above them. */
	private static function coverage_panel( array $a, $done ) {
		$said = '';
		if ( $done ) {
			$said = $done['changed'] ? sprintf( 1 === $done['changed'] ? __( 'Updated: %s job title changed.', 'ai-workwatch' ) : __( 'Updated: %s job titles changed.', 'ai-workwatch' ), number_format_i18n( $done['changed'] ) ) : __( 'Nothing was changed.', 'ai-workwatch' );
			if ( $done['lost'] ) {
				/* translators: %s: what the person typed */
				$said .= ' ' . sprintf( __( 'We could not find one occupation for: %s. Pick from the list, or use a four-digit ANZSCO code.', 'ai-workwatch' ), implode( ', ', array_slice( $done['lost'], 0, 5 ) ) );
			}
			$said = '<p class="aiww-fix-said" role="status">' . esc_html( $said ) . '</p>';
		}
		if ( ! $a['unmatched'] ) {
			return '<div class="aiww-cover is-full">' . $said . '<p><strong>' . esc_html( sprintf( __( 'These results cover everyone on your list: %s people.', 'ai-workwatch' ), self::num( $a['headcount'] ) ) ) . '</strong> <a class="aiww-fix-link" href="#aiww-fix-done">' . esc_html__( 'Check the matches', 'ai-workwatch' ) . '</a></p></div>';
		}
		$c = $a['matched'] / $a['headcount'];
		return '<div class="aiww-cover is-part">' . $said . '<p class="aiww-cover-h"><strong>' . esc_html( self::coverage_head( $a ) ) . '</strong></p>'
			. '<span class="aiww-cover-bar" aria-hidden="true"><i style="width:' . esc_attr( round( 100 * $c, 1 ) ) . '%"></i></span>'
			. '<p>' . esc_html( self::coverage_text( $a ) ) . ( $a['matched'] ? ' <a class="aiww-fix-link" href="#aiww-emp-glance">' . esc_html__( 'Skip to the results so far', 'ai-workwatch' ) . '</a>' : '' ) . '</p></div>';
	}

	/** The roles left out, for the printed report. */
	private static function unmatched_print( array $a ) {
		$h = '<section class="aiww-panel aiww-emp-print-only"><div class="aiww-panel-head"><h3>' . esc_html__( 'Not assessed', 'ai-workwatch' ) . '</h3></div><p>' . esc_html__( 'These job titles are not matched to an occupation. They are left out of the scores, not guessed.', 'ai-workwatch' ) . '</p><ul class="aiww-emp-list">';
		$l = self::by_title( $a['unmatched'] );
		foreach ( array_slice( $l, 0, 50 ) as $u ) {
			$h .= '<li><strong>' . esc_html( $u['role'] ) . '</strong> · ' . esc_html( self::num( $u['count'] ) ) . '</li>';
		}
		return $h . ( count( $l ) > 50 ? '<li>' . esc_html( sprintf( __( 'and %s more', 'ai-workwatch' ), number_format_i18n( count( $l ) - 50 ) ) ) . '</li>' : '' ) . '</ul></section>';
	}

	/** Rows with the same job title together, most people first: one choice covers them all. */
	private static function by_title( array $rows ) {
		$out = array();
		foreach ( $rows as $r ) {
			$k = strtolower( $r['role'] );
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'role' => $r['role'], 'count' => 0.0, 'teams' => array(), 'code' => $r['code'] ?? '', 'how' => $r['how'], 'confidence' => $r['confidence'] ?? 'none' );
			}
			$out[ $k ]['count'] += $r['count'];
			if ( '' !== $r['team'] ) {
				$out[ $k ]['teams'][ $r['team'] ] = true;
			}
		}
		uasort( $out, static function ( $x, $y ) {
			return $y['count'] <=> $x['count'] ?: strcmp( $x['role'], $y['role'] );
		} );
		return $out;
	}

	/** The list as it was read, with any codes: what the picker sends back. */
	public static function roster_csv( array $rows ) {
		$f = fopen( 'php://temp', 'r+' );
		fputcsv( $f, array( 'role', 'headcount', 'team', 'anzsco' ), ',', '"', '\\' );
		foreach ( $rows as $r ) {
			fputcsv( $f, array( $r['role'], $r['count'], $r['team'], $r['code'] ), ',', '"', '\\' );
		}
		rewind( $f );
		$csv = stream_get_contents( $f );
		fclose( $f );
		return $csv;
	}

	/**
	 * Puts the picker's choices into the list. Typed text wins over a ticked
	 * choice when it names one occupation; text that doesn't is reported.
	 * Returns rows, the number of titles changed and the text not found.
	 */
	public static function apply_picks( array $rows, array $in ) {
		$occ  = self::occupations();
		$get  = static function ( $k, $i ) use ( $in ) {
			$v = $in[ $k ][ $i ] ?? '';
			return is_string( $v ) ? sanitize_text_field( $v ) : '';
		};
		$pick = array();
		$lost = array();
		foreach ( array_keys( (array) ( $in['aiww_t'] ?? array() ) ) as $i ) {
			$t = strtolower( $get( 'aiww_t', $i ) );
			$c = $get( 'aiww_pick', $i );
			$q = $get( 'aiww_find', $i );
			if ( '' !== $q ) {
				$m = self::match( $q );
				if ( '' !== $m['code'] ) {
					$c = $m['code'];
				} else {
					$lost[] = $q;
				}
			}
			if ( '' !== $t && ( self::LEFT_OUT === $c || isset( $occ[ $c ] ) ) ) {
				$pick[ $t ] = $c;
			}
		}
		$seen = array();
		foreach ( $rows as &$r ) {
			$t = strtolower( $r['role'] );
			if ( isset( $pick[ $t ] ) ) {
				$now = self::match( $r['role'], $r['code'] );
				if ( $pick[ $t ] !== $now['code'] && ! ( 'left' === $now['how'] && self::LEFT_OUT === $pick[ $t ] ) ) {
					$r['code']  = $pick[ $t ];
					$seen[ $t ] = true;
				}
			}
		}
		unset( $r );
		return array( 'rows' => $rows, 'changed' => count( $seen ), 'lost' => $lost );
	}

	/** Up to three everyday titles in an occupation, so its official name means something. */
	private static function such_as( $code, $skip ) {
		static $by = null;
		if ( null === $by ) {
			$by = array();
			foreach ( (array) ( self::json( 'role-titles.json' )['titles'] ?? array() ) as $t => $c ) {
				if ( strlen( $t ) > 5 ) {
					$by[ $c ][] = (string) $t;
				}
			}
			// Occupations our own list doesn't cover: the ABS's titles.
			$own = $by;
			foreach ( (array) ( self::json( 'official-titles.json' )['titles'] ?? array() ) as $t => $c ) {
				if ( is_string( $c ) && '' !== $c && ! isset( $own[ $c ] ) ) {
					$by[ $c ][] = (string) $t;
				}
			}
		}
		$l = array_values( array_diff( $by[ $code ] ?? array(), array( AIWW_Titles::norm( $skip ) ) ) );
		$n = count( $l );
		$l = $n > 3 ? array( $l[0], $l[ (int) floor( $n / 2 ) ], $l[ $n - 1 ] ) : $l;
		return preg_replace_callback( '/\b(?:hr|it|ict|ndis|whs|ohs|ai|gp|ceo|cfo)\b/', static function ( $m ) {
			return strtoupper( $m[0] );
		}, $l );
	}

	/** One title in the picker: the closest occupations, a search, and "none of these". */
	private static function fix_item( array $u, $i ) {
		$occ  = self::occupations();
		$m    = self::matcher()->match( $u['role'] );
		$l    = array_slice( array_values( array_unique( array_filter( array_merge( array( $u['code'], $m['code'] ), $m['alternatives'] ), static function ( $c ) use ( $occ ) {
			return isset( $occ[ $c ] );
		} ) ) ), 0, AIWW_Titles::CHOICES );
		$team = array_keys( $u['teams'] );
		$now  = 'left' === $u['how'] ? self::LEFT_OUT : $u['code'];
		$why  = array(
			'several'  => __( 'Used for different jobs. Which is closest to the work?', 'ai-workwatch' ),
			'unscored' => __( 'Jobs and Skills Australia has no AI exposure score for this job. Pick the nearest one, or leave it out.', 'ai-workwatch' ),
			'code'     => __( 'You chose this.', 'ai-workwatch' ),
			'left'     => __( 'You left this out.', 'ai-workwatch' ),
		);
		$hint = $why[ $u['how'] ] ?? ( '' !== $u['code'] ? ( 'possible' === $u['confidence'] ? __( 'Matched from a similar title. Please check.', 'ai-workwatch' ) : '' ) : ( $l ? __( 'We don\'t know this title. Is one of these close?', 'ai-workwatch' ) : __( 'We don\'t know this title. Search for a job like it.', 'ai-workwatch' ) ) );
		$who  = ( 1.0 === $u['count'] ? __( '1 person', 'ai-workwatch' ) : sprintf( __( '%s people', 'ai-workwatch' ), self::num( $u['count'] ) ) ) . ( $team ? ' · ' . implode( ', ', array_slice( $team, 0, 3 ) ) . ( count( $team ) > 3 ? ' +' . ( count( $team ) - 3 ) : '' ) : '' );
		$h    = '<fieldset class="aiww-fix-role" data-people="' . esc_attr( $u['count'] ) . '"><legend><strong>' . esc_html( $u['role'] ) . '</strong> <small>' . esc_html( $who ) . '</small></legend>'
			. '<input type="hidden" name="aiww_t[' . (int) $i . ']" value="' . esc_attr( $u['role'] ) . '">' . ( '' !== $hint ? '<p class="aiww-fix-why">' . esc_html( $hint ) . '</p>' : '' ) . '<div class="aiww-fix-opts">';
		$opt  = static function ( $code, $name, $eg ) use ( $i, $now ) {
			return '<label class="aiww-fix-opt"><input type="radio" name="aiww_pick[' . (int) $i . ']" value="' . esc_attr( $code ) . '"' . ( (string) $now === (string) $code ? ' checked' : '' ) . '><span><strong>' . esc_html( $name ) . '</strong>' . ( $eg ? '<small>' . esc_html( $eg ) . '</small>' : '' ) . '</span></label>';
		};
		foreach ( $l as $c ) {
			$eg = self::such_as( $c, $u['role'] );
			$h .= $opt( $c, $occ[ $c ]['name'], $eg ? sprintf( __( 'Such as %s', 'ai-workwatch' ), implode( ', ', $eg ) ) : '' );
		}
		return $h . $opt( self::LEFT_OUT, __( 'None of these fits: leave it out', 'ai-workwatch' ), '' ) . '</div>'
			. '<div class="aiww-fix-find"><label>' . esc_html( $l ? __( 'Something else? Search for a job title, occupation or ANZSCO code', 'ai-workwatch' ) : __( 'Search for a job title, occupation or ANZSCO code', 'ai-workwatch' ) ) . ' <input type="search" name="aiww_find[' . (int) $i . ']" class="aiww-search" autocomplete="off" maxlength="100"></label><ul hidden></ul></div></fieldset>';
	}

	/**
	 * Matches job titles without entering the list again: the list travels
	 * with the form, and nothing is stored. Works without JavaScript;
	 * assets/aiww-fix.js adds the live search and the running total.
	 */
	private static function fix_panel( array $a, array $parsed ) {
		$open = array();
		$left = array();
		foreach ( self::by_title( $a['unmatched'] ) as $u ) {
			if ( 'left' === $u['how'] ) {
				$left[] = $u;
			} else {
				$open[] = $u;
			}
		}
		$done = self::by_title( $a['rows'] );
		uasort( $done, static function ( $x, $y ) {
			return ( 'possible' === $y['confidence'] ) <=> ( 'possible' === $x['confidence'] ) ?: $y['count'] <=> $x['count'];
		} );
		$done = array_merge( $left, array_values( $done ) );
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'aiww-titles', AIWW_URL . 'assets/aiww-titles.js', array(), AIWW_VERSION, true );
			wp_enqueue_script( 'aiww-fix', AIWW_URL . 'assets/aiww-fix.js', array( 'aiww-titles' ), AIWW_VERSION, true );
		}
		$go = '<p class="aiww-fix-go"><button type="submit" name="aiww_roster_go" value="1" class="aiww-btn">' . AIWW_Icons::line( 'exposure' ) . esc_html__( 'Update my results', 'ai-workwatch' ) . '</button> <span class="aiww-fix-live" aria-live="polite"></span></p>';
		$h  = '<form method="post" class="aiww-fix aiww-emp-form" id="aiww-fix" action="' . esc_url( add_query_arg( 'aiww_tab', 'workforce', AIWW_App::url( 'employers' ) ) ) . '#aiww-emp-results" data-matched="' . esc_attr( $a['matched'] ) . '" data-total="' . esc_attr( $a['headcount'] ) . '">'
			. '<input type="hidden" name="aiww_fix" value="1"><input type="hidden" name="aiww_cut" value="' . ( $parsed['truncated'] ? '1' : '' ) . '"><textarea name="aiww_roster" hidden aria-hidden="true">' . esc_textarea( self::roster_csv( $parsed['rows'] ) ) . '</textarea>';
		$i  = 0;
		if ( $open ) {
			$h .= '<section class="aiww-panel aiww-fix-open"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'search' ) . esc_html( sprintf( 1 === count( $open ) ? __( 'Match %s more job title', 'ai-workwatch' ) : __( 'Match %s more job titles', 'ai-workwatch' ), number_format_i18n( count( $open ) ) ) ) . '</h3></div>'
				. '<p>' . esc_html__( 'Pick the occupation closest to the work each person does. Your list is kept, so there is nothing to enter again. Skip any you are unsure about.', 'ai-workwatch' ) . '</p>';
			foreach ( array_slice( $open, 0, self::FIX_MAX ) as $u ) {
				$h .= self::fix_item( $u, $i++ );
			}
			$h .= ( count( $open ) > self::FIX_MAX ? '<p class="aiww-note">' . esc_html( sprintf( __( 'The %1$s titles with the most people are shown. Update your results to see the next ones.', 'ai-workwatch' ), number_format_i18n( self::FIX_MAX ) ) ) . '</p>' : '' ) . $go . '</section>';
		}
		if ( $done ) {
			$h .= '<details class="aiww-panel aiww-fix-done" id="aiww-fix-done"><summary class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'table' ) . esc_html__( 'Check or change the titles already matched', 'ai-workwatch' ) . ' (' . esc_html( number_format_i18n( count( $done ) ) ) . ')</h3></summary><div>';
			foreach ( array_slice( $done, 0, self::FIX_MAX ) as $u ) {
				$h .= self::fix_item( $u, $i++ );
			}
			$h .= ( count( $done ) > self::FIX_MAX ? '<p class="aiww-note">' . esc_html( sprintf( __( 'The first %s are shown. For the others, add an "anzsco" column with the four-digit code to your list.', 'ai-workwatch' ), number_format_i18n( self::FIX_MAX ) ) ) . '</p>' : '' ) . $go . '</div></details>';
		}
		$data = wp_json_encode( array( 'occ' => array_map( static function ( $o ) {
			return $o['name'];
		}, self::occupations() ), 'titles' => self::titles() ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE );
		return $h . '</form><script type="application/json" id="aiww-fix-data">' . $data . '</script>';
	}

	/** Whether the plans panel is on the page. */
	private static function show_pricing() {
		return AIWW_Settings::get( 'employer_show_pricing' ) && self::plans();
	}

	/** Always shown while the split is on, so nobody meets a price at the end. */
	private static function pricing_panel() {
		$plans = self::plans();
		if ( ! self::split() && ! self::show_pricing() ) {
			return '';
		}
		$h = '<section id="aiww-emp-pricing" class="aiww-panel aiww-emp-plans"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'employer' ) . esc_html__( 'Plans', 'ai-workwatch' ) . '</h3></div><div class="aiww-emp-plan-grid">';
		foreach ( $plans as $p ) {
			$h .= '<div class="aiww-emp-plan"><h4>' . esc_html( $p['name'] ) . '</h4><p class="aiww-num">' . esc_html( $p['price'] ) . '</p><p>' . esc_html( $p['text'] ) . '</p></div>';
		}
		$h .= '</div>' . self::included_table();
		return $h . ( self::split() ? self::offer_links( self::tool_url( 'examples' ) ) : '<p class="aiww-note">' . esc_html__( 'Every feature is free while the employer tools are in preview.', 'ai-workwatch' ) . '</p>' ) . '</section>';
	}

	private static function method_panel() {
		$n = count( self::evidence() );
		return '<details id="aiww-emp-method" class="aiww-panel aiww-emp-more"><summary class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'methodology' ) . esc_html__( 'How this works and what it can tell you', 'ai-workwatch' ) . '</h3></summary><div class="aiww-emp-more-in">' . self::about() . '<dl class="aiww-gloss">'
			. '<div><dt>' . esc_html__( 'Matching your titles', 'ai-workwatch' ) . '</dt><dd>' . esc_html( sprintf( __( 'Each title is matched to one of %1$s Australian occupations (ANZSCO v1.3 unit groups) using about %2$s job titles: the Australian Bureau of Statistics\'s official title lists, plus everyday titles we added with AI assistance. Sharing a word such as "manager" is never enough. A title used for several jobs, such as "case manager", is not matched: you are shown the choices. The match is always shown so you can change it, and a four-digit ANZSCO code overrides it.', 'ai-workwatch' ), number_format_i18n( count( self::occupations() ) ), number_format_i18n( round( count( self::titles() ), -2 ) ) ) ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Automation exposure', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'From Jobs and Skills Australia\'s Generative AI Capacity Study (2025): how well generative AI could potentially do an occupation\'s tasks on its own, rated from 0 to 1 and averaged over the tasks. It is not a share of tasks or working hours. JSA calls 0.7 and above high, 0.5 to 0.7 medium, 0.25 to 0.5 low and below 0.25 very low.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Augmentation exposure', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'From the same study: how well AI could help a person with the tasks, on the same scale.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Redesign, Augment, Human-centred', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'Our grouping of the two scores: Redesign when automation exposure is 0.5 or more; Augment when automation is lower but augmentation is 0.5 or more; Human-centred when both are below 0.5. It is a planning aid, not a JSA category.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'What exposure is not', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'Exposure measures what the technology could do, not what employers will do, and not the chance of losing a job. Studies using national payroll data in Denmark, Finland, the US and Australia find little effect on total employment so far, with clearer effects on hiring of young workers, freelancers and task content.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Link to our own research', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'The results pages read the verdicts of the tracker\'s own hypothesis tests directly, so when a verdict changes, the advice here changes with it. While a test is inconclusive the tools say so and do not treat its estimate as an effect. The Detailed workplace planner also compares a plan\'s time savings with what studies have measured in real workplaces.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Which research is used', 'ai-workwatch' ) . '</dt><dd>' . esc_html( sprintf( __( '%d studies: randomised trials, studies of payroll or job-ad records, and official Australian reports, each labelled peer-reviewed, working paper or report, with its limits. No news articles, vendor claims or opinion surveys. Summaries are written with AI assistance and checked against the original; follow the links before relying on them.', 'ai-workwatch' ), $n ) ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Workplace law', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'The tools do not give legal or industrial relations advice and include no consultation templates. Any change to roles, duties, hours or headcount is subject to the Fair Work Act, modern awards and enterprise agreements, including consultation about major workplace change, and to work health and safety law. Employers need their own Fair Work or employment-law advice.', 'ai-workwatch' ) . '</dd></div>'
			. '<div><dt>' . esc_html__( 'Your data', 'ai-workwatch' ) . '</dt><dd>' . esc_html__( 'Nothing you enter is saved or sent to any other service, and no AI model calculates anything. Results are calculated on this site from the published data each time. The optional AI cross-check of the workforce report sends only summary figures and official occupation names, and only when you start it; code checks every number it writes against the report.', 'ai-workwatch' ) . '</dd></div>'
			. '</dl></div></details>';
	}
}
