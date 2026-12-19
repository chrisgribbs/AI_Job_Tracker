<?php
/**
 * Updates from GitHub releases, using WordPress's Update URI mechanism.
 * Publish a release tagged vX.Y.Z with an ai-workwatch.zip asset (the
 * included GitHub Action does this) and WordPress offers the update.
 *
 * WorkWatch → Updates shows the last check, any error, and an
 * "Update now" button, so updates never depend on WordPress's own timing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Updater {

	/** Cache key includes the installed version, so an update never reads an older install's answer. */
	private static function cache_key() {
		return 'aiww_release_' . str_replace( '.', '_', AIWW_VERSION );
	}

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_download' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		// WordPress only re-asks plugins about updates every 12 hours (hourly
		// on the Plugins screen) and stores the answer. Our release check is
		// applied whenever that stored answer is read, so a new release shows
		// as soon as we have seen it, whatever WordPress's own timing.
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'inject' ) );
		foreach ( array( 'load-plugins.php', 'load-update-core.php', 'load-update.php', 'load-index.php', 'toplevel_page_aiww' ) as $screen ) {
			add_action( $screen, array( __CLASS__, 'refresh_if_stale' ) );
		}
		// "Check again" on Dashboard > Updates also refreshes our release check.
		add_action( 'load-update-core.php', static function () {
			if ( ! empty( $_GET['force-check'] ) ) {
				delete_site_transient( self::cache_key() );
			}
		} );
		// Clean up the cache used by versions before 0.5.1.
		if ( false !== get_site_transient( 'aiww_release' ) ) {
			delete_site_transient( 'aiww_release' );
		}
	}

	/** Install new releases automatically unless turned off in Settings. */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && plugin_basename( AIWW_FILE ) === $item->plugin && AIWW_Settings::get( 'auto_update' ) ) {
			return true;
		}
		return $update;
	}

	/**
	 * Latest release on GitHub: ['version','package','url'] or [] if unknown.
	 * Every check is recorded in the aiww_release_checked option for the
	 * Updates screen: time, method, result and error.
	 */
	public static function latest_release( $force = false ) {
		$cached = get_site_transient( self::cache_key() );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$repo = (string) AIWW_Settings::get( 'github_repo' );
		$tok  = AIWW_Settings::get_secret( 'github_token' );
		$out  = array();
		$diag = array( 'time' => current_time( 'mysql' ), 'repo' => $repo, 'method' => '', 'errors' => array() );

		// 1. GitHub API (needed for private repos; 60 requests/hour per IP without a token).
		$args = array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/vnd.github+json' ) );
		if ( $tok ) {
			$args['headers']['Authorization'] = 'Bearer ' . $tok;
		}
		$res = wp_remote_get( "https://api.github.com/repos/$repo/releases/latest", $args );
		if ( is_wp_error( $res ) ) {
			$diag['errors'][] = 'GitHub API: ' . $res->get_error_message();
		} elseif ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			$body             = json_decode( wp_remote_retrieve_body( $res ), true );
			$diag['errors'][] = 'GitHub API: HTTP ' . wp_remote_retrieve_response_code( $res ) . ( isset( $body['message'] ) ? ' (' . $body['message'] . ')' : '' );
		} else {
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
			if ( ! $out ) {
				$diag['errors'][] = 'GitHub API: latest release ' . ( $b['tag_name'] ?? '?' ) . ' has no ai-workwatch.zip asset';
			} else {
				$diag['method'] = 'GitHub API';
			}
		}

		// 2. Public repos: the releases/latest page redirects to the newest tag
		//    and is not subject to the API limit.
		if ( ! $out && ! $tok ) {
			$r = wp_remote_head( "https://github.com/$repo/releases/latest", array( 'timeout' => 15, 'redirection' => 0 ) );
			if ( is_wp_error( $r ) ) {
				$diag['errors'][] = 'github.com: ' . $r->get_error_message();
			} else {
				$loc = (string) wp_remote_retrieve_header( $r, 'location' );
				if ( preg_match( '#/releases/tag/v?([0-9][0-9A-Za-z.\-]*)$#', $loc, $m ) ) {
					$out            = array(
						'version' => $m[1],
						'package' => "https://github.com/$repo/releases/download/v{$m[1]}/ai-workwatch.zip",
						'url'     => "https://github.com/$repo/releases/tag/v{$m[1]}",
					);
					$diag['method'] = 'GitHub releases page';
				} else {
					$diag['errors'][] = 'github.com: HTTP ' . wp_remote_retrieve_response_code( $r ) . ', no release redirect';
				}
			}
		}

		$diag['found'] = $out['version'] ?? null;
		update_option( 'aiww_release_checked', $diag, false );
		// Remember a failed check only briefly, so one bad response can't hide updates.
		set_site_transient( self::cache_key(), $out, self::TTL );
		return $out;
	}

	/** How long one GitHub answer is trusted (well inside GitHub's 60/hour limit). */
	const TTL = 600;

	/** Ask GitHub again if our last check is older than the cache lifetime. */
	public static function refresh_if_stale() {
		$diag = get_option( 'aiww_release_checked' );
		$age  = empty( $diag['time'] ) ? PHP_INT_MAX : strtotime( current_time( 'mysql' ) ) - strtotime( $diag['time'] );
		return self::latest_release( $age >= self::TTL );
	}

	/**
	 * Put our release into WordPress's stored update list when it is read.
	 * Uses only the cached answer, so it never adds a request to a page load.
	 */
	public static function inject( $t ) {
		if ( ! is_object( $t ) ) {
			return $t;
		}
		$r    = get_site_transient( self::cache_key() );
		$base = plugin_basename( AIWW_FILE );
		if ( empty( $r['version'] ) ) {
			return $t;
		}
		if ( version_compare( $r['version'], AIWW_VERSION, '>' ) ) {
			if ( ! isset( $t->response ) || ! is_array( $t->response ) ) {
				$t->response = array();
			}
			$t->response[ $base ] = (object) array(
				'id'          => 'github.com/' . AIWW_Settings::get( 'github_repo' ),
				'slug'        => dirname( $base ),
				'plugin'      => $base,
				'new_version' => $r['version'],
				'url'         => $r['url'],
				'package'     => $r['package'],
			);
			unset( $t->no_update[ $base ] );
		} elseif ( isset( $t->response[ $base ] ) && version_compare( $t->response[ $base ]->new_version ?? '0', AIWW_VERSION, '<=' ) ) {
			unset( $t->response[ $base ] ); // Already installed; don't nag.
		}
		return $t;
	}

	/**
	 * Hourly, from the plugin's own cron: check GitHub and, when auto-update
	 * is on, install a new release straight away rather than waiting for
	 * WordPress's twice-daily auto-update run. Each version is attempted at
	 * most once this way; WordPress's own run still retries after that.
	 */
	public static function hourly() {
		$r = self::refresh_if_stale();
		if ( empty( $r['version'] ) || ! version_compare( $r['version'], AIWW_VERSION, '>' ) || ! AIWW_Settings::get( 'auto_update' ) ) {
			return;
		}
		// Only from cron: outside cron WordPress deactivates a plugin while
		// updating it and expects a browser to switch it back on.
		if ( ! wp_doing_cron() || get_option( 'aiww_autoupdate_tried' ) === $r['version'] || ! function_exists( 'wp_maybe_auto_update' ) ) {
			return;
		}
		update_option( 'aiww_autoupdate_tried', $r['version'], false );
		wp_maybe_auto_update();
	}

	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( AIWW_FILE ) !== $plugin_file ) {
			return $update;
		}
		// WordPress is doing its own update check: make sure our answer is fresh.
		$r = self::refresh_if_stale();
		if ( empty( $r['version'] ) ) {
			return $update;
		}
		return array(
			'id'      => 'github.com/' . AIWW_Settings::get( 'github_repo' ),
			'slug'    => dirname( plugin_basename( AIWW_FILE ) ),
			'version' => $r['version'],
			'url'     => $r['url'],
			'package' => version_compare( $r['version'], AIWW_VERSION, '>' ) ? $r['package'] : '',
		);
	}

	/** Force a fresh check by us and by WordPress. Returns what WordPress now knows. */
	public static function check_now() {
		self::latest_release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$t    = get_site_transient( 'update_plugins' );
		$base = plugin_basename( AIWW_FILE );
		return array(
			'wp_checked' => isset( $t->checked[ $base ] ),
			'wp_update'  => isset( $t->response[ $base ] ) ? $t->response[ $base ]->new_version : null,
		);
	}

	/** Private repos: release assets need the token and an octet-stream Accept header. */
	public static function auth_download( $args, $url ) {
		$tok  = AIWW_Settings::get_secret( 'github_token' );
		$repo = (string) AIWW_Settings::get( 'github_repo' );
		if ( $tok && 0 === strpos( $url, "https://api.github.com/repos/$repo/releases/assets/" ) ) {
			$args['headers']['Authorization'] = 'Bearer ' . $tok;
			$args['headers']['Accept']        = 'application/octet-stream';
		}
		return $args;
	}
}
