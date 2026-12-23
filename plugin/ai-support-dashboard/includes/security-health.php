<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shared-Login Privacy & Security Configuration Health Checks (F-04, F-09, F-03).
 * Reads ONLY the single boolean `chatbot_discussions` from `mwai_options` — NEVER accesses
 * `ai_envs`, `apikey`, or any provider credential fields.
 */
function aisd_get_security_health_status() {
    $mwai_raw = get_option('mwai_options', null);
    $discussions_enabled = null; // null = AI Engine options not present / unverified
    if (is_array($mwai_raw)) {
        $discussions_enabled = !empty($mwai_raw['chatbot_discussions']);
    }

    $hmac_source = aisd_hmac_secret_source();
    $kill_switch = aisd_is_kill_switch_active();
    $content_mode = aisd_get_content_collection_mode();
    $net_cfg = get_option('aisd_network_config', []);
    $proxy_count = (is_array($net_cfg) && !empty($net_cfg['trusted_proxies']) && is_array($net_cfg['trusted_proxies']))
        ? count($net_cfg['trusted_proxies'])
        : 0;

    return [
        'discussions_enabled' => $discussions_enabled,
        'hmac_source'         => $hmac_source, // 'constant' | 'db_option' | 'missing'
        'kill_switch_active'  => $kill_switch,
        'content_mode'        => $content_mode,
        'trusted_proxy_count' => $proxy_count,
    ];
}

/**
 * Renders a high-severity admin security alert if Meow Discussions is enabled under shared logins (F-04)
 * or if HMAC secret is missing (F-09).
 */
function aisd_render_security_banners($lang = 'en') {
    $st = aisd_get_security_health_status();
    if ($st['discussions_enabled'] === true) {
        if ($lang === 'ja') {
            echo '<p class="notice notice-warning inline">AI Engine の会話履歴が有効です。共有アカウントで履歴を閲覧できる場合は、同じアカウントの利用者間で会話が表示されることがあります。このプラグインは会話本文を保存しません。</p>';
        } else {
            echo '<p class="notice notice-warning inline">AI Engine Discussions is enabled. People sharing an account can share its visible history. AISD collects metadata only.</p>';
        }
    }
    if ($st['hmac_source'] !== 'constant') {
        if ($lang === 'ja') {
            echo '<div class="aisd-security-warn" role="status"><strong>【HMAC鍵未設定】</strong> 有効なセッション識別用HMACシークレット（<code>wp-config.php</code> の <code>AISD_HMAC_SECRET</code>、32文字以上のランダム値）が設定されていないため、データ収集を停止しています（チャットボット自体は通常どおり動作します）。設定後、管理者が収集を明示的に有効化するまで収集は再開しません。</div>';
        } else {
            echo '<div class="notice notice-warning inline"><p><strong>[HMAC Secret Not Configured — Collection Blocked]</strong> A valid externally configured <code>AISD_HMAC_SECRET</code> (&ge;32 random characters, <code>wp-config.php</code>) is required. Collection is blocked (the chatbot keeps working) and must be explicitly re-enabled by an administrator after configuration.</p></div>';
        }
    }
}

/**
 * v0.7.0 — Mandatory security conditions for collection. While any blocker exists, the effective collection
 * mode is 'disabled' and any existing collection authorization is revoked (see aisd_get_collection_mode).
 */
function aisd_collection_blockers($acknowledge_discussions = false) {
    $st = aisd_get_security_health_status();
    $b = [];
    $authorization = aisd_collection_authorization();
    if ($st['discussions_enabled'] === true && $acknowledge_discussions !== true
        && ($authorization['discussions_acknowledged'] ?? false) !== true) {
        $b['discussions_ack_required'] = '会話履歴が有効です。共有アカウントの履歴閲覧範囲を確認し、メタデータの収集を許可してください。';
    }
    if ($st['hmac_source'] !== 'constant') {
        $b['hmac_not_configured'] = 'wp-config.php に有効な AISD_HMAC_SECRET（32文字以上のランダム値）が設定されていません。';
    }
    return $b;
}

/**
 * v0.7.0 — Explicit collection authorization.
 * Collection runs only if an administrator with aisd_manage_settings explicitly enabled it while every
 * mandatory check passed. The record is revoked whenever a blocker appears or collection is disabled,
 * so fixing an unsafe configuration never re-activates collection by itself.
 */
