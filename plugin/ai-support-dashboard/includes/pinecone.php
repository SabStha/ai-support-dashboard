<?php
/**
 * Pinecone knowledge-search usage (moved from the lab mu-plugin knowledge-lab.php).
 *
 * - Index hosts come from AI Engine's own settings (mwai_options.embeddings_envs, type "pinecone",
 *   field "server"). Nothing about the index is typed into this file.
 * - Counts only what this site sends: usage.readUnits from Pinecone responses and usage.total_tokens
 *   from OpenAI embedding responses. Organization-wide usage is not available through the API on
 *   Starter/Standard plans (Admin API usage export is Enterprise only), so it is not shown here.
 * - Stores counters and HTTP status only: never text, vectors, keys or headers.
 */
defined('ABSPATH') || exit;

const AISD_PC_PREFIX = 'aisd_pc_';

/** Pinecone environments configured in AI Engine: [id => host]. */
function aisd_pc_envs() {
    $opts = get_option('mwai_options', []);
    $envs = [];
    foreach ((array)($opts['embeddings_envs'] ?? []) as $env) {
        if (!is_array($env) || ($env['type'] ?? '') !== 'pinecone') continue;
        $host = strtolower((string)wp_parse_url('https://' . preg_replace('#^https?://#i', '', (string)($env['server'] ?? '')), PHP_URL_HOST));
        if ($host !== '' && str_ends_with($host, '.pinecone.io')) $envs[(string)($env['id'] ?? '')] = $host;
    }
    return $envs;
}

function aisd_pc_configured() {
    return (bool)aisd_pc_envs();
}

/** Is any AI Engine chatbot pointed at one of the Pinecone environments? */
function aisd_pc_chatbot_linked() {
    $envs = aisd_pc_envs();
    foreach ((array)get_option('mwai_chatbots', []) as $bot) {
        if (is_array($bot) && isset($envs[(string)($bot['embeddingsEnvId'] ?? '')])) return true;
    }
    return false;
}

/** Counters use the UTC calendar month: Pinecone states billing dates in UTC (exact quota reset time not documented). */
function aisd_pc_month() {
    return gmdate('Y-m');
}

function aisd_pc_total($key, $month = null) {
    $v = get_option(AISD_PC_PREFIX . 'month_' . ($month ?? aisd_pc_month()) . '_' . $key, null);
    return $v === null ? null : (int)$v;
}

function aisd_pc_record($key, $row) {
    global $wpdb;
    update_option(AISD_PC_PREFIX . 'last_' . $key, $row, false);
    if (($row['code'] ?? 0) !== 200 || !is_numeric($row['units'] ?? null)) return;
    $units = (int)ceil((float)$row['units']);
    $name = AISD_PC_PREFIX . 'month_' . aisd_pc_month() . '_' . $key;
    $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload)
        VALUES (%s,%d,'no') ON DUPLICATE KEY UPDATE option_value=CAST(option_value AS UNSIGNED)+%d",
        $name, $units, $units));
    wp_cache_delete($name, 'options');
    wp_cache_delete('notoptions', 'options');
    if (get_option(AISD_PC_PREFIX . 'since') === false) add_option(AISD_PC_PREFIX . 'since', substr($row['time'], 0, 10), '', false);
}

add_action('http_api_debug', static function ($response, $context, $class, $args, $url) {
    if ($context !== 'response' || is_wp_error($response)) return;
    $host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));
    $path = (string)wp_parse_url($url, PHP_URL_PATH);
    if ($host === 'api.openai.com' && $path === '/v1/embeddings') $key = 'embedding';
    elseif (in_array($host, aisd_pc_envs(), true)) $key = 'query';
    else return;
    $data = json_decode(wp_remote_retrieve_body($response), true);
    $units = $key === 'embedding' ? ($data['usage']['total_tokens'] ?? null) : ($data['usage']['readUnits'] ?? null);
    if ($key === 'query' && $units === null) return; // describe_index_stats etc. carry no read units
    $info = ['time' => wp_date('Y-m-d H:i:s', null, new DateTimeZone('Asia/Tokyo')), 'code' => (int)wp_remote_retrieve_response_code($response), 'units' => $units];
    if (isset($data['matches']) && is_array($data['matches'])) $info['matches'] = count($data['matches']);
    aisd_pc_record($key, $info);
}, 10, 5);

/** One-time copy of counters recorded by the old lab mu-plugin (eng95_*). */
add_action('admin_init', static function () {
    global $wpdb;
    if (!current_user_can('manage_options') || get_option(AISD_PC_PREFIX . 'migrated')) return;
    $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'eng95\\_%'", ARRAY_A);
    $months = [];
    foreach ((array)$rows as $r) {
        if (preg_match('/^eng95_month_(\d{4}-\d{2})_(query|embedding)$/', $r['option_name'], $m)) {
            add_option(AISD_PC_PREFIX . 'month_' . $m[1] . '_' . $m[2], (int)$r['option_value'], '', false);
            $months[] = $m[1];
        } elseif (preg_match('/^eng95_last_(query|embedding)$/', $r['option_name'], $m)) {
            add_option(AISD_PC_PREFIX . 'last_' . $m[1], maybe_unserialize($r['option_value']), '', false);
        }
    }
    if ($months && get_option(AISD_PC_PREFIX . 'since') === false) {
        sort($months);
        add_option(AISD_PC_PREFIX . 'since', $months[0], '', false); // month precision: exact first day unknown
    }
    add_option(AISD_PC_PREFIX . 'migrated', 1, '', false);
});

