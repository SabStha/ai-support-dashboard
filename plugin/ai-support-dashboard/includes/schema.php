<?php
if (!defined('ABSPATH')) {
    exit;
}

define('AISD_SCHEMA_VERSION', '8');

/**
 * Centralized table allowlist — prevents dynamic/unvalidated table-name interpolation.
 */
function aisd_allowed_table($key) {
    global $wpdb;
    $suffixes = [
        'turns'    => 'aisd_lab_turns',
        'calls'    => 'aisd_api_calls',
        'rates'    => 'aisd_model_rates',
        'fx'       => 'aisd_fx_rates',
        'coverage' => 'aisd_coverage_daily',
        'audit'    => 'aisd_audit_log',
    ];
    if (!isset($suffixes[$key])) {
        return '';
    }
    $tbl = $wpdb->prefix . $suffixes[$key];
    return preg_match('/^[a-zA-Z0-9_]+$/', $tbl) ? $tbl : '';
}

function aisd_live_table() {
    return aisd_allowed_table('turns');
}

function aisd_api_calls_table() {
    return aisd_allowed_table('calls');
}

function aisd_model_rates_table() {
    return aisd_allowed_table('rates');
}

function aisd_fx_rates_table() {
    return aisd_allowed_table('fx');
}

function aisd_coverage_table() {
    return aisd_allowed_table('coverage');
}

function aisd_audit_log_table() {
    return aisd_allowed_table('audit');
}

/**
 * Granular capability constants (F-08 least-privilege RBAC).
 */
function aisd_custom_capabilities() {
    return [
        'aisd_view_overview',
        'aisd_review_quality',
        'aisd_manage_settings',
    ];
}

// Grant sensitive capabilities only once. A later role-policy change must survive admin_init.
function aisd_install_native_capabilities() {
    if (get_option('aisd_native_caps_installed') === '1') return;
    $admin = get_role('administrator');
    if (!$admin) return;
    foreach (['aisd_view_accounts','aisd_view_conversations'] as $cap) {
        if (!$admin->has_cap($cap)) $admin->add_cap($cap);
    }
    update_option('aisd_native_caps_installed','1',false);
    // On an in-place upgrade the current WP_User was resolved before the role changed.
    wp_get_current_user()->get_role_caps();
}
add_action('init', static function () {
    if (is_admin() && current_user_can('manage_options')) aisd_install_native_capabilities();
}, 5);

function aisd_ensure_admin_capabilities() {
    $admin = get_role('administrator');
    if (!$admin) {
        return;
    }
    foreach (aisd_custom_capabilities() as $cap) {
        if (!$admin->has_cap($cap)) {
            $admin->add_cap($cap);
        }
    }
}

function aisd_user_can($cap) {
    if (!function_exists('current_user_can')) {
        return false;
    }
    if (current_user_can($cap)) {
        return true;
    }
    // Backward-safe fallback for WordPress Administrators before capability grant completes.
    return current_user_can('manage_options');
}

/**
 * Strict calendar date validator (F-06): rejects impossible dates like 2026-99-99 or 2026-02-31.
 */
function aisd_is_valid_ymd($str) {
    if (!is_string($str) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m)) {
        return false;
    }
    $y = (int)$m[1];
    $mo = (int)$m[2];
    $d = (int)$m[3];
    if ($y < 2020 || $y > 2100) {
        return false;
    }
    return checkdate($mo, $d, $y);
}

/**
 * Observable fail-open error logger (F-12): rate-limited per context key, never logs prompts or secrets.
 */
