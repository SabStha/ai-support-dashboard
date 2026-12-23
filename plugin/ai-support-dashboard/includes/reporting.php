<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bounded, Memory-Efficient, 100% Parameterized Reporting Engine (v0.6.0).
 *
 * Security & scalability improvements over v0.5.1:
 *   - F-02: Eliminates unbounded monthly full-text SELECT and unbounded SQL IN (...) lists.
 *           Computes volume, daily/hourly counts, quality queues, topics, first-turn sessions,
 *           and grouped API call costs directly in SQL with strict bounds + 5-min transient caching.
 *   - F-03: Strictly 'live' data only in production package.
 *   - F-06: Strict calendar date validation (`aisd_is_valid_ymd`) prevents DateTimeImmutable HTTP 500s.
 *   - F-10: 100% `$wpdb->prepare()` — zero raw string SQL concatenations.
 */

function aisd_invalidate_report_cache() {
    // v0.7.0: every invalidation writes a NEW value. A seconds-only value made a second invalidation within the same
    // second a no-op (update_option skips identical values), so a report cached in that second could stay stale.
    update_option('aisd_report_cache_ver', gmdate('YmdHis') . '-' . bin2hex(random_bytes(6)), false);
}

function aisd_compute_period_window($period = 'week', $reference_today_jst = null, $custom_start = '', $custom_end = '') {
    $tz_jst = new DateTimeZone('Asia/Tokyo');
    $tz_utc = new DateTimeZone('UTC');
    if ($reference_today_jst !== null && aisd_is_valid_ymd((string)$reference_today_jst)) {
        $today = new DateTimeImmutable($reference_today_jst . ' 00:00:00', $tz_jst);
    } else {
        $today = new DateTimeImmutable('today', $tz_jst);
    }

    if ($period === 'custom') {
        if (!aisd_is_valid_ymd($custom_start) || !aisd_is_valid_ymd($custom_end)
            || $custom_start > $custom_end || $custom_end > $today->format('Y-m-d')) {
            throw new InvalidArgumentException('Invalid reporting dates.');
        }
        $start = new DateTimeImmutable($custom_start, $tz_jst);
        $end = (new DateTimeImmutable($custom_end, $tz_jst))->modify('+1 day');
        $days = $start->diff($end)->days;
        if ($days > 366) {
            throw new InvalidArgumentException('Reporting range exceeds 366 days.');
        }
        $prior_end = $start;
        $prior_start = $start->modify('-' . $days . ' days');
        $label = 'Custom';
        $granularity = 'daily';
    } elseif ($period === 'month') {
        $start = $today->modify('first day of this month')->modify('-1 month');
        $end   = $start->modify('+1 month');
        $prior_start = $start->modify('-1 month');
        $prior_end   = $start;
        $label = 'Last Completed Month';
        $granularity = 'daily';
    } elseif ($period === 'current_week') {
        // v0.7.0: in-progress current week (Mon..Sun JST). Never comparable while in progress.
        $start = $today->modify('monday this week');
        $end   = $today->modify('+1 day');
        $prior_start = $start->modify('-7 days');
        $prior_end   = $start;
        $label = 'Current Week (In Progress)';
        $granularity = 'daily';
    } elseif ($period === 'four_weeks') {
        $end   = $today->modify('monday this week');
        $start = $end->modify('-28 days');
        $prior_start = $start->modify('-28 days');
        $prior_end   = $start;
        $label = 'Last 4 Completed Weeks';
        $granularity = 'weekly';
    } else {
        $period = 'week';
        $end   = $today->modify('monday this week');
        $start = $end->modify('-7 days');
        $prior_start = $start->modify('-7 days');
        $prior_end   = $start;
        $label = 'Last Completed Week (Mon–Sun)';
        $granularity = 'daily';
    }

    return [
        'period'          => $period,
        'label'           => $label,
        'granularity'     => $granularity,
        'today_jst'       => $today->format('Y-m-d'),
        'start_jst'       => $start->format('Y-m-d'),
        'end_incl_jst'    => $end->modify('-1 day')->format('Y-m-d'),
        'end_excl_jst'    => $end->format('Y-m-d'),
        'from_utc'        => $start->setTimezone($tz_utc)->format('Y-m-d H:i:s'),
        'to_utc'          => $end->setTimezone($tz_utc)->format('Y-m-d H:i:s'),
        'days'            => (int)$start->diff($end)->days,
        'prior_start_jst' => $prior_start->format('Y-m-d'),
        'prior_end_incl'  => $prior_end->modify('-1 day')->format('Y-m-d'),
        'prior_from_utc'  => $prior_start->setTimezone($tz_utc)->format('Y-m-d H:i:s'),
        'prior_to_utc'    => $prior_end->setTimezone($tz_utc)->format('Y-m-d H:i:s'),
        'prior_days'      => (int)$prior_start->diff($prior_end)->days,
    ];
}

function aisd_percentile($values, $p) {
    if (empty($values)) {
        return null;
    }
    sort($values, SORT_NUMERIC);
    $n = count($values);
    $k = ($n - 1) * ($p / 100.0);
    $f = (int)floor($k);
    $c = (int)ceil($k);
    if ($f === $c) {
        return (float)$values[(int)$k];
    }
    return (float)($values[$f] * ($c - $k) + $values[$c] * ($k - $f));
}

/**
 * v0.7.0: per-JST-day count of ALL captured chatbot records (any status, any traffic bucket) in a window.
 * Used only to reconcile coverage: a past day that has records but no finalized heartbeat is "partial",
 * never silently "no data". Bounded: at most one row per day in the window.
 */
function aisd_get_activity_days($from_utc, $to_utc) {
    global $wpdb;
    $turns_table = aisd_live_table();
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE(DATE_ADD(created_utc, INTERVAL 9 HOUR)) AS d_jst, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND created_utc >= %s AND created_utc < %s
             GROUP BY d_jst",
            'live',
            'chatbot',
            $from_utc,
            $to_utc
        ),
        ARRAY_A
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[(string)$r['d_jst']] = (int)$r['n'];
    }
    return $out;
}

