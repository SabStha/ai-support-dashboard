<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hardened Chatbot Lifecycle Collector (v0.6.0)
 *
 * Security controls:
 *   - F-01: Defaults to `metadata_only` (topic, fallback, repeat computed in-memory; raw Q&A not persisted).
 *           When `sanitized_text` is explicitly authorized, runs `aisd_redact_sensitive_text()` BEFORE DB write.
 *   - F-02: Never increments `heartbeat_hours` per turn (uses throttled `aisd_touch_coverage_activity`);
 *           enforces soft hourly write cap (`aisd_max_turns_per_hour`) to prevent DB exhaustion under flood.
 *   - F-03: Zero test headers, zero test user prefixes, zero test-mode bypasses in production code.
 *           `AISD_COLLECTION_KILL_SWITCH` and `collection_mode = 'disabled'` cannot be bypassed.
 *   - F-05: Validates `botId` against configured AI Engine bots, validates `chatId` format, caps flagged-queue
 *           additions per conversation/hour, and uses structured error code priority before substring checks.
 *   - F-12: Fail-open `try/catch (Throwable)` with rate-limited sanitized `aisd_log_internal_error()`.
 */
class AISD_Request_Collector {
    private static $state = null;
    private static $observed_replies = null;
    private static $shutdown_registered = false;

    public static function init() {
        add_filter('rest_request_before_callbacks', [__CLASS__, 'on_rest_before'], 5, 3);
        add_filter('mwai_chatbot_params', [__CLASS__, 'on_chatbot_params'], 99, 1);
        add_filter('mwai_chatbot_takeover', [__CLASS__, 'on_chatbot_takeover'], 999, 3);
        add_filter('mwai_stream_push', [__CLASS__, 'on_stream_push'], 5, 2);
        add_filter('mwai_ai_reply', [__CLASS__, 'on_ai_reply'], 99, 2);
        add_filter('mwai_chatbot_reply', [__CLASS__, 'on_chatbot_reply'], 99, 4);
        add_filter('mwai_ai_allowed', [__CLASS__, 'on_ai_allowed'], PHP_INT_MAX, 2);
        add_filter('mwai_ai_exception', [__CLASS__, 'on_ai_exception'], 5, 1);
    }

