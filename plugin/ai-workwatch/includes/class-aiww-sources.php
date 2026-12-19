<?php
/**
 * Authoritative discovery sources: feeds the publisher itself offers.
 *
 * Tiers (stored on each article and on the event it becomes):
 *   official – government, regulators and statistical agencies speaking
 *              in their own name.
 *   primary  – an organisation's own announcement (company newsroom or
 *              investor page, union release). It proves what the
 *              organisation said, not that the claim is true; the
 *              codebook's attribution rules still apply.
 *   secondary – news reports and any feed you add yourself, unless you
 *              mark it otherwise.
 *
 * Only feeds a publisher publishes are read (RSS/Atom, or the feed a page
 * advertises with <link rel="alternate">). No page scraping. Every source
 * is checked from this site; one without a working feed is shown as such
 * and skipped, never trusted blindly.
 *
 * ASX: the ASX website terms prohibit automated monitoring and commercial
 * use of Market Announcements without ASX's written consent, so there is no
 * direct ASX adapter. Listed companies' own investor/news feeds carry the
 * same announcements and are used instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Sources {

	const TIERS = array( 'official', 'primary', 'secondary' );

	/** key => [name, url (feed, or a page that advertises one), tier, kind] */
	const BUILTIN = array(
		// Government and regulators.
		'dewr_ministers' => array( 'Employment and Workplace Relations ministers – media releases', 'https://ministers.dewr.gov.au/releases.xml', 'official', 'Government' ),
		'dewr'           => array( 'Department of Employment and Workplace Relations – announcements', 'https://www.dewr.gov.au/announcements', 'official', 'Government' ),
		'industry'       => array( 'Department of Industry, Science and Resources – news', 'https://www.industry.gov.au/news', 'official', 'Government' ),
		'jsa'            => array( 'Jobs and Skills Australia – news', 'https://www.jobsandskills.gov.au/news', 'official', 'Government' ),
		'fwo'            => array( 'Fair Work Ombudsman – news', 'https://www.fairwork.gov.au/newsroom/news', 'official', 'Regulator' ),
		// Unions, in their own name.
		'actu'           => array( 'ACTU – media releases', 'https://www.actu.org.au/media-release/feed/', 'primary', 'Union' ),
		'fsu'            => array( 'Finance Sector Union – news', 'https://www.fsunion.org.au/feed/', 'primary', 'Union' ),
		// Large employers' own newsrooms.
		'qantas'         => array( 'Qantas – newsroom', 'https://www.qantasnewsroom.com.au/feed/', 'primary', 'Company' ),
		// Established news outlets. Reports, so secondary: they often quote
		// the ABS or a company, and the event links to the original report.
		'abc_business'   => array( 'ABC News – business', 'https://www.abc.net.au/news/feed/104217374/rss.xml', 'secondary', 'News' ),
		'abc_justin'     => array( 'ABC News – just in', 'https://www.abc.net.au/news/feed/10719976/rss.xml', 'secondary', 'News' ),
		'smh_business'   => array( 'Sydney Morning Herald – business', 'https://www.smh.com.au/rss/business.xml', 'secondary', 'News' ),
		'smh_tech'       => array( 'Sydney Morning Herald – technology', 'https://www.smh.com.au/rss/technology.xml', 'secondary', 'News' ),
		'age_business'   => array( 'The Age – business', 'https://www.theage.com.au/rss/business.xml', 'secondary', 'News' ),
		'guardian_au'    => array( 'Guardian Australia', 'https://www.theguardian.com/australia-news/rss', 'secondary', 'News' ),
		'sbs'            => array( 'SBS News – latest', 'https://www.sbs.com.au/news/topic/latest/feed', 'secondary', 'News' ),
		'itnews'         => array( 'iTnews', 'https://www.itnews.com.au/RSS/rss.ashx', 'secondary', 'News' ),
	);

	/**
	 * Established outlets whose reports are accepted from open discovery
	 * (GDELT). Anything else found that way is dropped. Editable in Settings.
	 */
	const NEWS_DOMAINS = 'abc.net.au, afr.com, smh.com.au, theage.com.au, brisbanetimes.com.au, watoday.com.au, canberratimes.com.au, theaustralian.com.au, reuters.com, aap.com.au, apnews.com, bloomberg.com, ft.com, bbc.com, bbc.co.uk, theguardian.com, sbs.com.au, itnews.com.au, innovationaus.com, theconversation.com';

	public static function news_domains() {
		$v = trim( (string) AIWW_Settings::get( 'news_domains' ) );
		return array_values( array_filter( array_map( static function ( $d ) {
			return strtolower( preg_replace( '#^www\.#', '', trim( $d ) ) );
		}, preg_split( '/[\s,]+/', '' === $v ? self::NEWS_DOMAINS : $v ) ) ) );
	}

	/** Is this URL from an allowlisted outlet (domain or a subdomain of it)? */
	public static function is_trusted_news( $url ) {
		$host = strtolower( preg_replace( '#^www\.#', '', (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		foreach ( self::news_domains() as $d ) {
			if ( $host === $d || str_ends_with( $host, '.' . $d ) ) {
				return true;
			}
		}
		return false;
	}

	const RECHECK_FAILED = WEEK_IN_SECONDS;

	/**
	 * Off by default: these publishers block or time out requests from web
	 * servers (checked from the live site). They stay listed so they can be
	 * switched on if that changes; the block is respected, never bypassed.
	 */
	const DEFAULT_OFF = array( 'dewr_ministers', 'dewr', 'industry', 'jsa', 'fwo', 'qantas' );

	/** Apply DEFAULT_OFF once per site, keeping any later choice in the Data sources tab. */
	public static function apply_defaults() {
		if ( (int) get_option( 'aiww_sources_defaults', 0 ) >= 1 ) {
			return;
		}
		$off = array_filter( array_map( 'trim', explode( ',', (string) AIWW_Settings::get( 'sources_off' ) ) ) );
		AIWW_Settings::update( array( 'sources_off' => implode( ',', array_unique( array_merge( $off, self::DEFAULT_OFF ) ) ) ) );
		update_option( 'aiww_sources_defaults', 1, false );
	}

	/** All configured sources: key => [name, url, tier, kind, builtin, enabled]. */
	public static function all() {
		$off = array_filter( array_map( 'trim', explode( ',', (string) AIWW_Settings::get( 'sources_off' ) ) ) );
		$out = array();
		foreach ( self::BUILTIN as $k => $s ) {
			$out[ $k ] = array( 'name' => $s[0], 'url' => $s[1], 'tier' => $s[2], 'kind' => $s[3], 'builtin' => true, 'enabled' => ! in_array( $k, $off, true ) );
		}
		// Your own feeds: "URL" or "URL | official|primary|secondary".
		foreach ( preg_split( '/\r\n|\n/', (string) AIWW_Settings::get( 'rss_sources' ) ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( empty( $parts[0] ) || ! preg_match( '#^https?://#i', $parts[0] ) ) {
				continue;
			}
			$tier = in_array( strtolower( $parts[1] ?? '' ), self::TIERS, true ) ? strtolower( $parts[1] ) : 'secondary';
			$out[ 'c_' . substr( md5( $parts[0] ), 0, 10 ) ] = array( 'name' => wp_parse_url( $parts[0], PHP_URL_HOST ), 'url' => $parts[0], 'tier' => $tier, 'kind' => 'Your feed', 'builtin' => false, 'enabled' => true );
		}
		return $out;
	}

	public static function health() {
		return (array) get_option( 'aiww_source_health', array() );
	}

	/**
	 * Fetch one source and record its health. Returns the SimplePie feed or
	 * WP_Error. A page without an advertised feed is an error, not a guess.
	 */
	public static function fetch( $key, array $src ) {
		include_once ABSPATH . WPINC . '/feed.php';
		// Identify honestly as a feed reader with a contact URL (never pose as a
		// browser), and allow slow government servers 20 seconds.
		$opts = static function ( $feed ) {
			$feed->set_useragent( 'AIWorkWatch/' . AIWW_VERSION . ' (feed reader; +' . home_url( '/' ) . ')' );
			$feed->set_timeout( 20 );
		};
		add_action( 'wp_feed_options', $opts );
		$feed = fetch_feed( $src['url'] ); // SimplePie: also finds a feed a page advertises.
		remove_action( 'wp_feed_options', $opts );
		$h    = array( 'checked' => time(), 'ok' => false, 'feed' => '', 'title' => '', 'items' => 0, 'newest' => '', 'error' => '' );
		if ( is_wp_error( $feed ) ) {
			$msg        = $feed->get_error_message();
			if ( false !== stripos( $msg, 'could not be found' ) ) {
				$msg = 'No feed published at this address';
			} elseif ( preg_match( '/status code "?(\d{3})/', $msg, $m ) ) {
				$msg = 'Publisher returned HTTP ' . $m[1];
			}
			$h['error'] = mb_substr( $msg, 0, 200 );
		} else {
			$items       = $feed->get_items( 0, 50 );
			$h['ok']     = count( $items ) > 0;
			$h['feed']   = (string) $feed->subscribe_url();
			$h['title']  = mb_substr( wp_strip_all_tags( (string) $feed->get_title() ), 0, 120 );
			$h['items']  = count( $items );
			$h['newest'] = $items ? (string) $items[0]->get_date( 'Y-m-d' ) : '';
			$h['error']  = $items ? '' : 'Feed has no items';
		}
		$all         = self::health();
		$all[ $key ] = $h;
		update_option( 'aiww_source_health', $all, false );
		return $h['ok'] ? $feed : new WP_Error( 'aiww_source', $h['error'] );
	}

	/** Check every enabled source now. Returns [ok, failed]. */
	public static function check_all() {
		$ok = 0;
		$bad = 0;
		foreach ( self::all() as $k => $s ) {
			if ( ! $s['enabled'] ) {
				continue;
			}
			is_wp_error( self::fetch( $k, $s ) ) ? $bad++ : $ok++;
		}
		update_option( 'aiww_sources_checked', time(), false );
		return array( $ok, $bad );
	}

	/** Weekly from cron (and soon after install), even with the AI engine off. */
	public static function maybe_check() {
		self::apply_defaults();
		// Weekly, and once after each plugin update (the source list may have changed).
		if ( time() - (int) get_option( 'aiww_sources_checked', 0 ) >= WEEK_IN_SECONDS || get_option( 'aiww_sources_ver' ) !== AIWW_VERSION ) {
			update_option( 'aiww_sources_ver', AIWW_VERSION, false );
			self::check_all();
		}
	}

	/** Should discovery read this source now? Failed ones wait a week. */
	public static function usable( $key ) {
		$h = self::health()[ $key ] ?? null;
		return ! $h || ! empty( $h['ok'] ) || time() - (int) $h['checked'] >= self::RECHECK_FAILED;
	}

	/** Compact summary for the status endpoint. */
	public static function summary() {
		$h   = self::health();
		$out = array( 'ok' => 0, 'failed' => 0, 'unchecked' => 0, 'list' => array() );
		foreach ( self::all() as $k => $s ) {
			if ( ! $s['enabled'] ) {
				continue;
			}
			$x = $h[ $k ] ?? null;
			$out[ $x ? ( $x['ok'] ? 'ok' : 'failed' ) : 'unchecked' ]++;
			$out['list'][ $k ] = $x ? ( $x['ok'] ? 'ok ' . $x['items'] . ' items, newest ' . $x['newest'] : 'failed: ' . $x['error'] ) : 'unchecked';
		}
		return $out;
	}
}