function aisd_get_coverage_series($start_jst, $days, $today_jst, $activity_days = []) {
    global $wpdb;
    $tz = new DateTimeZone('Asia/Tokyo');
    $start_dt = new DateTimeImmutable($start_jst . ' 00:00:00', $tz);
    $end_incl = $start_dt->modify('+' . ($days - 1) . ' days')->format('Y-m-d');

    $cov_table = aisd_coverage_table();
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT date_jst, status, heartbeat_hours, collection_enabled
             FROM `{$cov_table}`
             WHERE data_env = %s AND date_jst >= %s AND date_jst <= %s",
            'live',
            $start_jst,
            $end_incl
        ),
        OBJECT_K
    ) ?: [];

    $coverage_read_failed = !empty($wpdb->last_error);

    $series = [];
    $complete_days = 0;
    $no_data_days = 0;
    $partial_days = 0;
    $in_progress_days = 0;
    $future_days = 0;
    $unverified_days = 0;
    $activity_days = is_array($activity_days) ? $activity_days : [];

    for ($i = 0; $i < $days; $i++) {
        $d = $start_dt->modify("+{$i} days")->format('Y-m-d');
        $has_activity = !empty($activity_days[$d]);
        if ($d > $today_jst) {
            $st = 'future';
            $future_days++;
        } elseif (!isset($rows[$d])) {
            if ($d === $today_jst && $has_activity) {
                $st = 'in_progress';
                $in_progress_days++;
            } elseif ($has_activity) {
                // v0.7.0: records exist but no heartbeat row (e.g. legacy data or cron never ran) -> partial, not "no data".
                $st = 'partial';
                $partial_days++;
                $unverified_days++;
            } else {
                $st = 'no_data';
                $no_data_days++;
            }
        } else {
            $st = (string)$rows[$d]->status;
            if ($d === $today_jst && ($st !== 'no_data' || $has_activity)) {
                $st = 'in_progress';
                $in_progress_days++;
            } elseif ($st === 'complete') {
                $complete_days++;
            } elseif ($st === 'partial') {
                $partial_days++;
            } elseif ($st === 'in_progress' || $has_activity) {
                // v0.7.0: a past day never finalized by the hourly heartbeat (WP-Cron missed) is partial, not "no data".
                $st = 'partial';
                $partial_days++;
                $unverified_days++;
            } else {
                $st = 'no_data';
                $no_data_days++;
            }
        }
        $series[$d] = $st;
    }

    return [
        'days_map'         => $series,
        'query_failed'     => $coverage_read_failed,
        'total_days'       => $days,
        'complete_days'    => $complete_days,
        'partial_days'     => $partial_days,
        'no_data_days'     => $no_data_days,
        'in_progress_days' => $in_progress_days,
        'future_days'      => $future_days,
        'unverified_days'  => $unverified_days,
        'is_fully_covered' => ($complete_days === $days && $days > 0),
    ];
}

function aisd_compare_periods($cur_val, $cur_complete, $cur_days, $prior_val, $prior_complete, $prior_days) {
    if (!$cur_complete || !$prior_complete || $cur_val === null || $prior_val === null) {
        return [
            'comparable'           => false,
            'reason'               => 'incomplete_or_missing_coverage',
            'pct_change'           => null,
            'daily_avg_pct_change' => null,
        ];
    }
    if ((float)$prior_val <= 0.0) {
        return [
            'comparable'           => true,
            'reason'               => 'prior_period_zero',
            'pct_change'           => null,
            'daily_avg_pct_change' => null,
        ];
    }
    $pct = (((float)$cur_val - (float)$prior_val) / (float)$prior_val) * 100.0;
    $cur_avg = $cur_days > 0 ? ((float)$cur_val / $cur_days) : 0.0;
    $pri_avg = $prior_days > 0 ? ((float)$prior_val / $prior_days) : 0.0;
    $avg_pct = $pri_avg > 0.0 ? (($cur_avg - $pri_avg) / $pri_avg) * 100.0 : null;

    return [
        'comparable'           => true,
        'reason'               => 'ok',
        'pct_change'           => round($pct, 1),
        'daily_avg_pct_change' => $avg_pct !== null ? round($avg_pct, 1) : null,
    ];
}

/**
 * Returns static, strictly allowlisted SQL predicate fragment for traffic_scope (no user input).
 */
function aisd_traffic_scope_sql($traffic_scope, $alias = '') {
    $prefix = $alias !== '' ? "{$alias}." : '';
    $cutoff = '';
    if (has_filter('aisd_report_first_turn_id')) {
        $first_id = (int)apply_filters('aisd_report_first_turn_id', 0);
        if ($first_id > 0) {
            $cutoff = " AND {$prefix}id >= {$first_id}";
        }
    }
    if ($traffic_scope === 'customer') {
        return $cutoff . " AND {$prefix}wp_role_class != 'wp_admin' AND {$prefix}network_group != 'internal'";
    }
    if ($traffic_scope === 'all_non_admin') {
        return $cutoff . " AND {$prefix}wp_role_class != 'wp_admin'";
    }
    if (in_array($traffic_scope, ['internal', 'external', 'unknown'], true)) {
        return $cutoff . " AND {$prefix}network_group = '{$traffic_scope}'";
    }
    return $cutoff;
}

function aisd_report_network_group($group) {
    return in_array($group, ['internal', 'external'], true) ? $group : 'unknown';
}

/**
 * Attribute each identified session to its first included turn. Earlier turns
 * in the same cohort exclude the session from later reporting windows.
 */
function aisd_count_sessions_in_window($from_utc, $to_utc, $traffic_scope, $by_origin = false) {
    global $wpdb;
    $table = aisd_live_table();
    $traffic = aisd_traffic_scope_sql($traffic_scope, 't');
    $prior = aisd_traffic_scope_sql($traffic_scope, 'p');
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT t.network_group, COUNT(*) AS n
         FROM `{$table}` t
         WHERE t.data_env = 'live' AND t.scope = 'chatbot' AND t.status IN ('completed','failed','interrupted')
           AND t.created_utc >= %s AND t.created_utc < %s{$traffic}
           AND t.analytics_session_id <> '' AND t.analytics_session_id NOT LIKE 'unlinked:%%'
           AND NOT EXISTS (
             SELECT 1 FROM `{$table}` p FORCE INDEX (session_idx)
             WHERE p.data_env = 'live' AND p.scope = 'chatbot' AND p.status IN ('completed','failed','interrupted')
               AND p.analytics_session_id = t.analytics_session_id{$prior}
               AND (p.created_utc < t.created_utc OR (p.created_utc = t.created_utc AND p.id < t.id))
           )
         GROUP BY t.network_group", $from_utc, $to_utc
    ), ARRAY_A);
    $failed = !empty($wpdb->last_error);
    // A turn without any conversation identity remains a one-turn approximation.
    $unlinked = $wpdb->get_results($wpdb->prepare(
        "SELECT t.network_group, COUNT(*) AS n
         FROM `{$table}` t
         WHERE t.data_env = 'live' AND t.scope = 'chatbot' AND t.status IN ('completed','failed','interrupted')
           AND t.created_utc >= %s AND t.created_utc < %s{$traffic}
           AND (t.analytics_session_id LIKE 'unlinked:%%' OR (t.analytics_session_id = '' AND t.conversation = ''))
         GROUP BY t.network_group", $from_utc, $to_utc
    ), ARRAY_A);
    $failed = $failed || !empty($wpdb->last_error);
    // Legacy threads have no assigned session. Preserve the existing per-window
    // approximation and put mixed-origin threads into unknown.
    $legacy = $wpdb->get_results($wpdb->prepare(
        "SELECT legacy.network_group, COUNT(*) AS n
         FROM (
             SELECT CASE WHEN COUNT(DISTINCT t.network_group) = 1 THEN MIN(t.network_group) ELSE 'unknown' END AS network_group
             FROM `{$table}` t
             WHERE t.data_env = 'live' AND t.scope = 'chatbot' AND t.status IN ('completed','failed','interrupted')
               AND t.created_utc >= %s AND t.created_utc < %s{$traffic}
               AND t.analytics_session_id = '' AND t.conversation <> ''
             GROUP BY t.bot, LEFT(t.conversation, 16)
         ) legacy GROUP BY legacy.network_group", $from_utc, $to_utc
    ), ARRAY_A);
    $failed = $failed || !empty($wpdb->last_error);
    $counts = ['internal' => 0, 'external' => 0, 'unknown' => 0];
    foreach (array_merge($rows ?: [], $unlinked ?: [], $legacy ?: []) as $row) {
        $counts[aisd_report_network_group($row['network_group'])] += (int)$row['n'];
    }
    return $by_origin ? ($failed ? null : $counts) : array_sum($counts);
}

