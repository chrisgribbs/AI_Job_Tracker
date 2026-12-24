<?php
/**
 * Plugin Name:       AI WorkWatch Australia
 * Description:       Lightweight tracker of documented AI-related employment events in Australia, with an editorial review queue, verified counters, official statistics and an optional OpenRouter AI engine.
 * Version:           0.57.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Chris Gribble
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-workwatch
 * Update URI:        https://github.com/chrisgribbs/AI_Job_Tracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AIWW_VERSION', '0.57.0' );
define( 'AIWW_FILE', __FILE__ );
define( 'AIWW_DIR', plugin_dir_path( __FILE__ ) );
define( 'AIWW_URL', plugin_dir_url( __FILE__ ) );
define( 'AIWW_DB_VERSION', '5' );
// Public methodology version. Change it whenever a counting rule changes,
// and add an entry to docs/METHODOLOGY.md.
define( 'AIWW_METHOD_VERSION', '2.10 (December 2026)' );

require_once AIWW_DIR . 'includes/class-aiww-settings.php';
require_once AIWW_DIR . 'includes/class-aiww-db.php';
require_once AIWW_DIR . 'includes/class-aiww-events.php';
require_once AIWW_DIR . 'includes/class-aiww-signals.php';
require_once AIWW_DIR . 'includes/class-aiww-reliability.php';
require_once AIWW_DIR . 'includes/class-aiww-feed.php';
require_once AIWW_DIR . 'includes/class-aiww-abs.php';
require_once AIWW_DIR . 'includes/class-aiww-openrouter.php';
require_once AIWW_DIR . 'includes/class-aiww-router.php';
require_once AIWW_DIR . 'includes/class-aiww-sources.php';
require_once AIWW_DIR . 'includes/class-aiww-dashboard.php';
require_once AIWW_DIR . 'includes/class-aiww-engine.php';
require_once AIWW_DIR . 'includes/class-aiww-updater.php';
require_once AIWW_DIR . 'includes/class-aiww-public.php';
require_once AIWW_DIR . 'includes/class-aiww-icons.php';
require_once AIWW_DIR . 'includes/class-aiww-app.php';
require_once AIWW_DIR . 'includes/class-aiww-seo.php';
require_once AIWW_DIR . 'includes/class-aiww-guidance.php';
require_once AIWW_DIR . 'includes/class-aiww-trends.php';
require_once AIWW_DIR . 'includes/class-aiww-panel.php';
require_once AIWW_DIR . 'includes/class-aiww-modelcheck.php';
require_once AIWW_DIR . 'includes/class-aiww-evidence.php';
require_once AIWW_DIR . 'includes/class-aiww-titles.php';
require_once AIWW_DIR . 'includes/class-aiww-employer.php';
require_once AIWW_DIR . 'includes/class-aiww-payroll.php';
require_once AIWW_DIR . 'includes/class-aiww-planner.php';
require_once AIWW_DIR . 'includes/class-aiww-planner-chat.php';
require_once AIWW_DIR . 'includes/class-aiww-planner-assist.php';
require_once AIWW_DIR . 'includes/class-aiww-planner-accounts.php';
require_once AIWW_DIR . 'includes/class-aiww-crosscheck.php';
require_once AIWW_DIR . 'includes/class-aiww-examples.php';

if ( is_admin() ) {
	require_once AIWW_DIR . 'includes/class-aiww-admin.php';
}

register_activation_hook( __FILE__, array( 'AIWW_DB', 'install' ) );
register_activation_hook( __FILE__, array( 'AIWW_Engine', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'AIWW_Engine', 'unschedule' ) );

add_action( 'plugins_loaded', static function () {
	AIWW_DB::maybe_upgrade();
	AIWW_Feed::init();
	AIWW_Engine::init();
	AIWW_Updater::init();
	AIWW_Public::init();
	AIWW_App::init();
	AIWW_SEO::init();
	AIWW_Guidance::init();
	AIWW_Panel::init();
	AIWW_Dashboard::init();
	AIWW_Planner::init();
	AIWW_Planner_Chat::init();
	AIWW_Planner_Assist::init();
	AIWW_Planner_Accounts::init();
	AIWW_CrossCheck::init();
	if ( is_admin() ) {
		AIWW_Admin::init();
	}
} );
