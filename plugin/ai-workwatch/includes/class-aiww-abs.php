<?php
/**
 * ABS Data API (SDMX, no key). Dataflows and keys are discovered from the
 * API by the site owner and saved in settings, never guessed here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_ABS {

	const BASE = 'https://data.api.abs.gov.au/rest/';

	/** Search dataflows by keyword. Returns [ [id, version, name], ... ] or WP_Error. */
	public static function discover( $keyword = '' ) {
		$list = get_transient( 'aiww_abs_dataflows' );
		if ( ! is_array( $list ) ) {
			$res = wp_remote_get( self::BASE . 'dataflow/all?detail=allstubs', array(
				'timeout' => 30,
				'headers' => array( 'Accept' => 'application/vnd.sdmx.structure+json' ),
			) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
				return new WP_Error( 'aiww_abs', 'ABS returned HTTP ' . wp_remote_retrieve_response_code( $res ) );
			}
			$list = self::parse_dataflows( wp_remote_retrieve_body( $res ) );
			if ( ! $list ) {
				return new WP_Error( 'aiww_abs', 'Could not read the ABS dataflow list.' );
			}
			set_transient( 'aiww_abs_dataflows', $list, DAY_IN_SECONDS );
		}
		if ( '' === $keyword ) {
			return $list;
		}
		return array_values( array_filter( $list, static function ( $d ) use ( $keyword ) {
			return false !== stripos( $d['name'] . ' ' . $d['id'], $keyword );
		} ) );
	}

	private static function parse_dataflows( $body ) {
		$out  = array();
		$json = json_decode( $body, true );
		if ( isset( $json['data']['dataflows'] ) ) {
			foreach ( $json['data']['dataflows'] as $d ) {
				$name  = is_array( $d['name'] ?? null ) ? reset( $d['name'] ) : ( $d['name'] ?? ( $d['names']['en'] ?? '' ) );
				$out[] = array( 'id' => $d['id'], 'version' => $d['version'] ?? '', 'name' => (string) $name );
			}
			return $out;
		}
		// XML fallback.
		if ( preg_match_all( '#<structure:Dataflow[^>]*\bid="([^"]+)"[^>]*\bversion="([^"]*)"[^>]*>.*?<common:Name[^>]*>([^<]*)</common:Name>#s', $body, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$out[] = array( 'id' => $row[1], 'version' => $row[2], 'name' => html_entity_decode( $row[3] ) );
			}
		}
		return $out;
	}

	/** Configured series from settings: label|dataflow|key|unit */
	/**
	 * Headline series pulled automatically when none are configured. Keys were
	 * read from the ABS Data API's own structure definitions and tested
	 * against the live API (December 2026), not guessed.
	 */
	const DEFAULT_SERIES = "Employed persons, seasonally adjusted|LF|M3.3.1599.20.AUS.M|'000 persons\n"
		. "Unemployment rate, seasonally adjusted|LF|M13.3.1599.20.AUS.M|%\n"
		. "Participation rate, seasonally adjusted|LF|M12.3.1599.20.AUS.M|%\n"
		. "Job vacancies, seasonally adjusted|JV|M1.7.TOT.20.AUS.Q|'000";

	public static function series() {
		$out = array();
		$cfg = trim( (string) AIWW_Settings::get( 'abs_series' ) );
		foreach ( preg_split( '/\r\n|\n/', '' === $cfg ? self::DEFAULT_SERIES : $cfg ) as $line ) {
			$p = array_map( 'trim', explode( '|', $line ) );
			if ( count( $p ) >= 3 && '' !== $p[1] ) {
				$out[] = array( 'label' => $p[0], 'dataflow' => $p[1], 'key' => $p[2] ? $p[2] : 'all', 'unit' => $p[3] ?? '' );
			}
		}
		return $out;
	}

	public static function data_url( $dataflow, $key, $n = 36 ) {
		return self::BASE . 'data/' . rawurlencode( $dataflow ) . '/' . str_replace( '%2B', '+', rawurlencode( $key ) ) . '?format=csv&lastNObservations=' . (int) $n;
	}

	/** Fetch every configured series. Repeat imports update, never duplicate. */
	public static function import_all() {
		$report = array();
		foreach ( self::series() as $s ) {
			$r = self::import_series( $s );
			$report[] = $s['label'] . ': ' . ( is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : $r . ' observations' );
		}
		update_option( 'aiww_abs_last', array( 'time' => current_time( 'mysql' ), 'report' => $report ), false );
		return $report;
	}

	public static function import_series( array $s ) {
		global $wpdb;
		$url = self::data_url( $s['dataflow'], $s['key'] );
		$res = wp_remote_get( $url, array( 'timeout' => 30, 'headers' => array( 'Accept' => 'text/csv' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'aiww_abs', "HTTP $code" );
		}
		$rows = self::parse_csv( wp_remote_retrieve_body( $res ) );
		if ( ! $rows ) {
			return new WP_Error( 'aiww_abs', 'No observations in response' );
		}
		$t   = AIWW_DB::t( 'observations' );
		$now = current_time( 'mysql', true );
		$n   = 0;
		foreach ( $rows as $r ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO $t (source, dataflow, series_key, label, period, value, unit, source_url, imported_at)
				 VALUES ('ABS', %s, %s, %s, %s, %f, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE value = VALUES(value), label = VALUES(label), unit = VALUES(unit), imported_at = VALUES(imported_at)",
				$s['dataflow'], $r['series'], $s['label'], $r['period'], $r['value'], $s['unit'], $url, $now
			) );
			$n++;
		}
		return $n;
	}

	/** SDMX-CSV: dimension columns come before TIME_PERIOD. */
	public static function parse_csv( $csv ) {
		$lines = array_values( array_filter( preg_split( '/\r\n|\n/', trim( $csv ) ) ) );
		if ( count( $lines ) < 2 ) {
			return array();
		}
		$head = str_getcsv( array_shift( $lines ) );
		$tp   = array_search( 'TIME_PERIOD', $head, true );
		$ov   = array_search( 'OBS_VALUE', $head, true );
		if ( false === $tp || false === $ov ) {
			return array();
		}
		$out = array();
		foreach ( $lines as $line ) {
			$c = str_getcsv( $line );
			if ( ! isset( $c[ $ov ] ) || '' === $c[ $ov ] || ! is_numeric( $c[ $ov ] ) ) {
				continue;
			}
			$dims  = array_slice( $c, 1, $tp - 1 );
			$out[] = array( 'series' => mb_substr( implode( '.', $dims ), 0, 191 ), 'period' => $c[ $tp ], 'value' => (float) $c[ $ov ] );
		}
		return $out;
	}

	/**
	 * Latest observations for a configured series, for display. Rows are found by
	 * dataflow and key, not by label: a forecast question can import the same ABS
	 * series under its own label, and each observation is stored only once.
	 * Labels that are not configured, and keys covering several series, use the label.
	 */
	public static function latest( $label, $limit = 24 ) {
		global $wpdb;
		$sql = 'SELECT period, value, unit, series_key, source_url, imported_at FROM ' . AIWW_DB::t( 'observations' );
		foreach ( self::series() as $s ) {
			if ( $s['label'] !== $label || ! preg_match( '/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)+$/', $s['key'] ) ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare(
				$sql . " WHERE source = 'ABS' AND dataflow = %s AND series_key = %s ORDER BY period DESC LIMIT %d",
				$s['dataflow'], $s['key'], $limit
			), ARRAY_A );
			if ( $rows ) {
				return $rows;
			}
		}
		return $wpdb->get_results( $wpdb->prepare( $sql . ' WHERE label = %s ORDER BY period DESC LIMIT %d', $label, $limit ), ARRAY_A );
	}
}
