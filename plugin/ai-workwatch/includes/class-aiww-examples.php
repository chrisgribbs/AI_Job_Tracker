<?php
/**
 * Examples tab of WorkWatch Pro: finished, read-only results for fictional
 * organisations, so a visitor sees the complete product before starting.
 * Free, with no sign-in, whatever access the tools themselves need.
 *
 * Nothing here is a cut-down version. Each organisation shows the planner's
 * full report (drawn by assets/aiww-planner.js from its own SAMPLES), the quick
 * workforce analysis and a cross-check, all through the same code that makes
 * the real ones, so the examples change whenever the product does.
 *
 * data/examples.json holds each role list, which must match SAMPLES, and the
 * cross-check. Its facts are real output for that role list, frozen so the
 * wording written about them stays correct. The four passes are illustrative
 * and labelled so; the code check runs on them for real, each time.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Examples {

	private static $data = null;

	/** Organisations whose report includes their sector's limits on AI: the link to them, and a warning for the parts that leave them out. */
	private static function limits( $org ) {
		$l = array(
			'rto'  => array( __( 'What ASQA limits', 'ai-workwatch' ), __( "These two parts do not know ASQA's rules.", 'ai-workwatch' ) ),
			'ndis' => array( __( 'What the NDIS rules mean for AI', 'ai-workwatch' ), __( 'These two parts do not know the NDIS rules.', 'ai-workwatch' ) ),
		);
		return $l[ $org ] ?? null;
	}

	/** Query variable set by the clean addresses: 'index' for the list, or an example's slug. */
	const QUERY_VAR = 'aiww_ex';

	/**
	 * The organisations, in the order shown. Keys match SAMPLES in assets/aiww-planner.js.
	 * First the name and staff line, then what its own page needs to be found in search:
	 * slug (its address, never changed once live), title (at most 65 characters), h1,
	 * desc (70 to 160 characters), intro (shown under the heading) and updated (the date
	 * the example last changed). Title, h1 and desc each say it is fictional. Everything
	 * else follows from this list: address, sitemap, structured data, link preview, links.
	 */
	public static function orgs() {
		return array(
			'ngo' => array(
				__( 'Small community NGO', 'ai-workwatch' ),
				__( '7 staff. Case support and youth programs.', 'ai-workwatch' ),
				'slug' => 'small-charity-ngo',
				'title' => __( 'AI plan for a small charity or NGO: fictional example', 'ai-workwatch' ),
				'h1' => __( 'How could a small charity or NGO use AI? A fictional example', 'ai-workwatch' ),
				'desc' => __( 'A finished AI plan for a fictional Australian community NGO with 7 staff: which tasks AI could help with, what it might cost and how ready the team is.', 'ai-workwatch' ),
				'intro' => __( 'A made-up community organisation with seven staff, where receipts are keyed in by hand and case notes are typed up from handwriting. See which of those tasks AI might help with, what stays with people, what it could cost, and what to sort out before any client data is used.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
			'mower' => array(
				__( 'Mower sales and service shop', 'ai-workwatch' ),
				__( '9 staff. Showroom, workshop and deliveries.', 'ai-workwatch' ),
				'slug' => 'sales-and-repair-shop',
				'title' => __( 'AI for a small sales and repair shop: fictional example', 'ai-workwatch' ),
				'h1' => __( 'How could a sales and repair shop use AI? A fictional example', 'ai-workwatch' ),
				'desc' => __( 'A finished AI plan for a fictional Australian mower shop with 9 staff: invoices, parts lookups, quotes and workshop jobs, with costs and first steps.', 'ai-workwatch' ),
				'intro' => __( 'A made-up mower shop with a showroom, a workshop and nine staff. Supplier invoices are keyed by hand, parts are looked up by phone and catalogue, and some staff already use ChatGPT with no rules. See where AI might save time, how little changes for the mechanics, and what to do first.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
			'fashion' => array(
				__( 'Independent clothing shop', 'ai-workwatch' ),
				__( '11 staff. A store and an online shop.', 'ai-workwatch' ),
				'slug' => 'clothing-shop',
				'title' => __( 'AI for a small clothing shop: fictional example', 'ai-workwatch' ),
				'h1' => __( 'How could a small clothing shop use AI? A fictional example', 'ai-workwatch' ),
				'desc' => __( 'A finished AI plan for a fictional Australian clothing shop with 11 staff: product descriptions, stock, bookkeeping and the shop floor, with costs.', 'ai-workwatch' ),
				'intro' => __( 'A made-up clothing shop with a store, an online shop and eleven staff. Product descriptions are written one by one and stock counts are matched by hand. See how AI might change the online, stock and bookkeeping work, what stays the same on the shop floor, and whether it pays for itself.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
			'community' => array(
				__( 'Community services organisation', 'ai-workwatch' ),
				__( '113 staff. Case management and disability support.', 'ai-workwatch' ),
				'slug' => 'community-services-provider',
				'title' => __( 'AI in community services: fictional 113-staff example', 'ai-workwatch' ),
				'h1' => __( 'How could a community services provider use AI? A fictional example', 'ai-workwatch' ),
				'desc' => __( 'A finished AI workforce plan for a fictional Australian community services provider with 113 staff: case notes, rosters, finance, readiness and costs.', 'ai-workwatch' ),
				'intro' => __( 'A made-up provider of case management and disability support with 113 staff. Progress notes, funder reports and roster changes take up time, and some staff use AI without approval. See how the effect differs between support workers and office teams, and how ready the organisation is.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
			'rto' => array(
				__( 'Registered training organisation', 'ai-workwatch' ),
				__( '20 staff. Trainers, student support and compliance, with ASQA limits.', 'ai-workwatch' ),
				'slug' => 'registered-training-organisation-rto',
				'title' => __( 'AI in an RTO and ASQA\'s limits: fictional example', 'ai-workwatch' ),
				'h1' => __( 'How could an RTO use AI within ASQA\'s limits? A fictional example', 'ai-workwatch' ),
				'desc' => __( 'A finished AI plan for a fictional registered training organisation with 20 staff: what ASQA\'s rules mean for assessment, enrolments, policies and calls.', 'ai-workwatch' ),
				'intro' => __( 'A made-up registered training organisation with 20 staff. See which work AI might take on or speed up, such as enrolments, policies and routine calls, and which work this example keeps for people, such as assessment judgements. It separates what the Standards require, what is ASQA guidance and what was simply a cautious choice.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
			'ndis' => array(
				__( 'NDIS provider', 'ai-workwatch' ),
				__( '25 staff. Disability support, rostering and claims, with NDIS limits.', 'ai-workwatch' ),
				'slug'    => 'ndis-provider',
				'title'   => __( 'AI for NDIS providers: a fictional 25-staff example', 'ai-workwatch' ),
				'h1'      => __( 'How AI could change work at a fictional NDIS provider', 'ai-workwatch' ),
				'desc'    => __( 'A fictional NDIS provider with 25 staff: what AI could do for rostering, progress notes and claims, what people must keep, and what it costs.', 'ai-workwatch' ),
				'intro'   => __( 'This made-up provider has 25 staff who give in-home and community support, run one shared home and coordinate supports. The example goes through every role and shows where AI could save office time, where ordinary software is enough, and which work stays with people. It sets out the NDIS and privacy rules behind each choice, so an owner or manager can compare it with their own service.', 'ai-workwatch' ),
				'updated' => '2026-12-23',
			),
		);
	}

	/** Search copy for an example's page, or for the list of examples when $org is ''. Same fields as AIWW_SEO::copy(), plus intro. */
	public static function copy( $org ) {
		if ( '' === $org ) {
			return array(
				'title' => __( 'Fictional AI workforce plan examples for Australian employers', 'ai-workwatch' ),
				'h1'    => __( 'AI workforce plan examples', 'ai-workwatch' ),
				'desc'  => __( 'Finished AI workforce plans for fictional Australian organisations, from a clothing shop to a training provider: tasks, costs and readiness. Free to read.', 'ai-workwatch' ),
				'intro' => __( 'See exactly what you get before you start: complete, finished results for made-up organisations. Free to read, with no sign-in. Pick the one most like yours.', 'ai-workwatch' ),
			);
		}
		$o = self::orgs()[ $org ];
		return array(
			'title' => $o['title'],
			'h1'    => $o['h1'],
			'desc'  => $o['desc'],
			'intro' => $o['intro'],
		);
	}

	/** Date an example last changed, or the latest of them for the list. */
	public static function updated( $org ) {
		return '' === $org ? max( array_column( self::orgs(), 'updated' ) ) : self::orgs()[ $org ]['updated'];
	}

	/** Link preview image: the example's own if there is one in assets/share, or the shared one. */
	public static function image( $org ) {
		$f = 'assets/share/' . $org . '.png';
		return AIWW_URL . ( '' !== $org && is_readable( AIWW_DIR . $f ) ? $f : 'assets/share/examples.png' ) . '?ver=' . AIWW_VERSION;
	}

	public static function data() {
		if ( null === self::$data ) {
			$path       = AIWW_DIR . 'data/examples.json';
			$d          = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$data = is_array( $d ) && isset( $d['orgs'] ) ? $d['orgs'] : array();
		}
		return self::$data;
	}

	/** Paths under the employers section that belong to the examples => value of QUERY_VAR. */
	public static function paths() {
		$p = array( 'examples' => 'index' );
		foreach ( self::orgs() as $o ) {
			$p[ 'examples/' . $o['slug'] ] = $o['slug'];
		}
		return $p;
	}

	/** Value of QUERY_VAR when the page was reached by a clean address, or ''. */
	public static function routed() {
		$v = get_query_var( self::QUERY_VAR );
		return is_string( $v ) && in_array( $v, self::paths(), true ) ? $v : '';
	}

	/** The organisation asked for, or '' for the list of examples. */
	public static function current() {
		$v = self::routed();
		if ( '' !== $v ) {
			foreach ( self::orgs() as $k => $o ) {
				if ( $v === $o['slug'] ) {
					return $k;
				}
			}
			return '';
		}
		$k = isset( $_GET['aiww_example'] ) && is_string( $_GET['aiww_example'] ) ? $_GET['aiww_example'] : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		return isset( self::orgs()[ $k ] ) ? $k : '';
	}

	/** Address of an example, or of the list when $org is ''. */
	public static function url( $org = '' ) {
		$base = AIWW_App::url( 'employers' );
		if ( get_option( AIWW_App::PAGE_OPT ) && get_option( 'permalink_structure' ) ) {
			return trailingslashit( $base ) . 'examples/' . ( '' !== $org ? self::orgs()[ $org ]['slug'] . '/' : '' );
		}
		return add_query_arg( array_filter( array( 'aiww_tab' => 'examples', 'aiww_example' => $org ) ), $base );
	}

	/** Where an old ?aiww_tab=examples address has moved to, or ''. Anything else in the address, such as a campaign tag, is kept. */
	public static function moved_to() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( ! get_option( 'permalink_structure' ) || 'examples' !== ( $_GET['aiww_tab'] ?? '' ) || ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) || 'employers' !== AIWW_App::view() ) {
			return '';
		}
		$keep = array_filter( array_diff_key( wp_unslash( $_GET ), array_flip( array( 'aiww_tab', 'aiww_example', AIWW_App::QUERY_VAR, 'page_id', 'pagename' ) ) ), 'is_string' );
		// phpcs:enable
		return $keep ? add_query_arg( array_map( 'rawurlencode', $keep ), self::url( self::current() ) ) : self::url( self::current() );
	}

	public static function redirect() {
		$to = AIWW_App::is_app_page() ? self::moved_to() : '';
		if ( '' !== $to ) {
			wp_safe_redirect( $to, 301 );
			exit;
		}
	}

	/** The example's cross-check, put through the same steps as a live run but with stored answers: no model is called. */
	public static function run( $org ) {
		$x   = self::data()[ $org ];
		$run = AIWW_CrossCheck::new_run( $x['facts'] );
		foreach ( array_keys( $run['stages'] ) as $k ) {
			$run = AIWW_CrossCheck::advance( $run, static function ( $model ) use ( $x, $k ) {
				return array( 'data' => $x['passes'][ $k ], 'model' => $model, 'cost' => 0 );
			} );
		}
		return $run;
	}

	/** The quick workforce analysis for the example's role list, with the finished cross-check under it. */
	private static function analysis( $org ) {
		$x    = self::data()[ $org ] ?? null;
		if ( ! $x ) {
			return '';
		}
		$csv  = "role,team,anzsco,headcount\n";
		foreach ( $x['roster'] as $r ) {
			$csv .= implode( ',', $r ) . "\n";
		}
		$ads    = AIWW_Employer::ads();
		$parsed = AIWW_Employer::parse_roster( $csv );
		$cc     = class_exists( 'AIWW_CrossCheck' ) ? AIWW_CrossCheck::panel( $x['facts'], 'workforce', self::run( $org ) ) : '';
		return AIWW_Employer::workforce_report( $parsed, AIWW_Employer::analyse( $parsed['rows'], $ads ), $ads, $cc );
	}

	/** Links to every example, the open one marked. */
	private static function nav( $cur ) {
		$h = '<nav aria-label="' . esc_attr__( 'Example organisations', 'ai-workwatch' ) . '"><ul class="aiww-ex-orgs">';
		foreach ( self::orgs() as $k => $o ) {
			$h .= '<li><a class="aiww-ex-org" href="' . esc_url( self::url( $k ) ) . '"' . ( $k === $cur ? ' aria-current="page"' : '' ) . '><strong>' . esc_html( $o[0] ) . '</strong><small>' . esc_html( $o[1] ) . '</small></a></li>';
		}
		return $h . '</ul></nav>';
	}

	private static function start_panel() {
		return '<section class="aiww-panel aiww-ex-end"><div class="aiww-panel-head"><h3>' . esc_html__( 'Ready to do your own?', 'ai-workwatch' ) . '</h3></div><p>' . esc_html__( 'Your plan starts blank. Nothing from the examples is carried over.', 'ai-workwatch' ) . '</p><p><a class="aiww-btn" href="' . esc_url( AIWW_Employer::tool_url( 'planner' ) ) . '">' . esc_html__( 'Start your own plan', 'ai-workwatch' ) . '</a></p></section>';
	}

	/** The list of examples: a light page of its own, so each example is one step from it. */
	private static function index() {
		$h = '<ul class="aiww-ex-list">';
		foreach ( self::orgs() as $k => $o ) {
			$h .= '<li class="aiww-panel"><h2><a href="' . esc_url( self::url( $k ) ) . '">' . esc_html( $o[0] ) . '</a></h2><p class="aiww-ex-staff">' . esc_html( $o[1] ) . '</p><p>' . esc_html( $o['intro'] ) . '</p></li>';
		}
		return $h . '</ul><section class="aiww-panel"><div class="aiww-panel-head"><h3>' . esc_html__( 'What every example shows', 'ai-workwatch' ) . '</h3></div>'
			. '<p>' . esc_html__( 'A one-page summary, the full report from the Detailed workplace planner and the quick workforce analysis, exactly as a real organisation would get them. You can save the full report as a PDF.', 'ai-workwatch' ) . '</p>'
			. '<p>' . esc_html__( 'The organisations are made up, and so are their staff numbers, costs and ratings. The results show how the tools work. They are not evidence of what AI has done in a real workplace, or a prediction for yours.', 'ai-workwatch' ) . '</p></section>' . self::start_panel();
	}

	public static function view() {
		$cur = self::current();
		if ( '' === $cur ) {
			return self::index();
		}
		wp_enqueue_script( 'aiww-compare', AIWW_URL . 'assets/aiww-compare.js', array(), AIWW_VERSION, true );
		wp_enqueue_script( 'aiww-planner', AIWW_URL . 'assets/aiww-planner.js', array( 'aiww-compare' ), AIWW_VERSION, true );
		// The planner's own data, without the parts that belong to someone's own plan.
		$boot = array_merge( AIWW_Planner::boot_data(), array( 'titles' => (object) array(), 'chat' => '', 'fill' => '', 'payCheck' => '', 'account' => null, 'offer' => null ) );
		$reg  = self::limits( $cur );
		// Task lists come with the page here, because the report is drawn in one go.
		$boot['tasks']  = array();
		$boot['skills'] = array();
		foreach ( array_unique( array_column( self::data()[ $cur ]['roster'], 2 ) ) as $c ) {
			$boot['tasks'][ (string) $c ] = AIWW_Planner::tasks_for( (string) $c );
			$boot['skills'][ (string) $c ] = AIWW_Employer::skills_for( (string) $c );
		}
		$boot['tasks']  = (object) $boot['tasks'];
		$boot['skills'] = (object) $boot['skills'];
		$orgs = self::orgs();
		$cc   = class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' );

		// With the split on, each part says whether it is free, so the examples promise nothing extra.
		$tag = static function ( $feature ) {
			return AIWW_Employer::split() ? ' <span class="aiww-tag">' . ( in_array( $feature, AIWW_Employer::PAID, true ) ? esc_html( AIWW_Employer::paid_plan()['name'] ) : esc_html__( 'Free', 'ai-workwatch' ) ) . '</span>' : '';
		};

		$h  = self::nav( $cur );
		$h .= '<div id="aiww-examples" data-org="' . esc_attr( $cur ) . '" data-boot="aiww-planner-data">';

		$h .= '<section class="aiww-panel aiww-ex-get"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'briefings' ) . esc_html( $orgs[ $cur ][0] ) . '</h3></div>'
			. '<p>' . esc_html__( 'This organisation is made up, and so are its staff numbers, costs and ratings. The results are complete: these are the same pages made for a real organisation. Nothing here can be changed, and any plan you have started is not touched.', 'ai-workwatch' ) . '</p><ul>'
			. '<li><a href="#aiww-ex-summary">' . esc_html__( 'One-page summary', 'ai-workwatch' ) . '</a>' . $tag( 'report' ) . '</li>'
			. '<li><a href="#aiww-ex-report">' . esc_html__( 'Full report', 'ai-workwatch' ) . '</a> ' . esc_html__( 'from the Detailed workplace planner, all 12 sections', 'ai-workwatch' ) . $tag( 'report' ) . '</li>'
			. ( $reg ? '<li><a href="#aiww-ex-rules">' . esc_html( $reg[0] ) . '</a> ' . esc_html__( 'and how each limit changed the task lists', 'ai-workwatch' ) . $tag( 'report' ) . '</li>' : '' )
			. '<li><a href="#aiww-ex-analysis">' . esc_html__( 'Quick workforce analysis', 'ai-workwatch' ) . '</a>' . $tag( 'workforce' ) . '</li>'
			. ( $cc ? '<li><a href="#aiww-cc">' . esc_html__( 'AI cross-check', 'ai-workwatch' ) . '</a> ' . esc_html__( 'by Claude, ChatGPT and Gemini (illustrative wording)', 'ai-workwatch' ) . $tag( 'crosscheck' ) . '</li>' : '' )
			. '</ul><p class="aiww-ex-do"><button type="button" class="aiww-btn" data-ex-do="pdf" hidden>' . esc_html__( 'Print or save the full report as PDF', 'ai-workwatch' ) . '</button>'
			. '<button type="button" class="aiww-btn aiww-btn-quiet" data-ex-do="csv" hidden>' . esc_html__( 'Download results (CSV)', 'ai-workwatch' ) . '</button>'
			. '<button type="button" class="aiww-btn aiww-btn-quiet" data-ex-do="json" hidden>' . esc_html__( 'Download inputs (JSON)', 'ai-workwatch' ) . '</button></p></section>';

		$wait = '<p class="aiww-empty">' . esc_html__( 'The report is drawn in your browser and needs JavaScript.', 'ai-workwatch' ) . '</p>';
		$h   .= '<h2 class="aiww-ex-h" id="aiww-ex-summary">' . esc_html__( 'One-page summary', 'ai-workwatch' ) . '</h2><p class="aiww-ex-sub">' . esc_html__( 'The front page of the report.', 'ai-workwatch' ) . '</p><div class="aiww-ex-paper" data-ex="summary">' . $wait . '</div>';
		$h   .= '<h2 class="aiww-ex-h" id="aiww-ex-report">' . esc_html__( 'Full report', 'ai-workwatch' ) . '</h2><p class="aiww-ex-sub">' . esc_html__( 'Everything behind the summary, as it appears in the PDF. Go to a section:', 'ai-workwatch' ) . '</p><ol class="aiww-ex-toc" data-ex="toc"></ol><div class="aiww-ex-paper" data-ex="report">' . $wait . '</div>';
		$h   .= '<h2 class="aiww-ex-h" id="aiww-ex-analysis">' . ( $cc ? esc_html__( 'Quick workforce analysis and AI cross-check', 'ai-workwatch' ) : esc_html__( 'Quick workforce analysis', 'ai-workwatch' ) ) . '</h2><p class="aiww-ex-sub">' . esc_html__( 'What the shorter tool gives for the same role list, counted in people instead of full-time jobs.', 'ai-workwatch' ) . '</p>'
			. ( $reg ? '<p class="aiww-stale"><strong>' . esc_html( $reg[1] ) . '</strong> ' . esc_html__( 'They use national exposure scores for each occupation, so a high score here does not mean the work may be given to AI.', 'ai-workwatch' ) . ' <a href="#aiww-ex-rules">' . esc_html__( 'Check the limits first', 'ai-workwatch' ) . '</a>.</p>' : '' )
			. self::analysis( $cur );
		$h   .= '</div>' . self::start_panel();
		return $h . '<script type="application/json" id="aiww-planner-data">' . wp_json_encode( $boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>';
	}
}
