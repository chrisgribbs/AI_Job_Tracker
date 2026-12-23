<?php
/**
 * Unit tests that need neither WordPress nor a database:
 * Krippendorff's alpha, Wilson intervals and the AI extraction guardrails.
 * Run: php tests/unit.php
 */
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
class AIWW_Events { const COUNTED_ATTRIBUTION = array( 'employer_stated', 'employer_mentioned' ); }
$dir = __DIR__ . '/../plugin/ai-workwatch/includes/';
require $dir . 'class-aiww-reliability.php';
eval( preg_replace( '/^<\?php/', '', file_get_contents( $dir . 'class-aiww-engine.php' ) ) );

$fails = 0;
function ok( $c, $m ) { global $fails; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $fails += $c ? 0 : 1; }

// Krippendorff's alpha: published binary example (Krippendorff 2011, "Computing Krippendorff's alpha-reliability").
$a = array( 0, 1, 0, 0, 0, 0, 0, 0, 1, 0 );
$b = array( 1, 1, 1, 0, 0, 1, 0, 0, 0, 0 );
$p = array();
foreach ( $a as $i => $v ) { $p[] = array( $v, $b[ $i ] ); }
ok( abs( AIWW_Reliability::alpha_nominal( $p ) - 0.095 ) < 0.001, 'alpha matches published example (0.095)' );
ok( 1.0 === (float) AIWW_Reliability::alpha_nominal( array( array( 'a', 'a' ), array( 'b', 'b' ) ) ), 'perfect agreement gives 1' );
ok( null === AIWW_Reliability::alpha_nominal( array( array( 'a', 'a' ), array( 'a', 'a' ) ) ), 'no variation gives undefined' );
$w = AIWW_Reliability::wilson( 8, 10 );
ok( abs( $w[1] - 0.490 ) < 0.001 && abs( $w[2] - 0.943 ) < 0.001, 'Wilson interval 8/10 = 0.490 to 0.943' );

// Guardrails.
$art = "Example Bank said on Monday it would cut 1,200 Australian roles over two years. \"Artificial intelligence lets us serve customers differently,\" chief executive Jane Doe said. The bank also cited weaker demand. Globally the group employs 40,000.";
$d   = array( 'au_jobs_min' => 1200, 'au_jobs_max' => 1200, 'global_jobs' => null, 'number_precision' => 'exact', 'evidence_quote' => 'it would cut 1,200 Australian roles over two years', 'attribution' => 'employer_stated', 'attribution_quote' => '"Artificial intelligence lets us serve customers differently," chief executive Jane Doe said', 'ai_role' => 'primary', 'other_reasons' => array( 'weak demand' ), 'announcement_date' => '2026-12-01' );
$g   = function ( $over ) use ( $d, $art ) { return AIWW_Engine::guard_extraction( array_merge( $d, $over ), $art, '2026-12-02 08:00:00' ); };
$r   = $g( array() );
ok( 1200 === $r['event']['au_jobs_min'] && 'employer_stated' === $r['event']['attribution'], 'keeps a fully supported extraction' );
ok( false !== strpos( implode( ' ', $r['notes'] ), 'primary cause' ), 'asks reviewer to confirm primary cause when other reasons exist' );
$r = $g( array( 'au_jobs_min' => 1500, 'au_jobs_max' => 1500 ) );
ok( null === $r['event']['au_jobs_min'] && 'unknown' === $r['event']['number_precision'], 'drops a number missing from the quote' );
$r = $g( array( 'evidence_quote' => 'it will cut 1,200 jobs' ) );
ok( null === $r['event']['au_jobs_min'] && '' === $r['quote'], 'drops numbers when the quote is not in the article' );
$r = $g( array( 'attribution_quote' => 'The CEO blamed AI' ) );
ok( 'unconfirmed' === $r['event']['attribution'] && 'unconfirmed' === $r['event']['ai_role'], 'downgrades an unsupported employer attribution' );
$r = $g( array( 'evidence_quote' => 'Globally the group employs 40,000', 'au_jobs_min' => 40000, 'au_jobs_max' => 40000 ) );
ok( false !== strpos( implode( ' ', $r['notes'] ), 'global figure' ), 'flags a figure not shown to be Australian' );
$r = $g( array( 'announcement_date' => '2027-01-05' ) );
ok( null === $r['event']['announcement_date'], 'removes an announcement date after the article date' );
ok( array( 1500000, 2000, 3400 ) === AIWW_Engine::numbers_in( 'cut 1.5 million and 2 thousand, 3 400 roles' ), 'reads number formats' );

// Misses and false alarms: 6 hits, 2 false alarms, 3 misses, 9 clear.
$e = AIWW_Reliability::errors( array_merge( array_fill( 0, 6, array( true, true ) ), array_fill( 0, 2, array( true, false ) ), array_fill( 0, 3, array( false, true ) ), array_fill( 0, 9, array( false, false ) ) ) );
ok( 20 === $e['n'] && 6 === $e['hit'] && 2 === $e['false_alarm'] && 3 === $e['miss'] && 9 === $e['clear'], 'errors() counts hits, false alarms, misses and clears' );
ok( abs( $e['miss_rate'][0] - 3 / 9 ) < 1e-9 && abs( $e['false_alarm_rate'][0] - 2 / 8 ) < 1e-9 && abs( $e['f1'] - 12 / 17 ) < 1e-9, 'errors() gives the miss rate, false alarm rate and F1' );
$e = AIWW_Reliability::errors( array() );
ok( 0 === $e['n'] && null === $e['f1'] && null === $e['miss_rate'][0], 'errors() with nothing to compare gives no rate' );

echo $fails ? "$fails failed\n" : "All passed\n";
exit( $fails ? 1 : 0 );
