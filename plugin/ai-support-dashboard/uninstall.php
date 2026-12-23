<?php
/**
 * Safe Plugin Uninstall Handler (F-13 / F-01).
 * Always clears scheduled WP-Cron jobs. Drops custom tables and options ONLY when the
 * administrator explicitly opted in via `aisd_delete_data_on_uninstall = 1`.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

wp_clear_scheduled_hook('aisd_hourly_coverage_heartbeat');
wp_clear_scheduled_hook('aisd_daily_maintenance');
wp_clear_scheduled_hook('aisd_fx_sync');
foreach ([0, 1, 2] as $attempt) {
    wp_clear_scheduled_hook('aisd_fx_retry', [$attempt]);
}
update_option('aisd_fx_sync_mode', 'off', false);

// v0.7.0: a collection authorization never survives uninstall (a reinstall must be explicitly enabled again).
delete_option('aisd_collection_authorization');
delete_option('aisd_native_permissions');
delete_option('aisd_native_caps_installed');
update_option('aisd_collection_mode', 'disabled', false);
update_option('aisd_live_enabled', 0, false);

$delete_all = (bool)get_option('aisd_delete_data_on_uninstall', false);
if (!$delete_all) {
    return;
}

global $wpdb;
$suffixes = [
    'aisd_lab_turns',
    'aisd_api_calls',
    'aisd_model_rates',
    'aisd_fx_rates',
    'aisd_coverage_daily',
    'aisd_audit_log',
];
foreach ($suffixes as $suffix) {
    $tbl = $wpdb->prefix . $suffix;
    if (preg_match('/^[a-zA-Z0-9_]+$/', $tbl)) {
        $wpdb->query("DROP TABLE IF EXISTS `{$tbl}`");
    }
}

$options = [
    'aisd_live_schema',
    'aisd_080_legacy_price_ids',
    'aisd_fx_sync_mode',
    'aisd_fx_sync_status',
    'aisd_fx_last_success',
    'aisd_live_enabled',
    'aisd_collection_mode',
    'aisd_content_collection_mode',
    'aisd_redact_ipv4',
    'aisd_text_retention_days',
    'aisd_metadata_retention_days',
    'aisd_max_turns_per_hour',
    'aisd_session_timeout_minutes',
    'aisd_weekly_sample_size',
    'aisd_delete_data_on_uninstall',
    'aisd_network_config',
    'aisd_topic_rules',
    'aisd_hmac_secret',
    'aisd_collection_authorization',
    'aisd_report_cache_ver',
    'aisd_model_rates',
    'aisd_price_sync',
];
foreach ($options as $opt) {
    delete_option($opt);
}
// Pinecone usage counters (aisd_pc_*).
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'aisd\\_pc\\_%'");

$admin = get_role('administrator');
if ($admin) {
    foreach (['aisd_view_overview', 'aisd_review_quality', 'aisd_manage_settings', 'aisd_view_accounts', 'aisd_view_conversations'] as $cap) {
        $admin->remove_cap($cap);
    }
}
