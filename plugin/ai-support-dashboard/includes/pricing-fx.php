<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Effective-dated model pricing and historical USD/JPY FX engine (strictly 'live' in production package — F-03).
 * Enforces strict calendar date validation (F-06) and realistic FX bounds.
 */
function aisd_get_effective_rates() {
    global $wpdb;
    $table = aisd_model_rates_table();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return [];
    }
    return $wpdb->get_results(
        $wpdb->prepare(
            "SELECT model_prefix, effective_from, in_per_1m, cached_in_per_1m, out_per_1m, notes
             FROM `{$table}`
             WHERE data_env = %s
             ORDER BY effective_from DESC, CHAR_LENGTH(model_prefix) DESC",
            'live'
        ),
        ARRAY_A
    ) ?: [];
}

function aisd_lookup_effective_rate($model, $date_jst, $rate_rows = null) {
    $model = trim((string)$model);
    if ($model === '' || !aisd_is_valid_ymd($date_jst)) {
        return null;
    }
    $rows = is_array($rate_rows) ? $rate_rows : aisd_get_effective_rates();
    $best = null;
    $best_score = null;

    foreach ($rows as $r) {
        $prefix = (string)$r['model_prefix'];
        $eff    = (string)$r['effective_from'];
        if ($eff > $date_jst) {
            continue;
        }
        $exact = ($model === $prefix);
        $pref  = (!$exact && strpos($model, $prefix . '-') === 0);
        if (!$exact && !$pref) {
            continue;
        }
        $score = [
            $exact ? 1 : 0,
            strlen($prefix),
            $eff,
        ];
        if ($best === null || $score > $best_score) {
            $best = $r;
            $best_score = $score;
        }
    }
    return $best;
}

function aisd_estimate_call_cost_usd($model, $date_jst, $in_tokens, $cached_tokens, $out_tokens, $call_type = 'chat_completion', $rate_rows = null) {
    if ($in_tokens === null || ($call_type !== 'embedding' && $out_tokens === null)) {
        return null;
    }
    $rate = aisd_lookup_effective_rate($model, $date_jst, $rate_rows);
    if ($rate === null) {
        return null;
    }
    $in_t = max(0, (int)$in_tokens);
    $cached_t = min(max(0, (int)$cached_tokens), $in_t);
    $uncached_t = $in_t - $cached_t;
    $out_t = ($call_type === 'embedding') ? 0 : max(0, (int)$out_tokens);

    return (
        ($uncached_t * (float)$rate['in_per_1m']) +
        ($cached_t   * (float)$rate['cached_in_per_1m']) +
        ($out_t      * (float)$rate['out_per_1m'])
    ) / 1000000.0;
}

function aisd_get_fx_map() {
    global $wpdb;
    $table = aisd_fx_rates_table();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return [];
    }
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT rate_date_jst, usd_jpy, published_date, is_carried_forward, source
             FROM `{$table}`
             WHERE data_env = %s
             ORDER BY rate_date_jst ASC",
            'live'
        ),
        ARRAY_A
    ) ?: [];
    $map = [];
    foreach ($rows as $r) {
        $map[$r['rate_date_jst']] = [
            'rate'               => (float)$r['usd_jpy'],
            'published_date'     => (string)$r['published_date'],
            'is_carried_forward' => (bool)$r['is_carried_forward'],
            'source'             => (string)$r['source'],
        ];
    }
    return $map;
}

