<?php
/**
 * Database schema. Seven small custom tables; everything else is in wp_options.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIWW_DB {

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'aiww_' . $name;
	}

	public static function maybe_upgrade() {
		if ( get_option( 'aiww_db_version' ) !== AIWW_DB_VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$events = self::t( 'events' );
		$revs   = self::t( 'event_revisions' );
		$items  = self::t( 'items' );
		$obs    = self::t( 'observations' );
		$ailog  = self::t( 'ai_log' );

		// Employment events. Unknown numbers stay NULL, never estimated.
		dbDelta( "CREATE TABLE $events (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_key varchar(191) NOT NULL,
			title varchar(255) NOT NULL DEFAULT '',
			organisation varchar(191) NOT NULL DEFAULT '',
			summary text NULL,
			category varchar(40) NOT NULL DEFAULT 'adoption_unquantified',
			announcement_date date NULL,
			effective_date date NULL,
			discovered_date date NULL,
			au_jobs_min int(11) NULL,
			au_jobs_max int(11) NULL,
			global_jobs int(11) NULL,
			number_precision varchar(12) NOT NULL DEFAULT 'unknown',
			ai_role varchar(16) NOT NULL DEFAULT 'unconfirmed',
			attribution varchar(24) NOT NULL DEFAULT 'unconfirmed',
			other_reasons varchar(500) NOT NULL DEFAULT '',
			change_status varchar(12) NOT NULL DEFAULT 'planned',
			scope varchar(40) NOT NULL DEFAULT '',
			industry varchar(120) NOT NULL DEFAULT '',
			occupations text NULL,
			source_url text NULL,
			source_name varchar(191) NOT NULL DEFAULT '',
			source_reliability varchar(16) NOT NULL DEFAULT 'secondary',
			source_domain varchar(191) NOT NULL DEFAULT '',
			evidence text NULL,
			org_key varchar(191) NOT NULL DEFAULT '',
			followup_due date NULL,
			followup_outcome varchar(16) NOT NULL DEFAULT '',
			needs_second tinyint(1) NOT NULL DEFAULT 0,
			coder2_category varchar(40) NULL,
			coder2_attribution varchar(24) NULL,
			coder2_au_jobs_min int(11) NULL,
			coder2_by varchar(60) NOT NULL DEFAULT '',
			coder2_at datetime NULL,
			review_status varchar(12) NOT NULL DEFAULT 'pending',
			merged_into bigint(20) unsigned NULL,
			origin varchar(12) NOT NULL DEFAULT 'manual',
			ai_model varchar(120) NOT NULL DEFAULT '',
			ai_original longtext NULL,
			content_hash char(40) NOT NULL DEFAULT '',
			feed_hash char(40) NOT NULL DEFAULT '',
			review_note text NULL,
			reviewed_by bigint(20) unsigned NULL,
			reviewed_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_key (event_key),
			KEY review_status (review_status),
			KEY category (category),
			KEY announcement_date (announcement_date),
			KEY org_key (org_key),
			KEY needs_second (needs_second)
		) $c;" );

		// Every change to an event keeps the previous version here.
		dbDelta( "CREATE TABLE $revs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			snapshot longtext NOT NULL,
			reason varchar(255) NOT NULL DEFAULT '',
			changed_by varchar(60) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id)
		) $c;" );

		// Discovered articles (RSS / GDELT). Hash prevents re-processing.
		dbDelta( "CREATE TABLE $items (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hash char(40) NOT NULL,
			url text NOT NULL,
			title varchar(255) NOT NULL DEFAULT '',
			body text NULL,
			source varchar(191) NOT NULL DEFAULT '',
			published datetime NULL,
			status varchar(16) NOT NULL DEFAULT 'queued',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			reliability varchar(16) NOT NULL DEFAULT 'secondary',
			event_id bigint(20) unsigned NULL,
			note varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash),
			KEY status (status)
		) $c;" );

		// Official statistics (ABS etc.), with provenance.
		dbDelta( "CREATE TABLE $obs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(40) NOT NULL,
			dataflow varchar(120) NOT NULL,
			series_key varchar(191) NOT NULL,
			label varchar(191) NOT NULL DEFAULT '',
			period varchar(20) NOT NULL,
			value double NULL,
			unit varchar(60) NOT NULL DEFAULT '',
			source_url text NULL,
			imported_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY series_period (source,dataflow,series_key,period),
			KEY label (label)
		) $c;" );

		// Every AI request with tokens and cost.
		dbDelta( "CREATE TABLE $ailog (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			model varchar(120) NOT NULL DEFAULT '',
			purpose varchar(40) NOT NULL DEFAULT '',
			prompt_version varchar(20) NOT NULL DEFAULT '',
			input_tokens int(11) NOT NULL DEFAULT 0,
			output_tokens int(11) NOT NULL DEFAULT 0,
			cost_usd decimal(12,6) NOT NULL DEFAULT 0,
			ok tinyint(1) NOT NULL DEFAULT 1,
			error varchar(255) NOT NULL DEFAULT '',
			item_id bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) $c;" );

		// One row per day: the public counter exactly as it stood, so any
		// figure the site has shown can be reproduced later.
		$snaps = self::t( 'snapshots' );
		dbDelta( "CREATE TABLE $snaps (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			snap_date date NOT NULL,
			method_version varchar(40) NOT NULL DEFAULT '',
			stats longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY snap_date (snap_date)
		) $c;" );

		// Workforce plans people chose to save to their account. "rev" goes up
		// with each save, so an older copy cannot replace a newer one.
		$plans = self::t( 'plans' );
		dbDelta( "CREATE TABLE $plans (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			name varchar(191) NOT NULL DEFAULT '',
			roles int(11) NOT NULL DEFAULT 0,
			rev int(11) NOT NULL DEFAULT 1,
			data longtext NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) $c;" );
		AIWW_Planner_Accounts::add_role();

		self::backfill();
		if ( version_compare( (string) get_option( 'aiww_db_version', '0' ), '3', '<' ) ) {
			// Before v3 a failed article was never retried; give it the two
			// remaining tries under the new three-attempt limit.
			$wpdb->query( 'UPDATE ' . self::t( 'items' ) . " SET status = 'retry', attempts = 1 WHERE status = 'error'" );
		}
		update_option( 'aiww_db_version', AIWW_DB_VERSION );
	}

	/** Fill derived columns added in schema 2 for rows created before it. */
	private static function backfill() {
		global $wpdb;
		$t    = self::t( 'events' );
		$rows = $wpdb->get_results( "SELECT id, organisation, source_url FROM $t WHERE org_key = '' OR source_domain = ''", ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$wpdb->update( $t, array(
				'org_key'       => AIWW_Events::org_key( (string) $r['organisation'] ),
				'source_domain' => AIWW_Events::domain( (string) $r['source_url'] ),
			), array( 'id' => $r['id'] ) );
		}
	}
}
