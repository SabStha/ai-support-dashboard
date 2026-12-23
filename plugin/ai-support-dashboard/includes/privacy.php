<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Privacy-by-Design Sensitive Data Redaction & Bounded Retention (F-01).
 *
 * IMPORTANT SECURITY LIMITATION (explicitly documented):
 * Pattern-based redaction reduces accidental exposure of common credentials and PII,
 * but CANNOT guarantee removal of every secret, proprietary configuration snippet,
 * custom license format, or sensitive business description. For maximum confidentiality,
 * retain `aisd_content_collection_mode = 'metadata_only'` (the default).
 */

function aisd_luhn_check($digits) {
    $digits = preg_replace('/\D/', '', (string)$digits);
    $len = strlen($digits);
    if ($len < 13 || $len > 19) {
        return false;
    }
    $sum = 0;
    $alt = false;
    for ($i = $len - 1; $i >= 0; $i--) {
        $n = (int)$digits[$i];
        if ($alt) {
            $n *= 2;
            if ($n > 9) {
                $n -= 9;
            }
        }
        $sum += $n;
        $alt = !$alt;
    }
    return ($sum % 10) === 0;
}

/**
 * Deterministic pre-storage scrubber for sanitized_text mode.
 */
function aisd_redact_sensitive_text($text, $redact_ipv4 = null) {
    $s = (string)$text;
    if ($s === '') {
        return '';
    }
    $do_ipv4 = ($redact_ipv4 !== null) ? (bool)$redact_ipv4 : (bool)get_option('aisd_redact_ipv4', 1);

    // 1. PEM private keys / certificates
    $s = preg_replace(
        '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/i',
        '[REDACTED_PRIVATE_KEY]',
        $s
    );

    // 2. Bearer / Authorization tokens & JWTs
    $s = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]{16,}=*/i', 'Bearer [REDACTED_TOKEN]', $s);
    $s = preg_replace('/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', '[REDACTED_JWT]', $s);

    // 3. Common provider API keys & secrets (OpenAI, AWS, GitHub, Slack, Google, Stripe)
    $s = preg_replace('/\bsk-(?:proj-|live-|test-)?[A-Za-z0-9_-]{16,}\b/', '[REDACTED_API_KEY]', $s);
    $s = preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[REDACTED_AWS_KEY]', $s);
    $s = preg_replace('/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/', '[REDACTED_TOKEN]', $s);
    $s = preg_replace('/\bxox[baprs]-[A-Za-z0-9-]{16,}\b/', '[REDACTED_TOKEN]', $s);
    $s = preg_replace('/\bAIza[0-9A-Za-z_-]{30,}\b/', '[REDACTED_API_KEY]', $s);

    // 4. Generic key/password/secret assignment patterns (e.g. password=..., api_key: ..., token=...)
    $s = preg_replace(
        '/\b(password|passwd|pwd|api[_-]?key|secret|access[_-]?token|private[_-]?key|license[_-]?key)\s*([:=])\s*[\'"]?([^\s\'",;]{6,})[\'"]?/i',
        '$1$2[REDACTED_SECRET]',
        $s
    );

    // 5. Email addresses
    $s = preg_replace('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[REDACTED_EMAIL]', $s);

    // 6. Payment card numbers (Luhn-validated 13-19 digits with optional spaces/hyphens)
    $s = preg_replace_callback('/\b(?:\d[ -]*?){13,19}\b/', function ($m) {
        return aisd_luhn_check($m[0]) ? '[REDACTED_CARD]' : $m[0];
    }, $s);

    // 7. Optional IPv4 redaction (protects customer internal/public infrastructure IPs in pasted logs)
    if ($do_ipv4) {
        $s = preg_replace_callback('/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/', function ($m) {
            return '[REDACTED_IP]';
        }, $s);
    }

    return $s;
}

/**
 * Bounded retention enforcement (F-01 + F-12):
 * 1. Scrubs raw text (question, answer, review_note) older than `aisd_text_retention_days` while preserving aggregate metrics.
 * 2. Deletes expired rows from ALL analytics tables (turns, api_calls including orphans, coverage, audit_log)
 *    older than `aisd_metadata_retention_days` in bounded batches.
 */
function aisd_run_retention_cleanup($text_days_override = null, $meta_days_override = null) {
    global $wpdb;
    if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION) {
        return ['text_scrubbed' => 0, 'turns_deleted' => 0, 'calls_deleted' => 0, 'coverage_deleted' => 0, 'audit_deleted' => 0];
    }

    $text_days = $text_days_override !== null
        ? max(1, min(180, (int)$text_days_override))
        : max(1, min(180, (int)get_option('aisd_text_retention_days', 30)));
    $meta_days = $meta_days_override !== null
        ? max(30, min(1095, (int)$meta_days_override))
        : max(30, min(1095, (int)get_option('aisd_metadata_retention_days', 365)));

    $text_cutoff_utc = gmdate('Y-m-d H:i:s', time() - ($text_days * 86400));
    $meta_cutoff_utc = gmdate('Y-m-d H:i:s', time() - ($meta_days * 86400));
    $meta_cutoff_jst = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))
        ->modify('-' . $meta_days . ' days')
        ->format('Y-m-d');

    $turns_tbl = aisd_live_table();
    $calls_tbl = aisd_api_calls_table();
    $cov_tbl   = aisd_coverage_table();
    $audit_tbl = aisd_audit_log_table();
    $now_utc   = gmdate('Y-m-d H:i:s');

    // Step 1: Scrub raw text in bounded batches while keeping counts/costs/sessions/grades intact.
    $text_scrubbed = (int)$wpdb->query($wpdb->prepare(
        "UPDATE `{$turns_tbl}`
         SET question = '', answer = '', review_note = '', text_redacted_utc = %s
         WHERE created_utc < %s
           AND text_redacted_utc IS NULL
           AND (question != '' OR answer != '' OR (review_note IS NOT NULL AND review_note != ''))
         LIMIT 1000",
        $now_utc,
        $text_cutoff_utc
    ));

    // Step 2: Delete expired rows across all analytics tables in bounded batches.
    $turns_deleted = (int)$wpdb->query($wpdb->prepare(
        "DELETE FROM `{$turns_tbl}` WHERE created_utc < %s LIMIT 1000",
        $meta_cutoff_utc
    ));
    $calls_deleted = (int)$wpdb->query($wpdb->prepare(
        "DELETE FROM `{$calls_tbl}` WHERE created_utc < %s LIMIT 2000",
        $meta_cutoff_utc
    ));
    $cov_deleted = (int)$wpdb->query($wpdb->prepare(
        "DELETE FROM `{$cov_tbl}` WHERE date_jst < %s LIMIT 500",
        $meta_cutoff_jst
    ));
    $audit_deleted = (int)$wpdb->query($wpdb->prepare(
        "DELETE FROM `{$audit_tbl}` WHERE created_utc < %s LIMIT 2000",
        $meta_cutoff_utc
    ));

    if ($text_scrubbed > 0 || $turns_deleted > 0 || $calls_deleted > 0) {
        aisd_audit_log(
            'retention_cleanup',
            'system',
            'cron',
            "text_scrubbed={$text_scrubbed}, turns_deleted={$turns_deleted}, calls_deleted={$calls_deleted}, cov_deleted={$cov_deleted}"
        );
    }

    return [
        'text_scrubbed'    => $text_scrubbed,
        'turns_deleted'    => $turns_deleted,
        'calls_deleted'    => $calls_deleted,
        'coverage_deleted' => $cov_deleted,
        'audit_deleted'    => $audit_deleted,
    ];
}
