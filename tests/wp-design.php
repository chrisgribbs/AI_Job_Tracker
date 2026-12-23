<?php
// Run inside WordPress with data loaded: wp eval-file tests/wp-design.php
// Checks the v0.10 design pass: help guide, section tips, plain-language findings,
// chart axes and yearly change, the sortable occupations table and the admin help.
if ( ! class_exists( 'AIWW_Admin' ) ) {
	require_once AIWW_DIR . 'includes/class-aiww-admin.php';
}
$GLOBALS['F'] = 0;
function ok( $c, $m ) { echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $GLOBALS['F']++; } }

// Period helpers.
ok( AIWW_Public::period( '2026-11' ) === 'Nov 2026', 'monthly period reads as Nov 2026' );
ok( AIWW_Public::period( '2026-Q3' ) === 'Sep qtr 2026', 'quarterly period reads as Sep qtr 2026' );
ok( AIWW_Public::period( '2026' ) === '2026', 'other periods are left alone' );
ok( AIWW_Public::year_before( '2026-11' ) === '2025-11' && AIWW_Public::year_before( '2026-Q3' ) === '2025-Q3' && '' === AIWW_Public::year_before( 'x' ), 'year before for months and quarters' );

// The whole app on the overview.
$page = (int) get_option( 'aiww_app_page' );
$GLOBALS['post'] = get_post( $page );
setup_postdata( $GLOBALS['post'] );
$html = AIWW_App::render( array() );
ok( false !== strpos( $html, '<dialog id="aiww-help"' ) && substr_count( $html, 'data-aiww-help' ) >= 3, 'help guide and its openers are on the page' );
ok( false !== strpos( $html, 'class="aiww-gloss"' ) && false !== strpos( $html, 'class="aiww-faq"' ), 'help has a glossary and common questions' );
ok( false !== strpos( $html, 'class="aiww-findings"' ) && false !== strpos( $html, 'What this means' ), 'counter states the outcome in plain words' );
ok( false !== strpos( $html, 'class="aiww-howcount"' ), 'counting notes sit in a collapsible section' );
if ( get_option( 'aiww_occupations' ) ) {
	ok( substr_count( $html, 'class="aiww-risk-list' ) === 2 && strpos( $html, 'aiww-risk' ) < strpos( $html, 'aiww-panel-hero' ), 'overview opens with the 5 most and 5 least exposed jobs' );
}
if ( AIWW_Trends::overview_lines() ) {
	ok( false !== strpos( $html, 'class="aiww-chart aiww-trend-chart"' ) && strpos( $html, 'aiww-trend-chart' ) < strpos( $html, 'aiww-panel-hero' ), 'overview shows trend lines for most and least exposed jobs before the counter' );
}
ok( false === strpos( $html, 'Job cuts where the employer gave no AI reason' ) || false === strpos( substr( $html, strpos( $html, 'Latest AI-linked events' ), 6000 ), 'cat-reductions_not_ai' ), 'overview latest events leave out comparison rounds' );
ok( preg_match( '/<p>' . preg_quote( esc_html__( 'Help and glossary', 'ai-workwatch' ), '/' ) . '|data-aiww-help>Help and glossary/', $html ) === 1, 'footer links to the help guide' );

// Sections: every view renders its "how to read this page" tips, apart from the overview.
foreach ( array_keys( AIWW_App::views() ) as $v ) {
	if ( 'overview' === $v ) {
		continue;
	}
	set_query_var( 'aiww_view', $v );
	$h = AIWW_App::render( array() );
	ok( false !== strpos( $h, 'aiww-view-' . $v ) && ( 'research' === $v || false !== strpos( $h, 'class="aiww-howto"' ) ), "$v has its reading tips" );
	if ( 'statistics' === $v && AIWW_ABS::series() ) {
		ok( substr_count( $h, 'class="aiww-axis"' ) >= 4, 'statistics charts have axis labels' );
		ok( false !== strpos( $h, 'class="aiww-delta' ), 'statistics show the change on a year earlier' );
		ok( false !== strpos( $h, 'class="aiww-figs"' ), 'statistics offer the figures as a table' );
	}
	if ( 'occupations' === $v ) {
		ok( false !== strpos( $h, 'data-aiww-table' ) && false !== strpos( $h, 'data-sort="num"' ), 'occupations table is sortable and paged' );
		ok( false !== strpos( $h, 'class="aiww-expo is-' ), 'exposure scores show as levelled meters' );
	}
	if ( 'research' === $v ) {
		ok( false !== strpos( $h, 'class="aiww-toc"' ), 'research has an on-this-page list' );
	}
}
set_query_var( 'aiww_view', '' );

// Admin: every tab has a one-line purpose and help.
ok( count( AIWW_Admin::TAB_HELP ) === 9, 'every admin tab has help text' );
exit( $GLOBALS['F'] ? 1 : 0 );