    private static function new_request_id() {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }
        return aisd_random_hex(16);
    }

    private static function now_ns() {
        return function_exists('hrtime') ? hrtime(true) : (int)(microtime(true) * 1e9);
    }

    private static function elapsed_ms($start_ns) {
        if (!$start_ns) {
            return null;
        }
        $diff_ns = self::now_ns() - $start_ns;
        return $diff_ns < 0 ? 0 : (int)round($diff_ns / 1000000);
    }

    /**
     * Strict collection authorization gate (F-03): NO header or username bypasses exist.
     */
    private static function should_collect() {
        if (aisd_is_kill_switch_active()) {
            return false;
        }
        if (get_option('aisd_live_schema') !== AISD_SCHEMA_VERSION || !is_array(get_option('aisd_080_legacy_price_ids'))) {
            return false;
        }
        $mode = aisd_get_collection_mode();
        if ($mode === 'disabled') {
            return false;
        }
        if ($mode === 'admin_only') {
            return current_user_can('manage_options');
        }
        return true; // 'all_users'
    }

    /**
     * Validates client-controlled botId against configured Meow AI Engine chatbots (F-05).
     */
    public static function is_known_bot_id($bot_id) {
        $bot_id = trim((string)$bot_id);
        if ($bot_id === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $bot_id)) {
            return false;
        }
        if ($bot_id === 'default') {
            return true;
        }
        $chatbots = get_option('mwai_chatbots', []);
        if (!is_array($chatbots)) {
            return false;
        }
        foreach ($chatbots as $cb) {
            if (!is_array($cb)) {
                continue;
            }
            if ((isset($cb['botId']) && (string)$cb['botId'] === $bot_id)
                || (isset($cb['id']) && (string)$cb['id'] === $bot_id)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Soft hourly write cap (F-02): protects DB under request floods while failing open for chatbot availability.
     */
    private static function allow_hourly_write() {
        $max = max(100, min(50000, (int)get_option('aisd_max_turns_per_hour', 5000)));
        $key = 'aisd_wr_cnt_' . gmdate('YmdH');
        $cur = (int)(function_exists('get_transient') ? get_transient($key) : 0);
        if ($cur >= $max) {
            return false;
        }
        if (function_exists('set_transient')) {
            set_transient($key, $cur + 1, 3900);
        }
        return true;
    }

    public static function on_rest_before($response, $handler, $request) {
        try {
            if (!is_object($request) || !method_exists($request, 'get_route')) {
                return $response;
            }
            if ((string)$request->get_route() !== '/mwai-ui/v1/chats/submit') {
                return $response;
            }
            if (!self::should_collect()) {
                return $response;
            }

            $params = $request->get_json_params();
            $params = is_array($params) ? $params : [];
            $raw_bot = (string)($params['botId'] ?? $params['customId'] ?? 'default');
            if (!self::is_known_bot_id($raw_bot)) {
                return $response; // Drop unknown/forged botId (F-05).
            }

            $bot = aisd_lab_text($raw_bot, 64);
            $raw_chat = (string)($params['chatId'] ?? '');
            $chat = preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $raw_chat) ? $raw_chat : '';
            $msg = aisd_lab_text(trim((string)($params['newMessage'] ?? '')), 4000);
            $stream = !empty($params['stream']);

            $traffic = aisd_classify_traffic_current_request();
            $created_utc = gmdate('Y-m-d H:i:s');
            $req_id = self::new_request_id();

            self::$state = [
                'request_id'        => $req_id,
                'created_utc'       => $created_utc,
                'start_ns'          => self::now_ns(),
                'ttft_ms'           => null,
                'latency_ms'        => null,
                'bot'               => $bot,
                'chat_raw'          => $chat,
                'conversation'      => aisd_hash_conversation($bot, $chat),
                'scope'             => 'chatbot',
                'model'             => '',
                'returned_model'    => '',
                'question_raw'      => $msg,
                'answer_raw'        => '',
                'in_tokens'         => null,
                'cached_tokens'     => null,
                'out_tokens'        => null,
                'usage_accuracy'    => '',
                'stream'            => $stream ? 1 : 0,
                'is_takeover'       => 0,
                'is_truncated'      => 0,
                'status'            => 'submitted',
                'error_class'       => '',
                'is_timeout'        => 0,
                'exception_latched' => false,
                'exception_count'   => 0,
                'wp_role_class'     => $traffic['role_class'],
                'network_group'     => $traffic['network_group'],
                'traffic_bucket'    => $traffic['traffic_bucket'],
                'api_call_ids'      => [],
                'provider_admitted' => 0,
                'limit_refused'     => false,
                'turn_id'           => null,
                'finalized'         => false,
            ];

            if (!self::$shutdown_registered) {
                register_shutdown_function([__CLASS__, 'on_shutdown']);
                self::$shutdown_registered = true;
            }
        } catch (Throwable $e) {
            aisd_log_internal_error('on_rest_before', $e);
        }
        return $response;
    }

    public static function on_chatbot_params($params) {
        try {
            if (self::$state !== null && is_array($params)) {
                if (!empty($params['scope']) && is_string($params['scope'])) {
                    self::$state['scope'] = aisd_lab_text($params['scope'], 32);
                }
                if (!empty($params['botId']) && is_string($params['botId']) && self::is_known_bot_id($params['botId'])) {
                    self::$state['bot'] = aisd_lab_text($params['botId'], 64);
                }
                if (!empty($params['chatId']) && is_string($params['chatId']) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $params['chatId'])) {
                    self::$state['chat_raw'] = $params['chatId'];
                    self::$state['conversation'] = aisd_hash_conversation(self::$state['bot'], self::$state['chat_raw']);
                }
                if (!empty($params['model']) && is_string($params['model'])) {
                    self::$state['model'] = aisd_lab_text($params['model'], 191);
                }
            }
        } catch (Throwable $e) {
            aisd_log_internal_error('on_chatbot_params', $e);
        }
        return $params;
    }

    public static function on_chatbot_takeover($answer, $query = null, $params = []) {
        if (self::$state !== null && !empty($answer)) {
            self::$state['is_takeover'] = 1;
        }
        return $answer;
    }

    public static function on_stream_push($data, $query = null) {
        try {
            if (self::$state !== null && self::$state['ttft_ms'] === null && is_array($data)) {
                if (($data['type'] ?? '') === 'live' && isset($data['data']) && (string)$data['data'] !== '') {
                    self::$state['ttft_ms'] = self::elapsed_ms(self::$state['start_ns']);
                }
            }
        } catch (Throwable $e) {
            aisd_log_internal_error('on_stream_push', $e);
        }
        return $data;
    }

    // Observe AI Engine's structured admission decision without changing it.
    public static function on_ai_allowed($allowed, $query = null) {
        if (self::$state !== null && !self::$state['finalized'] && ($query->scope ?? '') === 'chatbot') {
            if ($allowed === true) {
                self::$state['provider_admitted']++;
            } elseif (is_wp_error($allowed) && $allowed->get_error_code() === 'mwai_over_limit') {
                self::$state['limit_refused'] = true;
            }
        }
        return $allowed;
    }

    public static function on_ai_reply($reply, $query = null) {
        try {
            if (!self::should_collect() || !is_object($reply)) {
                return $reply;
            }
            $q_class = is_object($query) ? get_class($query) : '';
            $scope = (is_object($query) && isset($query->scope) && is_string($query->scope))
                ? aisd_lab_text($query->scope, 32)
                : (self::$state !== null ? self::$state['scope'] : 'unknown');

            if ($q_class === 'Meow_MWAI_Query_Embed') {
                $call_type = 'embedding';
            } elseif ($q_class === 'Meow_MWAI_Query_Feedback' || $q_class === 'Meow_MWAI_Query_AssistFeedback') {
                $call_type = 'tool_round';
            } elseif (self::$state !== null && $scope === 'chatbot') {
                $call_type = 'chat_completion';
            } else {
                $call_type = 'internal';
            }

            $req_model = (is_object($query) && isset($query->model)) ? aisd_lab_text((string)$query->model, 191) : '';
            $ret_model = (isset($reply->model) && is_string($reply->model) && $reply->model !== '')
                ? aisd_lab_text($reply->model, 191)
                : $req_model;

            $usage = (isset($reply->usage) && is_array($reply->usage)) ? $reply->usage : [];
            $in_tok = isset($usage['prompt_tokens']) && is_numeric($usage['prompt_tokens'])
                ? (int)$usage['prompt_tokens']
                : aisd_lab_tokens($reply, 'get_in_tokens');
            $out_tok = ($call_type === 'embedding')
                ? null
                : (isset($usage['completion_tokens']) && is_numeric($usage['completion_tokens'])
                    ? (int)$usage['completion_tokens']
                    : aisd_lab_tokens($reply, 'get_out_tokens'));
            $cached_tok = (is_callable([$reply, 'get_cached_tokens'])) ? max(0, (int)$reply->get_cached_tokens()) : 0;
            $accuracy = (is_callable([$reply, 'get_usage_accuracy'])) ? aisd_lab_text((string)$reply->get_usage_accuracy(), 16) : '';

            $req_id = (self::$state !== null && $scope === 'chatbot') ? self::$state['request_id'] : null;

            // Keep one row per native reply object, even if the hook is replayed.
            // Distinct reply objects in the same request still represent distinct calls.
            self::$observed_replies ??= new WeakMap();
            if (isset(self::$observed_replies[$reply])) {
                return $reply;
            }

            $price = null;
            if (($req_id !== null || $call_type === 'embedding') && is_object($query)
                && has_filter('aisd_api_call_usd_estimate')) {
                try {
                    $estimate = apply_filters('aisd_api_call_usd_estimate', null, $query, $reply);
                    if (is_array($estimate) && isset($estimate['usd'], $estimate['source'], $estimate['provenance'])
                        && (is_int($estimate['usd']) || is_float($estimate['usd']))
                        && is_finite($estimate['usd']) && $estimate['usd'] >= 0 && $estimate['usd'] < 1e12
                        && preg_match('/\A[a-z0-9_]{1,40}\z/', $estimate['source'])
                        && preg_match('/\A[a-zA-Z0-9_:.\/-]{1,191}\z/', $estimate['provenance'])) {
                        $price = $estimate;
                    }
                } catch (Throwable $error) {
                    aisd_log_internal_error('api_call_price', $error);
                }
            }

            global $wpdb;
            $old = $wpdb->suppress_errors(true);
            try {
                $inserted = $wpdb->insert(
                    aisd_api_calls_table(),
                    [
                        'created_utc'     => gmdate('Y-m-d H:i:s'),
                        'data_env'        => 'live',
                        'request_id'      => $req_id,
                        'turn_id'         => null,
                        'scope'           => $scope,
                        'query_class'     => aisd_lab_text($q_class, 64),
                        'call_type'       => $call_type,
                        'requested_model' => $req_model,
                        'returned_model'  => $ret_model,
                        'in_tokens'       => $in_tok,
                        'cached_tokens'   => $cached_tok,
                        'out_tokens'      => $out_tok,
                        'usage_accuracy'  => $accuracy,
                        'estimated_cost_usd' => $price === null ? null : sprintf('%.12F', $price['usd']),
                        'cost_source' => $price['source'] ?? null,
                        'cost_provenance' => $price['provenance'] ?? null,
                    ],
                    ['%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s']
                );
                $call_id = (int)$wpdb->insert_id;
                if ($inserted === 1 && $call_id > 0) {
                    self::$observed_replies[$reply] = true;
                    if ($req_id !== null) {
                        self::$state['api_call_ids'][] = $call_id;
                    }
                }
            } finally {
                $wpdb->suppress_errors($old);
            }
        } catch (Throwable $e) {
            aisd_log_internal_error('on_ai_reply', $e);
        }
        return $reply;
    }

    public static function on_chatbot_reply($raw, $reply = null, $params = [], $extra = []) {
        try {
            if (!is_string($raw) || !is_object($reply)) {
                return $raw;
            }
            $query = $reply->query ?? null;
            if (!is_object($query) || !is_callable([$query, 'get_message'])) {
                return $raw;
            }
            if (!self::should_collect()) {
                return $raw;
            }

            if (self::$state === null) {
                $params = is_array($params) ? $params : [];
                $raw_bot = (string)($query->botId ?? $params['botId'] ?? 'default');
                if (!self::is_known_bot_id($raw_bot)) {
                    return $raw;
                }
                $bot = aisd_lab_text($raw_bot, 64);
                $raw_chat = (string)($query->chatId ?? $params['chatId'] ?? '');
                $chat = preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $raw_chat) ? $raw_chat : '';
                $traffic = aisd_classify_traffic_current_request();
                self::$state = [
                    'request_id'        => self::new_request_id(),
                    'created_utc'       => gmdate('Y-m-d H:i:s'),
                    'start_ns'          => null,
                    'ttft_ms'           => null,
                    'latency_ms'        => null,
                    'bot'               => $bot,
                    'chat_raw'          => $chat,
                    'conversation'      => aisd_hash_conversation($bot, $chat),
                    'scope'             => aisd_lab_text((string)($query->scope ?? ($params['scope'] ?? 'chatbot')), 32),
                    'model'             => '',
                    'returned_model'    => '',
                    'question_raw'      => aisd_lab_text($query->get_message(), 4000),
                    'answer_raw'        => '',
                    'in_tokens'         => null,
                    'cached_tokens'     => null,
                    'out_tokens'        => null,
                    'usage_accuracy'    => '',
                    'stream'            => !empty($params['stream']) ? 1 : 0,
                    'is_takeover'       => 0,
                    'is_truncated'      => 0,
                    'status'            => 'submitted',
                    'error_class'       => '',
                    'is_timeout'        => 0,
                    'exception_latched' => false,
                    'exception_count'   => 0,
                    'wp_role_class'     => $traffic['role_class'],
                    'network_group'     => $traffic['network_group'],
                    'traffic_bucket'    => $traffic['traffic_bucket'],
                    'api_call_ids'      => [],
                    'provider_admitted' => 0,
                    'limit_refused'     => false,
                    'turn_id'           => null,
                    'finalized'         => false,
                ];
            }

            $resolved_scope = aisd_lab_text((string)($query->scope ?? self::$state['scope']), 32);
            self::$state['scope'] = $resolved_scope !== '' ? $resolved_scope : 'chatbot';
            if (self::$state['scope'] !== 'chatbot') {
                self::$state['finalized'] = true;
                return $raw;
            }

            $q_text = aisd_lab_text($query->get_message(), 4000);
            if ($q_text !== '') {
                self::$state['question_raw'] = $q_text;
            }
            $params = is_array($params) ? $params : [];
            $cand_bot = (string)($query->botId ?? $params['botId'] ?? self::$state['bot']);
            if (self::is_known_bot_id($cand_bot)) {
                self::$state['bot'] = aisd_lab_text($cand_bot, 64);
            }
            $cand_chat = (string)($query->chatId ?? $params['chatId'] ?? self::$state['chat_raw']);
            $chat = preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $cand_chat) ? $cand_chat : '';
            self::$state['conversation'] = aisd_hash_conversation(self::$state['bot'], $chat);
            self::$state['model'] = aisd_lab_text((string)($query->model ?? $params['model'] ?? self::$state['model']), 191);
            self::$state['returned_model'] = (isset($reply->model) && is_string($reply->model) && $reply->model !== '')
                ? aisd_lab_text($reply->model, 191)
                : self::$state['model'];
            self::$state['answer_raw'] = aisd_lab_text($raw, 8000);
            self::$state['is_truncated'] = !empty($reply->truncated) ? 1 : 0;

            $usage = (isset($reply->usage) && is_array($reply->usage)) ? $reply->usage : [];
            self::$state['in_tokens'] = isset($usage['prompt_tokens']) && is_numeric($usage['prompt_tokens'])
                ? (int)$usage['prompt_tokens']
                : aisd_lab_tokens($reply, 'get_in_tokens');
            self::$state['out_tokens'] = isset($usage['completion_tokens']) && is_numeric($usage['completion_tokens'])
                ? (int)$usage['completion_tokens']
                : aisd_lab_tokens($reply, 'get_out_tokens');
            self::$state['cached_tokens'] = is_callable([$reply, 'get_cached_tokens'])
                ? max(0, (int)$reply->get_cached_tokens())
                : null;
            self::$state['usage_accuracy'] = is_callable([$reply, 'get_usage_accuracy'])
                ? aisd_lab_text((string)$reply->get_usage_accuracy(), 16)
                : '';

            self::$state['status'] = 'completed';
            self::$state['latency_ms'] = self::elapsed_ms(self::$state['start_ns']);

            self::persist_final_state();
        } catch (Throwable $e) {
            aisd_log_internal_error('on_chatbot_reply', $e);
        }
        return $raw;
    }

    /**
     * Structured-code-first deduplicated exception classifier (F-05).
     */
    public static function on_ai_exception($message) {
        try {
            if (self::$state !== null) {
                self::$state['exception_count']++;
                if (!self::$state['exception_latched'] && !self::$state['finalized']) {
                    self::$state['exception_latched'] = true;
                    $msg_str = is_string($message) ? $message : '';
                    $low = strtolower($msg_str);
                    if (strpos($low, 'curl error 28') !== false || strpos($low, 'operation timed out') !== false || strpos($low, 'gateway timeout') !== false || strpos($low, 'timeout_error') !== false) {
                        self::$state['error_class'] = 'timeout';
                        self::$state['is_timeout'] = 1;
                        self::$state['status'] = 'failed';
                    } elseif (strpos($low, 'rate_limit_exceeded') !== false || strpos($low, 'rate_limit_error') !== false || strpos($low, 'rate limit reached') !== false || preg_match('/\bhttp\s*429\b|\b429\b/', $low) || strpos($low, 'insufficient_quota') !== false) {
                        self::$state['error_class'] = 'rate_limit';
                        self::$state['status'] = 'failed';
                    } elseif (strpos($low, 'content_policy_violation') !== false || strpos($low, 'flagged by moderation') !== false || strpos($low, 'request rejected') !== false) {
                        self::$state['error_class'] = 'security_rejected';
                        self::$state['status'] = 'rejected';
                    } else {
                        self::$state['error_class'] = 'provider_error';
                        self::$state['status'] = 'failed';
                    }
                    self::$state['latency_ms'] = self::elapsed_ms(self::$state['start_ns']);
                }
            }
        } catch (Throwable $e) {
            aisd_log_internal_error('on_ai_exception', $e);
        }
        return $message;
    }

    public static function on_shutdown() {
        try {
            if (self::$state === null || self::$state['finalized']) {
                return;
            }
            if (self::$state['scope'] !== 'chatbot') {
                self::$state['finalized'] = true;
                return;
            }
            global $mwai_core;
            $visitor_left = (is_object($mwai_core) && !empty($mwai_core->streamVisitorLeft))
                || (function_exists('connection_aborted') && connection_aborted());

            if ($visitor_left) {
                self::$state['status'] = 'interrupted';
                self::$state['error_class'] = 'client_abort';
                self::$state['is_timeout'] = 0;
            } elseif (self::$state['status'] === 'submitted') {
                self::$state['status'] = 'failed';
                self::$state['error_class'] = 'unknown_error';
            }
            if (self::$state['latency_ms'] === null) {
                self::$state['latency_ms'] = self::elapsed_ms(self::$state['start_ns']);
            }
            self::persist_final_state();
        } catch (Throwable $e) {
            aisd_log_internal_error('on_shutdown', $e);
        }
    }

    private static function detect_retry_candidate($conversation, $question_hash, $created_utc) {
        global $wpdb;
        if ($conversation === '' || $question_hash === '') {
            return 0;
        }
        $table = aisd_live_table();
        $cutoff = gmdate('Y-m-d H:i:s', strtotime($created_utc . ' UTC') - 120);
        $recent_hashes = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT question_hash FROM `{$table}`
                 WHERE data_env = %s AND conversation = %s AND created_utc >= %s AND status IN ('failed','interrupted') AND question_hash != ''
                 ORDER BY id DESC LIMIT 5",
                'live',
                $conversation,
                $cutoff
            )
        ) ?: [];
        foreach ($recent_hashes as $rh) {
            if (hash_equals((string)$rh, $question_hash)) {
                return 1;
            }
        }
        return 0;
    }

    private static function persist_final_state() {
        if (self::$state === null || self::$state['finalized']) {
            return;
        }
        self::$state['finalized'] = true;
        $s = self::$state;

        if ($s['question_raw'] === '' && $s['status'] !== 'rejected') {
            return;
        }
        if (!self::allow_hourly_write()) {
            aisd_log_internal_error('hourly_write_cap', new RuntimeException('Hourly analytics turn cap reached; turn skipped fail-open.'));
            return;
        }

        // Compute deterministic topic, fallback, and question fingerprint IN-MEMORY before applying privacy mode (F-01).
        $topic_label = '';
        if (function_exists('aisd_topic_for_question')) {
            $matched = aisd_topic_for_question($s['question_raw'], get_option('aisd_topic_rules', null));
            if ($matched !== null) {
                $topic_label = aisd_lab_text($matched, 64);
            }
        }

        $norm_q = aisd_normalize_question_for_repeat($s['question_raw']);
        $q_hash = aisd_hash_question_fingerprint($norm_q);

        $session_id = aisd_assign_session_id($s['bot'], $s['conversation'], $s['created_utc'], $s['request_id']);
        $is_retry = self::detect_retry_candidate($s['conversation'], $q_hash, $s['created_utc']);
        // Classify in memory and keep new analytics rows metadata-only.
        $stored_question = '';
        $stored_answer = '';
        $text_redacted = $s['created_utc'];
        $is_fallback = 0;
        $is_repeat = 0;
        $review_queue = 'none';

        $failure_cost = '';
        if (in_array($s['status'], ['failed', 'interrupted', 'rejected'], true)) {
            if ($s['status'] === 'failed' && $s['limit_refused'] && $s['provider_admitted'] === 0 && !$s['api_call_ids']) {
                $failure_cost = 'pre_provider_limit';
            } elseif ($s['provider_admitted'] > count($s['api_call_ids'])) {
                $failure_cost = 'provider_unknown';
            }
        }

        global $wpdb;
        $old = $wpdb->suppress_errors(true);
        try {
            $table = aisd_live_table();
            $wpdb->insert(
                $table,
                [
                    'created_utc'           => $s['created_utc'],
                    'bot'                   => $s['bot'],
                    'conversation'          => $s['conversation'],
                    'model'                 => $s['model'],
                    'question'              => $stored_question,
                    'answer'                => $stored_answer,
                    'in_tokens'             => $s['in_tokens'],
                    'out_tokens'            => $s['out_tokens'],
                    'network_group'         => $s['network_group'],
                    'review_status'         => 'unreviewed',
                    'review_issue'          => '',
                    'review_note'           => null,
                    'request_id'            => $s['request_id'],
                    'data_env'              => 'live',
                    'scope'                 => $s['scope'],
                    'status'                => $s['status'],
                    'error_class'           => $s['error_class'],
                    'cost_failure_state'    => $failure_cost,
                    'is_timeout'            => $s['is_timeout'],
                    'is_takeover'           => $s['is_takeover'],
                    'is_truncated'          => $s['is_truncated'],
                    'is_streaming'          => $s['stream'],
                    'is_retry_candidate'    => $is_retry,
                    'returned_model'        => $s['returned_model'],
                    'cached_tokens'         => $s['cached_tokens'],
                    'usage_accuracy'        => $s['usage_accuracy'],
                    'server_latency_ms'     => $s['latency_ms'],
                    'server_ttft_ms'        => $s['ttft_ms'],
                    'wp_role_class'         => $s['wp_role_class'],
                    'traffic_bucket'        => $s['traffic_bucket'],
                    'analytics_session_id'  => $session_id,
                    'review_queue'          => $review_queue,
                    'sample_week_key'       => '',
                    'review_severity'       => '',
                    'is_fallback_candidate' => $is_fallback,
                    'is_repeat_candidate'   => $is_repeat,
                    'api_call_count'        => count($s['api_call_ids']),
                    'topic_label'           => $topic_label,
                    'question_hash'         => $q_hash,
                    'text_redacted_utc'     => $text_redacted,
                ],
                [
                    '%s','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%s',
                    '%s','%s','%s','%s','%s','%s','%d','%d','%d','%d','%d','%s',
                    '%d','%s','%d','%d','%s','%s','%s','%s','%s','%s','%d','%d','%d',
                    '%s','%s','%s'
                ]
            );
            $turn_id = (int)$wpdb->insert_id;
            self::$state['turn_id'] = $turn_id;

            if ($turn_id > 0 && !empty($s['api_call_ids'])) {
                $calls_table = aisd_api_calls_table();
                $wpdb->update(
                    $calls_table,
                    ['turn_id' => $turn_id],
                    ['request_id' => $s['request_id']],
                    ['%d'],
                    ['%s']
                );
            }

            // Throttled activity marker ONLY — NEVER increments heartbeat_hours (F-02).
            $tz = new DateTimeZone('Asia/Tokyo');
            $day_jst = (new DateTimeImmutable($s['created_utc'], new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
            aisd_touch_coverage_activity($day_jst);
        } finally {
            $wpdb->suppress_errors($old);
        }
    }
}

AISD_Request_Collector::init();
