<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Administrative Audit Log (F-11).
 * Records security-relevant configuration and data-lifecycle actions WITHOUT sensitive data
 * (never stores prompts, answers, secrets, API keys, or raw IP addresses).
 */
function aisd_audit_log($action, $target_type = '', $target_id = '', $summary = '') {
    global $wpdb;
    try {
        if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
            return;
        }
        $tbl = aisd_audit_log_table();
        if ($tbl === '') {
            return;
        }
        $actor = function_exists('get_current_user_id') ? (int)get_current_user_id() : 0;
        return $wpdb->insert(
            $tbl,
            [
                'created_utc'   => gmdate('Y-m-d H:i:s'),
                'actor_user_id' => $actor,
                'action'        => sanitize_key((string)$action) ?: 'unknown',
                'target_type'   => sanitize_key((string)$target_type),
                'target_id'     => substr(preg_replace('/[^a-zA-Z0-9_.:-]/', '', (string)$target_id), 0, 64),
                'summary'       => substr(wp_strip_all_tags((string)$summary), 0, 255),
            ],
            ['%s', '%d', '%s', '%s', '%s', '%s']
        );
    } catch (Throwable $e) {
        aisd_log_internal_error('audit_log', $e);
    }
}

function aisd_get_recent_audit_logs($limit = 25) {
    global $wpdb;
    if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
        return [];
    }
    $tbl = aisd_audit_log_table();
    $lim = max(1, min(100, (int)$limit));
    return $wpdb->get_results(
        $wpdb->prepare("SELECT id, created_utc, actor_user_id, action, target_type, target_id, summary FROM `{$tbl}` ORDER BY id DESC LIMIT %d", $lim),
        ARRAY_A
    ) ?: [];
}