/**
 * v0.7.0: SQL-grouped estimated API cost for a window (same two bounded GROUP BY queries as v0.6.0),
 * additionally returning per-day and per-model JPY so trends and model breakdowns never re-query rows.
 *
 * Cost semantics (unchanged from v0.6.0):
 *   - A call is "priced" only if its tokens are complete AND an effective-dated model rate exists.
 *   - Cached input is billed at the cached rate; uncached input = in - min(cached, in).
 *   - JPY uses the JST-day USD/JPY rate, carried forward at most 7 days; calls without FX stay USD-only.
 *   - Unpriced calls are EXCLUDED from totals and surfaced through missing_rate_calls / missing_token_calls.
 */
function aisd_aggregate_api_costs($from_utc, $to_utc, $traffic_scope, $rate_rows = null, $fx_map = null) {
    global $wpdb;
    $turns_table = aisd_live_table();
    $calls_table = aisd_api_calls_table();
    $traffic_sql_t = aisd_traffic_scope_sql($traffic_scope, 't');
    $rate_rows = is_array($rate_rows) ? $rate_rows : aisd_get_effective_rates();
    $fx_map = is_array($fx_map) ? $fx_map : aisd_get_fx_map();

    $baseline = get_option('aisd_080_legacy_price_ids', []);
    $legacy_calls = (int)($baseline['calls'] ?? 0);
    $legacy_turns = (int)($baseline['turns'] ?? 0);

    $call_agg = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE(DATE_ADD(c.created_utc, INTERVAL 9 HOUR)) AS d_jst,
                    DATE(DATE_ADD(t.created_utc, INTERVAL 9 HOUR)) AS report_day,
                    CASE WHEN c.id <= %d THEN 1 ELSE 0 END AS legacy_price,
                    COALESCE(NULLIF(c.returned_model, ''), c.requested_model) AS eff_model,
                    c.call_type,
                    t.network_group,
                    c.usage_accuracy,
                    CASE WHEN c.estimated_cost_usd IS NULL THEN 0 ELSE 1 END AS stored_price,
                    SUM(c.estimated_cost_usd) AS stored_usd,
                    COUNT(*) AS calls_n,
                    SUM(CASE WHEN c.in_tokens IS NOT NULL AND (c.call_type = 'embedding' OR c.out_tokens IS NOT NULL) THEN 1 ELSE 0 END) AS complete_calls_n,
                    SUM(COALESCE(c.in_tokens, 0)) AS sum_in,
                    SUM(COALESCE(c.cached_tokens, 0)) AS sum_cached,
                    SUM(COALESCE(c.out_tokens, 0)) AS sum_out,
                    SUM(CASE WHEN c.in_tokens IS NOT NULL AND (c.call_type = 'embedding' OR c.out_tokens IS NOT NULL) THEN c.in_tokens ELSE 0 END) AS comp_in,
                    SUM(CASE WHEN c.in_tokens IS NOT NULL AND (c.call_type = 'embedding' OR c.out_tokens IS NOT NULL) THEN LEAST(COALESCE(c.cached_tokens, 0), c.in_tokens) ELSE 0 END) AS comp_cached,
                    SUM(CASE WHEN c.in_tokens IS NOT NULL AND (c.call_type = 'embedding' OR c.out_tokens IS NOT NULL) THEN COALESCE(c.out_tokens, 0) ELSE 0 END) AS comp_out
             FROM `{$calls_table}` c
             INNER JOIN `{$turns_table}` t ON c.turn_id = t.id
             WHERE c.data_env = %s AND t.data_env = %s AND t.scope = %s
               AND t.status IN ('completed','failed','interrupted')
               AND t.created_utc >= %s AND t.created_utc < %s{$traffic_sql_t}
             GROUP BY d_jst, report_day, legacy_price, eff_model, c.call_type, t.network_group, c.usage_accuracy, stored_price",
            $legacy_calls,
            'live',
            'live',
            'chatbot',
            $from_utc,
            $to_utc
        ),
        ARRAY_A
    ) ?: [];

    $call_read_failed = !empty($wpdb->last_error);

    // Legacy v0.4 fallback (completed turns with no child api_calls rows).
    $legacy_call_agg = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE(DATE_ADD(t.created_utc, INTERVAL 9 HOUR)) AS d_jst,
                    DATE(DATE_ADD(t.created_utc, INTERVAL 9 HOUR)) AS report_day,
                    1 AS legacy_price,
                    COALESCE(NULLIF(t.returned_model, ''), t.model) AS eff_model,
                    'chat_completion' AS call_type,
                    t.network_group,
                    t.usage_accuracy,
                    COUNT(*) AS calls_n,
                    SUM(CASE WHEN t.in_tokens IS NOT NULL AND t.out_tokens IS NOT NULL THEN 1 ELSE 0 END) AS complete_calls_n,
                    SUM(COALESCE(t.in_tokens, 0)) AS sum_in,
                    SUM(COALESCE(t.cached_tokens, 0)) AS sum_cached,
                    SUM(COALESCE(t.out_tokens, 0)) AS sum_out,
                    SUM(CASE WHEN t.in_tokens IS NOT NULL AND t.out_tokens IS NOT NULL THEN t.in_tokens ELSE 0 END) AS comp_in,
                    SUM(CASE WHEN t.in_tokens IS NOT NULL AND t.out_tokens IS NOT NULL THEN LEAST(COALESCE(t.cached_tokens, 0), t.in_tokens) ELSE 0 END) AS comp_cached,
                    SUM(CASE WHEN t.in_tokens IS NOT NULL AND t.out_tokens IS NOT NULL THEN COALESCE(t.out_tokens, 0) ELSE 0 END) AS comp_out
             FROM `{$turns_table}` t
             WHERE t.data_env = %s AND t.scope = %s AND t.status = %s AND t.is_takeover = 0 AND t.id <= %d
               AND t.created_utc >= %s AND t.created_utc < %s{$traffic_sql_t}
               AND NOT EXISTS (SELECT 1 FROM `{$calls_table}` c WHERE c.turn_id = t.id AND c.data_env = %s)
             GROUP BY d_jst, report_day, eff_model, t.network_group, t.usage_accuracy",
            'live',
            'chatbot',
            'completed',
            $legacy_turns,
            $from_utc,
            $to_utc,
            'live'
        ),
        ARRAY_A
    ) ?: [];

    $call_read_failed = $call_read_failed || !empty($wpdb->last_error);
    $missing_turns = $wpdb->get_results($wpdb->prepare(
        "SELECT DATE(DATE_ADD(t.created_utc, INTERVAL 9 HOUR)) AS d_jst, t.network_group,
           SUM(CASE WHEN t.cost_failure_state = 'pre_provider_limit' THEN 1 ELSE 0 END) AS confirmed_no_call,
           SUM(CASE WHEN t.cost_failure_state = 'pre_provider_limit' THEN 0 ELSE 1 END) AS n
         FROM `{$turns_table}` t
         WHERE t.id > %d AND t.data_env = %s AND t.scope = %s AND t.is_takeover = 0
           AND t.status IN ('completed','failed','interrupted')
           AND t.created_utc >= %s AND t.created_utc < %s{$traffic_sql_t}
           AND (t.cost_failure_state = 'provider_unknown'
             OR NOT EXISTS (SELECT 1 FROM `{$calls_table}` c WHERE c.turn_id = t.id AND c.data_env = %s))
         GROUP BY d_jst, t.network_group",
        $legacy_turns, 'live', 'chatbot', $from_utc, $to_utc, 'live'
    ), ARRAY_A);
    $missing_by_day = [];
    $by_origin = array_fill_keys(['internal', 'external', 'unknown'], [
        'calls' => 0, 'priced' => 0, 'fx_covered' => 0, 'missing' => 0, 'confirmed_no_call' => 0,
        'usd' => 0.0, 'jpy' => 0.0,
    ]);
    foreach ($missing_turns ?: [] as $row) {
        $origin = aisd_report_network_group($row['network_group']);
        $by_origin[$origin]['missing'] += (int)$row['n'];
        $by_origin[$origin]['confirmed_no_call'] += (int)$row['confirmed_no_call'];
        $missing_by_day[$row['d_jst']] = ($missing_by_day[$row['d_jst']] ?? 0) + (int)$row['n'];
    }

    $agg = [
        'query_failed' => $call_read_failed || !empty($wpdb->last_error),
        'missing_call_turns' => array_sum($missing_by_day),
        'confirmed_no_call_turns' => array_sum(array_column($missing_turns ?: [], 'confirmed_no_call')),
        'missing_by_day' => $missing_by_day,
        'total_calls'             => 0,
        'priced_calls'            => 0,
        'table_priced_calls'      => 0,
        'fx_covered_calls'        => 0,
        'provider_accurate_calls' => 0,
        'missing_rate_calls'      => 0,
        'missing_token_calls'     => 0,
        'in_tokens'               => 0,
        'cached_tokens'           => 0,
        'out_tokens'              => 0,
        'priced_in_tokens'        => 0,
        'priced_cached_tokens'    => 0,
        'priced_out_tokens'       => 0,
        'usd'                     => 0.0,
        'jpy'                     => 0.0,
        'fx_sources'              => [],
        'fx_carried_forward_used' => false,
        'fx_provisional_dates'    => [],
        'by_model'                => [],
        'by_day'                  => [],
        'unpriced_models'         => [],
    ];

    foreach (array_merge($call_agg, $legacy_call_agg) as $b) {
        $d_jst = (string)$b['d_jst'];
        $m_key = ((string)$b['eff_model'] !== '') ? (string)$b['eff_model'] : 'unknown';
        $calls_n = (int)$b['calls_n'];
        $comp_n = (int)$b['complete_calls_n'];

        if (!isset($agg['by_model'][$m_key])) {
            $agg['by_model'][$m_key] = [
                'model' => $m_key, 'calls' => 0, 'priced' => 0, 'fx_covered' => 0,
                'missing_rate' => 0, 'missing_tokens' => 0,
                'in' => 0, 'cached' => 0, 'out' => 0, 'usd' => 0.0, 'jpy' => 0.0,
            ];
        }
        $report_day = (string)$b['report_day'];
        if (!isset($agg['by_day'][$report_day])) {
            $agg['by_day'][$report_day] = ['calls' => 0, 'priced' => 0, 'fx_covered' => 0, 'in' => 0, 'cached' => 0, 'out' => 0, 'usd' => 0.0, 'jpy' => 0.0];
        }
        $bm = &$agg['by_model'][$m_key];
        $bd = &$agg['by_day'][$report_day];

        $origin = aisd_report_network_group($b['network_group']);
        $by_origin[$origin]['calls'] += $calls_n;
        $agg['total_calls'] += $calls_n;
        $bm['calls'] += $calls_n;
        $bd['calls'] += $calls_n;
        foreach ([['in', 'sum_in', 'in_tokens'], ['cached', 'sum_cached', 'cached_tokens'], ['out', 'sum_out', 'out_tokens']] as $tk) {
            $v = (int)$b[$tk[1]];
            $agg[$tk[2]] += $v;
            $bm[$tk[0]] += $v;
            $bd[$tk[0]] += $v;
        }
        if (in_array((string)$b['usage_accuracy'], ['tokens', 'full'], true)) {
            $agg['provider_accurate_calls'] += $calls_n;
        }
        $missing_tok = max(0, $calls_n - $comp_n);
        $agg['missing_token_calls'] += $missing_tok;
        $bm['missing_tokens'] += $missing_tok;

        if ($comp_n > 0) {
            $usd = !empty($b['stored_price']) && $comp_n === $calls_n ? (float)$b['stored_usd'] : null;
            // v0.9.2: a call without a stored per-call price (no AI Engine 4.0.0 adapter, e.g. AI Engine 3.8)
            // is estimated from the rate table copied daily from AI Engine, using the price valid on its JST date.
            $from_table = $usd === null && empty($b['stored_price']);
            if ($usd === null && (!empty($b['legacy_price']) || $from_table)) {
                $usd = aisd_estimate_call_cost_usd(
                $m_key,
                $d_jst,
                (int)$b['comp_in'],
                (int)$b['comp_cached'],
                (int)$b['comp_out'],
                (string)$b['call_type'],
                    $rate_rows
                );
            }
            if ($usd === null) {
                $agg['missing_rate_calls'] += $comp_n;
                $bm['missing_rate'] += $comp_n;
                $agg['unpriced_models'][$m_key] = true;
            } else {
                $by_origin[$origin]['priced'] += $comp_n;
                $by_origin[$origin]['usd'] += $usd;
                $agg['priced_calls'] += $comp_n;
                if ($from_table) {
                    $agg['table_priced_calls'] += $comp_n;
                }
                $agg['usd'] += $usd;
                $agg['priced_in_tokens'] += (int)$b['comp_in'];
                $agg['priced_cached_tokens'] += (int)$b['comp_cached'];
                $agg['priced_out_tokens'] += (int)$b['comp_out'];
                $bm['priced'] += $comp_n;
                $bm['usd'] += $usd;
                $bd['priced'] += $comp_n;
                $bd['usd'] += $usd;

                $fx = aisd_lookup_fx_usdjpy($d_jst, $fx_map, 7);
                if ($fx !== null) {
                    $jpy = $usd * $fx['rate'];
                    $by_origin[$origin]['fx_covered'] += $comp_n;
                    $by_origin[$origin]['jpy'] += $jpy;
                    $agg['fx_covered_calls'] += $comp_n;
                    $agg['jpy'] += $jpy;
                    $bm['fx_covered'] += $comp_n;
                    $bm['jpy'] += $jpy;
                    $bd['fx_covered'] += $comp_n;
                    $bd['jpy'] += $jpy;
                    $agg['fx_sources'][$fx['source']] = true;
                    if ($fx['provisional']) {
                        $agg['fx_provisional_dates'][$d_jst] = $fx['published_date'];
                    }
                    if ($fx['is_carried_forward']) {
                        $agg['fx_carried_forward_used'] = true;
                    }
                }
            }
        }
        unset($bm, $bd);
    }

    $agg['by_origin'] = $by_origin;
    $agg['fx_sources'] = array_keys($agg['fx_sources']);
    $agg['unpriced_models'] = array_keys($agg['unpriced_models']);
    uasort($agg['by_model'], function ($a, $b) {
        $c = $b['jpy'] <=> $a['jpy'];
        return $c !== 0 ? $c : ($b['calls'] <=> $a['calls']);
    });
    ksort($agg['by_day']);
    return $agg;
}

