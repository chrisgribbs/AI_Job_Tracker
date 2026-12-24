<?php
/**
 * Short guides to getting a staff list out of common payroll systems, and the
 * official industry figures the planner compares an organisation with.
 *
 * Both are data files kept by hand: data/payroll-guides.json (steps from each
 * vendor's help pages, with the date checked) and data/industry-benchmarks.json
 * (ABS). There is no connection to any payroll system.
 */
defined( 'ABSPATH' ) || exit;

class AIWW_Payroll {

	private static function file( $name ) {
		$path = AIWW_DIR . 'data/' . $name;
		$d    = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_array( $d ) ? $d : array();
	}

	public static function guides() {
		return self::file( 'payroll-guides.json' );
	}

	/** ABS figures by industry and business size, or null. */
	public static function benchmarks() {
		$d = self::file( 'industry-benchmarks.json' );
		return isset( $d['industry'], $d['all'] ) ? $d : null;
	}

	/** The folded panel of guides. $sends is true where the page sends its list to this site. */
	public static function panel( $sends ) {
		$g = self::guides();
		if ( empty( $g['systems'] ) ) {
			return '';
		}
		$h = '<details id="aiww-payroll" class="aiww-panel aiww-emp-more"><summary class="aiww-panel-head"><h3>' . AIWW_Icons::line( 'table' ) . esc_html__( 'Get a staff list from your payroll system', 'ai-workwatch' ) . '</h3></summary><div class="aiww-emp-more-in">'
			. '<p>' . esc_html__( 'You need one line for each person, with their job title. Team and weekly hours help too. People with the same job title and team are added up for you.', 'ai-workwatch' ) . '</p>'
			. '<p class="aiww-stale"><strong>' . esc_html__( 'Delete the personal details first.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Payroll files can hold names, dates of birth, tax file numbers and bank details. Before you upload, delete every column except job title, team and weekly hours.', 'ai-workwatch' ) . ' '
			. ( $sends ? esc_html__( 'As a second check, your browser cuts the file down to roles, headcount and team, and only those are sent to this site.', 'ai-workwatch' ) : esc_html__( 'The planner reads the file in your browser, keeps only the columns it uses and does not send the file anywhere.', 'ai-workwatch' ) ) . '</p>'
			. '<div class="aiww-pay-list">';
		foreach ( $g['systems'] as $s ) {
			$h .= '<details class="aiww-pay-guide"><summary>' . esc_html( $s['name'] ) . '</summary><ol>';
			foreach ( $s['steps'] as $x ) {
				$h .= '<li>' . esc_html( $x ) . '</li>';
			}
			$h  .= '</ol><p><strong>' . esc_html__( 'Keep:', 'ai-workwatch' ) . '</strong> ' . esc_html( $s['keep'] ) . '</p><p>' . esc_html( $s['note'] ) . '</p>';
			$src = array();
			foreach ( $s['sources'] as $x ) {
				$src[] = '<a href="' . esc_url( $x[1] ) . '" target="_blank" rel="noopener">' . esc_html( $x[0] ) . '</a>' . ( '' !== $x[2] ? ' (' . esc_html( $x[2] ) . ')' : '' );
			}
			$h .= ( $src ? '<p class="aiww-note">' . esc_html__( 'Source:', 'ai-workwatch' ) . ' ' . implode( '; ', $src ) . '</p>' : '' ) . '</details>';
		}
		return $h . '</div><ul class="aiww-emp-list"><li>' . esc_html__( 'Weekly hours become full-time equivalent by dividing by 38, up to one full-time job each.', 'ai-workwatch' ) . '</li><li>' . esc_html__( 'If your file has no hours, the planner counts each person as full time and asks you to check.', 'ai-workwatch' ) . '</li><li>' . esc_html__( 'Anyone with a finish date in the past is left out.', 'ai-workwatch' ) . '</li></ul>'
			. '<p class="aiww-note">' . esc_html( sprintf( __( 'Steps taken from each company\'s own help pages, last checked %s. We have not tried them inside each product, and menus change. These companies are not connected with this site.', 'ai-workwatch' ), $g['checked'] ) ) . '</p></div></details>';
	}
}
