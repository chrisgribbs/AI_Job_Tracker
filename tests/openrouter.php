<?php
// Request building and reply parsing for the multi-model comparison.
// Run: php tests/openrouter.php
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../plugin/ai-workwatch/includes/class-aiww-openrouter.php';

$f = 0;
function ok( $c, $m ) { global $f; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; $f += $c ? 0 : 1; }

$schema = array( 'type' => 'object' );
// Parameter lists as OpenRouter reports them (Dec 2026).
$opus  = array( 'reasoning', 'structured_outputs' );
$plain = array( 'temperature', 'seed', 'structured_outputs' );

$b = AIWW_OpenRouter::model_request( 'anthropic/claude-opus-5.5', 's', 'u', $schema, 'model_panel', 2500, $opus );
ok( ! isset( $b['temperature'] ), 'temperature is not sent to a model that refuses it' );
ok( 'low' === $b['reasoning']['effort'] && $b['max_tokens'] > 2500, 'reasoning models get low effort and room to reason' );
ok( true === $b['provider']['require_parameters'] && 'json_schema' === $b['response_format']['type'], 'structured output is still required' );

$b = AIWW_OpenRouter::model_request( 'mistralai/mistral-large-2512', 's', 'u', $schema, 'model_panel', 2500, $plain );
ok( 0 === $b['temperature'] && 1 === $b['seed'] && ! isset( $b['reasoning'] ) && 2500 === $b['max_tokens'], 'other models keep temperature 0 and a fixed seed' );

$b = AIWW_OpenRouter::model_request( 'x/y', 's', 'u', $schema, 'model_panel', 2500, null );
ok( 0 === $b['temperature'] && ! isset( $b['seed'] ), 'unknown parameters: temperature 0, with a retry without it if refused' );

$b = AIWW_OpenRouter::model_request( 'x/y', 's', 'u', $schema, 'planner_chat', 500, array( 'reasoning' ), array( 'no_reasoning' => true, 'provider' => array( 'data_collection' => 'deny', 'max_price' => array( 'prompt' => 1 ) ) ) );
ok( array( 'enabled' => false ) === $b['reasoning'] && 500 === $b['max_tokens'] && true === $b['provider']['require_parameters'] && 'deny' === $b['provider']['data_collection'], 'a call can switch reasoning off and add routing rules' );
ok( array( 'data_collection' => 'deny' ) === AIWW_OpenRouter::relax_provider( $b )['provider'] && ! isset( AIWW_OpenRouter::relax_provider( array( 'provider' => array( 'require_parameters' => true ) ) )['provider'] ), 'a second try keeps the privacy rule and drops the rest' );

ok( array( 'a' => 1 ) === AIWW_OpenRouter::parse_json_text( '{"a":1}' ), 'plain JSON is read' );
ok( array( 'a' => 1 ) === AIWW_OpenRouter::parse_json_text( "```json\n{\"a\":1}\n```" ), 'JSON in a code fence is read' );
ok( array( 'a' => array( 'b' => 2 ) ) === AIWW_OpenRouter::parse_json_text( 'Here it is: {"a":{"b":2}} Thanks.' ), 'JSON with text around it is read' );
ok( null === AIWW_OpenRouter::parse_json_text( '{"a":' ) && null === AIWW_OpenRouter::parse_json_text( '' ), 'cut-off or empty replies are refused' );

ok( AIWW_OpenRouter::retry_without_reasoning( 'cURL error 28: Operation timed out after 150001 milliseconds' ) && AIWW_OpenRouter::retry_without_reasoning( 'The answer was cut off at the token limit' ) && ! AIWW_OpenRouter::retry_without_reasoning( 'AI budget reached.' ), 'a timed-out or cut-off reasoning model is asked again without reasoning; other errors are not retried' );
ok( array( array( 'id' => 'web' ) ) === AIWW_OpenRouter::model_request( 'x/y', 's', 'u', $schema, 'planner_pay', 500, null, array( 'plugins' => array( array( 'id' => 'web' ) ) ) )['plugins'], 'a call can ask for a web search' );
ok( array( array( 'url' => 'https://a.au', 'content' => 'T' ) ) === AIWW_OpenRouter::sources( array( array( 'url_citation' => array( 'url' => 'https://a.au', 'content' => 'T' ) ), array( 'type' => 'x' ) ) ), 'pages it returned are passed on' );
exit( $f ? 1 : 0 );
