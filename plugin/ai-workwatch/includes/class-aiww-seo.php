<?php
/**
 * Search visibility for the tracker's sections.
 *
 * Every section of [ai_workwatch_app] gets its own search title, meta
 * description, social preview text, structured data (WebPage, breadcrumb,
 * and a Dataset on the sections that publish open data) and a place in the
 * site's XML sitemap. If Yoast SEO or Rank Math is active, their output is
 * fed through their own filters instead, so nothing is printed twice and
 * their canonical points at the section rather than the page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_SEO {

	public static function init() {
		add_filter( 'document_title_parts', array( __CLASS__, 'title_parts' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 2 );
		add_filter( 'jetpack_open_graph_tags', array( __CLASS__, 'jetpack_tags' ), 20 );
		add_filter( 'jetpack_seo_meta_tags', array( __CLASS__, 'jetpack_meta' ), 20 );
		add_filter( 'wp_sitemaps_posts_entry', array( __CLASS__, 'core_sitemap_entry' ), 10, 3 );
		add_action( 'init', array( __CLASS__, 'core_sitemap_provider' ), 30 );
		add_action( 'sm_buildmap', array( __CLASS__, 'google_xml_sitemaps' ) );

		// Yoast SEO and Rank Math: hand them our text and section canonical.
		add_filter( 'wpseo_title', array( __CLASS__, 'seo_title' ) );
		add_filter( 'wpseo_metadesc', array( __CLASS__, 'seo_desc' ) );
		add_filter( 'wpseo_opengraph_title', array( __CLASS__, 'seo_title' ) );
		add_filter( 'wpseo_opengraph_desc', array( __CLASS__, 'seo_desc' ) );
		add_filter( 'wpseo_opengraph_url', array( __CLASS__, 'seo_url' ) );
		add_filter( 'wpseo_canonical', array( __CLASS__, 'seo_url' ) );
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'seo_title' ) );
		add_filter( 'rank_math/frontend/description', array( __CLASS__, 'seo_desc' ) );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'seo_url' ) );
		add_filter( 'rank_math/opengraph/facebook/og_title', array( __CLASS__, 'seo_title' ) );
		add_filter( 'rank_math/opengraph/facebook/og_description', array( __CLASS__, 'seo_desc' ) );
		add_filter( 'rank_math/opengraph/facebook/og_url', array( __CLASS__, 'seo_url' ) );
	}

	/**
	 * Search copy for each section: the title people see in Google, the
	 * section's H1, and its meta description (kept under about 155 characters).
	 * Titles lead with the words people search for.
	 */
	public static function copy() {
		return array(
			'overview'    => array(
				'title' => __( 'AI Jobs Tracker Australia: job cuts, research, employer tools', 'ai-workwatch' ),
				'h1'    => __( 'AI jobs tracker for Australia: job cuts, research and employer tools', 'ai-workwatch' ),
				'desc'  => __( 'Is AI changing Australian jobs? See AI-linked job cuts with sources, check AI exposure by occupation, read the research and use free workforce planning tools.', 'ai-workwatch' ),
			),
			'explorer'    => array(
				'title' => __( 'AI job cuts in Australia by industry, employer and occupation', 'ai-workwatch' ),
				'h1'    => __( 'Explore AI job cuts by industry, employer and occupation', 'ai-workwatch' ),
				'desc'  => __( 'Where documented AI-linked job cuts in Australia fall, ranked by industry, employer and occupation, with the source behind every event.', 'ai-workwatch' ),
			),
			'events'      => array(
				'title' => __( 'Australian AI job cuts and layoffs: verified events list', 'ai-workwatch' ),
				'h1'    => __( 'Documented AI job cuts and changes in Australia', 'ai-workwatch' ),
				'desc'  => __( 'Every Australian job cut, hiring change and restructure publicly linked to AI, checked against its source. See which ones the employer itself blamed on AI.', 'ai-workwatch' ),
			),
			'new-jobs'    => array(
				'title' => __( 'New AI jobs in Australia: roles and skills AI is creating', 'ai-workwatch' ),
				'h1'    => __( 'What jobs is AI creating in Australia?', 'ai-workwatch' ),
				'desc'  => __( 'New roles, AI skills demand and employer hiring announcements in Australia, recorded with the same evidence rules as AI job cuts.', 'ai-workwatch' ),
			),
			'occupations' => array(
				'title' => __( 'Which jobs are most exposed to AI in Australia? Occupation list', 'ai-workwatch' ),
				'h1'    => __( 'Which Australian occupations are most exposed to AI?', 'ai-workwatch' ),
				'desc'  => __( 'Search every Australian occupation by AI automation and augmentation exposure, from Jobs and Skills Australia research, beside ABS employment figures.', 'ai-workwatch' ),
			),
			'employers'   => array(
				'title' => __( 'AI workforce planning for employers: role exposure check', 'ai-workwatch' ),
				'h1'    => __( 'How will AI change the roles in your workforce?', 'ai-workwatch' ),
				'desc'  => __( 'Check your job titles or whole workforce against official Australian AI exposure data, with plain-English implications and the research behind them. Free.', 'ai-workwatch' ),
			),
			'careers'     => array(
				'title' => __( 'Careers and AI in Australia: what to study and how to adapt', 'ai-workwatch' ),
				'h1'    => __( 'Making good decisions about work, study and AI', 'ai-workwatch' ),
				'desc'  => __( 'Evidence-based guidance for Australian workers and students on AI and careers, with free official tools for planning work and study.', 'ai-workwatch' ),
			),
			'statistics'  => array(
				'title' => __( 'Australian labour market statistics and AI: ABS data', 'ai-workwatch' ),
				'h1'    => __( 'Official Australian labour market statistics', 'ai-workwatch' ),
				'desc'  => __( 'ABS employment, unemployment, participation and job vacancy figures, for putting AI-linked job changes in Australia in scale.', 'ai-workwatch' ),
			),
			'research'    => array(
				'title' => __( 'Is AI taking jobs in Australia? Research and evidence', 'ai-workwatch' ),
				'h1'    => __( 'Research on AI and jobs in Australia', 'ai-workwatch' ),
				'desc'  => __( 'Our pre-registered study of AI and Australian jobs, plus what published research from the RBA, JSA, Stanford and others finds, rated by strength of evidence.', 'ai-workwatch' ),
			),
			'hypotheses'  => array(
				'title' => __( 'Does AI cut Australian jobs? Our pre-registered hypotheses', 'ai-workwatch' ),
				'h1'    => __( 'Hypotheses: what our study of AI and jobs tests', 'ai-workwatch' ),
				'desc'  => __( 'The hypotheses our study of AI and Australian work tests, each with its test and verdict rule, fixed in a public dated commit before testing.', 'ai-workwatch' ),
			),
			'briefings'   => array(
				'title' => __( 'AI and jobs in Australia: news briefings', 'ai-workwatch' ),
				'h1'    => __( 'Briefings: AI and Australian jobs', 'ai-workwatch' ),
				'desc'  => __( 'Short, sourced notes on the latest AI-linked job changes and research in Australia, and why they matter.', 'ai-workwatch' ),
			),
			'methodology' => array(
				'title' => __( 'How the AI jobs tracker counts AI job cuts: methodology', 'ai-workwatch' ),
				'h1'    => __( 'Methodology', 'ai-workwatch' ),
				'desc'  => __( 'How AI-linked job events are found, verified, coded and counted, the reliability checks behind them, and what the figures can and cannot show.', 'ai-workwatch' ),
			),
		);
	}

	/** One field of the current (or given) section's copy. */
	public static function get( $field, $view = null ) {
		if ( ! $view && AIWW_App::is_example() ) {
			return AIWW_Examples::copy( AIWW_Examples::current() )[ $field ] ?? '';
		}
		$view = $view ? $view : AIWW_App::view();
		$c    = self::copy();
		return isset( $c[ $view ][ $field ] ) ? $c[ $view ][ $field ] : '';
	}

	private static function active() {
		return ! is_admin() && AIWW_App::is_app_page();
	}

	private static function seo_plugin() {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' );
	}

	public static function title_parts( $parts ) {
		if ( self::active() ) {
			$parts['title'] = self::get( 'title' );
		}
		return $parts;
	}

	public static function seo_title( $title ) {
		return self::active() ? self::get( 'title' ) . ' - ' . get_bloginfo( 'name' ) : $title;
	}

	public static function seo_desc( $desc ) {
		return self::active() ? self::get( 'desc' ) : $desc;
	}

	public static function seo_url( $url ) {
		return self::active() ? AIWW_App::here() : $url;
	}

	public static function jetpack_tags( $tags ) {
		if ( ! self::active() ) {
			return $tags;
		}
		$tags['og:title']            = self::get( 'title' );
		$tags['og:description']      = self::get( 'desc' );
		$tags['og:url']              = AIWW_App::here();
		$tags['og:type']             = 'website';
		$tags['twitter:text:title']  = self::get( 'title' );
		$tags['twitter:description'] = self::get( 'desc' );
		if ( AIWW_App::is_example() ) {
			$tags['og:image']            = AIWW_Examples::image( AIWW_Examples::current() );
			$tags['og:image:width']      = '1200';
			$tags['og:image:height']     = '630';
			$tags['og:image:alt']        = self::get( 'h1' );
			$tags['twitter:image']       = $tags['og:image'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Jetpack's SEO tools print a description taken from the page's own content,
	 * the same on every section. Ours is already printed, so drop theirs here.
	 */
	public static function jetpack_meta( $meta ) {
		if ( self::active() && ! self::seo_plugin() ) {
			unset( $meta['description'] );
		}
		return $meta;
	}

	/** Meta description (unless an SEO plugin prints one) and JSON-LD. */
	public static function head() {
		if ( ! self::active() ) {
			return;
		}
		if ( ! self::seo_plugin() ) {
			echo '<meta name="description" content="' . esc_attr( self::get( 'desc' ) ) . '" />' . "\n";
		}
		echo '<script type="application/ld+json">' . wp_json_encode( self::schema(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}

	/**
	 * Structured data for an example, or the list of them. The organisation is
	 * made up, so it is never described as an Organization: only the page is
	 * described, and it says the example is fictional.
	 */
	private static function example_schema() {
		$org   = AIWW_Examples::current();
		$url   = AIWW_App::here();
		$home  = home_url( '/' );
		$site  = get_bloginfo( 'name' );
		$owner = array( '@type' => 'Person', 'name' => $site, 'url' => $home );
		$page  = array(
			'@type'              => '' === $org ? 'CollectionPage' : 'WebPage',
			'@id'                => $url . '#webpage',
			'url'                => $url,
			'name'               => self::get( 'title' ),
			'description'        => self::get( 'desc' ),
			'inLanguage'         => 'en-AU',
			'isPartOf'           => array( '@type' => 'WebSite', 'name' => $site, 'url' => $home ),
			'about'              => array( '@type' => 'Thing', 'name' => 'Workforce planning for artificial intelligence' ),
			'author'             => $owner,
			'primaryImageOfPage' => array( '@type' => 'ImageObject', 'url' => AIWW_Examples::image( $org ), 'width' => 1200, 'height' => 630 ),
			'dateModified'       => AIWW_Examples::updated( $org ),
			'breadcrumb'         => array( '@id' => $url . '#breadcrumb' ),
		);
		if ( '' === $org ) {
			$list = array();
			foreach ( array_keys( AIWW_Examples::orgs() ) as $i => $k ) {
				$list[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => AIWW_Examples::copy( $k )['title'], 'url' => AIWW_Examples::url( $k ) );
			}
			$page['mainEntity'] = array( '@type' => 'ItemList', 'itemListElement' => $list );
		} else {
			$page['mainEntity'] = array(
				'@type'               => 'CreativeWork',
				'name'                => self::get( 'h1' ),
				'genre'               => __( 'Fictional worked example', 'ai-workwatch' ),
				'abstract'            => __( 'The organisation is made up, and so are its staff numbers, costs and ratings. The results are illustrative.', 'ai-workwatch' ),
				'isAccessibleForFree' => true,
				'inLanguage'          => 'en-AU',
				'author'              => $owner,
				'dateModified'        => AIWW_Examples::updated( $org ),
			);
		}
		$brand  = (string) AIWW_Settings::get( 'brand_name' );
		$crumbs = array();
		foreach ( AIWW_App::trail( 'employers', $home, $site, $brand ? $brand : __( 'AI Jobs Tracker', 'ai-workwatch' ) ) as $name => $link ) {
			$crumbs[] = array( '@type' => 'ListItem', 'position' => count( $crumbs ) + 1, 'name' => $name, 'item' => $link );
		}
		return array( '@context' => 'https://schema.org', '@graph' => array( $page, array( '@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $crumbs ) ) );
	}

	/** Structured data for the current section. */
	public static function schema( $view = null ) {
		if ( ! $view && AIWW_App::is_example() ) {
			return self::example_schema();
		}
		$view  = $view ? $view : AIWW_App::view();
		$home  = home_url( '/' );
		$url   = AIWW_App::url( $view );
		$brand = (string) AIWW_Settings::get( 'brand_name' );
		$site  = get_bloginfo( 'name' );
		$last  = get_option( 'aiww_feed_last' );
		$mod   = ! empty( $last['time'] ) ? mysql2date( 'c', $last['time'], false ) : '';
		$owner = array( '@type' => 'Person', 'name' => $site, 'url' => $home );

		$page = array(
			'@type'       => 'overview' === $view ? 'WebPage' : 'CollectionPage',
			'@id'         => $url . '#webpage',
			'url'         => $url,
			'name'        => self::get( 'title', $view ),
			'description' => self::get( 'desc', $view ),
			'inLanguage'  => 'en-AU',
			'isPartOf'    => array( '@type' => 'WebSite', 'name' => $site, 'url' => $home ),
			'about'       => array( '@type' => 'Thing', 'name' => 'Artificial intelligence and employment in Australia' ),
			'author'      => $owner,
			'breadcrumb'  => array( '@id' => $url . '#breadcrumb' ),
		);
		if ( $mod ) {
			$page['dateModified'] = $mod;
		}

		$crumbs = array(
			array( '@type' => 'ListItem', 'position' => 1, 'name' => $site, 'item' => $home ),
			array( '@type' => 'ListItem', 'position' => 2, 'name' => $brand ? $brand : __( 'AI Jobs Tracker', 'ai-workwatch' ), 'item' => AIWW_App::url() ),
		);
		if ( 'overview' !== $view ) {
			$crumbs[] = array( '@type' => 'ListItem', 'position' => 3, 'name' => AIWW_App::views()[ $view ], 'item' => $url );
		}
		$graph = array( $page, array( '@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $crumbs ) );

		if ( in_array( $view, array( 'overview', 'events' ), true ) ) {
			$data = array(
				'@type'                 => 'Dataset',
				'name'                  => __( 'Documented AI-attributed job changes in Australia', 'ai-workwatch' ),
				'description'           => __( 'Verified Australian employment events publicly linked to artificial intelligence, each with its source, date, employer, industry, number of jobs and who attributed the change to AI. Collected and checked under a published, versioned method.', 'ai-workwatch' ),
				'url'                   => AIWW_App::url( 'events' ),
				'keywords'              => array( 'artificial intelligence', 'AI job losses', 'employment', 'Australia', 'layoffs', 'labour market' ),
				'license'               => 'https://creativecommons.org/licenses/by/4.0/',
				'isAccessibleForFree'   => true,
				'creator'               => $owner,
				'spatialCoverage'       => array( '@type' => 'Place', 'name' => 'Australia' ),
				'temporalCoverage'      => '2024-01-01/..',
				'version'               => (string) AIWW_METHOD_VERSION,
				'measurementTechnique'  => __( 'Editor-verified event coding with blind second coding', 'ai-workwatch' ),
				'distribution'          => array(
					array( '@type' => 'DataDownload', 'encodingFormat' => 'application/json', 'contentUrl' => rest_url( 'aiww/v1/events' ) ),
					array( '@type' => 'DataDownload', 'encodingFormat' => 'text/csv', 'contentUrl' => add_query_arg( 'format', 'csv', rest_url( 'aiww/v1/events' ) ) ),
				),
			);
			if ( $mod ) {
				$data['dateModified'] = $mod;
			}
			$graph[] = $data;
		}
		return array( '@context' => 'https://schema.org', '@graph' => $graph );
	}

	/* ----------------------------- Sitemaps ----------------------------- */

	/** Section URLs other than the overview (which is the page itself). */
	public static function section_urls() {
		if ( ! get_option( AIWW_App::PAGE_OPT ) || 'publish' !== get_post_status( (int) get_option( AIWW_App::PAGE_OPT ) ) ) {
			return array();
		}
		$urls = array();
		foreach ( array_keys( array_slice( AIWW_App::views(), 1 ) ) as $view ) {
			$urls[] = AIWW_App::url( $view );
		}
		return $urls;
	}

	/** Everything the sitemaps list for the tracker: URL => time it last changed (0 if unknown). Sections change with the data, examples only when edited. */
	public static function sitemap_urls() {
		$last = get_option( 'aiww_feed_last' );
		$time = ! empty( $last['time'] ) ? (int) strtotime( get_gmt_from_date( $last['time'] ) . ' UTC' ) : 0;
		$urls = array_fill_keys( self::section_urls(), $time );
		if ( $urls && class_exists( 'AIWW_Examples' ) ) {
			foreach ( array_merge( array( '' ), array_keys( AIWW_Examples::orgs() ) ) as $k ) {
				$urls[ AIWW_Examples::url( $k ) ] = (int) strtotime( AIWW_Examples::updated( $k ) . ' UTC' );
			}
		}
		return $urls;
	}

	/** Core sitemap: a small provider listing the tracker's sections. */
	public static function core_sitemap_provider() {
		if ( function_exists( 'wp_register_sitemap_provider' ) && class_exists( 'WP_Sitemaps_Provider' ) ) {
			require_once __DIR__ . '/class-aiww-sitemap.php';
			wp_register_sitemap_provider( 'aiwwsections', new AIWW_Sitemap_Provider() );
		}
	}

	/** Core sitemap: give the tracker page a fresh lastmod as data changes. */
	public static function core_sitemap_entry( $entry, $post, $post_type ) {
		if ( 'page' === $post_type && (int) $post->ID === (int) get_option( AIWW_App::PAGE_OPT ) ) {
			$last = get_option( 'aiww_feed_last' );
			if ( ! empty( $last['time'] ) ) {
				$entry['lastmod'] = mysql2date( 'c', $last['time'], false );
			}
		}
		return $entry;
	}

	/** Google XML Sitemaps (Arne Brachhold) plugin: add the sections too. */
	public static function google_xml_sitemaps() {
		if ( ! class_exists( 'GoogleSitemapGenerator' ) ) {
			return;
		}
		$gen = method_exists( 'GoogleSitemapGenerator', 'get_instance' ) ? GoogleSitemapGenerator::get_instance() : GoogleSitemapGenerator::GetInstance();
		$add = $gen && method_exists( $gen, 'add_url' ) ? 'add_url' : ( $gen && method_exists( $gen, 'AddUrl' ) ? 'AddUrl' : '' );
		if ( ! $add ) {
			return;
		}
		$sections = self::section_urls();
		foreach ( self::sitemap_urls() as $u => $time ) {
			$gen->$add( $u, $time, in_array( $u, $sections, true ) ? 'daily' : 'monthly', 0.7 );
		}
	}
}