function aisd_pc_since_label() {
    $s = (string)get_option(AISD_PC_PREFIX . 'since', '');
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return sprintf('%d年%d月%d日から', $m[1], $m[2], $m[3]);
    if (preg_match('/^(\d{4})-(\d{2})$/', $s, $m)) return sprintf('%d年%d月から', $m[1], $m[2]);
    return 'まだ記録がありません。最初の検索から';
}

/** KPI card on the dashboard summary row. */
function aisd_pc_card() {
    $month = aisd_pc_month();
    $ru = aisd_pc_total('query');
    echo '<div class="ad-pinecone"><span>Pinecone 読み取り量<i>' . esc_html($month) . ' UTC · 今月</i></span><strong>'
        . ($ru === null ? 'データなし' : esc_html(number_format($ru)) . ' <em>RU</em>')
        . '</strong><small>このサイトの記録のみ</small></div>';
}

/** Knowledge-search panel. */
function aisd_pc_panel() {
    $month = aisd_pc_month();
    $ru = aisd_pc_total('query');
    $tokens = aisd_pc_total('embedding');
    $cfg = aisd_lab_settings();
    echo '<div class="ad-label"><h2>ナレッジ検索</h2><span>' . esc_html($month) . ' （UTC 月） · このサイトのみ</span></div>';
    echo '<div class="aisd-kpis"><div><span>Pinecone 読み取り量</span><strong>' . ($ru === null ? 'データなし' : esc_html(number_format($ru)) . ' RU') . '</strong>';
    if ($ru !== null) {
        $pct = 100 * $ru / max(1, $cfg['ru']);
        echo '<small>月間上限 ' . esc_html(number_format($cfg['ru'])) . ' RU の ' . esc_html(number_format($pct, 4)) . '% 相当</small>';
        if ($pct >= $cfg['alert']) echo '<p role="alert">設定した警告しきい値に達しました。Pinecone Console でご確認ください。</p>';
    }
    echo '</div><div><span>OpenAI 埋め込み</span><strong>' . ($tokens === null ? 'データなし' : esc_html(number_format($tokens)) . ' トークン') . '</strong><small>Pinecone 枠の対象外</small></div></div>';
    echo '<p>今月の記録のみ · このサイトに限った集計です。組織全体の利用量や残り枠は含みません。</p>';
    echo '<p>' . esc_html($month) . '（UTC 月） · ' . (aisd_pc_chatbot_linked() ? 'チャットボットで Pinecone を使用中' : 'チャットボットで Pinecone 未選択') . '</p>';
    echo '<p>OpenAI が質問をベクトル化します。Pinecone の埋め込み枠は消費しません。</p>';
    echo '<p>RU は検索でデータを読み取る量の単位です。API は小数を切り上げるため、表示の合計は実際の消費量と異なる場合があります。</p>';
    echo '<details><summary>Pinecone ' . esc_html($cfg['plan']) . ' の利用上限と集計範囲</summary><div class="aisd-scroll" tabindex="0" role="region" aria-label="利用上限">
    <table class="widefat striped"><thead><tr><th>項目</th><th>上限（設定値）</th><th>このサイトでの用途</th></tr></thead><tbody>
    <tr><td>読み取り</td><td>月 ' . esc_html(number_format($cfg['ru'])) . ' RU</td><td>関連する資料の検索</td></tr>
    <tr><td>書き込み</td><td>月 ' . esc_html(number_format($cfg['wu'])) . ' WU</td><td>集計対象外</td></tr>
    <tr><td>ストレージ</td><td>' . esc_html(number_format($cfg['gb'])) . ' GB</td><td>保存済みのベクトルなど</td></tr>
</tbody></table></div>
    <p>' . esc_html(aisd_pc_since_label()) . 'このサイトで記録した検索と埋め込みを集計。他のアプリの利用は含みません。上限は「システム設定」で入力した目安です。契約プランと組織全体の使用量・残り枠は <a href="https://app.pinecone.io/" target="_blank" rel="noopener noreferrer">Pinecone Console の Usage</a> で確認してください。 <a href="https://www.pinecone.io/pricing/" target="_blank" rel="noopener noreferrer">料金表</a></p></details>';
    echo '<details><summary>直近の通信結果（各サービスの最終記録）</summary>';
    $any = false;
    foreach (['embedding' => 'OpenAI 埋め込み', 'query' => 'Pinecone 検索'] as $key => $label) {
        $row = get_option(AISD_PC_PREFIX . 'last_' . $key);
        if (!is_array($row)) continue;
        $any = true;
        echo '<p>' . esc_html($label . ' · ' . ($row['units'] ?? '—') . ($key === 'embedding' ? ' トークン' : ' RU · 検索候補 ' . ($row['matches'] ?? '—') . '件') . ' · ' . $row['time'] . ' JST · HTTP ' . (int)$row['code']) . '</p>';
    }
    if (!$any) echo '<p>データなし</p>';
    echo '</details>';
}
