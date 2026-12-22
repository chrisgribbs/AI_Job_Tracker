<?php
/**
 * The link between the research tracker and the employer tools.
 *
 * Reads the verdicts of the tracker's own hypothesis tests (data/hypotheses.json,
 * synced by AIWW_Panel) and says what each one means for workforce planning, so
 * that when a verdict changes the employer tools change with it. Also holds the
 * measured benchmarks a plan's time savings are compared with
 * (data/role-evidence.json, "benchmarks").
 */
defined( 'ABSPATH' ) || exit;

class AIWW_Evidence {

	/**
	 * Tests with a planning meaning: the question in an employer's words and
	 * what each verdict means for a plan. H3 is left out because its two halves
	 * cannot be told apart in this data, and H6 because it checks the method.
	 */
	private static function meanings() {
		return array(
			'H1' => array(
				'ask'          => __( 'Are AI-exposed occupations growing more slowly in Australia?', 'ai-workwatch' ),
				'inconclusive' => __( 'Not established. A high exposure score is not, on its own, a reason to plan for fewer people.', 'ai-workwatch' ),
				'rejected'     => __( 'No effect of a size that matters was found. Exposure is a reason to look at tasks, not headcount.', 'ai-workwatch' ),
				'supported'    => __( 'Yes, against their own earlier path. This is a national pattern and does not say what will happen in your organisation.', 'ai-workwatch' ),
			),
			'H2' => array(
				'ask'          => __( 'Are young workers in exposed occupations hit harder?', 'ai-workwatch' ),
				'inconclusive' => __( 'Not established in Australia. Protecting entry-level roles is a precaution based on US data.', 'ai-workwatch' ),
				'rejected'     => __( 'No gap of a size that matters was found in Australia, unlike in US payroll data.', 'ai-workwatch' ),
				'supported'    => __( 'Yes. Check your entry-level roles first and keep a way in for new starters.', 'ai-workwatch' ),
			),
			'H4' => array(
				'ask'          => __( 'Do job ads for exposed occupations fall first?', 'ai-workwatch' ),
				'inconclusive' => __( 'Not established. Read a fall in job ads as a sign of the wider hiring market, not of AI.', 'ai-workwatch' ),
				'rejected'     => __( 'No effect of a size that matters was found. Read job ads as a sign of the wider hiring market.', 'ai-workwatch' ),
				'supported'    => __( 'Yes. Falling ads for an exposed occupation are worth watching as an early sign.', 'ai-workwatch' ),
			),
			'H5' => array(
				'ask'          => __( 'Are hours changing in exposed occupations?', 'ai-workwatch' ),
				'inconclusive' => __( 'Not established. Do not assume AI will shorten or lengthen hours.', 'ai-workwatch' ),
				'rejected'     => __( 'No change of a size that matters was found. Do not build a plan on AI changing hours.', 'ai-workwatch' ),
				'supported'    => __( 'Yes. Check workloads and hours in exposed roles as you bring AI in.', 'ai-workwatch' ),
			),
			'H8' => array(
				'ask'          => __( 'Does the gap widen as AI becomes more capable?', 'ai-workwatch' ),
				'inconclusive' => __( 'Not established. More capable AI has not yet shown up as a growing gap, so do not scale up a plan just because the tools improve.', 'ai-workwatch' ),
				'rejected'     => __( 'No widening of a size that matters was found. Base plans on what you measure, not on new AI releases.', 'ai-workwatch' ),
				'supported'    => __( 'Yes. Review your plan more often, because the effect has grown with AI capability.', 'ai-workwatch' ),
			),
		);
	}

	public static function verdict_label( $v ) {
		$t = array(
			'supported'    => __( 'Supported', 'ai-workwatch' ),
			'rejected'     => __( 'No effect found', 'ai-workwatch' ),
			'inconclusive' => __( 'Inconclusive', 'ai-workwatch' ),
			'unproven'     => __( 'Supported, but the method check did not pass', 'ai-workwatch' ),
		);
		return $t[ $v ] ?? $v;
	}

