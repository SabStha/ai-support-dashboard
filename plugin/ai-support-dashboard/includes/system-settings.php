<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__.'/settings-ui.php';
function aisd_ai_engine_status() {
    $slug = 'ai-engine-pro/ai-engine-pro.php';
    $network = is_multisite() ? get_site_option('active_sitewide_plugins', []) : [];
    if (!in_array($slug, (array)get_option('active_plugins', []), true) && !isset($network[$slug])) {
        return 'AI Engine Pro が有効になっていません';
    }
    $file = WP_PLUGIN_DIR . '/' . $slug;
    $headers = is_readable($file) ? get_file_data($file, ['version' => 'Version']) : [];
    return 'AI Engine Pro ' . ($headers['version'] ?? '（バージョン未確認）') . ' が有効';
}

function aisd_fx_mode_for_submission($requested, $consent, $current, $internal_available) {
    if (!in_array($requested, ['off', 'ecb', 'internal'], true) || ($requested === 'internal' && !$internal_available)) {
        return null;
    }
    if ($requested === 'ecb' && $consent !== '1') {
        return $current === 'ecb' ? 'off' : null;
    }
    return $requested;
}

function aisd_settings_jst_time($value) {
    if (!$value) {
        return '—';
    }
    try {
        $date = is_int($value) ? new DateTimeImmutable('@' . $value) : new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i') . ' JST';
    } catch (Exception $error) {
        return '—';
    }
}

function aisd_parse_network_settings($input) {
    $config = [];
    foreach (['ranges', 'vpn_ranges', 'trusted_proxies'] as $key) {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > 8192) {
            return null;
        }
        $items = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        if ($items === false || count($items) > 100) {
            return null;
        }
        foreach ($items as $range) {
            if (!aisd_parse_cidr($range, $key === 'trusted_proxies' ? 16 : 1, $key === 'trusted_proxies' ? 48 : 1)) {
                return null;
            }
        }
        $config[$key] = array_values(array_unique($items));
    }

    $config['verified'] = ($input['verified'] ?? null) === '1';
    $config['outside'] = ($input['outside'] ?? null) === '1';
    $config['forwarding_verified'] = ($input['forwarding_verified'] ?? null) === '1';
    return $config;
}

add_action('admin_menu', function () {
    add_submenu_page('aisd-report', '管理ダッシュボード', '管理ダッシュボード', 'aisd_view_overview', 'aisd-report', 'aisd_render_management_overview');
    add_submenu_page('aisd-report', 'システム設定', 'システム設定', 'aisd_manage_settings', 'aisd-config', 'aisd_render_system_settings');
});