/**
 * v0.7.0: explicit data-state classification so the UI never conflates
 * "actual zero usage" with "no data collected" or "partial collection".
 */
function aisd_classify_usage_state($submitted, $cov) {
    $has_any_cov = ((int)$cov['complete_days'] + (int)$cov['partial_days'] + (int)$cov['in_progress_days']) > 0;
    if ((int)$submitted === 0) {
        if (!empty($cov['is_fully_covered'])) {
            return 'zero';          // 取得完了・利用0件
        }
        return $has_any_cov ? 'zero_partial' : 'no_data';
    }
    return !empty($cov['is_fully_covered']) ? 'complete' : 'partial';
}

function aisd_classify_cost_state($usage_state, $submitted, $agg) {
    if (!empty($agg['query_failed'])) {
        return (int)$agg['priced_calls'] > 0 ? 'partial' : 'no_data';
    }
    if ((int)$agg['total_calls'] === 0) {
        if ($usage_state === 'no_data') {
            return 'no_data';
        }
        if ((int)$submitted > 0) {
            if ((int)($agg['confirmed_no_call_turns'] ?? 0) === (int)$submitted && $usage_state === 'complete') {
                return 'zero';
            }
            return 'no_calls_recorded';
        }
        return $usage_state === 'zero' ? 'zero' : 'zero_partial';
    }
    if ((int)$agg['priced_calls'] === 0) {
        return 'unpriced';
    }
    if (!empty($agg['missing_call_turns']) || (int)$agg['priced_calls'] < (int)$agg['total_calls'] || (int)$agg['fx_covered_calls'] < (int)$agg['priced_calls']) {
        return 'partial';
    }
    return 'complete';
}

