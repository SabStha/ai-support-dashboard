<?php
if (!defined('ABSPATH')) {
    exit;
}

function aisd_normalize_question_for_repeat($text) {
    $s = (string)$text;
    if (function_exists('mb_convert_kana')) {
        $s = mb_convert_kana($s, 'as', 'UTF-8');
    }
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    $s = trim((string)preg_replace('/\s+/u', ' ', $s));
    $s = (string)preg_replace('/[？?！!。．.,、]+$/u', '', $s);
    return $s;
}

add_action('aisd_daily_maintenance', function () {
    aisd_run_retention_cleanup();
    aisd_invalidate_report_cache();
});
