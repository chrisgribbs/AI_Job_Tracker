<?php
/**
 * The tracker as its own section of the site: [ai_workwatch_app].
 *
 * Wraps the public shortcodes in an app shell with its own top bar,
 * section navigation, light and dark modes and footer, so readers can
 * see they are in the data tracker rather than the rest of the site.
 *
 * Each section has a clean URL under the page that holds the shortcode,
 * for example /ai-jobs-tracker/events/. The page is found automatically
 * when it is saved; no setting is needed. Without pretty permalinks the
 * sections fall back to ?aiww_view=events.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_App {

	const SHORTCODE = 'ai_workwatch_app';
	/**
	 * The AI model panel (predictions and model reliability) stays off the
	 * public site until the formal tests give it results to be scored against
	 * (method 2.5). The panel still runs and is visible in WordPress admin.
	 */
	const MODEL_PANEL_PUBLIC = false;
	const QUERY_VAR = 'aiww_view';
	const PAGE_OPT  = 'aiww_app_page';
	const SIG_OPT   = 'aiww_app_rewrite';
	const SETUP_OPT = 'aiww_app_setup';
	const SLUG      = 'ai-jobs-tracker';

	/** Section slug => label. The first is the section's home. */
	public static function views() {
		return array(
			'overview'    => __( 'Overview', 'ai-workwatch' ),
			'research'    => __( 'Research', 'ai-workwatch' ),
			'hypotheses'  => __( 'Hypotheses', 'ai-workwatch' ),
			'methodology' => __( 'Methodology', 'ai-workwatch' ),
			'explorer'    => __( 'Explorer', 'ai-workwatch' ),
			'events'      => __( 'Events', 'ai-workwatch' ),
			'new-jobs'    => __( 'New jobs', 'ai-workwatch' ),
			'occupations' => __( 'Occupations', 'ai-workwatch' ),
			'statistics'  => __( 'Statistics', 'ai-workwatch' ),
			'briefings'   => __( 'Briefings', 'ai-workwatch' ),
			'careers'     => __( 'Careers', 'ai-workwatch' ),
			'employers'   => __( 'For employers', 'ai-workwatch' ),
		);
	}

	/**
	 * The heart of the research project: its findings, its pre-registered
	 * hypotheses and its method. These lead the navigation everywhere and
	 * stay visible on phones without opening a menu or scrolling sideways.
	 */
	public static function key_views() {
		return array_intersect_key( self::views(), array_flip( array( 'research', 'hypotheses', 'methodology' ) ) );
	}

	/** The tracker's other sections: the data, the overview and guidance. */
	public static function data_views() {
		return array_diff_key( self::tracker_views(), self::key_views() );
	}

	/** The research tracker's own sections: every section except the employer tools. */
	public static function tracker_views() {
		$v = self::views();
		unset( $v['employers'] );
		return $v;
	}

	/** Whether a section belongs to WorkWatch Pro (the employer tools) rather than the research tracker. */
	public static function is_pro( $view ) {
		return 'employers' === $view;
	}

	/** Name of the employer product, kept separate from the research tracker. */
	private static function pro_brand() {
		return class_exists( 'AIWW_Employer' ) ? AIWW_Employer::brand() : 'WorkWatch Pro';
	}

	/**
	 * Breadcrumb trail for the page shown: site, tracker, then the section
	 * (or WorkWatch Pro and its tool). Label => URL; the last item is the
	 * current page.
	 */
	public static function trail( $view, $home, $site, $brand ) {
		$t = array( $site => $home, $brand => self::url() );
		if ( self::is_pro( $view ) ) {
			$t[ self::pro_brand() ] = self::url( 'employers' );
			if ( class_exists( 'AIWW_Employer' ) ) {
				$tools = AIWW_Employer::tools();
				$tab   = AIWW_Employer::tab();
				if ( isset( $tools[ $tab ] ) ) {
					$t[ $tools[ $tab ]['label'] ] = AIWW_Employer::tool_url( $tab );
				}
				$org = 'examples' === $tab ? AIWW_Examples::current() : '';
				if ( '' !== $org ) {
					$t[ AIWW_Examples::orgs()[ $org ][0] ] = AIWW_Examples::url( $org );
				}
			}
		} elseif ( 'overview' !== $view ) {
			$t[ self::views()[ $view ] ] = self::url( $view );
		}
		return $t;
	}

	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		add_filter( 'query_vars', static function ( $v ) {
			$v[] = self::QUERY_VAR;
			$v[] = AIWW_Examples::QUERY_VAR;
			return $v;
		} );
		add_action( 'init', array( __CLASS__, 'rewrites' ), 20 );
		add_filter( 'request', array( __CLASS__, 'request' ) );
		add_action( 'save_post_page', array( __CLASS__, 'detect_page' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'setup_once' ) );
		add_action( 'admin_post_aiww_pages', array( __CLASS__, 'do_pages' ) );
		add_action( 'admin_notices', array( __CLASS__, 'missing_notice' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'redirect_canonical', static function ( $url ) {
			return self::view() !== 'overview' ? false : $url;
		} );
		add_filter( 'get_canonical_url', static function ( $url, $post ) {
			return self::is_app_page( $post ) && 'overview' !== self::view() ? self::here() : $url;
		}, 10, 2 );
		add_action( 'template_redirect', array( 'AIWW_Examples', 'redirect' ) );
		add_action( 'wp_enqueue_scripts', static function () {
			if ( self::is_app_page() ) {
				self::styles();
			}
		}, 20 );
	}

	/** The section's stylesheet, and for WorkWatch Pro the print design its PDFs share. */
	private static function styles() {
		wp_enqueue_style( 'aiww' );
		if ( self::is_pro( self::view() ) ) {
			// An example shows the report on the page as well as in print.
			$screen = class_exists( 'AIWW_Employer' ) && 'examples' === AIWW_Employer::tab() && '' !== AIWW_Examples::current();
			wp_enqueue_style( 'aiww-rep', AIWW_URL . 'assets/aiww-rep.css', array( 'aiww' ), AIWW_VERSION, $screen ? 'all' : 'print' );
			wp_enqueue_style( 'aiww-report', AIWW_URL . 'assets/aiww-report.css', array( 'aiww-rep' ), AIWW_VERSION, 'print' );
		}
	}

	/** Remember which page holds the app, so its sections get clean URLs. */
	public static function detect_page( $id, $post ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return;
		}
		$has = 'publish' === $post->post_status && has_shortcode( $post->post_content, self::SHORTCODE );
		if ( $has ) {
			update_option( self::PAGE_OPT, (int) $id );
		} elseif ( (int) get_option( self::PAGE_OPT ) === (int) $id ) {
			delete_option( self::PAGE_OPT );
		}
	}

	/** Adds /{page}/{section}/ rules, flushing only when the page path changes. */
	/**
	 * Adds /{page}/{section}/ rules. Flushes when the page path, the list
	 * of sections or the plugin version changes, and whenever the stored
	 * rules are missing a section (another plugin, a concurrent request on
	 * old code during an update, or a permalink save can leave them stale).
	 */
	public static function rewrites() {
		$id   = (int) get_option( self::PAGE_OPT );
		$path = $id ? get_page_uri( $id ) : '';
		$rules = array();
		if ( $path ) {
			$views = implode( '|', array_keys( array_slice( self::views(), 1 ) ) );
			$to    = 'index.php?pagename=' . $path . '&' . self::QUERY_VAR . '=';
			// Each example of WorkWatch Pro has its own address, one level below the employers section.
			foreach ( class_exists( 'AIWW_Examples' ) ? AIWW_Examples::paths() : array() as $sub => $ex ) {
				$rules[ '^' . preg_quote( $path . '/employers/' . $sub, '#' ) . '/?$' ] = $to . 'employers&' . AIWW_Examples::QUERY_VAR . '=' . $ex;
			}
			$rules[ '^' . preg_quote( $path, '#' ) . '/(' . $views . ')/?$' ] = $to . '$matches[1]';
			foreach ( $rules as $rule => $query ) {
				add_rewrite_rule( $rule, $query, 'top' );
			}
		}
		$sig    = $path . '|' . implode( ',', array_keys( self::views() ) ) . '|' . AIWW_VERSION;
		$stored = get_option( 'rewrite_rules' );
		$stale  = get_option( 'permalink_structure' ) && is_array( $stored ) && array_diff_key( $rules, $stored );
		if ( get_option( self::SIG_OPT ) !== $sig || $stale ) {
			update_option( self::SIG_OPT, $sig );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Safety net: if a request for /{page}/{section}/ reaches WordPress as a
	 * child page that does not exist, serve the section anyway.
	 */
	public static function request( $vars ) {
		global $wp;
		if ( ! empty( $vars[ self::QUERY_VAR ] ) || ! isset( $wp->request ) ) {
			return $vars;
		}
		$id   = (int) get_option( self::PAGE_OPT );
		$path = $id ? get_page_uri( $id ) : '';
		if ( ! $path ) {
			return $vars;
		}
		$req = trim( (string) $wp->request, '/' );
		$pre = $path . '/';
		if ( 0 !== strpos( $req, $pre ) ) {
			return $vars;
		}
		$view = substr( $req, strlen( $pre ) );
		$set  = array( self::QUERY_VAR => $view );
		$ex   = class_exists( 'AIWW_Examples' ) && 0 === strpos( $view, 'employers/' ) ? ( AIWW_Examples::paths()[ substr( $view, 10 ) ] ?? '' ) : '';
		if ( '' !== $ex ) {
			$set  = array( self::QUERY_VAR => 'employers', AIWW_Examples::QUERY_VAR => $ex );
			$view = 'employers';
		}
		if ( 'overview' === $view || ! isset( self::views()[ $view ] ) || get_page_by_path( $req ) ) {
			return $vars;
		}
		$keep = array_diff_key( (array) $vars, array_flip( array( 'pagename', 'name', 'attachment', 'error', 'page', 'category_name', 'post_type', 'p', 'page_id' ) ) );
		return array_merge( $keep, array( 'pagename' => $path ), $set );
	}

	/* ---------------------------- Page setup ---------------------------- */

	/** First admin load after install or update: create the page once. */
	public static function setup_once() {
		if ( get_option( self::SETUP_OPT ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		update_option( self::SETUP_OPT, AIWW_VERSION );
		self::ensure_page( false );
	}

	/** The page that holds the app, if any (published, draft or private; not trashed). */
	public static function find_page() {
		$id = (int) get_option( self::PAGE_OPT );
		$p  = $id ? get_post( $id ) : null;
		if ( $p && 'page' === $p->post_type && 'trash' !== $p->post_status && has_shortcode( $p->post_content, self::SHORTCODE ) ) {
			return $id;
		}
		global $wpdb;
		$found = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s ORDER BY post_status = 'publish' DESC, ID ASC LIMIT 1",
			'%' . $wpdb->esc_like( '[' . self::SHORTCODE ) . '%'
		) );
		if ( $found ) {
			return $found;
		}
		$p = get_page_by_path( self::SLUG );
		return ( $p && 'trash' !== $p->post_status ) ? (int) $p->ID : 0;
	}

	/**
	 * A full-width page template from the active theme, if it has one.
	 * Templates that drop the site header (blank, canvas) are avoided, so
	 * readers keep the main site's navigation.
	 */
	public static function wide_template() {
		$templates = wp_get_theme()->get_page_templates( null, 'page' );
		foreach ( array( '/full[\s_-]*width/i', '/no[\s_-]*title/i', '/wide/i', '/no[\s_-]*sidebar/i' ) as $re ) {
			foreach ( $templates as $file => $name ) {
				if ( ( preg_match( $re, $name ) || preg_match( $re, $file ) ) && ! preg_match( '/blank|canvas|landing/i', $name . $file ) ) {
					return $file;
				}
			}
		}
		return '';
	}

	/**
	 * Creates the tracker page, or with $repair puts the shortcode back,
	 * publishes it and sets a full-width template. Never makes a second page.
	 * Returns a message for the admin screen.
	 */
	public static function ensure_page( $repair = true ) {
		$id      = self::find_page();
		$done    = array();
		$created = false;
		if ( ! $id ) {
			$id = wp_insert_post( array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'AI Jobs Tracker', 'ai-workwatch' ),
				'post_name'    => self::SLUG,
				'post_content' => "<!-- wp:shortcode -->\n[" . self::SHORTCODE . "]\n<!-- /wp:shortcode -->",
				'comment_status' => 'closed',
				'ping_status'  => 'closed',
			), true );
			if ( is_wp_error( $id ) ) {
				return sprintf( __( 'The tracker page could not be created: %s', 'ai-workwatch' ), $id->get_error_message() );
			}
			$created = true;
			$done[]  = __( 'Created the tracker page.', 'ai-workwatch' );
		} else {
			$p      = get_post( $id );
			$update = array( 'ID' => $id );
			if ( ! has_shortcode( $p->post_content, self::SHORTCODE ) ) {
				$block = "<!-- wp:shortcode -->\n[" . self::SHORTCODE . "]\n<!-- /wp:shortcode -->";
				$old   = '[ai_workwatch_dashboard]';
				$update['post_content'] = false !== strpos( $p->post_content, $old ) ? str_replace( $old, '[' . self::SHORTCODE . ']', $p->post_content ) : $block . "\n\n" . $p->post_content;
				$done[] = __( 'Added the tracker to the existing page.', 'ai-workwatch' );
			}
			if ( $repair && 'publish' !== $p->post_status ) {
				$update['post_status'] = 'publish';
				$done[]                = __( 'Published the page.', 'ai-workwatch' );
			}
			if ( count( $update ) > 1 ) {
				wp_update_post( $update );
			}
		}
		if ( $created || $repair ) {
			$tpl = self::wide_template();
			$cur = (string) get_post_meta( $id, '_wp_page_template', true );
			if ( $tpl && ( '' === $cur || 'default' === $cur ) ) {
				update_post_meta( $id, '_wp_page_template', $tpl );
				$done[] = sprintf( __( 'Set the full-width template "%s".', 'ai-workwatch' ), $tpl );
			}
		}
		update_option( self::PAGE_OPT, (int) $id );
		delete_option( self::SIG_OPT );
		self::rewrites(); // Adds the section URLs and flushes, since the signature was cleared.
		if ( ! $done ) {
			$done[] = __( 'The tracker page was already set up.', 'ai-workwatch' );
		}
		$done[] = get_option( 'permalink_structure' ) ? __( 'Section links refreshed.', 'ai-workwatch' ) : __( 'Plain permalinks are in use, so sections open as ?aiww_view=… links. Choose "Post name" under Settings › Permalinks for clean URLs.', 'ai-workwatch' );
		return implode( ' ', $done );
	}

	public static function do_pages() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'aiww_pages' );
		$msg = self::ensure_page( true );
		wp_safe_redirect( add_query_arg( array( 'page' => 'aiww', 'tab' => 'help', 'aiww_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function pages_button( $label ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">' . wp_nonce_field( 'aiww_pages', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="aiww_pages"><button class="button button-primary">' . esc_html( $label ) . '</button></form>';
	}

	/** Shown on the WorkWatch screens when the tracker page is missing. */
	public static function missing_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'aiww' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$id = self::find_page();
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html( $id ? __( 'The AI WorkWatch tracker page is not published.', 'ai-workwatch' ) : __( 'The AI WorkWatch tracker page does not exist yet.', 'ai-workwatch' ) ) . ' ' . self::pages_button( __( 'Create or repair pages', 'ai-workwatch' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Status box for the admin Shortcodes tab: the page, its template and every section link. */
	public static function admin_box() {
		$id  = self::find_page();
		$h   = '<div class="card" style="max-width:900px;margin:0 0 16px"><h2>' . esc_html__( 'Tracker pages', 'ai-workwatch' ) . '</h2>';
		if ( $id ) {
			$tpl = (string) get_post_meta( $id, '_wp_page_template', true );
			$h  .= '<p>' . esc_html__( 'Page:', 'ai-workwatch' ) . ' <a href="' . esc_url( get_permalink( $id ) ) . '" target="_blank">' . esc_html( get_the_title( $id ) ) . '</a> (' . esc_html( get_post_status( $id ) ) . ') · <a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html__( 'Edit', 'ai-workwatch' ) . '</a> · '
				. esc_html__( 'Template:', 'ai-workwatch' ) . ' <code>' . esc_html( $tpl ? $tpl : 'default' ) . '</code></p><p>' . esc_html__( 'Sections:', 'ai-workwatch' ) . ' ';
			$links = array();
			foreach ( self::views() as $slug => $label ) {
				$links[] = '<a href="' . esc_url( self::url( $slug ) ) . '" target="_blank">' . esc_html( $label ) . '</a>';
			}
			$h .= implode( ' · ', $links ) . '</p>';
		} else {
			$h .= '<p>' . esc_html__( 'No tracker page yet.', 'ai-workwatch' ) . '</p>';
		}
		$h .= '<p>' . self::pages_button( __( 'Create or repair pages', 'ai-workwatch' ) ) . '</p>';
		$h .= '<p class="description">' . esc_html__( 'Creates /ai-jobs-tracker/ with the tracker on it if it is missing, never a second copy. Repair puts the shortcode back, publishes the page, picks a full-width template if your theme has one and refreshes the section links.', 'ai-workwatch' ) . '</p>';
		return $h . '</div>';
	}

	public static function is_app_page( $post = null ) {
		$id = (int) get_option( self::PAGE_OPT );
		if ( ! $id ) {
			return false;
		}
		if ( $post ) {
			return (int) ( is_object( $post ) ? $post->ID : $post ) === $id;
		}
		return is_page( $id );
	}

	public static function body_class( $classes ) {
		if ( self::is_app_page() ) {
			$classes[] = 'aiww-app-page';
		}
		return $classes;
	}

	public static function view() {
		$v = sanitize_key( (string) get_query_var( self::QUERY_VAR ) );
		if ( '' === $v && isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$v = sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		return isset( self::views()[ $v ] ) ? $v : 'overview';
	}

	/** URL of a section of the app. */
	public static function url( $view = 'overview', $args = array() ) {
		$id   = (int) get_option( self::PAGE_OPT );
		$base = $id ? get_permalink( $id ) : get_permalink();
		if ( 'overview' !== $view ) {
			$base = ( $id && get_option( 'permalink_structure' ) ) ? trailingslashit( $base ) . $view . '/' : add_query_arg( self::QUERY_VAR, $view, $base );
		}
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/** The one address of the page being shown, for search engines and sharing. An example has its own; the other employer tools share their section's. */
	public static function here() {
		return self::is_example() ? AIWW_Examples::url( AIWW_Examples::current() ) : self::url( self::view() );
	}

	/** Whether this is the list of examples or one of them. */
	public static function is_example() {
		return self::is_pro( self::view() ) && class_exists( 'AIWW_Examples' ) && 'examples' === AIWW_Employer::tab();
	}

	public static function render( $atts = array() ) {
		$a = shortcode_atts( array( 'full' => 1, 'theme' => 'dark', 'home' => '' ), $atts );
		self::styles();
		wp_enqueue_script( 'aiww-app', AIWW_URL . 'assets/aiww-app.js', array(), AIWW_VERSION, true );
		if ( ! get_option( self::PAGE_OPT ) && get_the_ID() && is_page() ) {
			update_option( self::PAGE_OPT, (int) get_the_ID() );
		}
		$view   = self::view();
		$views  = self::views();
		$brand  = (string) AIWW_Settings::get( 'brand_name' );
		$accent = sanitize_hex_color( (string) AIWW_Settings::get( 'accent_color' ) );
		$theme  = 'light' === $a['theme'] ? 'light' : 'dark';
		$home   = $a['home'] ? $a['home'] : home_url( '/' );
		$site   = wp_parse_url( home_url(), PHP_URL_HOST );
		$site   = preg_replace( '/^www\./', '', (string) $site );

		$h  = '<div id="aiww-app" class="aiww aiww-app' . ( $a['full'] ? ' alignfull aiww-full' : '' ) . '" data-theme="' . esc_attr( $theme ) . '" data-area="' . ( self::is_pro( $view ) ? 'pro' : 'tracker' ) . '"' . ( $accent ? ' style="--aiww-accent:' . esc_attr( $accent ) . '"' : '' ) . '>';
		// Apply a saved light/dark choice before paint.
		$h .= '<script>try{var t=localStorage.getItem("aiww-theme");if(t)document.getElementById("aiww-app").setAttribute("data-theme",t)}catch(e){}</script>';

		$pro  = self::is_pro( $view );
		$pron = self::pro_brand();

		// First stop for keyboard and screen reader users: straight to the content.
		$h .= '<a class="aiww-skip" href="#aiww-main">' . esc_html__( 'Skip to content', 'ai-workwatch' ) . '</a>';

		// Top bar: where you are on the site, data status, help, theme switch.
		$trail = self::trail( $view, $home, $site, $brand );
		$last  = array_key_last( $trail );
		$h .= '<div class="aiww-bar"><div class="aiww-wrap aiww-bar-in">';
		$h .= '<div class="aiww-bar-left"><a class="aiww-back" href="' . esc_url( $home ) . '">' . AIWW_Icons::svg( 'back' ) . esc_html( sprintf( __( 'Back to %s', 'ai-workwatch' ), $site ) ) . '</a>';
		$h .= '<nav class="aiww-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'ai-workwatch' ) . '"><ol>';
		foreach ( $trail as $label => $link ) {
			$h .= '<li>' . ( $label !== array_key_first( $trail ) ? '<span class="aiww-crumb-sep" aria-hidden="true">/</span>' : '' ) . ( $label === $last
				? '<span aria-current="page">' . esc_html( $label ) . '</span>'
				: '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' ) . '</li>';
		}
		$h .= '</ol></nav></div>';
		$h .= '<div class="aiww-bar-right">' . self::status_pill()
			. '<button type="button" class="aiww-helpbtn" data-aiww-help aria-haspopup="dialog" aria-controls="aiww-help" aria-keyshortcuts="Shift+Slash" title="' . esc_attr__( 'Help (press ?)', 'ai-workwatch' ) . '">' . AIWW_Icons::svg( 'help' ) . '<span>' . esc_html__( 'Help', 'ai-workwatch' ) . '</span></button>'
			. '<button type="button" class="aiww-mode" data-aiww-mode aria-pressed="' . ( 'dark' === $theme ? 'true' : 'false' ) . '" aria-label="' . esc_attr__( 'Dark mode', 'ai-workwatch' ) . '" title="' . esc_attr__( 'Switch light or dark mode', 'ai-workwatch' ) . '">'
			. AIWW_Icons::svg( 'sun', 'aiww-i-sun' ) . AIWW_Icons::svg( 'moon', 'aiww-i-moon' ) . '</button></div>';
		$h .= '</div></div>';

		// Masthead: the tracker's name, and the way into WorkWatch Pro, set apart from the tracker's sections.
		$h .= '<header class="aiww-mast"><div class="aiww-wrap aiww-mast-in">';
		$h .= '<a class="aiww-logo" href="' . esc_url( self::url() ) . '"' . ( 'overview' === $view ? ' aria-current="page"' : '' ) . '>' . self::mark() . '<span><strong>' . esc_html( $brand ) . '</strong><small>' . esc_html__( 'Tracking AI and Australian work, from the evidence', 'ai-workwatch' ) . '</small></span></a>';
		if ( $pro ) {
			// Already in WorkWatch Pro: the button leads back to the research tracker.
			$h .= '<a class="aiww-pro-link aiww-to-tracker" href="' . esc_url( self::url() ) . '">'
				. '<span class="aiww-pro-ic">' . AIWW_Icons::line( 'back' ) . '</span><span><small>' . esc_html( sprintf( __( 'You are in %s', 'ai-workwatch' ), $pron ) ) . '</small><strong>' . esc_html__( 'Back to the research tracker', 'ai-workwatch' ) . '</strong></span></a>';
		} else {
			$h .= '<a class="aiww-pro-link" href="' . esc_url( self::url( 'employers' ) ) . '">'
				. '<span class="aiww-pro-ic">' . AIWW_Icons::line( 'employer' ) . '</span><span><small>' . esc_html__( 'For employers', 'ai-workwatch' ) . '</small><strong>' . esc_html( $pron ) . '</strong></span>'
				. AIWW_Icons::line( 'arrow', 'aiww-pro-arrow' ) . '</a>';
		}
		$h .= '</div></header>';

		// Up front on every page: the research is AI-assisted and directed by a person. Same meaning as docs/METHODOLOGY.md, section 0.
		$h .= '<div class="aiww-aibar"><div class="aiww-wrap"><p><strong>' . esc_html__( 'AI-assisted, directed by a person.', 'ai-workwatch' ) . '</strong> '
			. esc_html__( 'Dr Chris Gribble leads this research: its questions, scope and standards, and the decisions on what is adopted. AI\'s suggestions are judged on their merit. AI (mainly Claude, by Anthropic) helps speed up the work by writing code and drafting method and text. A person checks every counted event, and every statistic is computed in code from official data.', 'ai-workwatch' )
			. ' <a href="' . esc_url( self::url( 'methodology' ) ) . '">' . esc_html__( 'How AI is used', 'ai-workwatch' ) . '</a></p></div></div>';

		$h .= self::nav( $view, $brand, $pron );
		// The section's content. A div, not <main>: the theme's own <main> already wraps the page, and main landmarks must not nest.
		$h .= '<div id="aiww-main" tabindex="-1" class="aiww-view aiww-view-' . esc_attr( $view ) . '"><div class="aiww-wrap">' . self::{ 'view_' . str_replace( '-', '_', $view ) }() . '</div></div>';

		$h .= '<footer class="aiww-foot"><div class="aiww-wrap">'
			. self::footer_nav( $brand, $pron )
			. '<p>' . esc_html( sprintf( __( '%1$s is an independent research tracker. It records documented cases, not an estimate of all jobs affected by AI. Method version %2$s.', 'ai-workwatch' ), $brand, AIWW_METHOD_VERSION ) ) . '</p>'
			. '<p>' . esc_html__( 'WorkWatch AI research is AI-assisted and directed by Dr Chris Gribble. AI drafted most of the text, so check summaries against the linked sources before relying on them.', 'ai-workwatch' ) . '</p>'
			. '<p><a href="#aiww-help" data-aiww-help>' . esc_html__( 'Help and glossary', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( self::url( 'methodology' ) ) . '">' . esc_html__( 'Methodology', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( rest_url( 'aiww/v1/events' ) ) . '">' . esc_html__( 'Open data (JSON)', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( add_query_arg( 'format', 'csv', rest_url( 'aiww/v1/events' ) ) ) . '">' . esc_html__( 'CSV', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( rest_url( 'aiww/v1/counter-history' ) ) . '">' . esc_html__( 'Counter data (JSON)', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( $home ) . '">' . esc_html( sprintf( __( 'Back to %s', 'ai-workwatch' ), $site ) ) . '</a></p>'
			. '</div></footer>';

		$h .= self::help_dialog( $view, $home, $site );

		return $h . '</div>';
	}

	/**
	 * Section navigation. The research tracker's sections in one list, and
	 * WorkWatch Pro's tools in their own labelled list. On wide screens the
	 * tracker list is a bar and Pro is reached from the masthead; on narrow
	 * screens a Menu button opens both lists (without JavaScript both lists
	 * simply wrap, so nothing is ever out of reach).
	 */
	private static function nav( $view, $brand, $pron ) {
		$pro   = self::is_pro( $view );
		$cur   = self::views()[ $view ];
		$tools = class_exists( 'AIWW_Employer' ) ? AIWW_Employer::tools() : array();
		$tab   = $pro && class_exists( 'AIWW_Employer' ) ? AIWW_Employer::tab() : '';
		if ( $pro && isset( $tools[ $tab ] ) ) {
			$cur = $pron . ': ' . $tools[ $tab ]['label'];
		}
		$h  = '<nav class="aiww-nav' . ( $pro ? ' is-pro' : '' ) . '" aria-label="' . esc_attr__( 'Main', 'ai-workwatch' ) . '"><div class="aiww-wrap aiww-nav-in">';
		if ( ! $pro ) {
			// The study itself, always in view: findings, hypotheses and method.
			$h .= '<p class="aiww-nav-h" id="aiww-nav-h-key">' . esc_html__( 'The research', 'ai-workwatch' ) . '</p><ul class="aiww-nav-key" aria-labelledby="aiww-nav-h-key">';
			foreach ( self::key_views() as $slug => $label ) {
				$h .= '<li><a href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $view ? ' aria-current="page"' : '' ) . '><span class="aiww-nav-ic">' . AIWW_Icons::svg( $slug ) . '</span>' . esc_html( $label ) . '</a></li>';
			}
			$h .= '</ul>';
		}
		$h .= '<button type="button" class="aiww-menu-btn" aria-expanded="false" aria-controls="aiww-nav-menu" hidden>' . AIWW_Icons::svg( 'menu' )
			. '<span class="aiww-menu-l">' . esc_html( $pro ? __( 'Menu', 'ai-workwatch' ) : __( 'More', 'ai-workwatch' ) ) . '</span><span class="aiww-menu-cur' . ( $pro || isset( self::key_views()[ $view ] ) ? '' : ' aiww-sr' ) . '"><span class="aiww-sr">' . esc_html__( 'Current page:', 'ai-workwatch' ) . ' </span>' . esc_html( $cur ) . '</span>'
			. AIWW_Icons::svg( 'down', 'aiww-menu-caret' ) . '</button>';
		$h .= '<div class="aiww-nav-menu" id="aiww-nav-menu">';
		// The research tracker's sections.
		$track  = '<p class="aiww-nav-h" id="aiww-nav-h-tracker">' . esc_html( $pro ? sprintf( __( '%s research tracker', 'ai-workwatch' ), $brand ) : __( 'Data and guides', 'ai-workwatch' ) ) . '</p>';
		$track .= '<ul class="{cls}" aria-labelledby="aiww-nav-h-tracker">';
		foreach ( ( $pro ? self::tracker_views() : self::data_views() ) as $slug => $label ) {
			$track .= '<li><a href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $view ? ' aria-current="page"' : '' ) . '><span class="aiww-nav-ic">' . AIWW_Icons::svg( $slug ) . '</span>' . esc_html( $label ) . '</a></li>';
		}
		$track .= '</ul>';
		// WorkWatch Pro's tools.
		$protools = '';
		if ( $tools ) {
			$protools = '<p class="aiww-nav-h aiww-nav-h-pro" id="aiww-nav-h-pro">' . esc_html( sprintf( __( '%s for employers', 'ai-workwatch' ), $pron ) ) . '</p><ul class="{cls}" aria-labelledby="aiww-nav-h-pro">';
			foreach ( $tools as $k => $t ) {
				$protools .= '<li><a href="' . esc_url( AIWW_Employer::tool_url( $k ) ) . '"' . ( $pro && $k === $tab ? ' aria-current="page"' : '' ) . '><span class="aiww-nav-ic">' . AIWW_Icons::line( $t['icon'] ) . '</span>' . esc_html( $t['label'] ) . '</a></li>';
			}
			$protools .= '</ul>';
		}
		// The bar shows the part of the site you are in: the tracker's sections, or in
		// WorkWatch Pro its tools. The other part is in the phone Menu (and the masthead button).
		if ( $pro && $protools ) {
			$h .= str_replace( '{cls}', 'aiww-nav-track aiww-nav-pro', $protools );
			$h .= '<div class="aiww-nav-progroup aiww-nav-other">' . str_replace( '{cls}', 'aiww-nav-trackmenu', $track ) . '</div>';
		} else {
			$h .= str_replace( '{cls}', 'aiww-nav-track', $track );
			$h .= $protools ? '<div class="aiww-nav-progroup">' . str_replace( '{cls}', 'aiww-nav-pro', $protools ) . '</div>' : '';
		}
		return $h . '</div></div></nav>';
	}

	/** Footer index of every page, in the same two groups as the menu. */
	private static function footer_nav( $brand, $pron ) {
		$h = '<nav class="aiww-foot-nav" aria-label="' . esc_attr__( 'All pages', 'ai-workwatch' ) . '">';
		foreach ( array( __( 'The research', 'ai-workwatch' ) => self::key_views(), __( 'Data and guides', 'ai-workwatch' ) => self::data_views() ) as $head => $list ) {
			$h .= '<div><p class="aiww-foot-h">' . esc_html( $head ) . '</p><ul>';
			foreach ( $list as $slug => $label ) {
				$h .= '<li><a href="' . esc_url( self::url( $slug ) ) . '">' . esc_html( $label ) . '</a></li>';
			}
			$h .= '</ul></div>';
		}
		if ( class_exists( 'AIWW_Employer' ) ) {
			$h .= '<div class="aiww-foot-pro"><p class="aiww-foot-h">' . esc_html( sprintf( __( '%s for employers', 'ai-workwatch' ), $pron ) ) . '</p><ul>';
			foreach ( AIWW_Employer::tools() as $k => $t ) {
				$h .= '<li><a href="' . esc_url( AIWW_Employer::tool_url( $k ) ) . '">' . esc_html( $t['label'] ) . '</a></li>';
			}
			$h .= '</ul></div>';
		}
		return $h . '</nav>';
	}

	/** What each section is for, in one line. Used by the help panel and section tips. */
	public static function view_blurbs() {
		return array(
			'overview'    => __( 'The headline counts, what they mean, and the latest events and briefing.', 'ai-workwatch' ),
			'research'    => __( 'Our main findings, trends in the data, what published studies find, trends and model forecasts.', 'ai-workwatch' ),
			'hypotheses'  => __( 'The questions the study tests, each fixed in advance with its test and the rule for calling a result, and where each stands.', 'ai-workwatch' ),
			'methodology' => __( 'How events are found, checked and counted, and the limits of the figures.', 'ai-workwatch' ),
			'explorer'    => __( 'Rank documented cuts by industry, employer or occupation, search, and select a bar to see the events behind it.', 'ai-workwatch' ),
			'events'      => __( 'Every verified event with its source, filterable by type.', 'ai-workwatch' ),
			'new-jobs'    => __( 'Jobs and roles that employers link to AI, and signals from job ads.', 'ai-workwatch' ),
			'occupations' => __( 'Search all occupations and sort by how exposed their tasks are to AI.', 'ai-workwatch' ),
			'statistics'  => __( 'Official ABS labour market figures for scale: employment, unemployment, participation and vacancies.', 'ai-workwatch' ),
			'briefings'   => __( 'Short notes on what changed and why it matters.', 'ai-workwatch' ),
			'careers'     => __( 'Practical, evidence-based steps for workers and students, with free official tools.', 'ai-workwatch' ),
			'employers'   => __( 'Check your own job titles, or your whole workforce, against AI exposure and the research.', 'ai-workwatch' ),
		);
	}

	/** "How to read this page" tips for each section. */
	private static function view_tips( $view ) {
		$t = array(
			'overview'    => array(
				__( 'Red numbers are job cuts the employer itself linked to AI and that have taken effect. Amber is cuts announced but not yet carried out. Green is jobs created. Under each number are the events it is made of.', 'ai-workwatch' ),
				__( 'The counts are a record of documented cases, not an estimate of every job AI has affected.', 'ai-workwatch' ),
				__( 'Open "How these numbers are counted" under the counter for the exact rules and what was left out.', 'ai-workwatch' ),
			),
			'explorer'    => array(
				__( 'Choose Industry, Employer, Occupation or AI exposure to change what the bars rank.', 'ai-workwatch' ),
				__( 'Solid red bars are counted cuts, amber is announced cuts, and striped grey is cuts linked to AI only by others, which are not counted.', 'ai-workwatch' ),
				__( 'Select any bar to list the events and sources behind it. "Most first" flips the order.', 'ai-workwatch' ),
			),
			'events'      => array(
				__( 'Use the filters to show one type of event. The coloured edge shows the type: red for cuts, green for jobs created, grey for events logged only for comparison.', 'ai-workwatch' ),
				__( '"Counted as announced" and "Counted as already cut" say which total on the Overview the event adds to. Select the label to see that total. Events linked to AI only by journalists or analysts are listed but not counted.', 'ai-workwatch' ),
				__( 'Each event links to its source so you can check it.', 'ai-workwatch' ),
			),
			'new-jobs'    => array(
				__( 'Announced jobs are employer statements; measured figures come from job ads or official data. They are labelled separately.', 'ai-workwatch' ),
				__( 'New jobs are harder to count than cuts, so read the note at the end of the page before comparing the two.', 'ai-workwatch' ),
			),
			'occupations' => array(
				__( 'Automation exposure is a rating, averaged over an occupation\'s tasks, of how well AI could do them. Augmentation exposure rates how well AI could help a worker with them. Both run from 0 to 1. Neither is a share of tasks or of working hours.', 'ai-workwatch' ),
				__( 'Select a column heading to sort. Search by job title, alias or group.', 'ai-workwatch' ),
				__( 'Exposure is not the chance of losing a job: many highly exposed jobs are also highly augmented.', 'ai-workwatch' ),
			),
			'careers'     => array(
				__( 'Pick the tab that fits you: worker, school student or uni and TAFE student.', 'ai-workwatch' ),
				__( 'The steps are general guidance from the evidence, not personal advice. The linked government tools are free.', 'ai-workwatch' ),
			),
			'statistics'  => array(
				__( 'Each chart shows the last three years of an official ABS series, with the latest value and the change over a year.', 'ai-workwatch' ),
				__( 'These figures describe the whole labour market. A change here is not evidence about AI on its own.', 'ai-workwatch' ),
				__( 'Open "Show the figures" under a chart for the numbers as a table.', 'ai-workwatch' ),
			),
			'research'    => array(
				__( 'Start with the main findings: a plain-English summary of what our study has found so far and its limits.', 'ai-workwatch' ),
				__( 'Hover over or tap a label such as H1 to see what that hypothesis asks, in plain words.', 'ai-workwatch' ),
				__( 'Other research is on its own tab. Studies there are labelled by type; comparison-group studies are the strongest evidence of cause and effect.', 'ai-workwatch' ),
				__( 'Model forecasts are AI judgements, shown for comparison. They are not findings.', 'ai-workwatch' ),
			),
			'hypotheses'  => array(
				__( 'Each hypothesis was written down, with its test and the rule for calling the result, in a public dated commit before any test was run.', 'ai-workwatch' ),
				__( 'Hover over or tap a label such as H1 to see what it asks, in plain words.', 'ai-workwatch' ),
				__( 'Inconclusive means the data cannot yet tell; it is not a finding of no effect.', 'ai-workwatch' ),
			),
			'briefings'   => array(
				__( 'Newest first. Numbers in square brackets link to the sources.', 'ai-workwatch' ),
			),
			'methodology' => array(
				__( 'The method version on every page tells you which rules produced the figures.', 'ai-workwatch' ),
				__( 'Reliability figures update as more events are double-coded.', 'ai-workwatch' ),
			),
		);
		return $t[ $view ] ?? array();
	}

	/** The "How to read this page" panel shown under a section's title. */
	private static function howto( $view ) {
		$tips = self::view_tips( $view );
		if ( ! $tips ) {
			return '';
		}
		$h = '<details class="aiww-howto"><summary>' . AIWW_Icons::svg( 'tip' ) . esc_html__( 'How to read this page', 'ai-workwatch' ) . AIWW_Icons::svg( 'down', 'aiww-howto-caret' ) . '</summary><ul>';
		foreach ( $tips as $tip ) {
			$h .= '<li>' . esc_html( $tip ) . '</li>';
		}
		return $h . '</ul><p><a href="#aiww-help" data-aiww-help>' . esc_html__( 'Open the full help guide and glossary', 'ai-workwatch' ) . '</a></p></details>';
	}

	/** Help guide: start here, sections, glossary and common questions. A native dialog, so Esc and focus work without extra code. */
	private static function help_dialog( $view, $home, $site ) {
		$terms = array(
			__( 'Counted cut', 'ai-workwatch' )             => __( 'A verified job cut in Australia where the employer itself said AI was the reason or one of the reasons, and gave a number. It adds to one of two totals: already cut (red) or announced (amber).', 'ai-workwatch' ),
			__( 'Announced, not yet carried out', 'ai-workwatch' ) => __( 'A counted cut the employer has announced for the future. It moves to the cut totals when it takes effect, and is followed up after six months.', 'ai-workwatch' ),
			__( 'Reported link', 'ai-workwatch' )           => AIWW_Signals::meaning( 'reported' ) . ' ' . __( 'Shown beside the counter, never in it.', 'ai-workwatch' ),
			__( 'Possible link', 'ai-workwatch' )           => AIWW_Signals::meaning( 'possible' ),
			__( 'Disputed link', 'ai-workwatch' )           => AIWW_Signals::meaning( 'disputed' ),
			__( 'AI washing', 'ai-workwatch' )              => AIWW_Signals::washing_definition(),
			__( 'Unstated AI', 'ai-workwatch' )             => AIWW_Signals::unstated_definition(),
			__( 'Verified', 'ai-workwatch' )                => __( 'An editor has checked the event against its source. Nothing appears on the site until it is verified.', 'ai-workwatch' ),
			__( 'Comparison round', 'ai-workwatch' )        => __( 'A redundancy round with no AI link, logged so the tracker can show what share of all rounds cite AI.', 'ai-workwatch' ),
			__( 'Automation exposure', 'ai-workwatch' )     => __( 'From Jobs and Skills Australia: a rating from 0 to 1, averaged over an occupation\'s tasks, of how well generative AI could do them. Not a share of tasks or hours, and not the chance of losing a job.', 'ai-workwatch' ),
			__( 'Augmentation exposure', 'ai-workwatch' )   => __( 'A rating from 0 to 1, averaged over an occupation\'s tasks, of how well AI could assist a worker with them. Not a share of tasks or hours.', 'ai-workwatch' ),
			__( 'Method version', 'ai-workwatch' )          => __( 'The version of the counting rules behind the figures. When the rules change, the version changes.', 'ai-workwatch' ),
		);
		$faq = array(
			__( 'Why do many months show 0?', 'ai-workwatch' ) => __( 'Most cuts are announced well before they take effect, and few employers name AI. A zero means none was documented for that month, not that no jobs changed.', 'ai-workwatch' ),
			__( 'Why is a layoff I read about not counted?', 'ai-workwatch' ) => __( 'It is counted only if the employer itself links it to AI and a number of Australian jobs is reported. Otherwise it may be graded as a reported, possible or disputed link, or logged for comparison. Check the Events page.', 'ai-workwatch' ),
			__( 'How often is the data updated?', 'ai-workwatch' ) => __( 'New events are checked and added several times a day. Official statistics follow the ABS release calendar. The date in the top bar shows the last update.', 'ai-workwatch' ),
			__( 'Is this research made by AI?', 'ai-workwatch' ) => __( 'It is AI-assisted, not AI-directed. Dr Chris Gribble set the direction, scope and guardrails, brings the HR expertise, judges AI\'s suggestions on their merit and decides what is adopted. AI helps speed up the work: it wrote the analysis code, drafted most of the hypotheses, the method and the literature review, and wrote most of the text here. A person checks every counted event, and every statistic is computed in code from official ABS and JSA data. Methodology has the details.', 'ai-workwatch' ),
			__( 'Can I use the data?', 'ai-workwatch' ) => __( 'Yes. Every verified event is open data under CC BY 4.0, as JSON or CSV from the links in the footer. Please cite the method version.', 'ai-workwatch' ),
		);
		$h  = '<dialog id="aiww-help" class="aiww-dialog" aria-labelledby="aiww-help-title"><div class="aiww-dialog-in">';
		$h .= '<header class="aiww-dialog-head"><h2 id="aiww-help-title">' . AIWW_Icons::svg( 'help' ) . esc_html__( 'Help and glossary', 'ai-workwatch' ) . '</h2><button type="button" class="aiww-dialog-x" data-aiww-close aria-label="' . esc_attr__( 'Close help', 'ai-workwatch' ) . '">' . AIWW_Icons::svg( 'close' ) . '</button></header>';
		$h .= '<div class="aiww-dialog-body">';
		$h .= '<section><h3>' . esc_html__( 'Start here', 'ai-workwatch' ) . '</h3><ol class="aiww-start">'
			. '<li><strong>' . esc_html__( 'See the headline.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'The Overview shows documented AI-linked job cuts, announced cuts and jobs created, with official figures for scale.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Dig into the detail.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'The Explorer and Events pages show where cuts fall and the source for every case.', 'ai-workwatch' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Check the rules.', 'ai-workwatch' ) . '</strong> ' . esc_html__( 'Methodology explains exactly what is counted and what is not.', 'ai-workwatch' ) . '</li>'
			. '</ol></section>';
		$h .= '<section><h3>' . esc_html__( 'Research tracker sections', 'ai-workwatch' ) . '</h3><ul class="aiww-help-nav">';
		foreach ( self::view_blurbs() as $slug => $blurb ) {
			if ( self::is_pro( $slug ) ) {
				continue;
			}
			$h .= '<li><a class="aiww-hnav" href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $view ? ' aria-current="page"' : '' ) . '><span class="aiww-nav-ic">' . AIWW_Icons::svg( $slug ) . '</span><span><strong>' . esc_html( self::views()[ $slug ] ) . '</strong><small>' . esc_html( $blurb ) . '</small></span></a></li>';
		}
		$h .= '</ul></section>';
		if ( class_exists( 'AIWW_Employer' ) ) {
			$pron = self::pro_brand();
			$h   .= '<section class="aiww-help-pro"><h3>' . esc_html( sprintf( __( '%s: tools for employers', 'ai-workwatch' ), $pron ) ) . '</h3><p class="aiww-note">' . esc_html__( 'A separate product built on the tracker\'s open data. It does not change the research or how events are counted.', 'ai-workwatch' ) . '</p><ul class="aiww-help-nav">';
			foreach ( AIWW_Employer::tools() as $k => $t ) {
				$h .= '<li><a class="aiww-hnav" href="' . esc_url( AIWW_Employer::tool_url( $k ) ) . '"><span class="aiww-nav-ic">' . AIWW_Icons::line( $t['icon'] ) . '</span><span><strong>' . esc_html( $t['label'] ) . '</strong><small>' . esc_html( $t['desc'] . ( $t['includes'] ? '. ' . sprintf( __( 'Includes: %s', 'ai-workwatch' ), implode( ', ', array_column( $t['includes'], 'label' ) ) ) : '' ) ) . '.</small></span></a></li>';
			}
			$h .= '</ul></section>';
		}
		$h .= '<section><h3>' . esc_html__( 'Key terms', 'ai-workwatch' ) . '</h3><dl class="aiww-gloss">';
		foreach ( $terms as $k => $v ) {
			$h .= '<div><dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . '</dd></div>';
		}
		$h .= '</dl></section>';
		$h .= '<section><h3>' . esc_html__( 'Common questions', 'ai-workwatch' ) . '</h3>';
		foreach ( $faq as $q => $a ) {
			$h .= '<details class="aiww-faq"><summary>' . esc_html( $q ) . '</summary><p>' . esc_html( $a ) . '</p></details>';
		}
		$h .= '</section>';
		$h .= '<p class="aiww-note">' . sprintf(
			/* translators: %s: link to the main site */
			esc_html__( 'Spotted an error or missing event? Let us know through %s. Tip: press ? on any page to open this guide.', 'ai-workwatch' ),
			'<a href="' . esc_url( $home ) . '">' . esc_html( $site ) . '</a>'
		) . '</p>';
		return $h . '</div></div></dialog>';
	}

	/** Small signal mark: a pulse line in a rounded square. */
	private static function mark() {
		return '<svg class="aiww-mark" viewBox="0 0 40 40" aria-hidden="true"><rect x="1" y="1" width="38" height="38" rx="9"/><path d="M7 22h7l3-9 5 16 4-11 2 4h5"/></svg>';
	}

	/** Data status: green when the last refresh worked and is recent. */
	private static function status_pill() {
		$last = get_option( 'aiww_feed_last' );
		if ( empty( $last['time'] ) ) {
			return '<span class="aiww-pill is-warn"><i></i>' . esc_html__( 'Awaiting first data load', 'ai-workwatch' ) . '</span>';
		}
		$age = time() - strtotime( get_gmt_from_date( $last['time'] ) );
		$ok  = ! empty( $last['ok'] ) && $age <= 2 * DAY_IN_SECONDS;
		return '<span class="aiww-pill ' . ( $ok ? 'is-ok' : 'is-warn' ) . '"><i></i>' . esc_html( sprintf( $ok ? __( 'Data updated %s', 'ai-workwatch' ) : __( 'Data last updated %s', 'ai-workwatch' ), date_i18n( 'j M Y', strtotime( $last['time'] ) ) ) ) . '</span>';
	}

	/** A section's heading and lede. The heading is the page's H1, worded for search (see AIWW_SEO::copy()). */
	private static function intro( $title, $text ) {
		$h1 = class_exists( 'AIWW_SEO' ) ? AIWW_SEO::get( 'h1' ) : '';
		return '<div class="aiww-intro"><h1>' . esc_html( $h1 ? $h1 : $title ) . '</h1><p>' . esc_html( $text ) . '</p>' . self::howto( self::view() ) . '</div>';
	}

	private static function view_overview() {
		$s     = AIWW_Events::stats();
		$occ   = get_option( 'aiww_occupations' );
		$res   = get_option( 'aiww_research' );
		$brief = (array) get_option( 'aiww_briefings', array() );
		$n     = static function ( $v ) {
			return number_format_i18n( (int) $v );
		};

		$h  = '<div class="aiww-welcome"><h1>' . esc_html( class_exists( 'AIWW_SEO' ) ? AIWW_SEO::get( 'h1', 'overview' ) : __( 'AI jobs tracker for Australia: job cuts, research and employer tools', 'ai-workwatch' ) ) . '</h1><p>' . esc_html__( 'Independent research into whether, and how, AI is changing Australian work. Follow job cuts linked to AI, see which occupations are most exposed, read what our tests have found, and plan for your own workforce.', 'ai-workwatch' ) . '</p>'
			. '<button type="button" class="aiww-btn" data-aiww-help>' . AIWW_Icons::svg( 'help' ) . esc_html__( 'New here? How to read this', 'ai-workwatch' ) . '</button></div>';
		// Lead with what the data shows: who is most and least exposed, and how their job ads and employment are moving.
		$lines = class_exists( 'AIWW_Trends' ) ? AIWW_Trends::overview_lines() : array();
		$h    .= self::risk_panel( $lines['ads'] ?? null );
		$trend = self::trend_panel( 'ads', $lines['ads'] ?? null ) . self::trend_panel( 'employment', $lines['employment'] ?? null );
		if ( $trend ) {
			$h .= '<div class="aiww-grid aiww-grid-2 aiww-trend-grid">' . $trend . '</div>';
		}
		$h .= '<div class="aiww-panel aiww-panel-hero">' . AIWW_Public::counter( array( 'wrap' => 0 ) ) . '</div>';
		$h .= AIWW_Signals::panel();
		$h .= '<div class="aiww-grid aiww-grid-2">' . self::mini_ranking();
		$h .= '<section class="aiww-panel"><div class="aiww-panel-head"><h3>' . AIWW_Icons::svg( 'events' ) . esc_html__( 'Latest AI-linked events', 'ai-workwatch' ) . '</h3><a href="' . esc_url( self::url( 'events' ) ) . '">' . esc_html__( 'All events', 'ai-workwatch' ) . AIWW_Icons::svg( 'arrow' ) . '</a></div>' . AIWW_Public::events( array( 'wrap' => 0, 'limit' => 4, 'ai_only' => 1 ) ) . '</section>';
		$h .= '</div>';
		$h .= '<section class="aiww-panel"><div class="aiww-panel-head"><h3>' . AIWW_Icons::svg( 'briefings' ) . esc_html__( 'Latest briefing', 'ai-workwatch' ) . '</h3><a href="' . esc_url( self::url( 'briefings' ) ) . '">' . esc_html__( 'All briefings', 'ai-workwatch' ) . AIWW_Icons::svg( 'arrow' ) . '</a></div>' . AIWW_Public::briefing( array( 'wrap' => 0 ) ) . '</section>';

		$cards = array(
			'research'    => array( empty( $res['studies'] ) ? __( 'Coming soon', 'ai-workwatch' ) : sprintf( __( '%s studies', 'ai-workwatch' ), $n( count( $res['studies'] ) ) ), __( 'Our findings so far, and what published research says about AI and jobs.', 'ai-workwatch' ) ),
			'hypotheses'  => array( ( $nq = count( (array) ( AIWW_Panel::questions()['hypotheses'] ?? array() ) ) ) ? sprintf( _n( '%s hypothesis', '%s hypotheses', $nq, 'ai-workwatch' ), $n( $nq ) ) : __( 'Coming soon', 'ai-workwatch' ), __( 'What the study tests, fixed in advance, and where each test stands.', 'ai-workwatch' ) ),
			'methodology' => array( sprintf( __( 'Version %s', 'ai-workwatch' ), AIWW_METHOD_VERSION ), __( 'Counting rules, coverage, reliability and limits.', 'ai-workwatch' ) ),
			'explorer'    => array( __( 'Interactive', 'ai-workwatch' ), __( 'Rank and search cuts by industry, employer and occupation, and see AI exposure.', 'ai-workwatch' ) ),
			'events'      => array( sprintf( _n( '%s verified event', '%s verified events', (int) $s['events_total'], 'ai-workwatch' ), $n( $s['events_total'] ) ), __( 'Every documented case, its source and how it was coded.', 'ai-workwatch' ) ),
			'new-jobs'    => array( __( 'What is AI creating?', 'ai-workwatch' ), __( 'New roles, AI skills in demand and verified hiring announcements, with sources.', 'ai-workwatch' ) ),
			'careers'     => array( __( 'Workers and students', 'ai-workwatch' ), __( 'Evidence-based steps and free official tools for deciding what to do next.', 'ai-workwatch' ) ),
			'occupations' => array( empty( $occ['occupations'] ) ? __( 'Coming soon', 'ai-workwatch' ) : sprintf( __( '%s occupations', 'ai-workwatch' ), $n( count( $occ['occupations'] ) ) ), __( 'Official AI exposure measures for Australian occupations.', 'ai-workwatch' ) ),
			'statistics'  => array( sprintf( __( '%s official series', 'ai-workwatch' ), $n( count( AIWW_ABS::series() ) ) ), __( 'Labour market data from the Australian Bureau of Statistics.', 'ai-workwatch' ) ),
			'briefings'   => array( sprintf( _n( '%s briefing', '%s briefings', count( $brief ), 'ai-workwatch' ), $n( count( $brief ) ) ), __( 'Short daily notes on what changed and why it matters.', 'ai-workwatch' ) ),
		);
		$h .= '<div class="aiww-explore">';
		foreach ( $cards as $slug => $c ) {
			$h .= '<a class="aiww-card-link" href="' . esc_url( self::url( $slug ) ) . '"><span class="aiww-card-ic">' . AIWW_Icons::svg( $slug ) . '</span><span class="aiww-card-k">' . esc_html( self::views()[ $slug ] ) . AIWW_Icons::svg( 'arrow' ) . '</span><span class="aiww-card-v">' . esc_html( $c[0] ) . '</span><span class="aiww-card-d">' . esc_html( $c[1] ) . '</span></a>';
		}
		return $h . '</div>';
	}

	/* ------------------------------ Explorer ------------------------------ */

	/**
	 * Everything the explorer shows, built from verified events and the
	 * imported exposure data. Counting follows the counter's rules exactly:
	 * an event's jobs are added only when the employer links the cut to AI,
	 * AI is the primary or a contributing cause, a number of Australian jobs
	 * was reported, and an announced cut has not been reversed. Job numbers
	 * are never split across occupations; occupations are ranked by the
	 * number of events that name them.
	 */
	public static function explorer_data() {
		$cut  = array( 'jobs_eliminated', 'reductions_announced' );
		$rows = AIWW_Events::query( array( 'status' => 'verified', 'limit' => 2000 ) );
		$out  = array( 'events' => array(), 'exposure' => array() );
		foreach ( $rows as $e ) {
			$is_cut  = in_array( $e['category'], $cut, true );
			$bucket  = AIWW_Events::bucket( $e );
			$counted = '' !== $bucket;
			$by_emp  = in_array( $e['attribution'], AIWW_Events::COUNTED_ATTRIBUTION, true ) && in_array( $e['ai_role'], array( 'primary', 'contributing' ), true );
			$reverse = 'planned' === $e['change_status'] && 'reversed' === ( $e['followup_outcome'] ?? '' );
			$why     = '';
			if ( $is_cut && ! $counted ) {
				$why = ! $by_emp ? __( 'The employer has not linked it to AI', 'ai-workwatch' )
					: ( $reverse ? __( 'Announced, then reversed', 'ai-workwatch' ) : ( ! empty( $e['au_jobs_max'] ) ? __( 'Only a ceiling ("up to") was reported', 'ai-workwatch' ) : __( 'No exact number of Australian jobs reported', 'ai-workwatch' ) ) );
			}
			$out['events'][] = array(
				'org'      => (string) $e['organisation'],
				'title'    => (string) $e['title'],
				'date'     => (string) ( $e['effective_date'] ? $e['effective_date'] : $e['announcement_date'] ),
				'cat'      => AIWW_Events::CATEGORIES[ $e['category'] ] ?? $e['category'],
				'cut'      => $is_cut,
				'counted'  => $counted,
				'why'      => $why,
				'jobs'     => null === $e['au_jobs_min'] || '' === (string) $e['au_jobs_min'] ? null : (int) $e['au_jobs_min'],
				'jobs_max' => empty( $e['au_jobs_max'] ) ? null : (int) $e['au_jobs_max'],
				'approx'   => 'approximate' === $e['number_precision'],
				'label'    => AIWW_Public::jobs_label( $e ),
				'status'   => (string) $e['change_status'],
				'attr'     => AIWW_Signals::label( AIWW_Signals::of( $e )['grade'] ) ?: ( AIWW_Events::ATTRIBUTION[ $e['attribution'] ] ?? $e['attribution'] ),
				'industry' => (string) $e['industry'],
				'occs'     => array_values( array_filter( array_map( 'trim', explode( ',', (string) $e['occupations'] ) ) ) ),
				'scope'    => (string) ( AIWW_Events::SCOPE_LABELS[ $e['scope'] ] ?? $e['scope'] ),
				'url'      => esc_url_raw( (string) $e['source_url'] ),
				'src'      => (string) ( $e['source_name'] ? $e['source_name'] : wp_parse_url( (string) $e['source_url'], PHP_URL_HOST ) ),
			);
		}
		$occ = get_option( 'aiww_occupations' );
		foreach ( (array) ( $occ['occupations'] ?? array() ) as $o ) {
			$out['exposure'][] = array(
				'name' => $o['name'],
				'code' => trim( $o['classification'] . ' ' . $o['code'] ),
				'group'=> $o['group'],
				'alias'=> $o['aliases'],
				'emp'  => $o['employment'],
				'empp' => $o['employment_period'],
				'auto' => $o['automation_exposure'],
				'aug'  => $o['augmentation_exposure'],
				'notes'=> (string) ( $o['notes'] ?? '' ),
			);
		}
		$out['exposure_source'] = array( 'name' => (string) ( $occ['source'] ?? '' ), 'url' => (string) ( $occ['source_url'] ?? '' ), 'updated' => (string) ( $occ['updated'] ?? '' ) );
		return $out;
	}

	/** Counted jobs per industry, largest first, for server-rendered rankings. */
	private static function rank_industries( array $events ) {
		$r = array();
		foreach ( $events as $e ) {
			if ( ! $e['counted'] ) {
				continue;
			}
			$k = $e['industry'] ? $e['industry'] : __( 'Industry not stated', 'ai-workwatch' );
			$r[ $k ] = ( $r[ $k ] ?? 0 ) + $e['jobs'];
		}
		arsort( $r );
		return $r;
	}

	private static function view_explorer() {
		wp_enqueue_script( 'aiww-explorer', AIWW_URL . 'assets/aiww-explorer.js', array(), AIWW_VERSION, true );
		$d   = self::explorer_data();
		$h   = self::intro( __( 'Explore the data', 'ai-workwatch' ), __( 'Where documented AI-linked job cuts fall, ranked from most to least, and which occupations published research finds most exposed to AI. Search, switch views and select any bar to see the events and sources behind it.', 'ai-workwatch' ) );
		$h  .= '<div class="aiww-panel aiww-x" data-aiww-explorer>';
		$h  .= '<div class="aiww-x-controls">'
			. '<div class="aiww-seg" role="group" aria-label="' . esc_attr__( 'Rank by', 'ai-workwatch' ) . '">'
			. '<button type="button" data-mode="industry" aria-pressed="true">' . AIWW_Icons::svg( 'industry' ) . esc_html__( 'Industry', 'ai-workwatch' ) . '</button>'
			. '<button type="button" data-mode="org" aria-pressed="false">' . AIWW_Icons::svg( 'employer' ) . esc_html__( 'Employer', 'ai-workwatch' ) . '</button>'
			. '<button type="button" data-mode="occ" aria-pressed="false">' . AIWW_Icons::svg( 'occupation' ) . esc_html__( 'Occupation', 'ai-workwatch' ) . '</button>'
			. '<button type="button" data-mode="exposure" aria-pressed="false">' . AIWW_Icons::svg( 'exposure' ) . esc_html__( 'AI exposure', 'ai-workwatch' ) . '</button>'
			. '</div>'
			. '<input type="search" class="aiww-search aiww-x-q" placeholder="' . esc_attr__( 'Search employers, industries, occupations, events…', 'ai-workwatch' ) . '" aria-label="' . esc_attr__( 'Search the data', 'ai-workwatch' ) . '">'
			. '<button type="button" class="aiww-x-sort" aria-pressed="false">' . AIWW_Icons::svg( 'sort' ) . '<span>' . esc_html__( 'Most first', 'ai-workwatch' ) . '</span></button>'
			. '</div>';
		$h .= '<p class="aiww-x-desc aiww-note" aria-live="polite"></p>';
		$h .= '<div class="aiww-x-legend"></div>';
		$h .= '<div class="aiww-x-chart" role="list"></div>';
		$h .= '<div class="aiww-x-detail" aria-live="polite"></div>';
		// Without JavaScript: the industry ranking as a plain table.
		$h .= '<noscript><table class="aiww-table"><thead><tr><th>' . esc_html__( 'Industry', 'ai-workwatch' ) . '</th><th>' . esc_html__( 'Counted Australian jobs', 'ai-workwatch' ) . '</th></tr></thead><tbody>';
		foreach ( self::rank_industries( $d['events'] ) as $k => $v ) {
			$h .= '<tr><td>' . esc_html( $k ) . '</td><td>' . esc_html( number_format_i18n( $v ) ) . '</td></tr>';
		}
		$h .= '</tbody></table></noscript>';
		$h .= '<script type="application/json" class="aiww-x-data">' . wp_json_encode( $d, JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>';
		$h .= '</div>';
		$h .= '<p class="aiww-note">' . esc_html__( 'Job numbers come only from verified events that the employer itself linked to AI, counted the same way as the headline counter. Events linked to AI only by journalists, or with no number reported, are shown in grey and are not added in. One event\'s jobs are never split between occupations, so occupations are ranked by how many events name them. Exposure measures show how much of an occupation\'s tasks AI could change; they are not the chance of losing a job.', 'ai-workwatch' ) . '</p>';
		return $h;
	}

	/** Compact ranking for the overview, linking to the explorer. */
	private static function mini_ranking() {
		$d    = self::explorer_data();
		$rank = array_slice( self::rank_industries( $d['events'] ), 0, 5, true );
		$h    = '<section class="aiww-panel"><div class="aiww-panel-head"><h3>' . AIWW_Icons::svg( 'industry' ) . esc_html__( 'Where counted cuts fall, by industry', 'ai-workwatch' ) . '</h3><a href="' . esc_url( self::url( 'explorer' ) ) . '">' . esc_html__( 'Explore the data', 'ai-workwatch' ) . AIWW_Icons::svg( 'arrow' ) . '</a></div>';
		if ( ! $rank ) {
			return $h . '<p class="aiww-empty">' . esc_html__( 'No counted cuts are recorded yet.', 'ai-workwatch' ) . '</p></section>';
		}
		// Split each industry into cuts that have happened and cuts still to come.
		$plan = array();
		foreach ( $d['events'] as $e ) {
			if ( $e['counted'] && 'planned' === $e['status'] ) {
				$k          = $e['industry'] ? $e['industry'] : __( 'Industry not stated', 'ai-workwatch' );
				$plan[ $k ] = ( $plan[ $k ] ?? 0 ) + $e['jobs'];
			}
		}
		$max = max( $rank );
		$h  .= '<ol class="aiww-mini">';
		foreach ( $rank as $k => $v ) {
			$p    = min( $v, $plan[ $k ] ?? 0 );
			$done = $v - $p;
			$tip  = sprintf( __( '%1$s: %2$s happened, %3$s announced', 'ai-workwatch' ), $k, number_format_i18n( $done ), number_format_i18n( $p ) );
			$h   .= '<li title="' . esc_attr( $tip ) . '"><span class="aiww-mini-k">' . esc_html( $k ) . '</span><span class="aiww-mini-bar">'
				. ( $done ? '<i style="width:' . esc_attr( max( 2, round( 100 * $done / $max ) ) ) . '%"></i>' : '' )
				. ( $p ? '<i class="is-plan" style="width:' . esc_attr( max( 2, round( 100 * $p / $max ) ) ) . '%"></i>' : '' )
				. '</span><span class="aiww-mini-v">' . esc_html( number_format_i18n( $v ) ) . '</span></li>';
		}
		$h .= '</ol><p class="aiww-mini-key"><span><i></i>' . esc_html__( 'Cuts that have happened', 'ai-workwatch' ) . '</span><span><i class="is-plan"></i>' . esc_html__( 'Announced, not yet carried out', 'ai-workwatch' ) . '</span></p>';
		return $h . '<p class="aiww-note">' . esc_html__( 'Only cuts the employer itself linked to AI. Open the explorer to see every event, including those not counted.', 'ai-workwatch' ) . '</p></section>';
	}

	/** Occupations with an automation exposure score, as [ name, code, score, label ]. */
	private static function exposure_rows() {
		$occ  = get_option( 'aiww_occupations' );
		$rows = array();
		foreach ( (array) ( $occ['occupations'] ?? array() ) as $o ) {
			if ( preg_match( '/^([0-9.]+)\s*(?:\((.+)\))?/', (string) ( $o['automation_exposure'] ?? '' ), $m ) ) {
				$rows[] = array( (string) $o['name'], (string) $o['code'], (float) $m[1], $m[2] ?? '' );
			}
		}
		return $rows;
	}

	/**
	 * The five occupations most and least exposed to AI automation, side by
	 * side, each with its change in online job ads since the base month when
	 * the historical data is loaded.
	 */
	private static function risk_panel( $ads = null ) {
		$rows = self::exposure_rows();
		if ( count( $rows ) < 10 ) {
			return '';
		}
		usort( $rows, static function ( $a, $b ) {
			return $b[2] <=> $a[2] ?: strcmp( $a[0], $b[0] );
		} );
		$most  = array_slice( $rows, 0, 5 );
		$least = array_slice( $rows, -5 );
		usort( $least, static function ( $a, $b ) {
			return $a[2] <=> $b[2] ?: strcmp( $a[0], $b[0] );
		} );
		$since = $ads ? AIWW_Public::period( $ads['base'] ) : '';
		$list  = static function ( array $list, $cls ) use ( $ads, $since ) {
			$h = '<ol class="aiww-risk-list ' . $cls . '">';
			foreach ( $list as $i => $r ) {
				$chg = $ads['change'][ $r[1] ] ?? null;
				$h  .= '<li><span class="aiww-risk-n">' . ( $i + 1 ) . '</span><span class="aiww-risk-name">' . esc_html( $r[0] ) . '</span>'
					. '<span class="aiww-risk-bar"><i style="width:' . esc_attr( max( 2, round( 100 * $r[2] ) ) ) . '%"></i></span>'
					. '<span class="aiww-risk-v">' . esc_html( number_format( $r[2], 2 ) ) . '</span>';
				if ( null !== $chg ) {
					$dir = $chg > 0.005 ? 'up' : ( $chg < -0.005 ? 'down' : '' );
					$h  .= '<span class="aiww-risk-ads' . ( $dir ? ' is-' . $dir : '' ) . '" title="' . esc_attr( sprintf( __( 'Online job ads, %1$s against %2$s', 'ai-workwatch' ), AIWW_Public::period( $ads['latest'] ), $since ) ) . '">'
						. ( $dir ? AIWW_Icons::svg( $dir ) : '' ) . esc_html( sprintf( __( '%s job ads', 'ai-workwatch' ), sprintf( '%+d%%', round( 100 * $chg ) ) ) ) . '</span>';
				}
				$h .= '</li>';
			}
			return $h . '</ol>';
		};
		$occ = get_option( 'aiww_occupations' );
		$src = ! empty( $occ['source_url'] ) ? '<a href="' . esc_url( $occ['source_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Jobs and Skills Australia', 'ai-workwatch' ) . '</a>' : esc_html__( 'Jobs and Skills Australia', 'ai-workwatch' );
		$h   = '<section class="aiww-panel aiww-risk"><div class="aiww-panel-head"><h3>' . AIWW_Icons::svg( 'exposure' ) . esc_html__( 'Jobs most and least at risk from AI automation', 'ai-workwatch' ) . '</h3><a href="' . esc_url( self::url( 'occupations' ) ) . '">' . esc_html( sprintf( __( 'All %s occupations', 'ai-workwatch' ), number_format_i18n( count( $rows ) ) ) ) . AIWW_Icons::svg( 'arrow' ) . '</a></div>';
		$h  .= '<div class="aiww-risk-cols">'
			. '<div><h4 class="aiww-risk-h is-most">' . AIWW_Icons::svg( 'up' ) . esc_html__( '5 most exposed', 'ai-workwatch' ) . '</h4>' . $list( $most, 'is-most' ) . '</div>'
			. '<div><h4 class="aiww-risk-h is-least">' . AIWW_Icons::svg( 'down' ) . esc_html__( '5 least exposed', 'ai-workwatch' ) . '</h4>' . $list( $least, 'is-least' ) . '</div>'
			. '</div>';
		$h  .= '<p class="aiww-note">' . sprintf(
			/* translators: 1: source link. */
			esc_html__( 'Score: how well generative AI could do an occupation\'s tasks, rated 0 to 1 and averaged, from %s. It is not a share of tasks or hours, or the chance of losing the job.', 'ai-workwatch' ),
			$src
		) . ( $ads ? ' ' . esc_html( sprintf( __( 'Job ads: change in online job ads from %1$s to %2$s (JSA Internet Vacancy Index), across all of the economy\'s ups and downs, not only AI.', 'ai-workwatch' ), $since, AIWW_Public::period( $ads['latest'] ) ) ) : '' ) . '</p>';
		return $h . '</section>';
	}

	/** Most against least exposed fifth of occupations over time, indexed to the base month. */
	private static function trend_panel( $ds, $l ) {
		if ( empty( $l['most']['index'] ) || empty( $l['least']['index'] ) ) {
			return '';
		}
		$titles = array(
			'ads'        => __( 'Job ads: most vs least exposed jobs', 'ai-workwatch' ),
			'employment' => __( 'Employment: most vs least exposed jobs', 'ai-workwatch' ),
			'hours'      => __( 'Hours worked: most vs least exposed jobs', 'ai-workwatch' ),
		);
		$src    = array(
			'ads'        => __( 'JSA Internet Vacancy Index, 3-month average', 'ai-workwatch' ),
			'employment' => __( 'ABS Labour Force, Detailed (EQ08), quarterly', 'ai-workwatch' ),
			'hours'      => __( 'ABS Labour Force, Detailed (EQ08), quarterly', 'ai-workwatch' ),
		);
		$per  = $l['periods'];
		$base = AIWW_Public::period( $l['base'] );
		$end  = AIWW_Public::period( $l['latest'] );
		$m    = $l['most']['index'];
		$s    = $l['least']['index'];
		$vals = array_merge( $m, $s, array( 100 ) );
		$step = ( max( $vals ) - min( $vals ) ) > 60 ? 20 : 10;
		$lo   = floor( min( $vals ) / $step ) * $step;
		$hi   = ceil( max( $vals ) / $step ) * $step;
		$w    = 600;
		$ht   = 240;
		$pl   = 46;
		$pr   = 14;
		$pt   = 12;
		$pb   = 34;
		$n    = count( $per );
		$x    = static function ( $i ) use ( $n, $w, $pl, $pr ) {
			return round( $pl + $i * ( $w - $pl - $pr ) / max( 1, $n - 1 ), 1 );
		};
		$y    = static function ( $v ) use ( $lo, $hi, $ht, $pt, $pb ) {
			return round( $pt + ( $hi - $v ) / max( 1, $hi - $lo ) * ( $ht - $pt - $pb ), 1 );
		};
		$pts  = static function ( array $v ) use ( $x, $y ) {
			$o = array();
			foreach ( $v as $i => $val ) {
				$o[] = $x( $i ) . ',' . $y( $val );
			}
			return implode( ' ', $o );
		};
		$pm   = end( $m ) - 100;
		$psl  = end( $s ) - 100;
		$fmt  = static function ( $v ) {
			return sprintf( '%+.1f%%', $v );
		};
		$svg  = '<svg class="aiww-chart aiww-trend-chart" viewBox="0 0 ' . $w . ' ' . $ht . '" role="img" aria-label="' . esc_attr( sprintf( __( '%1$s, indexed to 100 in %2$s. By %3$s the most exposed fifth of occupations stood at %4$s and the least exposed fifth at %5$s.', 'ai-workwatch' ), $titles[ $ds ] ?? $ds, $base, $end, number_format( end( $m ), 1 ), number_format( end( $s ), 1 ) ) ) . '">';
		for ( $t = $lo; $t <= $hi + $step / 2; $t += $step ) {
			$svg .= '<line class="aiww-grid-l' . ( 100 == $t ? ' is-base' : '' ) . '" x1="' . $pl . '" x2="' . ( $w - $pr ) . '" y1="' . $y( $t ) . '" y2="' . $y( $t ) . '"/><text class="aiww-axis" x="' . ( $pl - 8 ) . '" y="' . ( $y( $t ) + 4 ) . '" text-anchor="end">' . esc_html( (int) $t ) . '</text>';
		}
		$bi = array_search( $l['base'], $per, true );
		if ( false !== $bi ) {
			$svg .= '<line class="aiww-base-v" x1="' . $x( $bi ) . '" x2="' . $x( $bi ) . '" y1="' . $pt . '" y2="' . ( $ht - $pb ) . '"/>';
		}
		$svg .= '<polyline class="aiww-tl is-least" points="' . esc_attr( $pts( $s ) ) . '"/><polyline class="aiww-tl is-most" points="' . esc_attr( $pts( $m ) ) . '"/>';
		$svg .= '<circle class="aiww-td is-least" cx="' . $x( $n - 1 ) . '" cy="' . $y( end( $s ) ) . '" r="4.5"/><circle class="aiww-td is-most" cx="' . $x( $n - 1 ) . '" cy="' . $y( end( $m ) ) . '" r="4.5"/>';
		$ticks = array( 0 => 'start', $n - 1 => 'end' );
		if ( false !== $bi && $bi > $n * 0.2 && $bi < $n * 0.8 ) {
			$ticks[ $bi ] = 'middle';
		}
		foreach ( $ticks as $i => $anchor ) {
			$svg .= '<text class="aiww-axis" x="' . $x( $i ) . '" y="' . ( $ht - 8 ) . '" text-anchor="' . $anchor . '">' . esc_html( AIWW_Public::period( $per[ $i ] ) ) . '</text>';
		}
		$svg .= '</svg>';

		$gap = $pm - $psl;
		$h   = '<section class="aiww-panel aiww-trend"><div class="aiww-panel-head"><h3>' . AIWW_Icons::svg( 'statistics' ) . esc_html( $titles[ $ds ] ?? $ds ) . '</h3><a href="' . esc_url( self::url( 'research' ) ) . '">' . esc_html__( 'Full trend analysis', 'ai-workwatch' ) . AIWW_Icons::svg( 'arrow' ) . '</a></div>';
		$h  .= '<div class="aiww-trend-figs">'
			. '<div class="aiww-trend-fig is-most"><span class="aiww-num">' . esc_html( $fmt( $pm ) ) . '</span><span class="aiww-lbl">' . esc_html( sprintf( __( 'Most exposed fifth (%d jobs)', 'ai-workwatch' ), $l['most']['occupations'] ) ) . '</span></div>'
			. '<div class="aiww-trend-fig is-least"><span class="aiww-num">' . esc_html( $fmt( $psl ) ) . '</span><span class="aiww-lbl">' . esc_html( sprintf( __( 'Least exposed fifth (%d jobs)', 'ai-workwatch' ), $l['least']['occupations'] ) ) . '</span></div>'
			. '</div>';
		$h  .= '<p class="aiww-trend-say">' . esc_html( sprintf(
			abs( $gap ) < 1 ? __( 'From %1$s to %2$s, the most and least exposed jobs moved about the same.', 'ai-workwatch' )
				: ( $gap < 0 ? __( 'From %1$s to %2$s, the most exposed jobs did %3$s points worse than the least exposed.', 'ai-workwatch' )
					: __( 'From %1$s to %2$s, the most exposed jobs did %3$s points better than the least exposed.', 'ai-workwatch' ) ),
			$base, $end, number_format( abs( $gap ), 1 )
		) ) . '</p>';
		$h  .= $svg;
		$h  .= '<p class="aiww-mini-key"><span><i class="is-most"></i>' . esc_html__( 'Most exposed fifth', 'ai-workwatch' ) . '</span><span><i class="is-least"></i>' . esc_html__( 'Least exposed fifth', 'ai-workwatch' ) . '</span><span>' . esc_html( sprintf( __( '%s = 100', 'ai-workwatch' ), $base ) ) . '</span></p>';
		$h  .= '<p class="aiww-note">' . esc_html( sprintf( __( 'Source: %1$s, latest data %2$s. Occupations are ranked by JSA automation exposure and split into fifths that each hold a fifth of 2021 employment, the same bands as the Research page; each line adds up its occupations. ChatGPT was released on 30 November 2022. A difference is a pattern to watch, not proof that AI caused it.', 'ai-workwatch' ), $src[ $ds ] ?? '', $end ) )
			. ( 'ads' === $ds ? ' ' . esc_html__( 'Job ads boomed after COVID and peaked in 2022, so some of any fall since then may be that boom ending. The gap in job ads between the most and least exposed jobs was already widening before ChatGPT\'s release on 30 November 2022, so on its own it is not evidence of an AI effect.', 'ai-workwatch' ) : '' ) . '</p>';
		return $h . '</section>';
	}

	private static function view_events() {
		$cat  = isset( $_GET['aiww_cat'] ) ? sanitize_key( wp_unslash( $_GET['aiww_cat'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$cat  = isset( AIWW_Events::CATEGORIES[ $cat ] ) ? $cat : '';
		$sig  = isset( $_GET['aiww_signal'] ) ? sanitize_key( wp_unslash( $_GET['aiww_signal'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$sig  = in_array( $sig, AIWW_Signals::GRADES, true ) ? $sig : '';
		$h    = self::intro( __( 'Documented events', 'ai-workwatch' ), __( 'Australian employment changes linked to AI in public reports, each checked by an editor against its source. Only events where the employer itself links the change to AI are added to the counter.', 'ai-workwatch' ) );
		$h   .= '<p class="aiww-chips-l">' . esc_html__( 'By strength of the AI link', 'ai-workwatch' ) . '</p><div class="aiww-chips" role="list">';
		foreach ( AIWW_Signals::GRADES as $k ) {
			$h .= '<a role="listitem" href="' . esc_url( self::url( 'events', array( 'aiww_signal' => $k ) ) ) . '"' . ( $k === $sig ? ' aria-current="true"' : '' ) . '>' . esc_html( AIWW_Signals::label( $k ) ) . '</a>';
		}
		$h   .= '</div><p class="aiww-chips-l">' . esc_html__( 'By type of change', 'ai-workwatch' ) . '</p>';
		$h   .= '<div class="aiww-chips" role="list">';
		$h   .= '<a role="listitem" href="' . esc_url( self::url( 'events' ) ) . '"' . ( '' === $cat && '' === $sig ? ' aria-current="true"' : '' ) . '>' . esc_html__( 'All', 'ai-workwatch' ) . '</a>';
		foreach ( AIWW_Events::CATEGORIES as $k => $label ) {
			if ( 'unrelated' === $k ) {
				continue;
			}
			$h .= '<a role="listitem" href="' . esc_url( self::url( 'events', array( 'aiww_cat' => $k ) ) ) . '"' . ( $k === $cat ? ' aria-current="true"' : '' ) . '>' . esc_html( preg_replace( '/^AI-related /', '', $label ) ) . '</a>';
		}
		$h .= '</div>';
		return $h . ( $sig ? '<p>' . esc_html( AIWW_Signals::meaning( $sig ) ) . '</p>' : '' ) . '<div class="aiww-panel">' . AIWW_Public::events( array( 'wrap' => 0, 'limit' => 100, 'category' => $sig ? '' : $cat, 'signal' => $sig ) ) . '</div>';
	}

	private static function view_new_jobs() {
		$d = get_option( AIWW_Guidance::CREATION_OPT );
		return self::intro( __( 'What jobs is AI creating?', 'ai-workwatch' ), ! empty( $d['intro'] ) ? $d['intro'] : __( 'New roles, demand for AI skills and employer hiring announcements in Australia, recorded with the same evidence rules as job cuts.', 'ai-workwatch' ) )
			. AIWW_Guidance::new_jobs( array( 'wrap' => 0 ) );
	}

	private static function view_careers() {
		$d = get_option( AIWW_Guidance::GUIDANCE_OPT );
		return self::intro( __( 'Making good decisions about work and study', 'ai-workwatch' ), ! empty( $d['intro'] ) ? $d['intro'] : __( 'What the Australian evidence says so far, and free official tools for workers and students.', 'ai-workwatch' ) )
			. AIWW_Guidance::careers( array( 'wrap' => 0 ) );
	}

	private static function view_occupations() {
		return self::intro( __( 'Occupations and AI exposure', 'ai-workwatch' ), __( 'How strongly AI could affect each occupation\'s tasks, from published Australian research, beside official employment figures.', 'ai-workwatch' ) )
			. '<div class="aiww-panel">' . AIWW_Public::occupations( array( 'wrap' => 0 ) ) . '</div>';
	}

	private static function view_employers() {
		// Straight to the tool: a heading and one line, with the background folded below it.
		list( $h, $lead ) = AIWW_Employer::lead( AIWW_Employer::tab() );
		$h1               = class_exists( 'AIWW_SEO' ) ? AIWW_SEO::get( 'h1' ) : '';
		$h                = '' !== $h ? $h : ( $h1 ? $h1 : __( 'AI and your workforce', 'ai-workwatch' ) );
		return '<div class="aiww-intro"><h1>' . esc_html( $h ) . '</h1><p>' . esc_html( $lead ) . '</p></div>' . AIWW_Employer::view();
	}

	private static function view_statistics() {
		$h      = self::intro( __( 'Official statistics', 'ai-workwatch' ), __( 'Labour market series from the Australian Bureau of Statistics, on their own release schedules. They show the whole labour market, not AI alone.', 'ai-workwatch' ) );
		$series = AIWW_ABS::series();
		if ( ! $series ) {
			return $h . '<div class="aiww-panel"><p class="aiww-empty">' . esc_html__( 'No official series have been set up yet.', 'ai-workwatch' ) . '</p></div>';
		}
		$h .= '<div class="aiww-grid aiww-grid-2">';
		foreach ( $series as $s ) {
			$h .= AIWW_Public::stats( array( 'label' => $s['label'], 'wrap' => 0 ) );
		}
		return $h . '</div>';
	}

	private static function view_research() {
		$tab   = isset( $_GET['aiww_tab'] ) ? sanitize_key( wp_unslash( $_GET['aiww_tab'] ) ) : 'ours'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs  = array(
			'ours'   => array( __( 'Our study', 'ai-workwatch' ), self::url( 'research' ) ),
			'models' => array( __( 'Model reliability', 'ai-workwatch' ), self::url( 'research', array( 'aiww_tab' => 'models' ) ) ),
			'other'  => array( __( 'Other research', 'ai-workwatch' ), self::url( 'research', array( 'aiww_tab' => 'other' ) ) ),
		);
		if ( ! self::MODEL_PANEL_PUBLIC ) {
			unset( $tabs['models'] );
		}
		$tab   = isset( $tabs[ $tab ] ) ? $tab : 'ours';
		$h  = self::intro( __( 'Research', 'ai-workwatch' ), 'other' === $tab
			? __( 'What published studies in Australia and overseas find about AI and jobs, labelled by how strong their evidence is.', 'ai-workwatch' )
			: ( 'models' === $tab ? __( 'How far the five AI models can be relied on: whether they agree with each other, give the same answer when asked again, and, once results arrive, were right.', 'ai-workwatch' ) : ( self::MODEL_PANEL_PUBLIC ? __( 'Our own study of whether AI is changing work in Australia: the main findings so far, how we are testing it, and what AI models predict.', 'ai-workwatch' ) : __( 'Our own study of whether AI is changing work in Australia: the main findings so far and how we are testing it.', 'ai-workwatch' ) ) ) );
		$h .= '<nav class="aiww-tabs" aria-label="' . esc_attr__( 'Research pages', 'ai-workwatch' ) . '">';
		foreach ( $tabs as $k => $t ) {
			$h .= '<a href="' . esc_url( $t[1] ) . '"' . ( $k === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $t[0] ) . '</a>';
		}
		$h .= '</nav>';
		if ( 'models' === $tab ) {
			return $h . '<div class="aiww-panel" id="aiww-r-reliability">' . AIWW_ModelCheck::render() . '</div>';
		}
		if ( 'other' === $tab ) {
			return $h . '<div class="aiww-panel" id="aiww-r-studies">' . AIWW_Public::research( array( 'wrap' => 0, 'limit' => 100 ) ) . '</div>';
		}
		$parts = array(
			'aiww-r-report' => array( __( 'Main findings', 'ai-workwatch' ), AIWW_Panel::report() ),
			'aiww-r-plan'   => array( __( 'How we are testing it', 'ai-workwatch' ), '<section class="aiww-plan"><h3>' . esc_html__( 'How we are testing it', 'ai-workwatch' ) . '</h3><p>' . esc_html__( 'The hypotheses, how each is tested and the rule for calling each result were fixed in a public dated commit before any test was run. Each has its own entry, with where it stands now.', 'ai-workwatch' ) . '</p><p><a class="aiww-btn" href="' . esc_url( self::url( 'hypotheses' ) ) . '">' . AIWW_Icons::svg( 'hypotheses' ) . esc_html__( 'See the hypotheses', 'ai-workwatch' ) . '</a> <a href="' . esc_url( self::url( 'methodology' ) ) . '">' . esc_html__( 'Read the methodology', 'ai-workwatch' ) . '</a></p></section>' ),
			'aiww-r-trends' => array( __( 'Trends in the data', 'ai-workwatch' ), AIWW_Trends::render() ),
		);
		if ( self::MODEL_PANEL_PUBLIC ) {
			$parts['aiww-r-models'] = array( __( 'What AI models predict', 'ai-workwatch' ), AIWW_Panel::render() );
		}
		$h .= '<nav class="aiww-toc" aria-label="' . esc_attr__( 'On this page', 'ai-workwatch' ) . '"><span>' . AIWW_Icons::svg( 'contents' ) . esc_html__( 'On this page', 'ai-workwatch' ) . '</span>';
		foreach ( $parts as $id => $p ) {
			$h .= '<a href="#' . esc_attr( $id ) . '">' . esc_html( $p[0] ) . '</a>';
		}
		$h .= '</nav>';
		foreach ( $parts as $id => $p ) {
			$h .= '<div class="aiww-panel" id="' . esc_attr( $id ) . '">' . $p[1] . '</div>';
		}
		return $h;
	}

	/** The pre-registered hypotheses: what is tested, how, and the verdict rules fixed in advance. */
	private static function view_hypotheses() {
		return self::intro( __( 'Hypotheses', 'ai-workwatch' ), __( 'What our study tests about AI and Australian jobs: each hypothesis, its test, the smallest effect worth detecting and the rule for calling the result, all fixed in advance.', 'ai-workwatch' ) )
			. '<div class="aiww-panel" id="aiww-r-plan">' . AIWW_Panel::plan() . '</div>'
			. '<p class="aiww-note"><a href="' . esc_url( self::url( 'research' ) ) . '">' . esc_html__( 'Main findings so far', 'ai-workwatch' ) . '</a> · <a href="' . esc_url( self::url( 'methodology' ) ) . '">' . esc_html__( 'Methodology', 'ai-workwatch' ) . '</a></p>';
	}

	private static function view_briefings() {
		return self::intro( __( 'Briefings', 'ai-workwatch' ), __( 'Short notes on newly documented events and research, with sources.', 'ai-workwatch' ) )
			. '<div class="aiww-panel">' . AIWW_Public::briefing( array( 'wrap' => 0, 'count' => 30 ) ) . '</div>';
	}

	private static function view_methodology() {
		return self::intro( __( 'Methodology', 'ai-workwatch' ), __( 'How events are found, checked and counted, and what the figures can and cannot tell you.', 'ai-workwatch' ) )
			. '<div class="aiww-panel">' . AIWW_Public::methodology( array( 'wrap' => 0, 'open' => 1 ) ) . '</div>';
	}
}