function aisd_cost_per_question($submitted, $cost, $agg, $coverage, $requires_fx = false) {
    if ($cost === null || $submitted <= 0 || !empty($agg['query_failed']) || !empty($agg['missing_call_turns'])
        || !empty($coverage['partial_days']) || !empty($coverage['no_data_days'])
        || $agg['priced_calls'] !== $agg['total_calls']
        || ($requires_fx && $agg['fx_covered_calls'] !== $agg['priced_calls'])) {
        return null;
    }
    return $cost / $submitted;
}

function aisd_build_management_report($period = 'week', $opts = []) {
    global $wpdb;
    $traffic_scope = isset($opts['traffic_scope']) && in_array($opts['traffic_scope'], ['customer', 'all_non_admin', 'internal', 'external', 'unknown', 'all'], true)
        ? $opts['traffic_scope']
        : 'customer';
    $ref_today = (isset($opts['reference_today_jst']) && aisd_is_valid_ymd((string)$opts['reference_today_jst']))
        ? (string)$opts['reference_today_jst']
        : null;
    $bypass_cache = !empty($opts['bypass_cache']);

    $win = aisd_compute_period_window($period, $ref_today, $opts['custom_start'] ?? '', $opts['custom_end'] ?? '');
    $cache_ver = (string)get_option('aisd_report_cache_ver', '1');
    // v0.7.0: distinct cache prefix + plugin version so stale v0.6.0 report arrays are never served after upgrade.
    $cache_key = 'aisd_rep8_origins_' . md5(AISD_SCHEMA_VERSION . '|' . AISD_PLUGIN_VERSION . '|' . $cache_ver . '|' . $win['period'] . '|' . $win['today_jst'] . '|' . $win['start_jst'] . '|' . $win['end_excl_jst'] . '|' . $traffic_scope);
    if (!$bypass_cache && function_exists('get_transient')) {
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $activity = aisd_get_activity_days($win['prior_from_utc'], $win['to_utc']);
    $cov = aisd_get_coverage_series($win['start_jst'], $win['days'], $win['today_jst'], $activity);
    $prior_cov = aisd_get_coverage_series($win['prior_start_jst'], $win['prior_days'], $win['today_jst'], $activity);

    $turns_table = aisd_live_table();
    $calls_table = aisd_api_calls_table();
    $traffic_sql = aisd_traffic_scope_sql($traffic_scope);
    $traffic_sql_t = aisd_traffic_scope_sql($traffic_scope, 't');

    // 1. SQL-level volume & status aggregation (zero full-text loading!).
    $vol_row = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT
                SUM(CASE WHEN status IN ('completed','failed','interrupted') THEN 1 ELSE 0 END) AS submitted,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status = 'interrupted' THEN 1 ELSE 0 END) AS interrupted,
                SUM(CASE WHEN status = 'failed' AND is_timeout = 1 THEN 1 ELSE 0 END) AS timeouts,
                SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) AS in_flight,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected,
                SUM(CASE WHEN status = 'completed' AND is_takeover = 1 THEN 1 ELSE 0 END) AS takeovers,
                SUM(CASE WHEN status = 'completed' AND is_truncated = 1 THEN 1 ELSE 0 END) AS truncated,
                SUM(CASE WHEN status IN ('completed','failed','interrupted') AND is_retry_candidate = 1 THEN 1 ELSE 0 END) AS retries
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND created_utc >= %s AND created_utc < %s{$traffic_sql}",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];

    $usage_read_failed = !empty($wpdb->last_error);
    $submitted   = (int)($vol_row['submitted'] ?? 0);
    $completed   = (int)($vol_row['completed'] ?? 0);
    $failed      = (int)($vol_row['failed'] ?? 0);
    $interrupted = (int)($vol_row['interrupted'] ?? 0);
    $timeouts    = (int)($vol_row['timeouts'] ?? 0);
    $in_flight   = (int)($vol_row['in_flight'] ?? 0);
    $rejected    = (int)($vol_row['rejected'] ?? 0);
    $takeovers   = (int)($vol_row['takeovers'] ?? 0);
    $truncated   = (int)($vol_row['truncated'] ?? 0);
    $retries     = (int)($vol_row['retries'] ?? 0);

    // 2. Recorded network origin, independent of WordPress role.
    $traffic_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT network_group, traffic_bucket, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
             GROUP BY network_group, traffic_bucket",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    $traffic_mix = ['external_network' => 0, 'internal_network' => 0, 'unknown' => 0, 'internal_admin' => 0];
    $origin_questions = empty($wpdb->last_error) ? ['internal' => 0, 'external' => 0, 'unknown' => 0] : null;
    foreach ($traffic_rows as $tr) {
        $origin_questions[aisd_report_network_group($tr['network_group'])] += (int)$tr['n'];
        $k = (string)$tr['traffic_bucket'];
        if (isset($traffic_mix[$k])) {
            $traffic_mix[$k] += (int)$tr['n'];
        } else {
            $traffic_mix['unknown'] += (int)$tr['n'];
        }
    }

    // 3. Prior period terminal question count.
    $prior_submitted = (int)$wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}",
            'live',
            'chatbot',
            $win['prior_from_utc'],
            $win['prior_to_utc']
        )
    );

    // 4. Daily & hourly counts in JST directly in SQL.
    $daily_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE(DATE_ADD(created_utc, INTERVAL 9 HOUR)) AS d_jst, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
             GROUP BY d_jst",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    $daily_counts = [];
    foreach ($daily_rows as $dr) {
        $daily_counts[(string)$dr['d_jst']] = (int)$dr['n'];
    }

    $hour_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT HOUR(DATE_ADD(created_utc, INTERVAL 9 HOUR)) AS h_jst, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
             GROUP BY h_jst",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    $hourly_counts = array_fill(0, 24, 0);
    foreach ($hour_rows as $hr) {
        $hk = (int)$hr['h_jst'];
        if ($hk >= 0 && $hk <= 23) {
            $hourly_counts[$hk] = (int)$hr['n'];
        }
    }

    // 5. Bounded latency & TTFT fetch (integers only, capped at 50,000 rows).
    $lat_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT server_latency_ms, server_ttft_ms
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status = %s
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
               AND (server_latency_ms IS NOT NULL OR server_ttft_ms IS NOT NULL)
             LIMIT 50000",
            'live',
            'chatbot',
            'completed',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    $latencies = [];
    $ttfts = [];
    foreach ($lat_rows as $lr) {
        if ($lr['server_latency_ms'] !== null) {
            $latencies[] = (float)$lr['server_latency_ms'];
        }
        if ($lr['server_ttft_ms'] !== null) {
            $ttfts[] = (float)$lr['server_ttft_ms'];
        }
    }

    // 6. First-turn-in-window session count using SQL NOT EXISTS (zero unbounded IN (...) list!).
    $origin_sessions = aisd_count_sessions_in_window($win['from_utc'], $win['to_utc'], $traffic_scope, true);
    $session_count = $origin_sessions === null ? null : array_sum($origin_sessions);
    $prior_session_count = aisd_count_sessions_in_window($win['prior_from_utc'], $win['prior_to_utc'], $traffic_scope);

    // 8. Topic rollup: uses precomputed `topic_label` (works in metadata_only mode!) + bounded fallback for legacy rows.
    $topic_groups = [];
    $topic_unknown = 0;
    $pre_topics = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT topic_label, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
               AND topic_label != ''
             GROUP BY topic_label",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    $pre_counted = 0;
    foreach ($pre_topics as $pt) {
        $lbl = (string)$pt['topic_label'];
        $n = (int)$pt['n'];
        $topic_groups[$lbl] = ($topic_groups[$lbl] ?? 0) + $n;
        $pre_counted += $n;
    }

    // Bounded legacy/untagged fallback (at most 5,000 unique questions).
    $legacy_q_rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT MIN(question) AS question, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
               AND topic_label = '' AND question != ''
             GROUP BY SHA2(question, 256)
             ORDER BY n DESC
             LIMIT 5000",
            'live',
            'chatbot',
            $win['from_utc'],
            $win['to_utc']
        ),
        ARRAY_A
    ) ?: [];
    if (!empty($legacy_q_rows) && function_exists('aisd_topic_rollup') && function_exists('aisd_topic_parse')) {
        $topic_rules = aisd_topic_parse(get_option('aisd_topic_rules', aisd_topic_defaults())) ?: [];
        $leg = aisd_topic_rollup($legacy_q_rows, $topic_rules);
        foreach ($leg['groups'] as $g => $cnt) {
            $topic_groups[$g] = ($topic_groups[$g] ?? 0) + (int)$cnt;
        }
    }
    arsort($topic_groups);
    $classified_total = array_sum($topic_groups);
    $topic_unknown = max(0, $submitted - $classified_total);
    $topics = ['groups' => $topic_groups, 'unknown' => $topic_unknown, 'covered' => $submitted];

    // 9. v0.7.0: SQL-grouped API call cost via the shared aggregator (identical bounded GROUP BY SQL as v0.6.0).
    $rate_rows = aisd_get_effective_rates();
    $fx_map = aisd_get_fx_map();
    $agg = aisd_aggregate_api_costs($win['from_utc'], $win['to_utc'], $traffic_scope, $rate_rows, $fx_map);
    $prior_agg = aisd_aggregate_api_costs($win['prior_from_utc'], $win['prior_to_utc'], $traffic_scope, $rate_rows, $fx_map);

    $total_calls = (int)$agg['total_calls'];
    $priced_calls = (int)$agg['priced_calls'];
    $fx_covered_calls = (int)$agg['fx_covered_calls'];

    // 10. Trend bars (explicitly distinguishing no_data NULL from 0) — usage AND estimated cost (JPY).
    $jst = new DateTimeZone('Asia/Tokyo');
    $trend_bars = [];
    $cost_bars = [];
    $start_dt = new DateTimeImmutable($win['start_jst'] . ' 00:00:00', $jst);
    $day_cost = function ($dk) use ($agg) {
        return isset($agg['by_day'][$dk]) ? $agg['by_day'][$dk] : ['calls' => 0, 'priced' => 0, 'fx_covered' => 0, 'usd' => 0.0, 'jpy' => 0.0];
    };
    if ($win['granularity'] === 'weekly') {
        for ($w = 0; $w < 4; $w++) {
            $w_start = $start_dt->modify('+' . ($w * 7) . ' days');
            $w_sum = 0;
            $w_complete = 0;
            $w_no_data = 0;
            $w_jpy = 0.0;
            $w_calls = 0;
            $w_priced = 0;
            $w_fx = 0;
            for ($d = 0; $d < 7; $d++) {
                $dk = $w_start->modify("+{$d} days")->format('Y-m-d');
                $st = $cov['days_map'][$dk] ?? 'no_data';
                if ($st === 'no_data' || $st === 'future') {
                    $w_no_data++;
                } else {
                    if ($st === 'complete') {
                        $w_complete++;
                    }
                    $w_sum += ($daily_counts[$dk] ?? 0);
                    $dc = $day_cost($dk);
                    $w_jpy += (float)$dc['jpy'];
                    $w_calls += (int)$dc['calls'];
                    $w_priced += (int)$dc['priced'];
                    $w_fx += (int)$dc['fx_covered'];
                }
            }
            $w_status = ($w_complete === 7) ? 'complete' : (($w_no_data === 7) ? 'no_data' : 'partial');
            $trend_bars[] = [
                'label'  => $w_start->format('n/j'),
                'date'   => $w_start->format('Y-m-d'),
                'count'  => ($w_no_data === 7) ? null : $w_sum,
                'status' => $w_status,
            ];
            // A period with API calls but nothing priced+converted is "cost unknown", never "¥0".
            $w_unpriced = ($w_calls > 0 && $w_fx === 0) || ($w_calls === 0 && ($w_sum > 0 || $w_complete !== 7));
            $cost_bars[] = [
                'label'           => $w_start->format('n/j'),
                'date'            => $w_start->format('Y-m-d'),
                'jpy'             => ($w_no_data === 7 || $w_unpriced) ? null : $w_jpy,
                'status'          => $w_unpriced ? 'unpriced' : $w_status,
                'pricing_partial' => ($w_priced < $w_calls || $w_fx < $w_priced),
            ];
        }
    } else {
        $dow = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        for ($i = 0; $i < $win['days']; $i++) {
            $d_obj = $start_dt->modify("+{$i} days");
            $dk = $d_obj->format('Y-m-d');
            $st = $cov['days_map'][$dk] ?? 'no_data';
            $is_gap = ($st === 'no_data' || $st === 'future');
            $cnt = $is_gap ? null : ($daily_counts[$dk] ?? 0);
            $lbl = ($win['days'] === 7) ? $dow[(int)$d_obj->format('N') - 1] : $d_obj->format('j');
            $trend_bars[] = [
                'label'  => $lbl,
                'date'   => $dk,
                'count'  => $cnt,
                'status' => $st,
            ];
            $dc = $day_cost($dk);
            $day_unpriced = !empty($agg['query_failed']) || (!$is_gap && (int)$dc['calls'] > 0 && (int)$dc['fx_covered'] === 0);
            $cost_bars[] = [
                'label'           => $lbl,
                'date'            => $dk,
                'usd'             => ($is_gap || !empty($agg['query_failed']) || ((int)$dc['priced'] === 0 && ($cnt !== 0 || $st !== 'complete' || (int)$dc['calls'] > 0))) ? null : (float)$dc['usd'],
                'jpy'             => ($is_gap || $day_unpriced || ((int)$dc['calls'] === 0 && ($cnt !== 0 || $st !== 'complete'))) ? null : (float)$dc['jpy'],
                'status'          => $day_unpriced ? 'unpriced' : $st,
                'pricing_partial' => (!empty($agg['missing_by_day'][$dk]) || (int)$dc['priced'] < (int)$dc['calls'] || (int)$dc['fx_covered'] < (int)$dc['priced']),
            ];
        }
    }

    $completion_denom = $completed + $failed + $interrupted;
    $completion_rate = $completion_denom > 0 ? round(($completed / $completion_denom) * 100.0, 1) : null;
    $error_rate = $completion_denom > 0 ? round(($failed / $completion_denom) * 100.0, 1) : null;

    $est_usd = $priced_calls > 0 ? (float)$agg['usd'] : null;
    $est_jpy = ($priced_calls > 0 && $fx_covered_calls > 0) ? (float)$agg['jpy'] : null;
    $cost_per_reply_jpy = ($est_jpy !== null && $completed > 0) ? ($est_jpy / $completed) : null;
    $cost_per_session_jpy = ($est_jpy !== null && $session_count > 0) ? ($est_jpy / $session_count) : null;
    $cost_per_question_usd = aisd_cost_per_question($submitted, $est_usd, $agg, $cov);
    $cost_per_question_jpy = aisd_cost_per_question($submitted, $est_jpy, $agg, $cov, true);
    $cost_per_reply_usd = ($est_usd !== null && $completed > 0) ? ($est_usd / $completed) : null;
    $cost_per_session_usd = ($est_usd !== null && $session_count > 0) ? ($est_usd / $session_count) : null;

    $submitted_comparison = aisd_compare_periods(
        $cov['is_fully_covered'] ? $submitted : null,
        $cov['is_fully_covered'],
        $win['days'],
        $prior_cov['is_fully_covered'] ? $prior_submitted : null,
        $prior_cov['is_fully_covered'],
        $win['prior_days']
    );
    $sessions_comparison = aisd_compare_periods(
        $cov['is_fully_covered'] ? $session_count : null,
        $cov['is_fully_covered'],
        $win['days'],
        $prior_cov['is_fully_covered'] ? $prior_session_count : null,
        $prior_cov['is_fully_covered'],
        $win['prior_days']
    );

    $usage_state = $usage_read_failed ? 'no_data' : aisd_classify_usage_state($submitted, $cov);
    $prior_usage_state = aisd_classify_usage_state($prior_submitted, $prior_cov);
    $cost_state = aisd_classify_cost_state($usage_state, $submitted, $agg);
    $prior_cost_state = aisd_classify_cost_state($prior_usage_state, $prior_submitted, $prior_agg);

    // Cost comparison is only meaningful when BOTH periods are fully covered AND fully priced (incl. FX).
    $cost_cmp_ok = $win['days'] === $win['prior_days'] && $cov['is_fully_covered'] && $prior_cov['is_fully_covered']
        && empty($agg['fx_provisional_dates']) && empty($prior_agg['fx_provisional_dates'])
        && in_array($cost_state, ['complete', 'zero'], true) && in_array($prior_cost_state, ['complete', 'zero'], true);
    $cost_comparison = aisd_compare_periods(
        $cost_cmp_ok ? (float)$agg['jpy'] : null,
        $cost_cmp_ok,
        $win['days'],
        $cost_cmp_ok ? (float)$prior_agg['jpy'] : null,
        $cost_cmp_ok,
        $win['prior_days']
    );
    if (!$cost_cmp_ok && $cov['is_fully_covered'] && $prior_cov['is_fully_covered']) {
        $cost_comparison['reason'] = 'pricing_incomplete';
    }

    $by_model_out = [];
    foreach ($agg['by_model'] as $bm) {
        $bm['share_pct'] = ($est_jpy !== null && $est_jpy > 0) ? round(($bm['jpy'] / $est_jpy) * 100.0, 1) : null;
        $by_model_out[] = $bm;
    }

    $result = [
        'window'         => $win,
        'traffic_scope'  => $traffic_scope,
        'coverage'       => $cov,
        'prior_coverage' => $prior_cov,
        'usage_state'    => $usage_state,
        'usage_read_failed' => $usage_read_failed,
        'traffic_mix'    => $traffic_mix,
        'network_origins' => [
            'questions' => $origin_questions,
            'sessions' => $origin_sessions,
            'cost' => $agg['query_failed'] ? null : $agg['by_origin'],
        ],
        'volume'         => [
            'submitted'             => $submitted,
            'completed'             => $completed,
            'failed'                => $failed,
            'interrupted'           => $interrupted,
            'timeouts'              => $timeouts,
            'in_flight_excluded'    => $in_flight,
            'rejected_excluded'     => $rejected,
            'takeovers'             => $takeovers,
            'truncated'             => $truncated,
            'retry_candidates'      => $retries,
            'sessions'              => $session_count,
            'prior_submitted'       => $prior_submitted,
            'prior_sessions'        => $prior_session_count,
            'questions_per_session' => $session_count > 0 ? round($submitted / $session_count, 2) : null,
            'comparison'            => $submitted_comparison,
            'sessions_comparison'   => $sessions_comparison,
        ],
        'reliability'    => [
            'completion_rate' => $completion_rate,
            'error_rate'      => $error_rate,
            'p50_latency_ms'  => aisd_percentile($latencies, 50),
            'p95_latency_ms'  => aisd_percentile($latencies, 95),
            'p50_ttft_ms'     => aisd_percentile($ttfts, 50),
            'p95_ttft_ms'     => aisd_percentile($ttfts, 95),
            'latency_samples' => count($latencies),
        ],
        'cost'           => [
            'missing_call_turns'      => (int)$agg['missing_call_turns'],
            'confirmed_no_call_turns' => (int)$agg['confirmed_no_call_turns'],
            'state'                   => $cost_state,
            'total_calls'             => $total_calls,
            'priced_calls'            => $priced_calls,
            'table_priced_calls'      => (int)$agg['table_priced_calls'],
            'fx_covered_calls'        => $fx_covered_calls,
            'provider_accurate_calls' => (int)$agg['provider_accurate_calls'],
            'missing_rate_calls'      => (int)$agg['missing_rate_calls'],
            'missing_token_calls'     => (int)$agg['missing_token_calls'],
            'fx_missing_calls'        => max(0, $priced_calls - $fx_covered_calls),
            'unpriced_models'         => $agg['unpriced_models'],
            'pricing_coverage_pct'    => $total_calls > 0 ? round(($priced_calls / $total_calls) * 100.0, 1) : null,
            'fx_coverage_pct'         => $priced_calls > 0 ? round(($fx_covered_calls / $priced_calls) * 100.0, 1) : null,
            'token_accuracy_pct'      => $total_calls > 0 ? round(((int)$agg['provider_accurate_calls'] / $total_calls) * 100.0, 1) : null,
            'in_tokens'               => (int)$agg['in_tokens'],
            'cached_tokens'           => (int)$agg['cached_tokens'],
            'out_tokens'              => (int)$agg['out_tokens'],
            'priced_in_tokens'        => (int)$agg['priced_in_tokens'],
            'priced_cached_tokens'    => (int)$agg['priced_cached_tokens'],
            'priced_out_tokens'       => (int)$agg['priced_out_tokens'],
            'est_usd'                 => $est_usd,
            'est_jpy'                 => $est_jpy,
            'cost_per_question_usd'   => $cost_per_question_usd,
            'cost_per_question_jpy'   => $cost_per_question_jpy,
            'cost_per_reply_jpy'      => $cost_per_reply_jpy,
            'cost_per_session_jpy'    => $cost_per_session_jpy,
            'cost_per_reply_usd'      => $cost_per_reply_usd,
            'cost_per_session_usd'    => $cost_per_session_usd,
            'fx_sources'              => $agg['fx_sources'],
            'fx_carried_forward_used' => (bool)$agg['fx_carried_forward_used'],
            'fx_provisional_dates'    => $agg['fx_provisional_dates'],
            'by_model'                => $by_model_out,
            'by_day'                  => $agg['by_day'],
            'prior_state'             => $prior_cost_state,
            'prior_est_jpy'           => ((int)$prior_agg['priced_calls'] > 0 && (int)$prior_agg['fx_covered_calls'] > 0) ? (float)$prior_agg['jpy'] : null,
            'comparison'              => $cost_comparison,
        ],
        'trend_bars'     => $trend_bars,
        'cost_bars'      => $cost_bars,
        'hourly_jst'     => $hourly_counts,
        'topics'         => $topics,
    ];

    if (!$bypass_cache && function_exists('set_transient')) {
        set_transient($cache_key, $result, 300);
    }

    return $result;
}

