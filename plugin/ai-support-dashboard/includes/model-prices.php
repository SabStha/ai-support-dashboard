<?php
/**
 * Model prices come from AI Engine (MWAI_OPENAI_MODELS via the mwai_openai_models filter),
 * not from a list typed into this plugin.
 *
 * Once a day (and on activation) the current AI Engine price of every per-token OpenAI model is
 * compared with the plugin's effective-dated rate table. When it is new or different, a row
 * effective from today (JST) is added, so past calls keep the price of their own date.
 * AI Engine updates its own price list with each AI Engine release.
 */
defined('ABSPATH') || exit;

/** [model => [in, cached, out]] per 1M tokens, from AI Engine. Empty when AI Engine is absent. */
function aisd_ai_engine_prices() {
    if (!defined('MWAI_OPENAI_MODELS')) return [];
    $out = [];
    foreach ((array)apply_filters('mwai_openai_models', MWAI_OPENAI_MODELS) as $m) {
        if (!is_array($m) || ($m['type'] ?? '') !== 'token' || !is_string($m['model'] ?? null)) continue;
        if (!is_numeric($m['unit'] ?? null) || abs((float)$m['unit'] - 1e-6) > 1e-12) continue;
        $p = $m['price'] ?? null;
        if (is_numeric($p)) {                                  // embeddings: one input price
            $out[$m['model']] = [(float)$p, (float)$p, 0.0];
        } elseif (is_array($p) && is_numeric($p['in'] ?? null) && is_numeric($p['out'] ?? null)) {
            $in = (float)$p['in'];
            $out[$m['model']] = [$in, is_numeric($p['cached'] ?? null) ? (float)$p['cached'] : $in, (float)$p['out']];
        }                                                      // realtime / audio / video: not per-token text, skipped
    }
    return $out;
}

/** @return int|null rows added or changed today, null when AI Engine prices are unavailable. */
function aisd_sync_ai_engine_prices() {
    $prices = aisd_ai_engine_prices();
    if (!$prices || !function_exists('aisd_upsert_model_rate')) return null;
    $today = wp_date('Y-m-d', null, new DateTimeZone('Asia/Tokyo'));
    $rows = aisd_get_effective_rates();
    $note = 'AI Engine ' . (defined('MWAI_VERSION') ? MWAI_VERSION : '');
    $changed = 0;
    foreach ($prices as $model => [$in, $cached, $out]) {
        $cur = null;
        foreach ($rows as $r) {                                // newest first; exact model only
            if ($r['model_prefix'] === $model && $r['effective_from'] <= $today) { $cur = $r; break; }
        }
        $same = $cur && abs($cur['in_per_1m'] - $in) < 1e-6 && abs($cur['cached_in_per_1m'] - $cached) < 1e-6 && abs($cur['out_per_1m'] - $out) < 1e-6;
        if (!$same && aisd_upsert_model_rate($model, $today, $in, $cached, $out, $note)) $changed++;
    }
    update_option('aisd_price_sync', ['day' => $today, 'source' => $note, 'models' => count($prices), 'changed' => $changed], false);
    if ($changed && function_exists('aisd_invalidate_report_cache')) aisd_invalidate_report_cache();
    return $changed;
}

/** Sync when the day or the AI Engine version changed since the last sync. */
function aisd_maybe_sync_ai_engine_prices() {
    $last = get_option('aisd_price_sync', []);
    $today = wp_date('Y-m-d', null, new DateTimeZone('Asia/Tokyo'));
    $ver = 'AI Engine ' . (defined('MWAI_VERSION') ? MWAI_VERSION : '');
    if (($last['day'] ?? '') !== $today || ($last['source'] ?? '') !== $ver) aisd_sync_ai_engine_prices();
}
// Daily background task (already scheduled and cleared by the plugin), plus administrators as a fallback.
add_action('aisd_daily_maintenance', 'aisd_maybe_sync_ai_engine_prices');
add_action('admin_init', static function () {
    if (current_user_can('manage_options')) aisd_maybe_sync_ai_engine_prices();
});

/** Read-only list for the settings page: latest effective price of each model. */
function aisd_render_price_table() {
    $sync = get_option('aisd_price_sync', []);
    echo '<p class="aisd-set-sub">単価は AI Engine のモデル一覧から毎日取得します（' . esc_html(($sync['source'] ?? '') !== '' ? $sync['source'] . ' · ' . ($sync['day'] ?? '') . ' 確認' : 'まだ取得していません') . '）。価格改定は AI Engine の更新で反映されます。過去の記録には、その日に有効だった単価を使います。</p>';
    $latest = [];
    foreach (aisd_get_effective_rates() as $r) if (!isset($latest[$r['model_prefix']])) $latest[$r['model_prefix']] = $r;
    if (!$latest) { echo '<p>データなし</p>'; return; }
    ksort($latest);
    echo '<details class="aisd-set-sub-group"><summary>適用中の単価（米ドル / 100万トークン）· ' . count($latest) . ' モデル</summary><div class="aisd-scroll" tabindex="0" role="region" aria-label="モデル単価"><table class="widefat striped"><thead><tr><th>モデル</th><th>入力</th><th>キャッシュ入力</th><th>出力</th><th>適用開始</th><th>取得元</th></tr></thead><tbody>';
    foreach ($latest as $m => $r) {
        echo '<tr><td>' . esc_html($m) . '</td><td>' . esc_html((float)$r['in_per_1m']) . '</td><td>' . esc_html((float)$r['cached_in_per_1m']) . '</td><td>' . esc_html((float)$r['out_per_1m']) . '</td><td>' . esc_html($r['effective_from']) . '</td><td>' . esc_html(str_starts_with((string)$r['notes'], 'AI Engine') ? $r['notes'] : '旧既定値') . '</td></tr>';
    }
    echo '</tbody></table></div></details>';
}