add_action('admin_post_aisd_config_save', function () {
    if (!aisd_user_can('aisd_manage_settings')) {
        wp_die('権限がありません。', '', ['response' => 403]);
    }
    check_admin_referer('aisd_config_save');
    $op = isset($_POST['operation']) && is_string($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '';
    $updated = true;
    if (in_array($op,['analysis','rate','limits'],true)) {
        $updated=aisd_lab_save($op);
    } elseif ($op === 'authorize') {
        $acknowledged = ($_POST['discussions_acknowledged'] ?? null) === '1';
        $updated = aisd_authorize_collection('all_users', get_current_user_id(), $acknowledged);
    } elseif ($op === 'pause') {
        aisd_revoke_collection_authorization('admin_disabled');
    } elseif ($op === 'network') {
        $config = aisd_parse_network_settings(wp_unslash($_POST));
        if ($config === null) {
            wp_die('IPアドレスまたはCIDRの形式と件数を確認してください。', '', ['response' => 400]);
        }
        update_option('aisd_network_config', $config, false);
        $updated = get_option('aisd_network_config') === $config;
        if ($updated) {
            aisd_audit_log('network_config_saved', 'settings', '', 'verified=' . (int)$config['verified']);
        }
    } elseif ($op === 'fx') {
        $requested = isset($_POST['fx_mode']) && is_string($_POST['fx_mode']) ? sanitize_key(wp_unslash($_POST['fx_mode'])) : '';
        $consent = isset($_POST['fx_consent']) && is_string($_POST['fx_consent']) ? wp_unslash($_POST['fx_consent']) : '';
        $old_mode = get_option('aisd_fx_sync_mode', 'off');
        $mode = aisd_fx_mode_for_submission($requested, $consent, $old_mode, defined('AISD_INTERNAL_FX_FILE'));
        if ($mode === null) {
            wp_die('為替データの取得方式と通信の許可を確認してください。', '', ['response' => 400]);
        }
        update_option('aisd_fx_sync_mode', $mode, false);
        $updated = get_option('aisd_fx_sync_mode', 'off') === $mode;
        if ($updated && ($mode === 'off' || $mode !== $old_mode || !wp_next_scheduled('aisd_fx_sync'))) {
            aisd_schedule_fx_sync($mode);
            aisd_audit_log('fx_sync_mode', 'settings', '', $mode);
        }
    } else {
        wp_die('操作を確認できません。', '', ['response' => 400]);
    }
    aisd_invalidate_report_cache();
    wp_safe_redirect(add_query_arg(['page' => 'aisd-config', 'tab'=>match($op){'analysis'=>'analysis','fx','limits','rate'=>'cost','network'=>'advanced',default=>'data'}, 'updated' => $updated ? '1' : '0'], admin_url('admin.php')));
    exit;
});

add_action('admin_enqueue_scripts', function () {
    if (($_GET['page'] ?? '') !== 'aisd-config' || !aisd_user_can('aisd_manage_settings')) {
        return;
    }
    $main = dirname(__DIR__) . '/ai-support-dashboard.php';
    $dir = dirname(__DIR__) . '/assets/';
    wp_enqueue_style('aisd-settings', plugins_url('assets/system-settings.css', $main), [], AISD_PLUGIN_VERSION . '.' . filemtime($dir . 'system-settings.css'));
    wp_enqueue_script('aisd-settings', plugins_url('assets/system-settings.js', $main), [], AISD_PLUGIN_VERSION . '.' . filemtime($dir . 'system-settings.js'), true);
});

/** Disclosure groups to open for a legacy ?tab= link, a redirect after saving, or ?turn_id= / ?erased=. */
function aisd_settings_open_groups() {
    if (isset($_GET['turn_id']) || ($_GET['erased'] ?? '') === '1') {
        return ['security', 'erase'];
    }
    return [
        'data' => ['data'],
        'cost' => ['cost', 'pinecone'],
        'advanced' => ['network', 'security'],
    ][aisd_native_input('tab')] ?? [];
}

function aisd_settings_group($id, $title, $hint, $open, $class = '') {
    echo '<details class="aisd-set-group ' . esc_attr($class) . '" id="aisd-g-' . esc_attr($id) . '"' . (in_array($id, $open, true) ? ' open data-aisd-focus' : '') . '>';
    echo '<summary><span class="aisd-set-group-title">' . esc_html($title) . '</span><span class="aisd-set-hint">' . esc_html($hint) . '</span></summary><div class="aisd-set-body">';
}

function aisd_render_system_settings() {
    if (!aisd_user_can('aisd_manage_settings')) {
        return;
    }
    $mode = aisd_get_collection_mode();
    $health = aisd_get_security_health_status();
    $fx = get_option('aisd_fx_sync_mode', 'off');
    $status = get_option('aisd_fx_sync_status', []);
    $last_success = get_option('aisd_fx_last_success', []);
    global $wpdb;
    $runtime = $wpdb->get_var($wpdb->prepare(
        'SELECT created_utc FROM `' . aisd_live_table() . '` WHERE data_env=%s AND scope=%s AND status=%s ORDER BY id DESC LIMIT 1',
        'live', 'chatbot', 'completed'
    ));
    $next_sync = wp_next_scheduled('aisd_fx_sync');
    foreach ([0, 1, 2] as $attempt) {
        $pending = wp_next_scheduled('aisd_fx_retry', [$attempt]);
        if ($pending && (!$next_sync || $pending < $next_sync)) {
            $next_sync = $pending;
        }
    }
    $sync_result = '初回同期待ち';
    if ($fx === 'off') {
        $sync_result = '停止中';
    } elseif (($status['mode'] ?? '') === $fx) {
        if (!empty($status['ok'])) {
            $sync_result = '同期成功';
        } elseif (($status['reason'] ?? '') === 'external_blocked') {
            $sync_result = 'WordPress の外部通信ポリシーにより停止。許可は保存済みです';
        } elseif (($status['reason'] ?? '') === 'transport_failed') {
            $sync_result = '通信先に接続できません。許可は保存済みです';
        } else {
            $sync_result = '同期失敗。円換算できない場合は米ドルで表示します';
        }
    }
    $post = admin_url('admin-post.php');
    $network = (array)get_option('aisd_network_config', []);
    $open = aisd_settings_open_groups();
    $tab = aisd_native_input('tab');
    ?>
    <div class="wrap aisd-settings" lang="ja">
      <header class="aisd-set-head">
        <div class="aisd-set-brand"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> AIサポート管理</div>
        <h1>システム設定</h1>
        <p>初回設定後は通常変更不要です。稼働状況の確認と分析の調整に使います。</p>
      </header>
      <hr class="wp-header-end">
      <?php if (($_GET['updated'] ?? '') === '1' || isset($_GET['native'])) { ?><p role="status" class="aisd-set-msg aisd-set-ok">設定を保存しました。</p><?php } ?>
      <?php if (($_GET['updated'] ?? '') === '0') { ?><p role="alert" class="aisd-set-msg aisd-set-error">設定を反映できませんでした。準備状況を確認してください。</p><?php } ?>
      <?php if (($_GET['erased'] ?? '') === '1') { ?><p role="status" class="aisd-set-msg aisd-set-ok">指定した記録の消去を実行しました。</p><?php } ?>

      <section class="aisd-set-section" id="aisd-status" aria-labelledby="aisd-status-h">
        <div class="aisd-set-label"><h2 id="aisd-status-h">稼働状況</h2>
          <a href="<?php echo esc_url(admin_url('admin.php?page=mwai_settings&nekoTab=settings')); ?>">AI Engine の設定を開く</a></div>
        <?php aisd_lab_home($mode, $runtime, $health); ?>
      </section>

      <section class="aisd-set-section" id="aisd-analysis" aria-labelledby="aisd-analysis-h"<?php if ($tab === 'analysis') { echo ' data-aisd-focus'; } ?>>
        <div class="aisd-set-label"><h2 id="aisd-analysis-h">分析設定</h2><span>保存後、選択期間の過去の会話にも反映されます</span></div>
        <?php aisd_lab_analysis(); ?>
      </section>

      <details class="aisd-set-section aisd-set-advanced" id="aisd-advanced"<?php if ($open) { echo ' open'; } ?>>
        <summary><h2>詳細設定</h2><span>初回導入時・運用変更時のみ</span></summary>

        <?php aisd_settings_group('data', 'データ連携・収集許可', 'AI Engine 保存データの読み取り許可', $open); ?>
          <?php aisd_native_settings(); ?>
          <p class="aisd-set-sub">利用情報の収集（開始・停止）は「稼働状況」で操作します。質問・回答の本文は保存しません。</p>
        </div></details>

        <?php aisd_settings_group('cost', '費用・為替', '円換算レートと為替の自動同期', $open); ?>
          <?php aisd_lab_cost(); ?>
          <dl class="aisd-set-facts">
            <div><dt>ECB 通信許可</dt><dd><?php echo $fx === 'ecb' ? '許可済み' : '未許可'; ?></dd></div>
            <div><dt>為替同期</dt><dd><?php echo esc_html($sync_result); ?></dd></div>
            <div><dt>最終成功</dt><dd><?php echo esc_html(aisd_settings_jst_time(($last_success['mode'] ?? '') === $fx ? ($last_success['at'] ?? null) : null)); ?></dd></div>
            <div><dt>次回予定</dt><dd><?php echo esc_html(aisd_settings_jst_time($fx !== 'off' && $next_sync ? (int)$next_sync : null)); ?></dd></div>
            <?php if (($last_success['mode'] ?? '') === $fx && !empty($last_success['through'])) { ?>
            <div><dt>最新観測日</dt><dd><?php echo esc_html($last_success['through']); ?></dd></div>
            <?php } ?>
          </dl>
          <form method="post" action="<?php echo esc_url($post); ?>" class="aisd-set-form">
            <input type="hidden" name="action" value="aisd_config_save">
            <input type="hidden" name="operation" value="fx">
            <?php wp_nonce_field('aisd_config_save'); ?>
            <label class="setting">為替データの取得元
              <select name="fx_mode">
                <option value="off" <?php selected($fx, 'off'); ?>>取得しない</option>
                <option value="ecb" <?php selected($fx, 'ecb'); ?>>ECB 参考為替レート</option>
                <?php if (defined('AISD_INTERNAL_FX_FILE')) { ?><option value="internal" <?php selected($fx, 'internal'); ?>>承認済み社内取込</option><?php } ?>
              </select>
            </label>
            <p><label><input type="checkbox" name="fx_consent" value="1" <?php checked($fx, 'ecb'); ?>> ECB への定期 HTTPS 通信を許可する</label></p>
            <p><button class="button">為替設定を保存</button></p>
          </form>
        </div></details>

        <?php aisd_settings_group('pinecone', 'Pinecone 利用上限', '月間読み取り量の目安と警告しきい値', $open); ?>
          <?php aisd_lab_limits(); ?>
        </div></details>

        <?php aisd_settings_group('network', '利用元の判定', '社内・VPN・プロキシの範囲', $open); ?>
          <p class="aisd-set-sub">ネットワーク管理者から、WordPress に到達する社内・企業VPNの送信元アドレスと、信頼するプロキシの範囲を取得してください。</p>
          <form method="post" action="<?php echo esc_url($post); ?>" class="aisd-set-form">
            <input type="hidden" name="action" value="aisd_config_save">
            <input type="hidden" name="operation" value="network">
            <?php wp_nonce_field('aisd_config_save'); ?>
            <?php foreach (['ranges' => '社内ネットワーク', 'vpn_ranges' => '企業VPNの出口', 'trusted_proxies' => '信頼するプロキシ'] as $key => $label) { ?>
            <p><label><?php echo esc_html($label); ?>（IPv4・IPv6のIPアドレスまたはCIDR、1行に1件）<br>
              <textarea name="<?php echo esc_attr($key); ?>" rows="3" class="large-text code"><?php echo esc_textarea(implode("\n", (array)($network[$key] ?? []))); ?></textarea>
            </label></p>
            <?php } ?>
            <p><label><input type="checkbox" name="forwarding_verified" value="1" <?php checked(!empty($network['forwarding_verified'])); ?>>
              信頼するプロキシが外部からの転送ヘッダーを除去し、接続元を X-Forwarded-For に記録することを確認した
            </label></p>
            <p><label><input type="checkbox" name="verified" value="1" <?php checked(!empty($network['verified'])); ?>>
              登録したIP範囲をネットワーク管理者と確認した
            </label></p>
            <p><label><input type="checkbox" name="outside" value="1" <?php checked(!empty($network['outside'])); ?>>
              確認できたグローバルIPが登録範囲外の場合は社外利用とする
            </label></p>
            <p><button class="button">利用元設定を保存</button></p>
          </form>
        </div></details>

        <?php aisd_settings_group('security', 'セキュリティ・システム診断', '緊急停止の状態と導入前チェック', $open); ?>
          <p>緊急停止：<strong><?php echo $health['kill_switch_active'] ? '発動中' : '未発動'; ?></strong> · 本文を保存しない設定 · 管理権限を分離</p>
          <p class="aisd-set-sub">緊急停止は wp-config.php の定数で管理します。この画面からは発動・解除できません。</p>
          <?php aisd_render_setup_checks(); ?>
        </div></details>

        <p class="aisd-set-divider">元に戻せない操作</p>
        <?php aisd_settings_group('erase', 'データ消去', '記録IDを指定して本文または記録を消去', $open, 'aisd-set-danger'); ?>
          <p>消去対象の記録IDを入力してください。本文のみ消去すると集計値は維持されます。記録を削除すると関連する API 呼び出しも削除されます。</p>
          <?php
          $turn_id = isset($_GET['turn_id']) && is_string($_GET['turn_id']) ? absint($_GET['turn_id']) : 0;
          ?>
          <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="aisd-set-inline">
            <input type="hidden" name="page" value="aisd-config">
            <label>記録ID <input name="turn_id" type="number" min="1" required></label>
            <button class="button">対象を確認</button>
          </form>
          <?php if ($turn_id) { ?>
            <p><strong><?php echo esc_html(sprintf('消去対象の記録ID %d', $turn_id)); ?></strong></p>
            <form method="post" action="<?php echo esc_url($post); ?>">
              <input type="hidden" name="action" value="aisd_turn_erasure">
              <input type="hidden" name="turn_id" value="<?php echo esc_attr((string)$turn_id); ?>">
              <?php wp_nonce_field('aisd_erasure_' . $turn_id); ?>
              <p><label><input type="checkbox" required>対象の記録 ID と消去範囲を確認しました</label></p><button class="button" name="erasure_op" value="redact_text">本文のみ消去</button>
              <button class="button aisd-set-destroy" name="erasure_op" value="delete_turn">記録と関連呼び出しを削除</button>
            </form>
          <?php } ?>
        </div></details>
      </details>
    </div>
    <?php
}
