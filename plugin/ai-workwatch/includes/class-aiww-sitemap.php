<?php
/**
 * Core WordPress sitemap provider for the tracker's sections,
 * served at /wp-sitemap-aiwwsections-1.xml and listed in /wp-sitemap.xml.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Sitemap_Provider extends WP_Sitemaps_Provider {

	public function __construct() {
		$this->name        = 'aiwwsections';
		$this->object_type = 'aiwwsections';
	}

	public function get_url_list( $page_num, $object_subtype = '' ) {
		if ( 1 !== (int) $page_num ) {
			return array();
		}
		$last = get_option( 'aiww_feed_last' );
		$mod  = ! empty( $last['time'] ) ? mysql2date( 'c', $last['time'], false ) : '';
		$list = array();
		foreach ( AIWW_SEO::section_urls() as $u ) {
			$list[] = $mod ? array( 'loc' => $u, 'lastmod' => $mod ) : array( 'loc' => $u );
		}
		return $list;
	}

	public function get_max_num_pages( $object_subtype = '' ) {
		return AIWW_SEO::section_urls() ? 1 : 0;
	}
}
