<?php
if (!defined('ABSPATH')) {
    exit;
}

function aisd_lab_text($v, $max = 8000) {
    if (!is_string($v)) {
        return '';
    }
    $v = wp_check_invalid_utf8($v, true);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : wp_check_invalid_utf8(substr($v, 0, $max), true);
}

function aisd_lab_tokens($reply, $method) {
    try {
        if (!is_object($reply) || !is_callable([$reply, $method])) {
            return null;
        }
        $v = $reply->$method();
        return is_numeric($v) && $v >= 0 ? (int)$v : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Targeted Privacy Redaction / Deletion Control for APPI & GDPR Erasure (F-01 / F-08 / F-11).
 */
add_action('admin_post_aisd_turn_erasure', function () {
    if (!aisd_user_can('aisd_manage_settings')) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $id = isset($_POST['turn_id']) && is_scalar($_POST['turn_id']) ? absint($_POST['turn_id']) : 0;
    check_admin_referer('aisd_erasure_' . $id);
    if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION || !$id) {
        wp_die('Invalid request.');
    }
    $op = isset($_POST['erasure_op']) && is_string($_POST['erasure_op']) ? sanitize_key(wp_unslash($_POST['erasure_op'])) : '';
    if (!in_array($op, ['redact_text', 'delete_turn'], true)) {
        wp_die('Invalid erasure operation.');
    }

    $result = aisd_erase_live_turn($id, $op);
    if (is_wp_error($result)) {
        $status = $result->get_error_code() === 'aisd_turn_missing' ? 404 : 500;
        wp_die(esc_html($result->get_error_message()), '', ['response' => $status]);
    }
    wp_safe_redirect(admin_url('admin.php?page=aisd-config&erased=1'));
    exit;
});

function aisd_erase_live_turn($id, $operation) {
    global $wpdb;
    if (!aisd_user_can('aisd_manage_settings') || (int)$id <= 0
        || get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION
        || !in_array($operation, ['redact_text', 'delete_turn'], true)) {
        return new WP_Error('aisd_turn_denied', '操作を実行できません。');
    }
    $id = (int)$id;
    $turns = aisd_live_table();
    $calls = aisd_api_calls_table();
    $failure = static function () use ($wpdb) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('aisd_turn_write_failed', '消去処理を完了できませんでした。');
    };
    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('aisd_turn_write_failed', '消去処理を開始できませんでした。');
    }
    $exists = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM `{$turns}` WHERE id = %d AND data_env = %s FOR UPDATE", $id, 'live'
    ));
    if (!empty($wpdb->last_error)) {
        return $failure();
    }
    if ((int)$exists !== $id) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('aisd_turn_missing', '対象の記録が見つかりません。');
    }
    $where = ['id' => $id, 'data_env' => 'live'];
    if ($operation === 'redact_text') {
        $saved = $wpdb->update($turns,
            ['question' => '', 'answer' => '', 'review_note' => '', 'text_redacted_utc' => gmdate('Y-m-d H:i:s')],
            $where, ['%s', '%s', '%s', '%s'], ['%d', '%s']) !== false;
    } else {
        $saved = $wpdb->delete($calls, ['turn_id' => $id, 'data_env' => 'live'], ['%d', '%s']) !== false
            && $wpdb->delete($turns, $where, ['%d', '%s']) === 1;
    }
    if (!$saved || $wpdb->query('COMMIT') === false) {
        return $failure();
    }
    aisd_audit_log($operation === 'redact_text' ? 'turn_text_redacted' : 'turn_deleted', 'turn', (string)$id,
        $operation === 'redact_text' ? 'Manual text redaction preserving aggregates' : 'Manual deletion of turn and linked calls');
    aisd_invalidate_report_cache();
    return true;
}