function aisd_collection_authorization() {
    $a = get_option('aisd_collection_authorization', null);
    if (!is_array($a) || !in_array($a['mode'] ?? '', ['admin_only', 'all_users'], true) || (int)($a['by'] ?? 0) <= 0) {
        return null;
    }
    return $a;
}

/**
 * Drops this process's cached copies of the collection-state options so the next read/write uses the database.
 * Another request (e.g. a chatbot request that detected a blocker) may have changed them since they were cached.
 */
function aisd_refresh_collection_state_cache() {
    foreach (['aisd_collection_authorization', 'aisd_collection_mode', 'aisd_live_enabled'] as $o) {
        wp_cache_delete($o, 'options');
    }
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
}

/** Returns true only when the authorization is verified as stored; false (and audit-logs) when blocked, not permitted or not persisted. */
function aisd_authorize_collection($mode, $user_id, $acknowledge_discussions = false) {
    $mode = (string)$mode;
    $user_id = (int)$user_id;
    if (!in_array($mode, ['admin_only', 'all_users'], true)) {
        return false;
    }
    $discussions_enabled = aisd_get_security_health_status()['discussions_enabled'] === true;
    $acknowledge_discussions = $discussions_enabled && $acknowledge_discussions === true;
    $blockers = aisd_collection_blockers($acknowledge_discussions);
    if ($discussions_enabled && !$acknowledge_discussions) {
        $blockers['discussions_ack_required'] = true;
    }
    if ($user_id <= 0 || !user_can($user_id, 'aisd_manage_settings') || $blockers || aisd_is_kill_switch_active()) {
        aisd_audit_log('collection_blocked', 'settings', 'aisd_collection_mode',
            'requested=' . $mode . ' user=' . $user_id . ' blockers=' . implode(',', array_keys($blockers)) . (aisd_is_kill_switch_active() ? ',kill_switch' : ''));
        return false;
    }
    aisd_refresh_collection_state_cache();
    update_option('aisd_collection_authorization', [
        'mode' => $mode,
        'by' => $user_id,
        'at_utc' => gmdate('Y-m-d H:i:s'),
        'discussions_acknowledged' => $acknowledge_discussions,
    ], false);
    update_option('aisd_collection_mode', $mode, false);
    update_option('aisd_live_enabled', 1, false);
    aisd_refresh_collection_state_cache();
    $stored = aisd_collection_authorization();
    if (!$stored || $stored['mode'] !== $mode || (int)$stored['by'] !== $user_id
        || ($stored['discussions_acknowledged'] ?? null) !== $acknowledge_discussions
        || get_option('aisd_collection_mode') !== $mode || aisd_collection_blockers()) {
        aisd_audit_log('collection_blocked', 'settings', 'aisd_collection_mode', 'requested=' . $mode . ' user=' . $user_id . ' not_persisted');
        return false;
    }
    aisd_audit_log('collection_authorized', 'settings', 'aisd_collection_mode', 'mode=' . $mode . ' user=' . $user_id . ' discussions_acknowledged=' . (int)$acknowledge_discussions);
    return true;
}

function aisd_revoke_collection_authorization($reason) {
    aisd_refresh_collection_state_cache();
    $had = get_option('aisd_collection_authorization', null) !== null;
    delete_option('aisd_collection_authorization');
    update_option('aisd_collection_mode', 'disabled', false);
    update_option('aisd_live_enabled', 0, false);
    aisd_refresh_collection_state_cache();
    if ($had) {
        aisd_audit_log('collection_authorization_revoked', 'settings', 'aisd_collection_mode', 'reason=' . substr(preg_replace('/[^a-z0-9_,=-]/i', '', (string)$reason), 0, 120));
    }
}

/**
 * v0.7.0 — Initial configuration & system health checks (read-only, no outbound requests).
 * Levels: block (collection stopped), warn (works but incomplete / not production-grade), ok, info.
 */
