<?php
/**
 * Updates from GitHub releases, using WordPress's Update URI mechanism.
 * Publish a release tagged vX.Y.Z with an ai-workwatch.zip asset (the
 * included GitHub Action does this) and WordPress offers the update.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Updater {

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_download' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		// "Check again" on Dashboard > Updates also refreshes our release check.
		add_action( 'load-update-core.php', static function () {
			if ( ! empty( $_GET['force-check'] ) ) {
				delete_site_transient( 'aiww_release' );
			}
		} );
	}

	/** Install new releases automatically unless turned off in Settings. */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && plugin_basename( AIWW_FILE ) === $item->plugin && AIWW_Settings::get( 'auto_update' ) ) {
			return true;
		}
		return $update;
	}

	public static function latest_release( $force = false ) {
		$cached = get_site_transient( 'aiww_release' );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$repo = (string) AIWW_Settings::get( 'github_repo' );
		$args = array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/vnd.github+json' ) );
		$tok  = AIWW_Settings::get_secret( 'github_token' );
		if ( $tok ) {
			$args['headers']['Authorization'] = 'Bearer ' . $tok;
		}
		$res = wp_remote_get( "https://api.github.com/repos/$repo/releases/latest", $args );
		$out = array();
		if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
			$b = json_decode( wp_remote_retrieve_body( $res ), true );
			foreach ( (array) ( $b['assets'] ?? array() ) as $a ) {
				if ( 'ai-workwatch.zip' === ( $a['name'] ?? '' ) ) {
					$out = array(
						'version' => ltrim( (string) $b['tag_name'], 'vV' ),
						'package' => $tok ? $a['url'] : $a['browser_download_url'],
						'url'     => $b['html_url'],
					);
				}
			}
		}
		// Fallback for public repos: github.com/…/releases/latest redirects to the
		// newest tag and is not subject to the API's 60-requests-an-hour limit,
		// which shared hosting often exhausts.
		if ( ! $out && ! $tok ) {
			$r = wp_remote_head( "https://github.com/$repo/releases/latest", array( 'timeout' => 15, 'redirection' => 0 ) );
			$loc = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' );
			if ( preg_match( '#/releases/tag/v?([0-9][0-9A-Za-z.\-]*)$#', $loc, $m ) ) {
				$out = array(
					'version' => $m[1],
					'package' => "https://github.com/$repo/releases/download/v{$m[1]}/ai-workwatch.zip",
					'url'     => "https://github.com/$repo/releases/tag/v{$m[1]}",
				);
			}
		}
		// Remember a failed check only briefly, so one bad response can't hide updates.
		set_site_transient( 'aiww_release', $out, $out ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		update_option( 'aiww_release_checked', array( 'time' => current_time( 'mysql' ), 'found' => $out['version'] ?? null ), false );
		return $out;
	}

	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( AIWW_FILE ) !== $plugin_file ) {
			return $update;
		}
		$r = self::latest_release();
		if ( empty( $r['version'] ) ) {
			return $update;
		}
		return array(
			'id'      => 'github.com/' . AIWW_Settings::get( 'github_repo' ),
			'slug'    => 'ai-workwatch',
			'version' => $r['version'],
			'url'     => $r['url'],
			'package' => version_compare( $r['version'], AIWW_VERSION, '>' ) ? $r['package'] : '',
		);
	}

	/** Private repos: release assets need the token and an octet-stream Accept header. */
	public static function auth_download( $args, $url ) {
		$tok = AIWW_Settings::get_secret( 'github_token' );
		$repo = (string) AIWW_Settings::get( 'github_repo' );
		if ( $tok && 0 === strpos( $url, "https://api.github.com/repos/$repo/releases/assets/" ) ) {
			$args['headers']['Authorization'] = 'Bearer ' . $tok;
			$args['headers']['Accept']        = 'application/octet-stream';
		}
		return $args;
	}
}
