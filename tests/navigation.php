<?php
/**
 * Navigation and accessibility of the app shell: skip link, breadcrumb,
 * grouped section menu, WorkWatch Pro kept apart from the research
 * tracker, its tool menu, footer index and help guide. WordPress stubbed.
 * Run: php tests/navigation.php
 */
define( 'ABSPATH', '/' );
define( 'AIWW_DIR', __DIR__ . '/../plugin/ai-workwatch/' );
define( 'AIWW_URL', '/wp-content/plugins/ai-workwatch/' );
define( 'AIWW_VERSION', 'test' );
define( 'AIWW_METHOD_VERSION', '2.5' );
define( 'DAY_IN_SECONDS', 86400 );
$OPT = array( 'permalink_structure' => '/%postname%/', 'aiww_app_page' => 7 );
$SET = array( 'brand_name' => 'AI WorkWatch Australia', 'accent_color' => '', 'employer_access' => 'free', 'employer_show_pricing' => 0, 'employer_plans' => '', 'employer_brand' => '', 'employer_contact_url' => '', 'employer_contact_text' => '' );
$QV  = '';
function __( $s ) { return $s; } function esc_html__( $s ) { return htmlspecialchars( $s ); } function esc_attr__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_textarea( $s ) { return htmlspecialchars( (string) $s ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); } function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); } function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); } function sanitize_hex_color( $c ) { return preg_match( '/^#[0-9a-f]{3,6}$/i', $c ) ? $c : ''; }
function _n( $a, $b, $n ) { return 1 == $n ? $a : $b; } function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } function wp_date( $f, $t = null ) { return date( $f, $t ?? time() ); } function date_i18n( $f, $t ) { return date( $f, $t ); } function get_gmt_from_date( $d ) { return $d; }
function get_option( $k, $d = false ) { global $OPT; return $OPT[ $k ] ?? $d; } function update_option( $k, $v ) { global $OPT; $OPT[ $k ] = $v; } function apply_filters( $h, $v ) { return $v; } function add_action() {}
function current_user_can() { return false; } function is_user_logged_in() { return false; } function get_current_user_id() { return 0; } function get_user_meta() { return ''; } function wp_login_url( $r ) { return '/wp-login.php'; } function wp_salt() { return 'salt'; }
function get_transient( $k ) { return false; } function set_transient() {} function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function add_query_arg( $a, $b = null ) { if ( ! is_array( $a ) ) { $a = array( $a => $b ); $b = func_get_args()[2] ?? ''; } return $b . ( strpos( $b, '?' ) === false ? '?' : '&' ) . http_build_query( $a ); }
function shortcode_atts( $d, $a ) { return array_merge( $d, (array) $a ); } function wp_enqueue_style() {} function wp_enqueue_script() {} function get_the_ID() { return 7; } function is_page() { return true; }
function get_query_var( $k ) { global $QV; return $QV; } function home_url( $p = '' ) { return 'https://ex.com' . $p; } function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_permalink() { return 'https://ex.com/ai-jobs-tracker/'; } function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; } function rest_url( $p ) { return 'https://ex.com/wp-json/' . $p; }
class AIWW_Settings { static function get( $k ) { global $SET; return $SET[ $k ] ?? null; } }
class AIWW_Panel { static function plan() { return '<section class="aiww-plan">plan</section>'; } static function questions() { return array( 'hypotheses' => array() ); } }
class AIWW_Public { static function period( $p ) { return (string) $p; } static function briefing() { return '<p>briefings</p>'; } static function methodology() { return '<p>method</p>'; } }
require AIWW_DIR . 'includes/class-aiww-icons.php';
require AIWW_DIR . 'includes/class-aiww-signals.php';
require AIWW_DIR . 'includes/class-aiww-app.php';
require AIWW_DIR . 'includes/class-aiww-evidence.php';
require AIWW_DIR . 'includes/class-aiww-titles.php'; require AIWW_DIR . 'includes/class-aiww-employer.php';
$OPT['aiww_occupations'] = json_decode( file_get_contents( __DIR__ . '/../data/occupations.json' ), true );

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