function aisd_get_setup_checks() {
    global $wpdb;
    $st = aisd_get_security_health_status();
    $c = [];
    $add = function ($key, $level, $label, $detail) use (&$c) {
        $c[] = ['key' => $key, 'level' => $level, 'label' => $label, 'detail' => $detail];
    };

    $tables = [aisd_live_table(), aisd_api_calls_table(), aisd_model_rates_table(), aisd_fx_rates_table(), aisd_coverage_table(), aisd_audit_log_table()];
    $missing_t = [];
    foreach ($tables as $t) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) !== $t) {
            $missing_t[] = $t;
        }
    }
    $schema_ok = (get_option('aisd_live_schema') === AISD_SCHEMA_VERSION && !$missing_t);
    $add('schema', $schema_ok ? 'ok' : 'block', 'データベース構成', $schema_ok ? 'スキーマ ' . AISD_SCHEMA_VERSION . '・必要テーブル 6/6' : 'スキーマ未完了または不足テーブルあり（プラグインを再有効化してください）');

    $engine = class_exists('Meow_MWAI_Core') || defined('MWAI_VERSION');
    $add('ai_engine', $engine ? 'ok' : 'warn', 'AI Engine', $engine ? '有効' : 'AI Engine が有効ではありません（収集元がないため記録されません）');

    if ($st['discussions_enabled'] === true) {
        $ack = (aisd_collection_authorization()['discussions_acknowledged'] ?? false) === true;
        $add('discussions', $ack ? 'info' : 'block', 'AI Engine Discussions', $ack
            ? '有効：メタデータ収集を許可済み'
            : '有効：共有アカウントの履歴閲覧範囲の確認と収集許可が必要');
    } elseif ($st['discussions_enabled'] === null) {
        $add('discussions', 'warn', 'AI Engine Discussions', 'AI Engine 設定を確認できません');
    } else {
        $add('discussions', 'ok', 'AI Engine Discussions', '無効');
    }

    if ($st['hmac_source'] === 'constant') {
        $add('hmac', 'ok', 'HMACシークレット', 'wp-config.php の AISD_HMAC_SECRET を使用');
    } elseif ($st['hmac_source'] === 'invalid_constant') {
        $add('hmac', 'block', 'HMACシークレット', 'AISD_HMAC_SECRET が無効（32文字未満・単純すぎる・説明用の例文のまま）：収集停止');
    } elseif ($st['hmac_source'] === 'db_option_ignored') {
        $add('hmac', 'block', 'HMACシークレット', 'v0.6.0 のDB保存鍵は v0.7.0 では使用しません。wp-config.php に AISD_HMAC_SECRET を設定してください（手順書「鍵の移行」参照）：収集停止');
    } else {
        $add('hmac', 'block', 'HMACシークレット', '未設定：wp-config.php に AISD_HMAC_SECRET を設定するまで収集停止');
    }

    if (aisd_is_kill_switch_active()) {
        $add('kill_switch', 'info', '緊急停止スイッチ', 'AISD_COLLECTION_KILL_SWITCH により収集停止中');
    }

    $content = aisd_get_content_collection_mode();
    $add('content_mode', $content === 'metadata_only' ? 'ok' : 'warn', '本文の保存', $content === 'metadata_only' ? 'メタデータのみ（本文は保存しない）' : '匿名化済み本文を保存中（承認済みであることを確認してください）');

    $effective = aisd_get_collection_mode();   // may revoke an authorization if a blocker exists
    $auth = aisd_collection_authorization();
    $blockers = aisd_collection_blockers();
    $labels = ['disabled' => '停止', 'admin_only' => '管理者のみ', 'all_users' => '全利用者'];
    if ($blockers) {
        $add('collection', 'block', '収集', '停止中：必須チェック未完了（' . count($blockers) . '件）。解消後、管理者が明示的に有効化するまで再開しません');
    } elseif (!$auth || $effective === 'disabled') {
        $add('collection', 'info', '収集', '停止中：必須チェックは完了。収集を開始するには、権限のある管理者が収集モードを選択して保存してください');
    } else {
        $u = get_userdata((int)$auth['by']);
        $add('collection', 'ok', '収集', '実行中：' . ($labels[$effective] ?? $effective) . '（' . ($u ? $u->user_login : 'user#' . (int)$auth['by']) . ' が ' . $auth['at_utc'] . ' UTC に有効化）');
    }

    $net = get_option('aisd_network_config', []);
    $net_ok = is_array($net) && !empty($net['verified']) && !empty($net['ranges']);
    $add('network', $net_ok ? 'ok' : 'warn', '社内ネットワーク範囲', $net_ok ? '登録・確認済み' : '未登録または未確認：管理者以外のアクセスはすべて「判別不能」になります');

    $cron_ok = wp_next_scheduled('aisd_hourly_coverage_heartbeat') && wp_next_scheduled('aisd_daily_maintenance');
    $no_wpcron = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
    $add('cron', $cron_ok ? ($no_wpcron ? 'info' : 'ok') : 'warn', '定期処理（データ取得確認）',
        $cron_ok ? ($no_wpcron ? 'DISABLE_WP_CRON 有効：サーバーの cron から wp-cron.php を毎時以上実行してください' : '毎時・毎日の処理が登録済み')
                 : '未登録：プラグインを再有効化してください（データ取得状況が「未取得」になります）');

    $tz_jst = new DateTimeZone('Asia/Tokyo');
    $today = (new DateTimeImmutable('now', $tz_jst))->format('Y-m-d');
    $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-30 days')->format('Y-m-d H:i:s');
    $calls_t = aisd_api_calls_table();
    $models = $wpdb->get_col($wpdb->prepare(
        "SELECT COALESCE(NULLIF(returned_model, ''), requested_model) AS m FROM `{$calls_t}` WHERE data_env = %s AND created_utc >= %s GROUP BY m ORDER BY m LIMIT 50",
        'live',
        $since
    )) ?: [];
    $unpriced = [];
    foreach ($models as $m) {
        if ($m !== '' && aisd_estimate_call_cost_usd($m, $today, 1, 0, 1) === null) {
            $unpriced[] = $m;
        }
    }
    if (!$models) {
        $add('pricing', 'info', 'モデル単価', '直近30日の利用モデルなし');
    } else {
        $add('pricing', $unpriced ? 'warn' : 'ok', 'モデル単価', $unpriced ? '単価未登録：' . implode(', ', $unpriced) . '（この呼び出しは推定費用から除外されます）' : '直近30日の利用モデルはすべて単価登録済み');
    }

    $fx_t = aisd_fx_rates_table();
    $last_fx = (string)$wpdb->get_var($wpdb->prepare("SELECT MAX(rate_date_jst) FROM `{$fx_t}` WHERE data_env = %s", 'live'));
    if ($last_fx === '') {
        $add('fx', 'warn', '為替レート（USD/JPY）', '未登録：円換算できません。設定画面で日付と為替を登録してください');
    } else {
        $age = (int)(new DateTimeImmutable($last_fx, $tz_jst))->diff(new DateTimeImmutable($today, $tz_jst))->format('%r%a');
        $add('fx', $age > 7 ? 'warn' : 'ok', '為替レート（USD/JPY）', '最新登録日 ' . $last_fx . ($age > 7 ? '：7日を超えているため最近の費用は円換算されません' : ''));
    }

    $avatars = (bool)get_option('show_avatars', 1);
    $add('avatars', $avatars ? 'warn' : 'ok', '外部画像（Gravatar）',
        $avatars ? 'WordPress コアのアバター表示が有効：管理画面から secure.gravatar.com へ画像リクエストが発生します（本プラグインではありません）。外部通信を制限する環境では「設定 > ディスカッション > アバターを表示」をオフにしてください'
                 : 'アバター表示オフ（外部画像リクエストなし）');
    return $c;
}

function aisd_render_setup_checks() {
    $checks = aisd_get_setup_checks();
    $sym = ['block' => '✕ 要対応（収集停止）', 'warn' => '△ 要確認', 'ok' => '✓ OK', 'info' => 'ℹ 情報'];
    $blocks = count(array_filter($checks, function ($x) { return $x['level'] === 'block'; }));
    echo '<div class="aisd-setup-checks" data-panel="setup_checks" data-blockers="' . (int)$blocks . '" style="background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:14px 0">';
    echo '<h2 style="margin-top:0">導入前チェック・システム状態</h2>';
    echo '<table class="widefat striped"><thead><tr><th>項目</th><th>状態</th><th>内容</th></tr></thead><tbody>';
    foreach ($checks as $x) {
        echo '<tr data-check="' . esc_attr($x['key']) . '" data-level="' . esc_attr($x['level']) . '"><td>' . esc_html($x['label']) . '</td><td><strong>'
            . esc_html($sym[$x['level']] ?? $x['level']) . '</strong></td><td>' . esc_html($x['detail']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