	/**
	 * The tracker's own results with a planning meaning, by id. Under the rules
	 * fixed in advance, H1 to H5 count only if the placebo check (H6) came out
	 * Rejected, so a Supported result without it is held back as "unproven" and
	 * carries the inconclusive meaning.
	 */
	public static function tests() {
		$hy = class_exists( 'AIWW_Panel' ) ? (array) ( AIWW_Panel::questions()['hypotheses'] ?? array() ) : array();
		$by = array();
		foreach ( $hy as $h ) {
			if ( ! empty( $h['result']['verdict'] ) ) {
				$by[ $h['id'] ] = $h;
			}
		}
		$clean = 'rejected' === ( $by['H6']['result']['verdict'] ?? '' );
		$out   = array();
		foreach ( self::meanings() as $id => $m ) {
			if ( ! isset( $by[ $id ] ) ) {
				continue;
			}
			$r = $by[ $id ]['result'];
			$v = 'supported' === $r['verdict'] && ! $clean && 'H8' !== $id ? 'unproven' : $r['verdict'];
			$out[ $id ] = array(
				'id'       => $id,
				'ask'      => $m['ask'],
				'verdict'  => $v,
				'label'    => self::verdict_label( $v ),
				'means'    => $m[ 'unproven' === $v ? 'inconclusive' : $v ],
				'estimate' => (string) ( $r['estimate'] ?? '' ),
				'date'     => (string) ( $r['date'] ?? '' ),
			);
		}
		return $out;
	}

	/** Date of the latest test result, or ''. */
	public static function updated() {
		$d = array_filter( array_column( self::tests(), 'date' ) );
		return $d ? max( $d ) : '';
	}

	/** One sentence on how a test bears on a piece of advice, or '' if it has not been run. */
	public static function line( $id ) {
		$v = self::tests()[ $id ]['verdict'] ?? '';
		$v = 'unproven' === $v ? 'inconclusive' : $v;
		$t = array(
			'H2' => array(
				'inconclusive' => __( 'Our own Australian test for young workers is inconclusive, so treat this as a precaution.', 'ai-workwatch' ),
				'rejected'     => __( 'Our own Australian test found no gap for young workers of a size that matters.', 'ai-workwatch' ),
				'supported'    => __( 'Our own Australian test supports this.', 'ai-workwatch' ),
			),
			'H4' => array(
				'inconclusive' => __( 'Our own Australian test of job ads is inconclusive.', 'ai-workwatch' ),
				'rejected'     => __( 'Our own Australian test found no job-ad effect of a size that matters.', 'ai-workwatch' ),
				'supported'    => __( 'Our own Australian test of job ads supports this.', 'ai-workwatch' ),
			),
		);
		return $t[ $id ][ $v ] ?? '';
	}

	/** Measured time savings and output gains, each with the study it comes from. */
	public static function benchmarks() {
		$by = array();
		foreach ( AIWW_Employer::evidence() as $s ) {
			$by[ $s['id'] ] = $s;
		}
		$add = static function ( $b ) use ( $by ) {
			$s = $by[ $b['study'] ?? '' ] ?? null;
			return $s && is_numeric( $b['pct'] ?? null ) ? array( 'pct' => (float) $b['pct'], 'where' => (string) $b['where'], 'title' => $s['title'], 'url' => $s['url'] ) : null;
		};
		$d = AIWW_Employer::benchmark_data();
		return array(
			'people' => array_filter( (array) ( $d['people'] ?? array() ), 'is_array' ),
			'skills' => array_filter( (array) ( $d['skills'] ?? array() ), 'is_array' ),
			'time' => $add( (array) ( $d['time_saved'] ?? array() ) ),
			'gain' => array_values( array_filter( array_map( $add, (array) ( $d['output_gain'] ?? array() ) ) ) ),
		);
	}

	/** The tests as a panel for the employer results pages. */
	public static function panel() {
		$tests = self::tests();
		if ( ! $tests ) {
			return '';
		}
		$h = '<section class="aiww-panel aiww-emp-tests"><div class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'methodology' ) . esc_html__( 'What our own Australian tests show so far', 'ai-workwatch' ) . '</h3></div>'
			. '<p>' . esc_html__( 'These come from the research tracker behind this tool and change here when a result changes.', 'ai-workwatch' ) . '</p>'
			. '<div class="aiww-scroll"><table class="aiww-table"><thead><tr><th scope="col">' . esc_html__( 'Question', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'Result', 'ai-workwatch' ) . '</th><th scope="col">' . esc_html__( 'What it means for your plan', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( $tests as $t ) {
			$h .= '<tr><td>' . esc_html( $t['ask'] ) . ' <small>' . esc_html( $t['id'] ) . '</small></td><td><strong>' . esc_html( $t['label'] ) . '</strong></td><td>' . esc_html( $t['means'] ) . '</td></tr>';
		}
		return $h . '</tbody></table></div><p class="aiww-note">' . esc_html__( 'Inconclusive means the data cannot yet tell a small effect from none. It does not mean there is no effect.', 'ai-workwatch' )
			. ' <a href="' . esc_url( AIWW_App::url( 'research' ) ) . '">' . esc_html__( 'See the figures and method', 'ai-workwatch' ) . '</a></p></section>';
	}
}