// A research tracker section.
$QV   = 'briefings';
$html = AIWW_App::render( array() );
ok( false !== strpos( $html, '<a class="aiww-skip" href="#aiww-main">Skip to content</a>' ) && false !== strpos( $html, 'id="aiww-main" tabindex="-1"' ), 'skip link leads to a focusable content area' );
ok( false === strpos( $html, '<main' ), 'no <main> of its own: the theme\'s main landmark is not nested' );
ok( preg_match( '#<nav class="aiww-crumbs" aria-label="Breadcrumb"><ol>.*<li><span class="aiww-crumb-sep" aria-hidden="true">/</span><span aria-current="page">Briefings</span></li></ol></nav>#s', $html ), 'breadcrumb is a list with readable names, the current page marked and separators hidden' );
ok( 1 === preg_match_all( '#<nav class="aiww-nav" aria-label="Main">#', $html ) && false !== strpos( $html, 'aria-controls="aiww-nav-menu" hidden' ), 'one main navigation, its Menu button hidden until scripts run' );
preg_match( '#<ul class="aiww-nav-key" aria-labelledby="aiww-nav-h-key">(.*?)</ul>#s', $html, $k );
ok( preg_match( '#research/">.*Research</a>.*hypotheses/">.*Hypotheses</a>.*methodology/">.*Methodology</a>#s', $k[1] ?? '' ) && 3 === substr_count( $k[1], '<li>' ), 'Research, Hypotheses and Methodology lead the navigation, in their own list' );
ok( strpos( $html, 'aiww-nav-key' ) < strpos( $html, 'aiww-menu-btn' ), 'the key list comes before the More button, outside the collapsible menu' );
preg_match( '#<ul class="aiww-nav-track"[^>]*>(.*?)</ul>#s', $html, $m );
ok( 8 === substr_count( $m[1] ?? '', '<li>' ) && false === strpos( $m[1] ?? '', 'employers' ) && false === strpos( $m[1], 'hypotheses' ), 'the data and guides list has the other eight sections' );
ok( 1 === substr_count( $m[1] ?? '', 'aria-current="page"' ) && false !== strpos( $m[1], 'briefings/" aria-current="page"' ), 'the current section is marked' );
$QV = 'hypotheses'; $hh = AIWW_App::render( array() );
ok( false !== strpos( $hh, 'hypotheses/" aria-current="page"' ) && false !== strpos( $hh, 'id="aiww-r-plan"' ), 'the hypotheses page renders the research plan and is marked current' );
$QV = 'briefings';
ok( preg_match( '#<ul class="aiww-nav-pro" aria-labelledby="aiww-nav-h-pro">#', $html ) && false !== strpos( $html, 'id="aiww-nav-h-pro">WorkWatch Pro for employers</p>' ), 'WorkWatch Pro has its own labelled list in the menu' );
ok( false !== strpos( $html, 'class="aiww-pro-link" href="https://ex.com/ai-jobs-tracker/employers/">' ) && false === strpos( $html, 'aiww-to-tracker' ), 'on tracker pages the masthead button leads to WorkWatch Pro' );
ok( 'tracker' === ( preg_match( '#data-area="(\w+)"#', $html, $a ) ? $a[1] : '' ), 'tracker pages are marked as the tracker area' );
ok( false !== strpos( $html, 'data-aiww-mode aria-pressed="true" aria-label="Dark mode"' ), 'theme switch says whether dark mode is on' );
ok( preg_match( '#<nav class="aiww-foot-nav" aria-label="All pages">.*The research.*Hypotheses.*Data and guides.*WorkWatch Pro for employers.*Detailed workplace planner#s', $html ), 'footer lists every page with the research first' );
ok( false !== strpos( $html, '<h3>Research tracker sections</h3>' ) && false !== strpos( $html, '<section class="aiww-help-pro"><h3>WorkWatch Pro: tools for employers</h3>' ), 'help guide lists the tracker and WorkWatch Pro separately' );

