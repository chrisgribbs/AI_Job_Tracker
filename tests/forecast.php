<?php
// Monthly AI cost forecast on the AI costs tab. Run: php tests/forecast.php
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-dashboard.php';
$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$avg = AIWW_Dashboard::avg_run_cost( array( array( 'cost_usd' => 0.2214 ), array( 'cost_usd' => 0.0181 ), array( 'cost_usd' => 0 ) ) );
ok( abs( $avg - 0.11975 ) < 1e-9, 'average run cost ignores runs that cost nothing' );
ok( 0.0 === AIWW_Dashboard::avg_run_cost( array() ), 'no runs yet: no run cost' );
// $0.10 of other AI use over 2 days in use, 31-day month, 2 runs at $0.22.
$fc = AIWW_Dashboard::forecast( 0.10, 2, 31, 0.22, 2 );
ok( abs( $fc - ( 0.05 * 31 + 0.44 ) ) < 1e-9, 'forecast = other use per day in use x days in month + 2 runs x average cost' );
ok( abs( AIWW_Dashboard::forecast( 0, 0, 31, 0.22, 2 ) - 0.44 ) < 1e-9, 'no other use yet: just the expected runs' );
exit( $f ? 1 : 0 );