function aisd_log_internal_error($context, $throwable) {
    try {
        $ctx = sanitize_key((string)$context) ?: 'general';
        $tkey = 'aisd_err_rl_' . $ctx;
        if (function_exists('get_transient') && get_transient($tkey)) {
            return;
        }
        if (function_exists('set_transient')) {
            set_transient($tkey, 1, 300);
        }
        $msg = is_object($throwable) && method_exists($throwable, 'getMessage')
            ? substr((string)$throwable->getMessage(), 0, 180)
            : 'unknown_error';
        // Scrub any key-like substrings defensively before logging.
        $msg = preg_replace('/sk-[A-Za-z0-9_-]{10,}/', '[REDACTED]', $msg);
        error_log('[AISD v' . AISD_PLUGIN_VERSION . '][' . $ctx . '] ' . $msg);
    } catch (Throwable $ignore) {
        // Must never break request execution.
    }
}

function aisd_live_install() {
    global $wpdb;
    $collate = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $turns_table = aisd_live_table();
    $calls_table = aisd_api_calls_table();
    $rates_table = aisd_model_rates_table();
    $fx_table    = aisd_fx_rates_table();
    $cov_table   = aisd_coverage_table();
    $audit_table = aisd_audit_log_table();

    // Non-destructive schema upgrade. Existing API calls retain null price metadata.
    dbDelta("CREATE TABLE {$turns_table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        created_utc datetime NOT NULL,
        bot varchar(191) NOT NULL DEFAULT '',
        conversation varchar(64) NOT NULL DEFAULT '',
        model varchar(191) NOT NULL DEFAULT '',
        question text NOT NULL,
        answer text NOT NULL,
        in_tokens bigint unsigned DEFAULT NULL,
        out_tokens bigint unsigned DEFAULT NULL,
        network_group varchar(16) NOT NULL DEFAULT 'unknown',
        review_status varchar(24) NOT NULL DEFAULT 'unreviewed',
        review_issue varchar(32) NOT NULL DEFAULT '',
        review_note text DEFAULT NULL,
        request_id varchar(64) DEFAULT NULL,
        data_env varchar(16) NOT NULL DEFAULT 'live',
        scope varchar(32) NOT NULL DEFAULT 'chatbot',
        status varchar(20) NOT NULL DEFAULT 'completed',
        error_class varchar(32) NOT NULL DEFAULT '',
        cost_failure_state varchar(24) NOT NULL DEFAULT '',
        is_timeout tinyint(1) NOT NULL DEFAULT 0,
        is_takeover tinyint(1) NOT NULL DEFAULT 0,
        is_truncated tinyint(1) NOT NULL DEFAULT 0,
        is_streaming tinyint(1) DEFAULT NULL,
        is_retry_candidate tinyint(1) NOT NULL DEFAULT 0,
        returned_model varchar(191) NOT NULL DEFAULT '',
        cached_tokens bigint unsigned DEFAULT NULL,
        usage_accuracy varchar(16) NOT NULL DEFAULT '',
        server_latency_ms int unsigned DEFAULT NULL,
        server_ttft_ms int unsigned DEFAULT NULL,
        wp_role_class varchar(20) NOT NULL DEFAULT 'unknown',
        traffic_bucket varchar(20) NOT NULL DEFAULT 'unknown',
        analytics_session_id varchar(96) NOT NULL DEFAULT '',
        review_queue varchar(20) NOT NULL DEFAULT 'none',
        sample_week_key varchar(16) NOT NULL DEFAULT '',
        review_severity varchar(16) NOT NULL DEFAULT '',
        is_fallback_candidate tinyint(1) NOT NULL DEFAULT 0,
        is_repeat_candidate tinyint(1) NOT NULL DEFAULT 0,
        api_call_count smallint unsigned NOT NULL DEFAULT 0,
        topic_label varchar(64) NOT NULL DEFAULT '',
        question_hash varchar(64) NOT NULL DEFAULT '',
        text_redacted_utc datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY request_id (request_id),
        KEY created_utc (created_utc),
        KEY data_env_created (data_env, created_utc),
        KEY data_env_scope_created (data_env, scope, created_utc),
        KEY bot_conv_created (data_env, bot(64), conversation, created_utc),
        KEY session_idx (data_env, analytics_session_id),
        KEY queue_idx (data_env, review_queue, review_status)
    ) {$collate};");

    dbDelta("CREATE TABLE {$calls_table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        created_utc datetime NOT NULL,
        data_env varchar(16) NOT NULL DEFAULT 'live',
        request_id varchar(64) DEFAULT NULL,
        turn_id bigint unsigned DEFAULT NULL,
        scope varchar(32) NOT NULL DEFAULT '',
        query_class varchar(64) NOT NULL DEFAULT '',
        call_type varchar(24) NOT NULL DEFAULT 'chat_completion',
        requested_model varchar(191) NOT NULL DEFAULT '',
        returned_model varchar(191) NOT NULL DEFAULT '',
        in_tokens bigint unsigned DEFAULT NULL,
        cached_tokens bigint unsigned NOT NULL DEFAULT 0,
        out_tokens bigint unsigned DEFAULT NULL,
        usage_accuracy varchar(16) NOT NULL DEFAULT '',
        estimated_cost_usd decimal(24,12) DEFAULT NULL,
        cost_source varchar(40) DEFAULT NULL,
        cost_provenance varchar(191) DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY data_env_created (data_env, created_utc),
        KEY request_id (request_id),
        KEY turn_id (turn_id)
    ) {$collate};");

    dbDelta("CREATE TABLE {$rates_table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        data_env varchar(16) NOT NULL DEFAULT 'live',
        model_prefix varchar(191) NOT NULL,
        effective_from date NOT NULL,
        in_per_1m decimal(10,4) NOT NULL,
        cached_in_per_1m decimal(10,4) NOT NULL,
        out_per_1m decimal(10,4) NOT NULL,
        notes varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        UNIQUE KEY env_model_effective (data_env, model_prefix(120), effective_from)
    ) {$collate};");

    dbDelta("CREATE TABLE {$fx_table} (
        rate_date_jst date NOT NULL,
        data_env varchar(16) NOT NULL DEFAULT 'live',
        usd_jpy decimal(10,4) NOT NULL,
        published_date date NOT NULL,
        is_carried_forward tinyint(1) NOT NULL DEFAULT 0,
        source varchar(64) NOT NULL DEFAULT 'manual',
        updated_utc datetime NOT NULL,
        PRIMARY KEY  (rate_date_jst, data_env)
    ) {$collate};");

    dbDelta("CREATE TABLE {$cov_table} (
        date_jst date NOT NULL,
        data_env varchar(16) NOT NULL DEFAULT 'live',
        status varchar(16) NOT NULL DEFAULT 'no_data',
        heartbeat_hours tinyint unsigned NOT NULL DEFAULT 0,
        last_heartbeat_hour_jst varchar(16) NOT NULL DEFAULT '',
        collection_enabled tinyint(1) NOT NULL DEFAULT 0,
        updated_utc datetime NOT NULL,
        PRIMARY KEY  (date_jst, data_env)
    ) {$collate};");

    dbDelta("CREATE TABLE {$audit_table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        created_utc datetime NOT NULL,
        actor_user_id bigint unsigned NOT NULL DEFAULT 0,
        action varchar(64) NOT NULL DEFAULT '',
        target_type varchar(32) NOT NULL DEFAULT '',
        target_id varchar(64) NOT NULL DEFAULT '',
        summary varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        KEY created_utc (created_utc),
        KEY action_created (action, created_utc)
    ) {$collate};");

    $ok_turns = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($turns_table))) === $turns_table)
        && ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$turns_table}` LIKE %s", 'topic_label')) === 'topic_label')
        && ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$turns_table}` LIKE %s", 'question_hash')) === 'question_hash')
        && ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$turns_table}` LIKE %s", 'request_id')) === 'request_id')
        && ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$turns_table}` LIKE %s", $wpdb->esc_like('cost_failure_state'))) === 'cost_failure_state');
    $ok_calls = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($calls_table))) === $calls_table);
    foreach (['estimated_cost_usd', 'cost_source', 'cost_provenance'] as $column) {
        $ok_calls = $ok_calls && $wpdb->get_var(
            $wpdb->prepare("SHOW COLUMNS FROM `{$calls_table}` LIKE %s", $wpdb->esc_like($column))
        ) === $column;
    }
    $ok_rates = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($rates_table))) === $rates_table);
    $ok_fx    = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($fx_table))) === $fx_table);
    $ok_cov   = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cov_table))) === $cov_table)
        && ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$cov_table}` LIKE %s", 'last_heartbeat_hour_jst')) === 'last_heartbeat_hour_jst');
    $ok_audit = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($audit_table))) === $audit_table);

    if ($ok_turns && $ok_calls && $ok_rates && $ok_fx && $ok_cov && $ok_audit) {
        // Mark pre-existing v0.4 rows (request_id IS NULL) as legacy without altering historical data.
        $wpdb->query($wpdb->prepare(
            "UPDATE `{$turns_table}` SET review_queue = %s WHERE request_id IS NULL AND review_queue = %s",
            'legacy',
            'none'
        ));

        // v0.7.0: no DB-stored HMAC secret is generated; an external AISD_HMAC_SECRET (wp-config.php) is required.

        // Preserve v0.4/v0.5 collection state without enabling unapproved collection.
        if (get_option('aisd_collection_mode', '') === '') {
            $was_enabled = (bool)get_option('aisd_live_enabled', false);
            add_option('aisd_collection_mode', $was_enabled ? 'admin_only' : 'disabled', '', false);
        }

        // Privacy by design (F-01): default strictly to metadata_only until explicitly authorized.
        if (get_option('aisd_content_collection_mode', '') === '') {
            add_option('aisd_content_collection_mode', 'metadata_only', '', false);
        }
        if (get_option('aisd_redact_ipv4', '') === '') {
            add_option('aisd_redact_ipv4', 1, '', false);
        }
        if (get_option('aisd_text_retention_days', '') === '') {
            add_option('aisd_text_retention_days', 30, '', false);
        }
        if (get_option('aisd_metadata_retention_days', '') === '') {
            add_option('aisd_metadata_retention_days', 365, '', false);
        }
        if (get_option('aisd_max_turns_per_hour', '') === '') {
            add_option('aisd_max_turns_per_hour', 5000, '', false);
        }
        if (get_option('aisd_session_timeout_minutes', '') === '') {
            add_option('aisd_session_timeout_minutes', 30, '', false);
        }
        if (get_option('aisd_weekly_sample_size', '') === '') {
            add_option('aisd_weekly_sample_size', 30, '', false);
        }
        if (get_option('aisd_delete_data_on_uninstall', '') === '') {
            add_option('aisd_delete_data_on_uninstall', 0, '', false);
        }

        $rate_count = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM `{$rates_table}` WHERE data_env = %s",
            'live'
        ));
        if ($rate_count === 0 && function_exists('aisd_sync_ai_engine_prices')) {
            aisd_sync_ai_engine_prices(); // prices come from AI Engine, not from this plugin
        }

        aisd_ensure_admin_capabilities();
        aisd_install_native_capabilities();

        if (!wp_next_scheduled('aisd_hourly_coverage_heartbeat')) {
            wp_schedule_event(time() + 60, 'hourly', 'aisd_hourly_coverage_heartbeat');
        }
        if (!wp_next_scheduled('aisd_daily_maintenance')) {
            wp_schedule_event(time() + 300, 'daily', 'aisd_daily_maintenance');
        }

        update_option('aisd_live_schema', AISD_SCHEMA_VERSION, false);
    }
}

function aisd_initialize_pricing_baseline() {
    global $wpdb;
    if (get_option('aisd_080_legacy_price_ids', null) !== null || get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
        return;
    }
    $calls = $wpdb->get_var('SELECT COALESCE(MAX(id), 0) FROM `' . aisd_api_calls_table() . '`');
    $turns = $wpdb->get_var('SELECT COALESCE(MAX(id), 0) FROM `' . aisd_live_table() . '`');
    if ($calls !== null && $turns !== null) {
        add_option('aisd_080_legacy_price_ids', ['calls' => (int)$calls, 'turns' => (int)$turns], '', false);
    }
}

function aisd_on_deactivate() {
    delete_option("aisd_native_permissions");
    wp_clear_scheduled_hook('aisd_fx_sync');
    foreach ([0, 1, 2] as $attempt) {
        wp_clear_scheduled_hook('aisd_fx_retry', [$attempt]);
    }
    wp_clear_scheduled_hook('aisd_hourly_coverage_heartbeat');
    wp_clear_scheduled_hook('aisd_daily_maintenance');
    // Reactivation never resumes collection by itself; an administrator must enable it explicitly again.
    if (function_exists('aisd_revoke_collection_authorization')) {
        aisd_revoke_collection_authorization('plugin_deactivated');
    }
}

add_action('admin_init', function () {
    if (current_user_can('manage_options')) {
        aisd_ensure_admin_capabilities();
        aisd_install_native_capabilities();
        if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
            aisd_live_install();
        }
        aisd_initialize_pricing_baseline();
    }
});

/**
 * Collection kill switch & collection mode resolver (F-03).
 * AISD_COLLECTION_KILL_SWITCH === true in wp-config.php unconditionally halts ALL collection.
 */
function aisd_is_kill_switch_active() {
    return defined('AISD_COLLECTION_KILL_SWITCH') && AISD_COLLECTION_KILL_SWITCH === true;
}

function aisd_get_collection_mode() {
    if (aisd_is_kill_switch_active()) {
        return 'disabled';
    }
    // v0.7.0: a mandatory security condition is unmet -> off, and any authorization is revoked so that fixing
    // the configuration never re-activates collection without a new explicit administrator action.
    if (!function_exists('aisd_collection_blockers') || !function_exists('aisd_collection_authorization')) {
        return 'disabled';   // fail closed if called before the security module is loaded
    }
    $blockers = aisd_collection_blockers();
    if ($blockers) {
        if (get_option('aisd_collection_authorization', null) !== null || get_option('aisd_collection_mode', 'disabled') !== 'disabled') {
            aisd_revoke_collection_authorization('blockers=' . implode(',', array_keys($blockers)));
        }
        return 'disabled';
    }
    // v0.7.0: only an explicit authorization record enables collection (the legacy aisd_live_enabled flag and a
    // bare aisd_collection_mode value no longer do). The configured mode may narrow, never widen, the authorized mode.
    $auth = aisd_collection_authorization();
    if ($auth === null) {
        return 'disabled';
    }
    $mode = get_option('aisd_collection_mode', '');
    if ($mode === $auth['mode'] || ($mode === 'admin_only' && $auth['mode'] === 'all_users')) {
        return $mode;
    }
    return 'disabled';
}

function aisd_get_content_collection_mode() {
    return 'metadata_only';
}

/**
 * Hourly WP-Cron heartbeat ONLY (F-02):
 * - Idempotent per JST hour (last_heartbeat_hour_jst prevents duplicate ticks from inflating heartbeat_hours).
 * - Chatbot traffic NEVER calls this function and NEVER increments heartbeat_hours.
 */
function aisd_record_coverage_heartbeat($date_jst = null, $enabled_override = null, $hour_key_override = null) {
    global $wpdb;
    if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
        return;
    }
    $tz = new DateTimeZone('Asia/Tokyo');
    $now_jst = new DateTimeImmutable('now', $tz);
    $today_jst = $now_jst->format('Y-m-d');
    $target_date = ($date_jst !== null && aisd_is_valid_ymd($date_jst)) ? $date_jst : $today_jst;
    $hour_key = (is_string($hour_key_override) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}$/', $hour_key_override))
        ? $hour_key_override
        : $now_jst->format('Y-m-d H');

    $mode = aisd_get_collection_mode();
    $is_enabled = ($enabled_override !== null) ? (bool)$enabled_override : ($mode !== 'disabled');

    $table = aisd_coverage_table();
    $existing = $wpdb->get_row(
        $wpdb->prepare("SELECT * FROM `{$table}` WHERE date_jst = %s AND data_env = %s", $target_date, 'live'),
        ARRAY_A
    );

    // Finalize yesterday if still marked in_progress.
    if ($target_date === $today_jst) {
        $yesterday = $now_jst->modify('-1 day')->format('Y-m-d');
        $yrow = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM `{$table}` WHERE date_jst = %s AND data_env = %s", $yesterday, 'live'),
            ARRAY_A
        );
        if ($yrow && $yrow['status'] === 'in_progress') {
            $new_status = ((int)$yrow['heartbeat_hours'] >= 20 && (int)$yrow['collection_enabled'] === 1) ? 'complete' : 'partial';
            $wpdb->update(
                $table,
                ['status' => $new_status, 'updated_utc' => gmdate('Y-m-d H:i:s')],
                ['date_jst' => $yesterday, 'data_env' => 'live'],
                ['%s', '%s'],
                ['%s', '%s']
            );
        }
    }

    // Hourly idempotency: do not increment more than once for the same JST hour.
    $already_ticked_hour = ($existing && (string)$existing['last_heartbeat_hour_jst'] === $hour_key);
    $prev_hours = $existing ? (int)$existing['heartbeat_hours'] : 0;
    if ($already_ticked_hour) {
        $hours = $prev_hours;
    } else {
        $hours = min(24, $prev_hours + ($is_enabled ? 1 : 0));
    }

    if ($target_date === $today_jst) {
        $status = $is_enabled ? 'in_progress' : ($existing ? $existing['status'] : 'no_data');
    } else {
        $status = $is_enabled ? ($hours >= 20 ? 'complete' : 'partial') : 'no_data';
    }

    $wpdb->replace(
        $table,
        [
            'date_jst'                => $target_date,
            'data_env'                => 'live',
            'status'                  => $status,
            'heartbeat_hours'         => $hours,
            'last_heartbeat_hour_jst' => $is_enabled ? $hour_key : ($existing ? (string)$existing['last_heartbeat_hour_jst'] : ''),
            'collection_enabled'      => $is_enabled ? 1 : 0,
            'updated_utc'             => gmdate('Y-m-d H:i:s'),
        ],
        ['%s', '%s', '%s', '%d', '%s', '%d', '%s']
    );
}

/**
 * Lightweight, throttled live-activity marker (F-02):
 * Records at most an `in_progress` placeholder with heartbeat_hours = 0 if no coverage row exists yet.
 * NEVER increments heartbeat_hours and NEVER promotes a day to `complete`.
 */
function aisd_touch_coverage_activity($date_jst) {
    global $wpdb;
    if (!aisd_is_valid_ymd($date_jst)) {
        return;
    }
    $tkey = 'aisd_cov_touch_' . $date_jst;
    if (function_exists('get_transient') && get_transient($tkey)) {
        return;
    }
    $table = aisd_coverage_table();
    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO `{$table}` (date_jst, data_env, status, heartbeat_hours, last_heartbeat_hour_jst, collection_enabled, updated_utc)
         VALUES (%s, %s, %s, 0, '', 1, %s)",
        $date_jst,
        'live',
        'in_progress',
        gmdate('Y-m-d H:i:s')
    ));
    if (function_exists('set_transient')) {
        set_transient($tkey, 1, 600);
    }
}

add_action('aisd_hourly_coverage_heartbeat', function () {
    aisd_record_coverage_heartbeat(null);
});