function aisd_lookup_fx_usdjpy($date_jst, $fx_map = null, $max_carry_days = 7, $today_jst = null) {
    if (!aisd_is_valid_ymd($date_jst)) {
        return null;
    }
    $tz = new DateTimeZone('Asia/Tokyo');
    $dt = new DateTimeImmutable($date_jst, $tz);
    $today_jst ??= (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $map = is_array($fx_map) ? $fx_map : aisd_get_fx_map();
    $max_days = max(0, min(14, (int)$max_carry_days));
    $ecb_nonpublication = aisd_ecb_nonpublication_day($dt);
    $previous_ecb_day = $dt->modify('-1 day');
    while (aisd_ecb_nonpublication_day($previous_ecb_day)) {
        $previous_ecb_day = $previous_ecb_day->modify('-1 day');
    }
    for ($days = 0; $days <= $max_days; $days++) {
        $day = $dt->modify("-{$days} days")->format('Y-m-d');
        if (!isset($map[$day])) {
            continue;
        }
        $row = $map[$day];
        $observed = $row['published_date'] ?? null;
        $rate = $row['rate'] ?? null;
        if (!aisd_is_valid_ymd($observed) || $observed > $day || !is_numeric($rate)
            || !is_finite((float)$rate) || (float)$rate <= 0) {
            return null;
        }
        $provisional = false;
        if ($row['source'] === 'ecb' && $days > 0 && !$ecb_nonpublication) {
            // Only today can use a provisional rate, and only from the immediately
            // preceding ECB publication day. Never cover a historical weekday gap.
            if ($date_jst !== $today_jst || $observed !== $previous_ecb_day->format('Y-m-d')) {
                return null;
            }
            $provisional = true;
        }
        return [
            'rate' => (float)$rate,
            'published_date' => $observed,
            'is_carried_forward' => $days > 0 || !empty($row['is_carried_forward']),
            'source' => $row['source'],
            'provisional' => $provisional,
        ];
    }
    return null;
}

function aisd_ecb_nonpublication_day(DateTimeImmutable $date) {
    if ((int)$date->format('N') >= 6 || in_array($date->format('m-d'), ['01-01', '05-01', '12-25', '12-26'], true)) {
        return true;
    }
    // TARGET closes on Good Friday and Easter Monday.
    if (function_exists('easter_days')) {
        $easter = $date->setDate((int)$date->format('Y'), 3, 21)
            ->modify('+' . easter_days((int)$date->format('Y'), CAL_EASTER_ALWAYS_GREGORIAN) . ' days');
        return in_array($date->format('Y-m-d'), [$easter->modify('-2 days')->format('Y-m-d'), $easter->modify('+1 day')->format('Y-m-d')], true);
    }
    return false;
}

function aisd_upsert_fx_rate($rate_date_jst, $usd_jpy, $published_date = null, $is_carried_forward = false, $source = 'manual') {
    global $wpdb;
    if (!aisd_is_valid_ymd((string)$rate_date_jst) || !is_numeric($usd_jpy) || !is_finite((float)$usd_jpy)) {
        return false;
    }
    $val = (float)$usd_jpy;
    if ($val < 10.0 || $val > 1000.0) {
        return false;
    }
    $pub = ($published_date && aisd_is_valid_ymd((string)$published_date)) ? $published_date : $rate_date_jst;
    return (bool)$wpdb->replace(
        aisd_fx_rates_table(),
        [
            'rate_date_jst'      => $rate_date_jst,
            'data_env'           => 'live',
            'usd_jpy'            => $val,
            'published_date'     => $pub,
            'is_carried_forward' => $is_carried_forward ? 1 : 0,
            'source'             => sanitize_key((string)$source) ?: 'manual',
            'updated_utc'        => gmdate('Y-m-d H:i:s'),
        ],
        ['%s', '%s', '%f', '%s', '%d', '%s', '%s']
    );
}

function aisd_upsert_model_rate($model_prefix, $effective_from, $in_per_1m, $cached_in_per_1m, $out_per_1m, $notes = '') {
    global $wpdb;
    if (!preg_match('/^[a-zA-Z0-9._:-]{1,191}$/D', (string)$model_prefix) || !aisd_is_valid_ymd((string)$effective_from)) {
        return false;
    }
    foreach ([$in_per_1m, $cached_in_per_1m, $out_per_1m] as $rv) {
        if (!is_numeric($rv) || !is_finite((float)$rv) || (float)$rv < 0.0 || (float)$rv > 10000.0) {
            return false;
        }
    }
    return (bool)$wpdb->replace(
        aisd_model_rates_table(),
        [
            'data_env'         => 'live',
            'model_prefix'     => $model_prefix,
            'effective_from'   => $effective_from,
            'in_per_1m'        => (float)$in_per_1m,
            'cached_in_per_1m' => (float)$cached_in_per_1m,
            'out_per_1m'       => (float)$out_per_1m,
            'notes'            => substr(wp_strip_all_tags((string)$notes), 0, 255),
        ],
        ['%s', '%s', '%s', '%f', '%f', '%f', '%s']
    );
}
