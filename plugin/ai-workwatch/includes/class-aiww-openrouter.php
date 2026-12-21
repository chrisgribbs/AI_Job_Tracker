<?php
/**
 * OpenRouter: "Sign in with OpenRouter" (OAuth PKCE), model list,
 * structured JSON calls, cost logging and budget enforcement.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_OpenRouter {

	const API = 'https://openrouter.ai/api/v1/';

	/** Failures per model during this PHP request (one engine run). */
	private static $failures = array();

	private static function b64url( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	public static function callback_url() {
		// OpenRouter drops any query string on the callback and appends
		// ?code=&state= itself, so the callback has no parameters of its own.
		// Our admin_init handler recognises the return by its state value.
		return admin_url( 'admin.php' );
	}

	/** Build the sign-in URL and remember the verifier for this admin user. */
	public static function auth_url() {
		$verifier = self::b64url( random_bytes( 48 ) );
		$state    = wp_generate_password( 24, false );
		set_transient( 'aiww_pkce_' . get_current_user_id(), array( 'v' => $verifier, 's' => $state ), 15 * MINUTE_IN_SECONDS );
		return add_query_arg( array(
			'callback_url'          => rawurlencode( self::callback_url() ),
			'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'state'                 => $state,
			'key_label'             => rawurlencode( 'AI WorkWatch ' . wp_parse_url( home_url(), PHP_URL_HOST ) ),
		), 'https://openrouter.ai/auth' );
	}

	/** True when $state matches a sign-in this admin started. */
	public static function is_our_state( $state ) {
		$saved = get_transient( 'aiww_pkce_' . get_current_user_id() );
		return is_array( $saved ) && '' !== (string) $state && hash_equals( $saved['s'], (string) $state );
	}

	/** Exchange the callback code for a key and store it encrypted. */
	public static function handle_callback( $code, $state ) {
		$saved = get_transient( 'aiww_pkce_' . get_current_user_id() );
		delete_transient( 'aiww_pkce_' . get_current_user_id() );
		if ( ! is_array( $saved ) ) {
			return new WP_Error( 'aiww_or', 'Sign-in expired. Please try again.' );
		}
		if ( $state && ! hash_equals( $saved['s'], (string) $state ) ) {
			return new WP_Error( 'aiww_or', 'Sign-in state did not match. Please try again.' );
		}
		$res = wp_remote_post( self::API . 'auth/keys', array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'code'                  => $code,
				'code_verifier'         => $saved['v'],
				'code_challenge_method' => 'S256',
			) ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['key'] ) ) {
			return new WP_Error( 'aiww_or', 'OpenRouter did not return a key (HTTP ' . wp_remote_retrieve_response_code( $res ) . ').' );
		}
		AIWW_Settings::set_secret( 'openrouter_key', $body['key'] );
		return true;
	}

	public static function connected() {
		return AIWW_Settings::has_secret( 'openrouter_key' );
	}

	public static function disconnect() {
		AIWW_Settings::set_secret( 'openrouter_key', '' );
	}

	private static function headers() {
		return array(
			'Authorization' => 'Bearer ' . AIWW_Settings::get_secret( 'openrouter_key' ),
			'Content-Type'  => 'application/json',
			'HTTP-Referer'  => home_url(),
			'X-Title'       => (string) AIWW_Settings::get( 'brand_name' ),
		);
	}

	/** Key info (usage / limit) from OpenRouter. */
	public static function key_info() {
		$res = wp_remote_get( self::API . 'key', array( 'timeout' => 15, 'headers' => self::headers() ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$b = json_decode( wp_remote_retrieve_body( $res ), true );
		return $b['data'] ?? new WP_Error( 'aiww_or', 'Could not read key info.' );
	}

	/**
	 * Models that support structured outputs, cheapest first.
	 * Cached for a day; never hard-coded.
	 */
	public static function models( $refresh = false ) {
		$cached = get_transient( 'aiww_or_models_v2' );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get( self::API . 'models', array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$b   = json_decode( wp_remote_retrieve_body( $res ), true );
		$out = array();
		foreach ( (array) ( $b['data'] ?? array() ) as $m ) {
			$params = (array) ( $m['supported_parameters'] ?? array() );
			if ( ! in_array( 'structured_outputs', $params, true ) && ! in_array( 'response_format', $params, true ) ) {
				continue;
			}
			$in  = (float) ( $m['pricing']['prompt'] ?? 0 ) * 1e6;
			$outp = (float) ( $m['pricing']['completion'] ?? 0 ) * 1e6;
			$out[] = array(
				'id'         => $m['id'],
				'name'       => $m['name'] ?? $m['id'],
				'in'         => $in,
				'out'        => $outp,
				'structured' => in_array( 'structured_outputs', $params, true ),
				'params'     => array_values( array_intersect( $params, array( 'temperature', 'seed', 'reasoning', 'structured_outputs' ) ) ),
				'context'    => (int) ( $m['context_length'] ?? 0 ),
				'created'    => (int) ( $m['created'] ?? 0 ),
			);
		}
		usort( $out, static function ( $a, $b ) {
			return ( $a['in'] + $a['out'] ) <=> ( $b['in'] + $b['out'] );
		} );
		set_transient( 'aiww_or_models_v2', $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * What OpenRouter itself reports for the connected key and account:
	 * usage today / this month for this key, the key's limit, and the
	 * account's credit balance. Cached 10 minutes; admin screens only.
	 * Any part OpenRouter refuses (e.g. org accounts for /credits) is null.
	 */
	public static function account( $force = false ) {
		if ( ! self::connected() ) {
			return null;
		}
		$c = get_transient( 'aiww_or_account' );
		if ( ! $force && is_array( $c ) ) {
			return $c;
		}
		$out = array( 'time' => time(), 'usage_daily' => null, 'usage_monthly' => null, 'usage' => null, 'limit' => null, 'limit_remaining' => null, 'credits' => null, 'credits_used' => null, 'balance' => null, 'error' => '' );
		$get = static function ( $path ) {
			$r = wp_remote_get( self::API . $path, array( 'timeout' => 10, 'headers' => self::headers() ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$b = json_decode( wp_remote_retrieve_body( $r ), true );
			return 200 === wp_remote_retrieve_response_code( $r ) && isset( $b['data'] ) ? $b['data'] : new WP_Error( 'aiww_or', 'HTTP ' . wp_remote_retrieve_response_code( $r ) );
		};
		$k = $get( 'key' );
		if ( is_wp_error( $k ) ) {
			$out['error'] = 'Key info: ' . $k->get_error_message();
		} else {
			foreach ( array( 'usage_daily', 'usage_monthly', 'usage', 'limit', 'limit_remaining' ) as $f ) {
				$out[ $f ] = isset( $k[ $f ] ) && is_numeric( $k[ $f ] ) ? (float) $k[ $f ] : null;
			}
		}
		$cr = $get( 'credits' );
		if ( is_wp_error( $cr ) ) {
			$out['error'] .= ( $out['error'] ? '; ' : '' ) . 'Credits: ' . $cr->get_error_message();
		} elseif ( isset( $cr['total_credits'], $cr['total_usage'] ) ) {
			$out['credits']      = (float) $cr['total_credits'] + (float) ( $cr['grant_credits'] ?? 0 );
			$out['credits_used'] = (float) $cr['total_usage'] + (float) ( $cr['grant_usage'] ?? 0 );
			$out['balance']      = $out['credits'] - $out['credits_used'];
		}
		set_transient( 'aiww_or_account', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** Purposes with a budget of their own, kept out of the AI engine's budget (the report cross-check and the planner's helpers). */
	const OWN_BUDGET = array( 'crosscheck', 'planner_chat', 'planner_pay' );

	/**
	 * Purposes bounded by a cost cap per run instead of the daily budget (the
	 * admin model comparison, Settings: cost cap per run). They still count
	 * toward the monthly budget, but not toward the news engine's daily budget,
	 * so a comparison run neither stops halfway at the daily limit nor uses up
	 * the day's budget for processing news.
	 */
	const RUN_CAPPED = array( 'model_panel' );

	/**
	 * Spend since $since. With no purpose: everything except purposes that
	 * have their own budget. With a purpose: that purpose only.
	 */
	public static function spend( $since, $purpose = null ) {
		global $wpdb;
		$t = AIWW_DB::t( 'ai_log' );
		if ( null !== $purpose ) {
			return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cost_usd),0) FROM $t WHERE created_at >= %s AND purpose = %s", $since, $purpose ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$own = implode( ',', array_fill( 0, count( self::OWN_BUDGET ), '%s' ) );
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(cost_usd),0) FROM $t WHERE created_at >= %s AND purpose NOT IN ($own)", array_merge( array( $since ), self::OWN_BUDGET ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Remaining budget check. Uses UTC month/day boundaries for simplicity.
	 * The report cross-check and the planner's helpers each have their own daily cap.
	 */
	public static function budget_ok( $purpose = '' ) {
		if ( in_array( $purpose, self::OWN_BUDGET, true ) ) {
			return self::spend( gmdate( 'Y-m-d 00:00:00' ), $purpose ) < (float) AIWW_Settings::get( $purpose . '_daily_budget' );
		}
		$month = self::spend( gmdate( 'Y-m-01 00:00:00' ) );
		if ( in_array( $purpose, self::RUN_CAPPED, true ) ) {
			// Bounded per run by its own cost cap; the monthly budget still applies.
			return $month < (float) AIWW_Settings::get( 'ai_monthly_budget' );
		}
		$day = self::spend( gmdate( 'Y-m-d 00:00:00' ) ) - self::spend( gmdate( 'Y-m-d 00:00:00' ), 'model_panel' );
		return $month < (float) AIWW_Settings::get( 'ai_monthly_budget' ) && $day < (float) AIWW_Settings::get( 'ai_daily_budget' );
	}

	/**
	 * Call a model for a JSON object matching $schema.
	 * The router picks the best model for $task, with fallbacks from other
	 * providers. Logs every attempt under the task name so routing can learn.
	 */
	public static function structured( $system, $user, array $schema, $purpose, $prompt_version, $item_id = null, $task = 'extract', $exclude_provider = '' ) {
		if ( ! self::connected() ) {
			return new WP_Error( 'aiww_or', 'OpenRouter is not connected.' );
		}
		$models = AIWW_Router::models_for( $task, $exclude_provider );
		if ( ! $models ) {
			return new WP_Error( 'aiww_or', 'No suitable AI model available for ' . $task . ' (check the OpenRouter model list and price limits).' );
		}
		$max_tokens = min( (int) AIWW_Settings::get( 'ai_max_output_tokens' ), (int) ( AIWW_Router::TASKS[ $task ]['max_tokens'] ?? 600 ) );
		$last = null;
		foreach ( $models as $model ) {
			// Circuit breaker: a model that failed twice in this run is skipped
			// for the rest of it, so one stuck model can't stall every article.
			if ( ( self::$failures[ $model ] ?? 0 ) >= 2 ) {
				continue;
			}
			if ( ! self::budget_ok() ) {
				return new WP_Error( 'aiww_budget', 'AI budget reached. Processing suspended until the budget resets.' );
			}
			$res = wp_remote_post( self::API . 'chat/completions', array(
				'timeout' => 45, // A stalled call gives up and the next model is tried.
				'headers' => self::headers(),
				'body'    => wp_json_encode( array(
					'model'           => $model,
					'messages'        => array(
						array( 'role' => 'system', 'content' => $system ),
						array( 'role' => 'user', 'content' => $user ),
					),
					'max_tokens'      => max( 50, $max_tokens ),
					'temperature'     => 0,
					'response_format' => array(
						'type'        => 'json_schema',
						'json_schema' => array( 'name' => $purpose, 'strict' => true, 'schema' => $schema ),
					),
					'provider'        => array( 'require_parameters' => true ),
					'usage'           => array( 'include' => true ),
				) ),
			) );
			$log = array( 'model' => $model, 'purpose' => $task, 'prompt_version' => $prompt_version, 'item_id' => $item_id, 'created_at' => current_time( 'mysql', true ) );
			if ( is_wp_error( $res ) ) {
				self::log( $log + array( 'ok' => 0, 'error' => mb_substr( $res->get_error_message(), 0, 255 ) ) );
				self::$failures[ $model ] = ( self::$failures[ $model ] ?? 0 ) + 1;
				$last = $res;
				continue;
			}
			$b     = json_decode( wp_remote_retrieve_body( $res ), true );
			$usage = (array) ( $b['usage'] ?? array() );
			$log  += array(
				'input_tokens'  => (int) ( $usage['prompt_tokens'] ?? 0 ),
				'output_tokens' => (int) ( $usage['completion_tokens'] ?? 0 ),
				'cost_usd'      => (float) ( $usage['cost'] ?? 0 ),
			);
			$text = $b['choices'][0]['message']['content'] ?? '';
			$data = is_string( $text ) ? json_decode( $text, true ) : null;
			if ( ! is_array( $data ) ) {
				$err  = $b['error']['message'] ?? 'Response was not valid JSON';
				self::log( $log + array( 'ok' => 0, 'error' => mb_substr( $err, 0, 255 ) ) );
				self::$failures[ $model ] = ( self::$failures[ $model ] ?? 0 ) + 1;
				$last = new WP_Error( 'aiww_or', $err );
				continue;
			}
			$missing = array_diff( $schema['required'] ?? array(), array_keys( $data ) );
			if ( $missing ) {
				self::log( $log + array( 'ok' => 0, 'error' => 'Missing fields: ' . implode( ',', $missing ) ) );
				self::$failures[ $model ] = ( self::$failures[ $model ] ?? 0 ) + 1;
				$last = new WP_Error( 'aiww_or', 'Response missing fields' );
				continue;
			}
			self::log( $log + array( 'ok' => 1 ) );
			$data['_model'] = $model;
			return $data;
		}
		return $last ? $last : new WP_Error( 'aiww_or', 'AI call failed' );
	}

	/**
	 * Ask one named model, with no fallback to another model or provider
	 * (the multi-model comparison needs each answer to come from the model
	 * it is published under). Same budget checks and cost log as above.
	 * Returns array( data, model, cost ) or WP_Error (error data: cost).
	 */
	const MODEL_TIMEOUT = 150; // Seconds to wait for one model before giving up on that attempt.

	/** True when a failed call is worth one retry without extended reasoning: it timed out or was cut off. Pure. */
	public static function retry_without_reasoning( $message ) {
		return (bool) preg_match( '/timed out|cURL error 28|Operation timed out|cut off at the token limit/i', (string) $message );
	}

	/**
	 * $on_retry, if given, is called with a short message before a retry, so the
	 * caller can show what is happening (the admin progress bar).
	 */
	public static function ask_model( $model, $system, $user, array $schema, $purpose, $prompt_version, $max_tokens = 1500, $on_retry = null, array $extra = array() ) {
		if ( ! self::connected() ) {
			return new WP_Error( 'aiww_or', 'OpenRouter is not connected.' );
		}
		if ( ! self::budget_ok( $purpose ) ) {
			return new WP_Error( 'aiww_budget', 'AI budget reached.' );
		}
		$params = null;
		$list   = self::models();
		foreach ( is_wp_error( $list ) ? array() : (array) $list as $m ) {
			if ( $m['id'] === $model && isset( $m['params'] ) ) {
				$params = (array) $m['params'];
			}
		}
		$body = self::model_request( $model, $system, $user, $schema, $purpose, $max_tokens, $params, $extra );
		$res  = self::post_model( $body, $prompt_version );
		if ( is_wp_error( $res ) && false !== stripos( $res->get_error_message(), 'No endpoints found' ) ) {
			// The model rejects a setting (often temperature on reasoning models): try once with only what every model takes.
			unset( $body['temperature'], $body['seed'] );
			$body = self::relax_provider( $body );
			$res = self::post_model( $body, $prompt_version );
		}
		if ( is_wp_error( $res ) && isset( $body['reasoning'] ) && self::retry_without_reasoning( $res->get_error_message() ) ) {
			// A reasoning model that thinks for too long: ask once more with reasoning switched off.
			if ( is_callable( $on_retry ) ) {
				call_user_func( $on_retry, sprintf( 'no answer after extended reasoning (%s); asking again without it', $res->get_error_message() ) );
			}
			$cost                = (float) ( $res->get_error_data()['cost'] ?? 0 );
			$body['reasoning']   = array( 'enabled' => false );
			$body['max_tokens']  = (int) $max_tokens;
			$body                = self::relax_provider( $body );
			$res = self::post_model( $body, $prompt_version );
			if ( ! is_wp_error( $res ) ) {
				$res['cost'] += $cost;
				$res['note']  = 'answered without extended reasoning';
			}
		}
		return $res;
	}

	/**
	 * Request body for a model comparison call. Settings a model does not support
	 * are left out (reasoning models refuse temperature), and reasoning models get
	 * low effort and room for their reasoning so the answer is not cut off.
	 * $params is the model's supported parameter list, or null when unknown.
	 * $extra: 'provider' (added routing rules), 'plugins' (such as web search) and
	 * 'no_reasoning' (answer straight away, for models that allow it).
	 */
	public static function model_request( $model, $system, $user, array $schema, $purpose, $max_tokens, $params = null, array $extra = array() ) {
		$has  = static function ( $p ) use ( $params ) {
			return null === $params || in_array( $p, $params, true );
		};
		$body = array(
			'model'           => $model,
			'messages'        => array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $user ),
			),
			'max_tokens'      => (int) $max_tokens,
			'response_format' => array(
				'type'        => 'json_schema',
				'json_schema' => array( 'name' => $purpose, 'strict' => true, 'schema' => $schema ),
			),
			'provider'        => array( 'require_parameters' => true ),
			'usage'           => array( 'include' => true ),
		);
		$body['provider'] += (array) ( $extra['provider'] ?? array() );
		if ( ! empty( $extra['plugins'] ) ) {
			$body['plugins'] = $extra['plugins'];
		}
		if ( $has( 'temperature' ) ) {
			$body['temperature'] = 0;
		}
		if ( null !== $params && in_array( 'seed', $params, true ) ) {
			$body['seed'] = 1;
		}
		if ( ! empty( $extra['no_reasoning'] ) ) {
			$body['reasoning'] = array( 'enabled' => false );
		} elseif ( null !== $params && in_array( 'reasoning', $params, true ) ) {
			$body['reasoning']  = array( 'effort' => 'low', 'exclude' => true );
			$body['max_tokens'] = (int) $max_tokens + 16000; // Billed only for tokens used; a model that needs more is retried without reasoning.
		}
		return $body;
	}

	/** Drops routing rules for a second try, except the privacy one, which always holds. */
	public static function relax_provider( array $body ) {
		$keep = array_intersect_key( (array) ( $body['provider'] ?? array() ), array( 'data_collection' => 1 ) );
		unset( $body['provider'] );
		return $keep ? $body + array( 'provider' => $keep ) : $body;
	}

	/** JSON object from a model's reply, allowing for code fences or text around it. */
	public static function parse_json_text( $text ) {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return null;
		}
		$data = json_decode( $text, true );
		if ( is_array( $data ) ) {
			return $data;
		}
		$a = strpos( $text, '{' );
		$b = strrpos( $text, '}' );
		if ( false === $a || false === $b || $b <= $a ) {
			return null;
		}
		$data = json_decode( substr( $text, $a, $b - $a + 1 ), true );
		return is_array( $data ) ? $data : null;
	}

	private static function post_model( array $body, $prompt_version ) {
		$res = wp_remote_post( self::API . 'chat/completions', array(
			'timeout' => self::MODEL_TIMEOUT,
			'headers' => self::headers(),
			'body'    => wp_json_encode( $body ),
		) );
		$log = array( 'model' => $body['model'], 'purpose' => $body['response_format']['json_schema']['name'], 'prompt_version' => $prompt_version, 'created_at' => current_time( 'mysql', true ) );
		if ( is_wp_error( $res ) ) {
			self::log( $log + array( 'ok' => 0, 'error' => mb_substr( $res->get_error_message(), 0, 255 ) ) );
			return $res;
		}
		$b     = json_decode( wp_remote_retrieve_body( $res ), true );
		$usage = (array) ( $b['usage'] ?? array() );
		$cost  = (float) ( $usage['cost'] ?? 0 );
		$log  += array(
			'input_tokens'  => (int) ( $usage['prompt_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $usage['completion_tokens'] ?? 0 ),
			'cost_usd'      => $cost,
		);
		$data = self::parse_json_text( $b['choices'][0]['message']['content'] ?? '' );
		if ( ! is_array( $data ) ) {
			$err = $b['error']['message'] ?? ( 'length' === ( $b['choices'][0]['finish_reason'] ?? '' ) ? 'The answer was cut off at the token limit' : 'Response was not valid JSON' );
			self::log( $log + array( 'ok' => 0, 'error' => mb_substr( $err, 0, 255 ) ) );
			return new WP_Error( 'aiww_or', $err, array( 'cost' => $cost ) );
		}
		self::log( $log + array( 'ok' => 1 ) );
		return array( 'data' => $data, 'model' => (string) ( $b['model'] ?? $body['model'] ), 'cost' => $cost, 'sources' => self::sources( $b['choices'][0]['message']['annotations'] ?? array() ) );
	}

	/** Pages a web search returned: address and the text OpenRouter passed to the model. */
	public static function sources( $annotations ) {
		$out = array();
		foreach ( is_array( $annotations ) ? $annotations : array() as $a ) {
			$c = $a['url_citation'] ?? null;
			if ( is_array( $c ) && is_string( $c['url'] ?? null ) ) {
				$out[] = array( 'url' => $c['url'], 'content' => is_string( $c['content'] ?? null ) ? $c['content'] : '' );
			}
		}
		return $out;
	}

	private static function log( array $row ) {
		global $wpdb;
		$wpdb->insert( AIWW_DB::t( 'ai_log' ), $row );
	}
}
