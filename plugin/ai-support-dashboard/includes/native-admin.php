<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/usage-trends.php';
require_once __DIR__.'/account-history.php';

// v0.9.2: the plugin has three pages only (管理ダッシュボード, 利用傾向分析, システム設定).
// The former 会話履歴・分析 (aisd-history) and API記録 (aisd-ledger) pages were removed; their URLs are no longer registered.
function aisd_native_pages() {
    return [
        'aisd-accounts'=>['利用傾向分析','aisd_view_accounts','chats'],
    ];
}
add_action('admin_menu',static function(){
    foreach (aisd_native_pages() as $page=>[$label,$cap,$key]) {
        $hook=add_submenu_page('aisd-report',$label,$label,$cap,$page,'aisd_native_screen');
        if ($hook) add_action('load-'.$hook,static function() {
            if ($_SERVER['REQUEST_METHOD']==='POST') check_admin_referer('aisd_native_search');
            nocache_headers();
            header('Referrer-Policy: no-referrer');
        });
    }
});
// Visible order: 管理ダッシュボード, 利用傾向分析, システム設定. Runs after every plugin submenu is registered;
// only reorders entries the current user can already see, never adds or removes any.
add_action('admin_menu',static function(){
    global $submenu;
    if (empty($submenu['aisd-report'])) return;
    $order=['aisd-report'=>0,'aisd-accounts'=>1,'aisd-config'=>2];
    $items=array_values($submenu['aisd-report']);
    usort($items,static fn($a,$b)=>($order[$a[2]] ?? 99)<=>($order[$b[2]] ?? 99));
    $submenu['aisd-report']=$items;
},999);
add_action('admin_post_aisd_native_save',static function(){
    if (!current_user_can('aisd_manage_settings') || !current_user_can('manage_options')) wp_die('権限がありません。','',['response'=>403]);
    check_admin_referer('aisd_native_save');
    $p=['actor'=>get_current_user_id(),'version'=>AISD_Native::version(),'utc'=>gmdate('Y-m-d H:i:s')];
    try {
        foreach (['logs','chats'] as $key) {
            $p[$key]=($_POST[$key] ?? '')==='1';
            if ($p[$key]) AISD_Native::table($key,true);
        }
        if (!$p['logs'] && !$p['chats']) delete_option('aisd_native_permissions');
        AISD_Native::audit('consent_'.(int)$p['logs'].(int)$p['chats']);
        if ($p['logs'] || $p['chats']) update_option('aisd_native_permissions',$p,false);
    } catch (Throwable $e) {
        delete_option('aisd_native_permissions');
        wp_die('読取条件を確認できないため連携を停止しました。','',['response'=>409]);
    }
    wp_safe_redirect(admin_url('admin.php?page=aisd-config&tab=data&native=1'));
    exit;
});
function aisd_native_settings() {
    if (!current_user_can('aisd_manage_settings') || !current_user_can('manage_options')) return;
    ?>
    <h3>AI Engine 保存データの利用</h3>
    <p>会話履歴と API 利用記録を個別に許可できます。</p>
    <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
      <input type="hidden" name="action" value="aisd_native_save">
      <?php wp_nonce_field('aisd_native_save');
      foreach (['logs'=>'Insights · 保存額が米ドル、記録時刻が UTC で対象範囲を確認済みです。推定額の利用を許可します。',
                'chats'=>'Discussions · 共有アカウントの履歴公開範囲、保存期限、社内の本文処理許可、UTC とゲスト表現を確認し、集計（頻出質問・改善候補の表示を含む）を許可します。'] as $key=>$text) {
          [$available,$state]=aisd_lab_source($key);
          if(!$available && !AISD_Native::approved($key)){
              echo '<div class="lab-note">'.esc_html($state).'</div>';
              continue;
          }
          echo '<p><label><input type="checkbox" name="'.esc_attr($key).'" value="1" '.checked(AISD_Native::approved($key),true,false).'>'.esc_html($text).'</label><br><small>'.esc_html($state).'</small></p>';
      } ?>
      <p>設定は収集許可と独立しています。両方のチェックを外して保存すると読み取りを停止します。会話履歴そのものの公開設定は AI Engine で管理してください。</p>
      <button class="button button-primary">連携設定を保存</button>
    </form>
    <?php
}
function aisd_native_input($key) {
    $raw=$_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($raw) && strlen($raw)<=384 ? trim(wp_unslash($raw)) : '';
}
function aisd_native_screen() {
    $page=isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key($_GET['page']) : '';
    $def=aisd_native_pages()[$page] ?? null;
    if (!$def || !current_user_can($def[1]) || !current_user_can('aisd_view_overview')) {
        aisd_audit_log('native_denied');
        wp_die('権限がありません。','',['response'=>403]);
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') check_admin_referer('aisd_native_search');
    aisd_trends_screen();
}