// WorkWatch Pro.
$QV   = 'employers';
$_GET = array( 'aiww_tab' => 'workforce' );
$html = AIWW_App::render( array() );
ok( 'pro' === ( preg_match( '#data-area="(\w+)"#', $html, $a ) ? $a[1] : '' ), 'employer pages are marked as the WorkWatch Pro area' );
ok( preg_match( '#<li><span class="aiww-crumb-sep" aria-hidden="true">/</span><a href="https://ex.com/ai-jobs-tracker/employers/">WorkWatch Pro</a></li><li><span class="aiww-crumb-sep" aria-hidden="true">/</span><span aria-current="page">Quick workforce analysis</span></li>#', $html ), 'breadcrumb names WorkWatch Pro and the tool' );
ok( false !== strpos( $html, '<a class="aiww-pro-link aiww-to-tracker" href="https://ex.com/ai-jobs-tracker/">' ) && false !== strpos( $html, 'Back to the research tracker</strong>' ), 'in WorkWatch Pro the masthead button leads back to the research tracker' );
ok( false === strpos( $html, 'aiww-pro-link" href="https://ex.com/ai-jobs-tracker/employers/"' ), 'and no longer links to the page you are on' );
preg_match( '#<ul class="aiww-nav-track aiww-nav-pro" aria-labelledby="aiww-nav-h-pro">(.*?)</ul>#s', $html, $m );
ok( 4 === substr_count( $m[1] ?? '', '<li>' ) && strpos( $m[1], 'aiww_tab=examples' ) < strpos( $m[1], 'Quick role check' ) && false !== strpos( $m[1], 'aiww_tab=workforce" aria-current="page"' ), 'in WorkWatch Pro the section bar holds its tools, the open one current' );
preg_match( '#<ul class="aiww-nav-trackmenu" aria-labelledby="aiww-nav-h-tracker">(.*?)</ul>#s', $html, $m );
ok( 11 === substr_count( $m[1] ?? '', '<li>' ) && false === strpos( $m[1], 'aria-current' ), 'the tracker sections stay in the phone Menu, none marked current' );
ok( false !== strpos( $html, 'Current page: </span>WorkWatch Pro: Quick workforce analysis' ), 'Menu button names the tool open now' );
ok( preg_match( '#<nav class="aiww-pro-nav" aria-label="WorkWatch Pro tools"><ul class="aiww-pro-tools">#', $html ), 'the tools are a labelled navigation landmark' );
preg_match( '#<nav class="aiww-pro-nav".*?</nav>#s', $html, $pn );
ok( 4 === substr_count( $pn[0] ?? '', 'class="aiww-pro-tool"' ) && 1 === substr_count( $pn[0] ?? '', 'aria-current="page"' ) && false !== strpos( $pn[0], 'aiww_tab=workforce" aria-current="page"' ), 'the examples and three tools, the open one marked current' );
ok( false !== strpos( $html, '<details id="aiww-emp-method" class="aiww-panel aiww-emp-more"><summary' ) && false === strpos( $html, 'aiww-emp-band' ), 'background and method are one folded panel, with no separate banner' );
ok( strpos( $html, 'id="aiww-roster"' ) < strpos( $html, 'id="aiww-emp-method"' ) && false !== strpos( $html, '<h1>Quick workforce analysis</h1>' ), 'the role list form comes before the background, under the tool\'s own heading' );
ok( preg_match( '#<textarea id="aiww-roster"[^>]*rows="3"#', $html ) && false !== strpos( $html, 'data-aiww-expand="aiww-roster"' ), 'paste box starts small and can be made bigger' );
preg_match( '#download="workforce-example.csv" href="data:text/csv;charset=utf-8;base64,([^"]+)"#', $html, $eg );
$eg = AIWW_Employer::parse_roster( base64_decode( $eg[1] ?? '' ) );
ok( 4 === count( $eg['rows'] ) && ! $eg['ignored'] && 0 === $eg['skipped'] && '2613' === $eg['rows'][0]['code'], 'the example file downloads and reads back with every column recognised' );
ok( false !== strpos( $html, 'id="aiww-emp-method"' ), 'the "how it works" link has a target' );

$_GET = array();
$html = AIWW_App::render( array() );
ok( false !== strpos( $html, '<span aria-current="page">Quick role check</span>' ), 'the quick check is the default tool' );
$_GET = array( 'aiww_tab' => array( 'x' ) );
ok( 'quick' === AIWW_Employer::tab(), 'a malformed tab falls back to the quick check' );
exit( $f ? 1 : 0 );
