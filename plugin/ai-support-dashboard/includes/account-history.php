<?php
if (!defined('ABSPATH')) exit;

/**
 * 利用傾向分析 → アカウント別利用詳細 → 会話を見る (popup).
 * Returns one account's AI Engine Discussions for the selected period as JSON, for the popup on page aisd-accounts.
 * - Needs aisd_view_accounts + aisd_view_conversations + aisd_view_overview, and a nonce.
 * - Every text is masked server-side (aisd_redact_sensitive_text + phone numbers) before it leaves the server.
 * - IP: only a partial form (last part hidden) is returned here. The full IP is sent only by ajax_ip(), one
 *   conversation at a time, to administrators, and each reveal is written to the audit log. No session data.
 * - Each view is written to the audit log.
 */
final class AISD_Account_History {
    const MAX_CONVERSATIONS = 30;
    const SCAN_LIMIT = 200;
    const QUESTION_SCAN_LIMIT = 1000;
    const MAX_TEXT = 6000;

    public static function can_view(): bool {
        return current_user_can('aisd_view_accounts') && current_user_can('aisd_view_conversations') && current_user_can('aisd_view_overview');
    }

    public static function mask(string $text): string {
        $s = aisd_redact_sensitive_text($text);
        // Phone numbers (JP style with hyphens, or 10–11 digit mobiles/landlines starting with 0, and +81 forms).
        $s = preg_replace('/(?<![\d-])(?:\+81[ -]?|0)\d{1,4}[ -]\d{1,4}[ -]\d{3,4}(?![\d-])/', '[REDACTED_PHONE]', $s);
        $s = preg_replace('/(?<!\d)0[5789]0\d{8}(?!\d)/', '[REDACTED_PHONE]', $s);
        if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') > self::MAX_TEXT) {
            $s = mb_substr($s, 0, self::MAX_TEXT, 'UTF-8') . ' [TRUNCATED]';
        }
        return $s;
    }

    public static function ajax(): void {
        if (!self::can_view()) {
            aisd_audit_log('native_denied');
            wp_send_json_error(['message' => '権限がありません。'], 403);
        }
        check_ajax_referer('aisd_account_history', 'nonce');
        $account = aisd_native_input('account');
        if (!preg_match('/^(guest|unknown|[1-9][0-9]{0,18})$/D', $account)) wp_send_json_error(['message' => 'アカウントを指定してください。'], 400);
        $bot = aisd_native_input('bot');
        try {
            $win = aisd_compute_period_window('custom', null, aisd_native_input('start'), aisd_native_input('end'));
        } catch (Throwable $e) {
            wp_send_json_error(['message' => '期間が正しくありません。'], 400);
        }
        try {
            $table = AISD_Native::table('chats');
            AISD_Native::audit('aisd_account_history', $account);
            wp_send_json_success(self::read($table, $win, $account, $bot));
        } catch (Throwable $e) {
            wp_send_json_error(['message' => '取得不可 · システム設定で Discussions の連携許可をご確認ください。'], 409);
        }
    }

    /** Partial IP for display: IPv4 → 192.168.80.xxx, IPv6 → first two groups + :xxxx. Empty → ''. */
    public static function partial_ip(?string $ip): string {
        $ip = trim((string)$ip);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return '';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return preg_replace('/\.\d+$/', '.xxx', $ip);
        $parts = explode(':', $ip);
        return $parts[0] . ':' . ($parts[1] ?? '') . ':xxxx';
    }

    public static function can_reveal_ip(): bool {
        return current_user_can('manage_options') && current_user_can('aisd_view_conversations');
    }

    /** Full IP of one conversation, on click. Administrators only; every reveal is audit-logged. */
    public static function ajax_ip(): void {
        if (!self::can_reveal_ip()) {
            aisd_audit_log('native_denied');
            wp_send_json_error(['message' => 'IP アドレスの表示は管理者のみです。'], 403);
        }
        check_ajax_referer('aisd_account_history', 'nonce');
        $id = aisd_native_input('id');
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id)) wp_send_json_error(['message' => '会話を指定してください。'], 400);
        try {
            $table = AISD_Native::table('chats');
            $rows = AISD_Native::rows('SELECT ip FROM `' . $table . '` WHERE id=' . (int)$id . ' LIMIT 1');
            if (!$rows) wp_send_json_error(['message' => '会話が見つかりません。'], 404);
            AISD_Native::audit('aisd_ip_reveal', $id);
            $ip = trim((string)($rows[0]['ip'] ?? ''));
            wp_send_json_success(['ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '']);
        } catch (Throwable $e) {
            wp_send_json_error(['message' => '取得不可'], 409);
        }
    }

    /** 管理ダッシュボード → 回答改善候補ランキング: who may open conversations for one candidate question. */
    public static function can_view_question(): bool {
        return current_user_can('aisd_view_conversations') && current_user_can('aisd_view_overview');
    }

    public static function ajax_question(): void {
        if (!self::can_view_question()) {
            aisd_audit_log('native_denied');
            wp_send_json_error(['message' => '権限がありません。'], 403);
        }
        check_ajax_referer('aisd_account_history', 'nonce');
        // One or more question fingerprints (similar wordings grouped by partial match), at most 50.
        $raw = isset($_POST['hashes']) && is_string($_POST['hashes']) && strlen($_POST['hashes']) <= 3300 ? wp_unslash($_POST['hashes']) : '';
        $list = array_values(array_unique(array_filter(explode(',', $raw), 'strlen')));
        if (!$list || count($list) > 50) wp_send_json_error(['message' => '質問を指定してください。'], 400);
        foreach ($list as $h) if (!preg_match('/^[a-f0-9]{64}$/D', $h)) wp_send_json_error(['message' => '質問を指定してください。'], 400);
        $hash = implode(',', $list);
        try {
            $win = aisd_compute_period_window('custom', null, aisd_native_input('start'), aisd_native_input('end'));
        } catch (Throwable $e) {
            wp_send_json_error(['message' => '期間が正しくありません。'], 400);
        }
        try {
            $table = AISD_Native::table('chats');
            AISD_Native::audit('aisd_question_history', substr($hash, 0, 64));
            wp_send_json_success(self::read($table, $win, '', '', $hash));
        } catch (Throwable $e) {
            wp_send_json_error(['message' => '取得不可 · システム設定で Discussions の連携許可をご確認ください。'], 409);
        }
    }

    /**
     * $hash set: conversations (any account) whose in-period questions include that exact question fingerprint.
     * The matching questions are marked hit, and the reply right after a hit is marked fb when it contains a 回答不能表現.
     */
    public static function read(string $table, array $win, string $account, string $bot, string $hash = ''): array {
        global $wpdb;
        $from = $win['from_utc']; $to = $win['to_utc'];
        $where = $wpdb->prepare('created < %s AND updated >= %s', $to, $from);
        if ($hash !== '') { /* any account */ }
        elseif ($account === 'guest') $where .= ' AND userId IS NULL';
        elseif ($account === 'unknown') $where .= ' AND userId IS NOT NULL AND userId <= 0';
        else $where .= $wpdb->prepare(' AND userId = %d', (int)$account);
        if ($bot !== '') $where .= $wpdb->prepare(' AND botId = %s', $bot);
        $rows = AISD_Native::rows("SELECT /*+ MAX_EXECUTION_TIME(3000) */ id,botId,ip,created,updated,
            IF(OCTET_LENGTH(messages)<=131072,messages,NULL) messages FROM `$table`
            WHERE $where ORDER BY updated DESC, id DESC LIMIT " . ($hash !== '' ? self::QUESTION_SCAN_LIMIT : self::SCAN_LIMIT));
        $quality = $hash !== '' ? new AISD_Effectiveness($win, false) : null;
        $wanted = $hash !== '' ? array_flip(explode(',', $hash)) : [];
        $names = aisd_trends_bot_names();
        $out = []; $matched = 0; $unreadable = 0;
        foreach ($rows as $row) {
            $messages = AISD_Native::messages($row['messages']);
            if ($messages === null) { $unreadable++; continue; }
            $inPeriod = 0; $first = null; $last = null; $hits = [];
            foreach ($messages as $k => $m) {
                if ($m['role'] !== 'user' || $m['utc'] === null || $m['utc'] < $from || $m['utc'] >= $to) continue;
                $inPeriod++;
                if ($wanted && isset($wanted[AISD_Native::fingerprint($m['text'])])) $hits[$k] = true;
                $first = $first === null ? $m['utc'] : min($first, $m['utc']);
                $last = $last === null ? $m['utc'] : max($last, $m['utc']);
            }
            if (!$inPeriod || ($hash !== '' && !$hits)) continue;
            $matched++;
            if (count($out) >= self::MAX_CONVERSATIONS) continue;
            $list = [];
            foreach ($messages as $k => $m) {
                $list[] = [
                    'role' => $m['role'],
                    'text' => self::mask($m['text']),
                    'time' => $m['utc'] ? AISD_Native::jst($m['utc']) : '',
                    // out = has a time and it is outside the selected period (messages without a time are never greyed out)
                    'out' => $m['utc'] !== null && ($m['utc'] < $from || $m['utc'] >= $to),
                    'kb' => (bool)$m['context'],
                    'hit' => isset($hits[$k]),
                    'fb' => $quality && $m['role'] === 'assistant' && isset($hits[$k - 1]) && $quality->is_fallback((string)$m['text']),
                ];
            }
            $botId = (string)($row['botId'] ?? '');
            $out[] = [
                'id' => (int)$row['id'],
                'ip' => self::partial_ip($row['ip'] ?? null),
                'bot' => $names[$botId] ?? ($botId === '' ? 'ID なし' : $botId),
                'first' => AISD_Native::jst($first),
                'last' => AISD_Native::jst($last),
                'questions' => $inPeriod,
                'hits' => count($hits),
                'messages' => $list,
            ];
        }
        return [
            'account' => $hash !== '' ? '' : aisd_trends_label('a:' . $account),
            'kind' => $hash !== '' ? '回答改善候補' : ($account === 'guest' ? 'お客様（ゲスト）' : ($account === 'unknown' ? '判別不能' : '社員')),
            'period' => $win['start_jst'] . ' ～ ' . $win['end_incl_jst'],
            'conversations' => $out,
            'matched' => $matched,
            'shown' => count($out),
            'scanLimited' => count($rows) >= ($hash !== '' ? self::QUESTION_SCAN_LIMIT : self::SCAN_LIMIT),
            'unreadable' => $unreadable,
        ];
    }
}

add_action('wp_ajax_aisd_account_history', [AISD_Account_History::class, 'ajax']);
add_action('wp_ajax_aisd_question_history', [AISD_Account_History::class, 'ajax_question']);
add_action('wp_ajax_aisd_conversation_ip', [AISD_Account_History::class, 'ajax_ip']);

add_action('admin_enqueue_scripts', static function ($hook) {
    $accounts = ($_GET['page'] ?? '') === 'aisd-accounts' && AISD_Account_History::can_view();
    $ranking = $hook === 'toplevel_page_aisd-report' && AISD_Account_History::can_view_question();
    if (!$accounts && !$ranking) return;
    $main = dirname(__DIR__) . '/ai-support-dashboard.php';
    $dir = dirname(__DIR__) . '/assets/';
    wp_enqueue_style('aisd-account-history', plugins_url('assets/account-history.css', $main), [], AISD_PLUGIN_VERSION . '.' . filemtime($dir . 'account-history.css'));
    wp_enqueue_script('aisd-account-history', plugins_url('assets/account-history.js', $main), [], AISD_PLUGIN_VERSION . '.' . filemtime($dir . 'account-history.js'), true);
    wp_localize_script('aisd-account-history', 'aisdAccountHistory', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('aisd_account_history'),
        'canIp' => AISD_Account_History::can_reveal_ip(),
    ]);
});
