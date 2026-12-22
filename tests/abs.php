<?php
/**
 * A headline ABS series must keep showing after a forecast question imports the
 * same series under its own label. On the live site the unemployment rate went
 * blank for this reason. Run: php tests/abs.php
 * Add --live to import from the real ABS Data API instead of sample rows.
 */
define( 'ABSPATH', '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
$LIVE = in_array( '--live', $argv, true );
$CFG  = '';

class AIWW_Settings { public static function get( $k ) { global $CFG; return 'abs_series' === $k ? $CFG : ''; } }
class AIWW_DB { public static function t( $n ) { return 'aiww_' . $n; } }
class WP_Error { public $m; public function __construct( $c, $m ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function current_time() { return gmdate( 'Y-m-d H:i:s' ); }
function update_option() { return true; }
function wp_remote_get( $url ) {
	global $LIVE;
	if ( $LIVE ) {
		$body = shell_exec( 'curl -sSf -m 60 ' . escapeshellarg( $url ) );
		return array( 'code' => $body ? 200 : 500, 'body' => (string) $body );
	}
	preg_match( '#/data/([^/]+)/([^?]+)#', $url, $m );
	$k = explode( '.', $m[2] );
	return array( 'code' => 200, 'body' => "DATAFLOW,MEASURE,SEX,AGE,TSEST,REGION,FREQ,TIME_PERIOD,OBS_VALUE\n"
		. "ABS:{$m[1]}(1.0.0)," . implode( ',', $k ) . ",2026-10,4.86\nABS:{$m[1]}(1.0.0)," . implode( ',', $k ) . ",2026-11,4.83\n" );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

// The observations table, with the same unique key as the real one.
class Fake_DB {
	private $db;
	public function __construct() {
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->db->exec( 'CREATE TABLE aiww_observations (source, dataflow, series_key, label, period, value REAL, unit, source_url, imported_at, UNIQUE (source, dataflow, series_key, period))' );
	}
	public function prepare( $sql, ...$args ) {
		return preg_replace_callback( '/%[sdf]/', function ( $m ) use ( &$args ) {
			$v = array_shift( $args );
			return '%s' === $m[0] ? $this->db->quote( (string) $v ) : ( '%d' === $m[0] ? (int) $v : (float) $v );
		}, $sql );
	}
	public function query( $sql ) {
		$sql = str_replace( 'ON DUPLICATE KEY UPDATE', 'ON CONFLICT (source, dataflow, series_key, period) DO UPDATE SET', $sql );
		return $this->db->exec( preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $sql ) );
	}
	public function get_results( $sql ) { return $this->db->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
}
$wpdb = new Fake_DB();

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-abs.php';

AIWW_ABS::import_all();
foreach ( AIWW_ABS::series() as $s ) {
	ok( count( AIWW_ABS::latest( $s['label'] ) ) >= 2, $s['label'] . ' has figures after import' );
}

// What a model comparison does before each run.
$plan = json_decode( file_get_contents( __DIR__ . '/../data/hypotheses.json' ), true );
foreach ( $plan['forecasts'] as $q ) {
	if ( 'LF' === $q['dataflow'] ) {
		AIWW_ABS::import_series( array( 'label' => 'Forecast ' . $q['id'] . ': ' . $q['question'], 'dataflow' => $q['dataflow'], 'key' => $q['key'], 'unit' => $q['unit'] ) );
	}
}
foreach ( AIWW_ABS::series() as $s ) {
	$rows = AIWW_ABS::latest( $s['label'] );
	ok( count( $rows ) >= 2 && $rows[0]['series_key'] === $s['key'], $s['label'] . ' still has figures after the forecast import' . ( $LIVE && $rows ? ': ' . $rows[0]['period'] . ' = ' . round( $rows[0]['value'], 1 ) : '' ) );
}
$rows = AIWW_ABS::latest( 'Unemployment rate, seasonally adjusted' );
ok( $rows && '%' === $rows[0]['unit'] && $rows[0]['period'] > $rows[1]['period'], 'unemployment rate is a percentage, newest first' );

ok( array() === AIWW_ABS::latest( 'No such series' ), 'an unknown label shows nothing' );
$CFG = 'Everything|LF|all|%';
AIWW_ABS::import_series( array( 'label' => 'Everything', 'dataflow' => 'XX', 'key' => 'A.B.C.D.E.M', 'unit' => '%' ) );
ok( count( AIWW_ABS::latest( 'Everything' ) ) >= ( $LIVE ? 0 : 2 ), 'a series set up without an exact key is still found by its label' );

echo $f ? "\n$f FAILED\n" : "\nAll passed\n";
exit( $f ? 1 : 0 );
