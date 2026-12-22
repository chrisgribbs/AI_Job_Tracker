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

	/** The organisations, in the order shown. Keys match SAMPLES in assets/aiww-planner.js. */
	public static function orgs() {
		return array(
			'ngo'       => array( __( 'Small community NGO', 'ai-workwatch' ), __( '7 staff. Case support and youth programs.', 'ai-workwatch' ) ),
			'mower'     => array( __( 'Mower sales and service shop', 'ai-workwatch' ), __( '9 staff. Showroom, workshop and deliveries.', 'ai-workwatch' ) ),
			'fashion'   => array( __( 'Independent clothing shop', 'ai-workwatch' ), __( '11 staff. A store and an online shop.', 'ai-workwatch' ) ),
			'community' => array( __( 'Community services organisation', 'ai-workwatch' ), __( '113 staff. Case management and disability support.', 'ai-workwatch' ) ),
			'rto'       => array( __( 'Registered training organisation', 'ai-workwatch' ), __( '20 staff. Trainers, student support and compliance, with ASQA limits.', 'ai-workwatch' ) ),
			'ndis'      => array(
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

	public static function data() {
		if ( null === self::$data ) {
			$path       = AIWW_DIR . 'data/examples.json';
			$d          = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$data = is_array( $d ) && isset( $d['orgs'] ) ? $d['orgs'] : array();
		}
		return self::$data;
	}

	/** The organisation asked for in the address, or the first. */
	public static function current() {
		$k = isset( $_GET['aiww_example'] ) && is_string( $_GET['aiww_example'] ) ? $_GET['aiww_example'] : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		return isset( self::orgs()[ $k ] ) ? $k : (string) array_key_first( self::orgs() );
	}

	public static function url( $org ) {
		return add_query_arg( array( 'aiww_tab' => 'examples', 'aiww_example' => $org ), AIWW_App::url( 'employers' ) );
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

	public static function view() {
		wp_enqueue_script( 'aiww-planner', AIWW_URL . 'assets/aiww-planner.js', array(), AIWW_VERSION, true );
		// The planner's own data, without the parts that belong to someone's own plan.
		$boot = array_merge( AIWW_Planner::boot_data(), array( 'titles' => (object) array(), 'chat' => '', 'fill' => '', 'payCheck' => '', 'account' => null, 'offer' => null ) );
		$cur  = self::current();
		$reg  = self::limits( $cur );
		// Task lists come with the page here, because the report is drawn in one go.
		$boot['tasks'] = array();
		foreach ( array_unique( array_column( self::data()[ $cur ]['roster'], 2 ) ) as $c ) {
			$boot['tasks'][ (string) $c ] = AIWW_Planner::tasks_for( (string) $c );
		}
		$boot['tasks'] = (object) $boot['tasks'];
		$orgs = self::orgs();
		$cc   = class_exists( 'AIWW_CrossCheck' ) && 'off' !== AIWW_Settings::get( 'crosscheck_access' );

		// With the split on, each part says whether it is free, so the examples promise nothing extra.
		$tag = static function ( $feature ) {
			return AIWW_Employer::split() ? ' <span class="aiww-tag">' . ( in_array( $feature, AIWW_Employer::PAID, true ) ? esc_html( AIWW_Employer::paid_plan()['name'] ) : esc_html__( 'Free', 'ai-workwatch' ) ) . '</span>' : '';
		};

		$h = '<nav aria-label="' . esc_attr__( 'Example organisations', 'ai-workwatch' ) . '"><ul class="aiww-ex-orgs">';
		foreach ( $orgs as $k => $o ) {
			$h .= '<li><a class="aiww-ex-org" href="' . esc_url( self::url( $k ) ) . '"' . ( $k === $cur ? ' aria-current="page"' : '' ) . '><strong>' . esc_html( $o[0] ) . '</strong><small>' . esc_html( $o[1] ) . '</small></a></li>';
		}
		$h .= '</ul></nav><div id="aiww-examples" data-org="' . esc_attr( $cur ) . '" data-boot="aiww-planner-data">';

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
		$h   .= '</div><section class="aiww-panel aiww-ex-end"><div class="aiww-panel-head"><h3>' . esc_html__( 'Ready to do your own?', 'ai-workwatch' ) . '</h3></div><p>' . esc_html__( 'Your plan starts blank. Nothing from the examples is carried over.', 'ai-workwatch' ) . '</p><p><a class="aiww-btn" href="' . esc_url( AIWW_Employer::tool_url( 'planner' ) ) . '">' . esc_html__( 'Start your own plan', 'ai-workwatch' ) . '</a></p></section>';
		return $h . '<script type="application/json" id="aiww-planner-data">' . wp_json_encode( $boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>';
	}
}
