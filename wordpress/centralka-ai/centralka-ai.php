<?php
/**
 * Plugin Name:       Centralka AI (Wirtualna Sekretarka)
 * Description:       Kokpit połączeń, ekstrakcja danych osobowych, reguły RODO, guardrails oraz zdalna konfiguracja wirtualnej centralki Asterisk + Gemini.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Centralka AI
 * Text Domain:       centralka-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CENTRALKA_AI_VERSION', '1.0.2' );
define( 'CENTRALKA_AI_FILE', __FILE__ );
define( 'CENTRALKA_AI_DIR', plugin_dir_path( __FILE__ ) );
define( 'CENTRALKA_AI_URL', plugin_dir_url( __FILE__ ) );

require_once CENTRALKA_AI_DIR . 'includes/class-centralka-db.php';
require_once CENTRALKA_AI_DIR . 'includes/class-centralka-settings.php';
require_once CENTRALKA_AI_DIR . 'includes/class-centralka-rest.php';
require_once CENTRALKA_AI_DIR . 'includes/class-centralka-updater.php';
require_once CENTRALKA_AI_DIR . 'includes/class-centralka-admin.php';

/**
 * Plugin activation: create DB table, default settings, and daily cleanup cron.
 */
function centralka_ai_activate() {
	Centralka_AI_DB::create_table();
	Centralka_AI_Settings::ensure_defaults();
	if ( ! wp_next_scheduled( 'centralka_ai_daily_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'centralka_ai_daily_cleanup' );
	}
}
register_activation_hook( __FILE__, 'centralka_ai_activate' );

/**
 * Plugin deactivation: clear scheduled cron hook.
 */
function centralka_ai_deactivate() {
	$timestamp = wp_next_scheduled( 'centralka_ai_daily_cleanup' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'centralka_ai_daily_cleanup' );
	}
}
register_deactivation_hook( __FILE__, 'centralka_ai_deactivate' );

/**
 * Cron handler for GDPR/RODO automatic retention cleanup.
 */
function centralka_ai_run_cleanup() {
	$options = Centralka_AI_Settings::get_options();
	$days    = isset( $options['retention_days'] ) ? (int) $options['retention_days'] : 90;
	if ( $days > 0 ) {
		Centralka_AI_DB::purge_older_than( $days );
	}
}
add_action( 'centralka_ai_daily_cleanup', 'centralka_ai_run_cleanup' );

/**
 * Bootstrap REST API and admin UI.
 */
function centralka_ai_init() {
	Centralka_AI_DB::maybe_upgrade();
	Centralka_AI_REST::register_hooks();
	Centralka_AI_Updater::register_hooks();
	if ( is_admin() ) {
		Centralka_AI_Admin::register_hooks();
	}
}
add_action( 'plugins_loaded', 'centralka_ai_init' );