/**
 * v0.7.0: Monthly usage & estimated-cost trend (last N completed JST calendar months + current month to date).
 * Bounded: one GROUP BY month count query + the shared bounded cost aggregator + one coverage query.
 */
function aisd_build_monthly_trend($traffic_scope = 'customer', $months = 6, $opts = []) {
    global $wpdb;
    $traffic_scope = in_array($traffic_scope, ['customer', 'all_non_admin', 'internal', 'external', 'unknown', 'all'], true) ? $traffic_scope : 'customer';
    $months = max(1, min(12, (int)$months));
    $tz_jst = new DateTimeZone('Asia/Tokyo');
    $tz_utc = new DateTimeZone('UTC');
    $ref = (isset($opts['reference_today_jst']) && aisd_is_valid_ymd((string)$opts['reference_today_jst'])) ? (string)$opts['reference_today_jst'] : null;
    $today = $ref !== null ? new DateTimeImmutable($ref . ' 00:00:00', $tz_jst) : new DateTimeImmutable('today', $tz_jst);
    $this_month = $today->modify('first day of this month');
    $start = $this_month->modify('-' . $months . ' months');
    $end = $this_month->modify('+1 month');
    $from_utc = $start->setTimezone($tz_utc)->format('Y-m-d H:i:s');
    $to_utc = $end->setTimezone($tz_utc)->format('Y-m-d H:i:s');

    $cache_ver = (string)get_option('aisd_report_cache_ver', '1');
    $cache_key = 'aisd_mon7_' . md5(AISD_PLUGIN_VERSION . '|' . $cache_ver . '|' . $today->format('Y-m-d') . '|' . $months . '|' . $traffic_scope);
    $bypass = !empty($opts['bypass_cache']);
    if (!$bypass && function_exists('get_transient')) {
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $turns_table = aisd_live_table();
    $traffic_sql = aisd_traffic_scope_sql($traffic_scope);
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE_FORMAT(DATE_ADD(created_utc, INTERVAL 9 HOUR), '%%Y-%%m') AS m_jst, COUNT(*) AS n
             FROM `{$turns_table}`
             WHERE data_env = %s AND scope = %s AND status IN ('completed','failed','interrupted')
               AND created_utc >= %s AND created_utc < %s{$traffic_sql}
             GROUP BY m_jst",
            'live',
            'chatbot',
            $from_utc,
            $to_utc
        ),
        ARRAY_A
    ) ?: [];
    $counts = [];
    foreach ($rows as $r) {
        $counts[(string)$r['m_jst']] = (int)$r['n'];
    }

    $agg = aisd_aggregate_api_costs($from_utc, $to_utc, $traffic_scope);
    $days_total = (int)$start->diff($end)->days;
    $activity = aisd_get_activity_days($from_utc, $to_utc);
    $cov = aisd_get_coverage_series($start->format('Y-m-d'), $days_total, $today->format('Y-m-d'), $activity);

    $out = [];
    for ($i = 0; $i <= $months; $i++) {
        $m_start = $start->modify('+' . $i . ' months');
        $mk = $m_start->format('Y-m');
        $m = [
            'month' => $mk, 'label' => $m_start->format('Y年n月'), 'in_progress' => ($mk === $this_month->format('Y-m')),
            'submitted' => $counts[$mk] ?? 0, 'calls' => 0, 'priced' => 0, 'fx_covered' => 0, 'jpy' => 0.0,
            'days' => 0, 'complete_days' => 0, 'partial_days' => 0, 'no_data_days' => 0,
        ];
        foreach ($cov['days_map'] as $dk => $st) {
            if (strpos($dk, $mk . '-') !== 0 || $st === 'future') {
                continue;
            }
            $m['days']++;
            if ($st === 'complete') {
                $m['complete_days']++;
            } elseif ($st === 'no_data') {
                $m['no_data_days']++;
            } else {
                $m['partial_days']++;
            }
        }
        foreach ($agg['by_day'] as $dk => $bd) {
            if (strpos($dk, $mk . '-') === 0) {
                $m['calls'] += (int)$bd['calls'];
                $m['priced'] += (int)$bd['priced'];
                $m['fx_covered'] += (int)$bd['fx_covered'];
                $m['jpy'] += (float)$bd['jpy'];
            }
        }
        $has_any = ($m['complete_days'] + $m['partial_days']) > 0 || $m['submitted'] > 0;
        $m['usage_state'] = !$has_any ? 'no_data' : (($m['complete_days'] === $m['days'] && $m['days'] > 0 && !$m['in_progress']) ? ($m['submitted'] > 0 ? 'complete' : 'zero') : 'partial');
        $m['est_jpy'] = (!$has_any) ? null : (($m['calls'] === 0) ? ($m['usage_state'] === 'zero' ? 0.0 : null) : (($m['fx_covered'] > 0) ? $m['jpy'] : null));
        $m['pricing_partial'] = ($m['priced'] < $m['calls'] || $m['fx_covered'] < $m['priced']
            || ($m['submitted'] > 0 && $m['calls'] === 0));
        foreach ($agg['missing_by_day'] as $date => $missing) {
            if ($missing > 0 && strpos($date, $mk . '-') === 0) {
                $m['pricing_partial'] = true;
                break;
            }
        }
        $m['cost_per_question_jpy'] = ($m['est_jpy'] !== null && $m['submitted'] > 0 && !$m['pricing_partial'] && $m['usage_state'] === 'complete') ? $m['est_jpy'] / $m['submitted'] : null;
        $out[] = $m;
    }

    if (!$bypass && function_exists('set_transient')) {
        set_transient($cache_key, $out, 300);
    }
    return $out;
}
