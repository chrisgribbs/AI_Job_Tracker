<?php
/**
 * Settings storage and secret encryption.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_Settings {

	const OPTION = 'aiww_settings';
	const OLD_PLANS = array( '3057b4c631dbd79579a6fd414322ba51', '7038998e3e3726a62eb42b88d5298024' ); // Earlier default plan lists, by md5.

	public static function defaults() {
		return array(
			// Branding.
			'brand_name'          => 'AI WorkWatch Australia',
			'accent_color'        => '#14b8a6',
			'tracking_start'      => '',
			// Claude-driven data feed (GitHub).
			'github_repo'         => 'chrisgribbs/AI_Job_Tracker',
			'github_branch'       => 'main',
			'feed_trust_status'   => 0,
			'auto_update'         => 1,
			// Research method.
			'source_panel'           => '',
			'panel_version'          => '',
			'org_aliases'            => '',
			'second_coding_rate'     => 15,
			'second_coding_threshold'=> 100,
			// Public cache.
			'cache_minutes'       => 30,
			// AI engine.
			'ai_enabled'          => 0,
			'ai_model'            => '', // Legacy; migrated to ai_model_extract.
			'ai_fallback_model'   => '',
			'ai_model_triage'     => '', // Blank = automatic.
			'ai_model_extract'    => '',
			'ai_model_verify'     => '',
			'ai_preferred_providers' => 'deepseek, qwen, mistralai',
			'ai_verify_min_jobs'  => 100,
			'ai_monthly_budget'   => 10,
			'cost_alert_pct'      => 80,
			'credit_alert'        => 2,
			'cost_alert_email'    => 0,
			'ai_daily_budget'     => 1,
			'ai_max_input_chars'  => 6000,
			'ai_max_output_tokens'=> 600,
			'ai_items_per_run'    => 20,
			'schedule_times'      => '06:00,12:00,18:00',
			'full_update'         => 'weekly', // weekly | daily | custom (uses schedule_times).
			'full_update_day'     => 'Monday',
			'full_update_time'    => '06:00',
			'rss_sources'         => '',
			'sources_off'         => '',
			'news_domains'        => '',
			'gdelt_enabled'       => 0,
			'gdelt_query'         => '("artificial intelligence" OR AI OR automation) (jobs OR redundancies OR layoffs OR "job cuts" OR hiring) sourcecountry:australia',
			'kw_ai'               => 'artificial intelligence, AI, automation, generative, chatbot, machine learning, ChatGPT, Copilot, LLM',
			'kw_jobs'             => 'jobs, job, redundanc, layoff, laid off, staff, workforce, roles, positions, employees, hiring, recruit, cuts, restructur',
			// Multi-model comparison (methodology section 6).
			'panel_providers'     => 'deepseek, anthropic, openai, qwen, mistralai',
			'panel_models'        => '', // Optional pins, one per line: model/id.
			'panel_max_price'     => 30, // USD per million tokens (input + output).
			'panel_run_cap'       => 1.5, // USD per run; five flagship models cost about $0.75 a run.
			'panel_schedule'      => 'off', // off | monthly.
			// ABS series: one per line "label|dataflow|key|unit".
			'abs_series'          => '',
			// Employer tools (WorkWatch Pro). 'split' turns on the free and paid split (AIWW_Employer::access()).
			'employer_brand'        => 'WorkWatch Pro',
			'employer_access'       => 'free', // free | split.
			'employer_show_pricing' => 0,
			'employer_plans'        => "Free tools | Free | The research tracker, the quick role check, the quick workforce analysis and the detailed workplace planner on screen\nWorkforce Diagnostic | A$750 one-off | The full planner report for your organisation, re-runs for 12 months as your plans, the data and the method change, and the AI cross-check\nRefresh edition | After 12 months | An updated diagnostic on the latest data and method, for past buyers (price to be set)\nConsultancy add-on | A$7,000 | Optional: pre-work and pre-conversations, a day on site, and follow-up, built on your diagnostic",
			'employer_checkout_url' => '',
			'employer_contact_url'  => '',
			'employer_contact_text' => 'Join the pilot group shaping WorkWatch Pro, or ask a question about the Workforce Diagnostic.',
			// Multi-AI cross-check of report commentary (AIWW_CrossCheck).
			'crosscheck_access'          => 'everyone', // off | admins | members | everyone.
			'crosscheck_daily_budget'    => 5,   // USD a day across everyone; a separate pot from the AI engine's budget.
			'crosscheck_runs_per_person' => 1,   // Per signed-up email address.
			'crosscheck_per_day'         => 3,   // Per visitor address a day, a backstop for made-up emails.
			'crosscheck_model_draft'     => '',  // Blank = anthropic/claude-sonnet-5.5.
			'crosscheck_model_review1'   => '',  // Blank = openai/gpt-6.2-sol.
			'crosscheck_model_review2'   => '',  // Blank = google/gemini-4-neon.
			'crosscheck_model_final'     => '',  // Blank = the drafting model.
			'crosscheck_contact_name'    => 'Chris Gribble',
			// Question helper in the guided planner (AIWW_Planner_Chat).
			'planner_chat'               => 1,
			'planner_chat_daily_budget'  => 1.0, // USD a day across everyone; a separate pot from the AI engine's budget.
			'planner_chat_per_day'       => 40,  // Questions per visitor address a day.
			// Award and market pay lookup by web search (AIWW_Planner_Assist).
			'planner_pay'                => 1,
			'planner_pay_daily_budget'   => 1.0, // USD a day across everyone, its own pot.
			'planner_pay_per_day'        => 40,  // Roles per visitor address a day.
			// Matching duties from a position description to official tasks. Off until its test passes (Quality tab).
			'planner_match'              => 0,
			// Saving plans to a WordPress user account (AIWW_Planner_Accounts).
			'planner_accounts'           => 1,
			'planner_signup'             => 1,   // Whether new people can create an account.
			'planner_chat_model'         => '',  // Blank = AIWW_Planner_Chat::DEFAULT_MODEL.
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		// Saving Settings stores every field, so an untouched plan list from v0.12 to v0.30 would keep describing the old split.
		if ( isset( $saved['employer_plans'] ) && in_array( md5( str_replace( "\r", '', trim( $saved['employer_plans'] ) ) ), self::OLD_PLANS, true ) ) {
			unset( $saved['employer_plans'] );
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all, false );
	}

	/* ---------- Secrets (OpenRouter key, GitHub token) ---------- */

	private static function crypto_key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|aiww', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function set_secret( $name, $value ) {
		if ( '' === $value || null === $value ) {
			delete_option( 'aiww_secret_' . $name );
			return;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $value, $nonce, self::crypto_key() );
		update_option( 'aiww_secret_' . $name, base64_encode( $nonce . $box ), false );
	}

	public static function get_secret( $name ) {
		$raw = get_option( 'aiww_secret_' . $name, '' );
		if ( ! $raw ) {
			return '';
		}
		$bin = base64_decode( $raw, true );
		if ( false === $bin || strlen( $bin ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::crypto_key() );
		return false === $plain ? '' : $plain;
	}

	public static function has_secret( $name ) {
		return '' !== self::get_secret( $name );
	}

	/** Site timezone (set WordPress to Australia/Brisbane). */
	public static function tz() {
		return wp_timezone();
	}
}
