<?php
/**
 * Careers and New jobs, with WordPress stubbed: data files clean up as
 * expected, links without a source are dropped, and both views render.
 * Run: php tests/guidance.php [out-dir]  (out-dir saves the HTML for a look)
 */
define( 'ABSPATH', '/' );
$OPT = array();
function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s ); }
function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url_raw( $s, $p = null ) { return preg_match( '#^https?://[^\s"<>]+$#i', (string) $s ) ? (string) $s : ''; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_unslash( $s ) { return $s; }
function add_query_arg( $k, $v ) { return '?' . $k . '=' . $v; }
function number_format_i18n( $n ) { return number_format( $n ); }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; }
function update_option( $k, $v ) { global $OPT; $OPT[ $k ] = $v; }
function is_wp_error( $x ) { return false; }
function add_shortcode() {}
function shortcode_atts( $d, $a ) { return array_merge( $d, (array) $a ); }
function wp_enqueue_style() {}
class AIWW_Events { public static function stats() { return array( 'created_total' => 0 ); } }
$EV_CATS = array();
class AIWW_Public { public static function events( $a ) { global $EV_CATS; return in_array( $a['category'], $EV_CATS, true ) ? '<article class="aiww-event cat-' . $a['category'] . '">x</article>' : '<p class="aiww-empty">none</p>'; } }
class AIWW_App {
	public static function views() { return array( 'overview' => 1, 'occupations' => 1, 'new-jobs' => 1, 'research' => 1, 'careers' => 1 ); }
	public static function url( $v ) { return '/ai-jobs-tracker/' . $v . '/'; }
}
class AIWW_Feed { public static function save( $k, array $v ) { update_option( $k, $v ); } public static function fetch_json( $p ) { return json_decode( file_get_contents( __DIR__ . '/../' . $p ), true ); } }
require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-guidance.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$raw = json_decode( file_get_contents( __DIR__ . '/../data/guidance.json' ), true );
$cr  = json_decode( file_get_contents( __DIR__ . '/../data/creation.json' ), true );
ok( is_array( $raw ) && is_array( $cr ), 'both data files are valid JSON' );

$r = AIWW_Guidance::sync( array( 'errors' => array() ) );
$g = get_option( AIWW_Guidance::GUIDANCE_OPT );
$c = get_option( AIWW_Guidance::CREATION_OPT );
ok( 3 === $r['guidance'] && ! $r['errors'], 'sync loads three audiences' );
ok( count( $g['facts'] ) === count( $raw['facts'] ), 'every fact in the file has a source and is kept' );
ok( count( $c['signals'] ) === count( $cr['signals'] ) && count( $c['roles'] ) === count( $cr['roles'] ), 'every signal and role has a source and is kept' );
$ids = array_column( $g['audiences'], 'id' );
ok( array( 'worker', 'school', 'tertiary' ) === $ids, 'audiences are worker, school, tertiary' );

// Sourcing rules.
$bad = AIWW_Guidance::clean_creation( array( 'signals' => array( array( 'label' => 'x', 'value' => '1' ), array( 'label' => 'y', 'value' => '2', 'url' => 'javascript:alert(1)' ) ), 'roles' => array( array( 'title' => 'z' ) ) ) );
ok( ! $bad['signals'] && ! $bad['roles'], 'signals and roles without a real source link are dropped' );
$bad = AIWW_Guidance::clean_guidance( array( 'facts' => array( array( 'text' => 'claim' ) ), 'audiences' => array( array( 'id' => 'a', 'label' => 'A', 'steps' => array( array( 'title' => 't', 'links' => array( array( 'label' => 'l', 'url' => '#occupations' ), array( 'label' => 'm', 'url' => 'ftp://x' ) ) ) ) ) ) ) );
ok( ! $bad['facts'], 'a fact without a source is dropped' );
ok( 1 === count( $bad['audiences'][0]['steps'][0]['links'] ), 'section links kept, other schemes dropped' );

// Rendering.
$_GET = array();
$html = AIWW_Guidance::careers( array( 'wrap' => 0 ) );
ok( 3 === substr_count( $html, 'role="tabpanel"' ) && 2 === substr_count( $html, 'role="tabpanel" id="aiww-for-school" aria-labelledby="aiww-tab-school" hidden' ) + substr_count( $html, 'id="aiww-for-tertiary" aria-labelledby="aiww-tab-tertiary" hidden' ), 'first audience shown, others hidden' );
ok( false !== strpos( $html, 'General information only.' ), 'disclaimer shown' );
ok( false !== strpos( $html, 'href="/ai-jobs-tracker/occupations/"' ), 'section links resolve to app URLs' );
ok( false !== strpos( $html, 'href="https://www.compared.edu.au/"' ) && false === strpos( $html, 'target=' ), 'outside links open in the same tab, so blocked pop-ups cannot stop them' );
$_GET = array( 'aiww_for' => 'school' );
$h2 = AIWW_Guidance::careers( array( 'wrap' => 0 ) );
ok( false !== strpos( $h2, 'id="aiww-for-worker" aria-labelledby="aiww-tab-worker" hidden' ) && false === strpos( $h2, 'id="aiww-for-school" aria-labelledby="aiww-tab-school" hidden' ), '?aiww_for=school opens that tab' );
$nj = AIWW_Guidance::new_jobs( array( 'wrap' => 0 ) );
ok( false !== strpos( $nj, 'No AI-related hiring announcements have been verified yet.' ), 'new jobs shows empty state when nothing is verified' );
ok( substr_count( $nj, 'class="aiww-signal"' ) === count( $cr['signals'] ), 'new jobs shows every signal' );
ok( false === strpos( $nj, 'Work redesign and reskilling' ), 'no work redesign section when none is verified' );
$EV_CATS = array( 'work_redesign' );
$nj = AIWW_Guidance::new_jobs( array( 'wrap' => 0 ) );
ok( false !== strpos( $nj, 'Work redesign and reskilling' ) && 1 === substr_count( $nj, 'cat-work_redesign' ), 'work redesign programs get their own section' );
ok( false !== strpos( $nj, 'No AI-related hiring announcements have been verified yet.' ), 'work redesign is not listed as new jobs' );
$EV_CATS = array();
update_option( AIWW_Guidance::GUIDANCE_OPT, array() );
ok( false !== strpos( AIWW_Guidance::careers( array( 'wrap' => 0 ) ), 'not been loaded' ), 'careers handles missing data' );

if ( ! empty( $argv[1] ) ) {
	$_GET = array();
	AIWW_Guidance::sync( array( 'errors' => array() ) );
	file_put_contents( $argv[1] . '/careers.html', AIWW_Guidance::careers( array( 'wrap' => 0 ) ) );
	file_put_contents( $argv[1] . '/newjobs.html', AIWW_Guidance::new_jobs( array( 'wrap' => 0 ) ) );
}
exit( $f ? 1 : 0 );
