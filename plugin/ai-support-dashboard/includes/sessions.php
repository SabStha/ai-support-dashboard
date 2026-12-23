<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Secure HMAC Secret Management (F-09):
 * - NO hardcoded fallback key literal.
 * - v0.7.0: ONLY an externally configured constant AISD_HMAC_SECRET (wp-config.php / secrets manager) is accepted.
 *   The v0.6.0 DB-stored key (wp_options.aisd_hmac_secret) is no longer read or created; it is left untouched
 *   so a rollback to v0.6.0 keeps working. Without a valid constant, collection is blocked
 *   (aisd_collection_blockers) and hashing fails closed (returns ''), never disrupting the chatbot.
 *
 * Key Rotation:
 * - Set a new AISD_HMAC_SECRET (and optionally increment AISD_HMAC_KEY_ID, e.g. 'v2').
 * - Existing historical rows remain readable and valid; subsequent turns start cleanly under new hashes.
 */
/** Valid = defined string, >= 32 chars, >= 12 distinct characters, not a documentation placeholder. */
function aisd_hmac_constant_valid() {
    if (!defined('AISD_HMAC_SECRET') || !is_string(AISD_HMAC_SECRET) || strlen(AISD_HMAC_SECRET) < 32) {
        return false;
    }
    if (count(array_unique(str_split(AISD_HMAC_SECRET))) < 12) {
        return false;
    }
    return !preg_match('/put your unique phrase|openssl rand|change[-_ ]?me|example|生成した値/iu', AISD_HMAC_SECRET);
}

/** 'constant' (valid wp-config secret) | 'invalid_constant' | 'db_option_ignored' (v0.6.0 DB key present, not used) | 'missing' */
function aisd_hmac_secret_source() {
    if (aisd_hmac_constant_valid()) {
        return 'constant';
    }
    if (defined('AISD_HMAC_SECRET') && (string)AISD_HMAC_SECRET !== '') {
        return 'invalid_constant';
    }
    $opt = get_option('aisd_hmac_secret', '');
    if (is_string($opt) && strlen($opt) >= 32) {
        return 'db_option_ignored';
    }
    return 'missing';
}

function aisd_hmac_secret() {
    if (aisd_hmac_constant_valid()) {
        return AISD_HMAC_SECRET;
    }
    return null; // Fail closed: NEVER fall back to a hardcoded literal!
}

function aisd_hmac_key_id() {
    if (defined('AISD_HMAC_KEY_ID') && is_string(AISD_HMAC_KEY_ID) && preg_match('/^[a-zA-Z0-9_-]{1,16}$/', AISD_HMAC_KEY_ID)) {
        return AISD_HMAC_KEY_ID;
    }
    return 'v1';
}

function aisd_hash_conversation($bot, $chat_id) {
    $chat_id = trim((string)$chat_id);
    if ($chat_id === '' || $chat_id === 'default' || $chat_id === 'N/A') {
        return '';
    }
    // Validate client-controlled chatId format strictly (F-05).
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $chat_id)) {
        return '';
    }
    $secret = aisd_hmac_secret();
    if ($secret === null) {
        return ''; // Fail closed without throwing or disrupting chatbot.
    }
    return hash_hmac('sha256', aisd_hmac_key_id() . ':' . (string)$bot . ':' . $chat_id, $secret);
}

/**
 * Keyed question fingerprint for repeat detection in metadata_only mode (F-01).
 */
function aisd_hash_question_fingerprint($normalized_question) {
    $q = trim((string)$normalized_question);
    if ($q === '') {
        return '';
    }
    $secret = aisd_hmac_secret();
    if ($secret === null) {
        return '';
    }
    return hash_hmac('sha256', 'qfp:' . aisd_hmac_key_id() . ':' . $q, $secret);
}

function aisd_session_timeout_minutes() {
    $v = (int)get_option('aisd_session_timeout_minutes', 30);
    return max(5, min(240, $v));
}

function aisd_random_hex($bytes = 8) {
    try {
        return bin2hex(random_bytes(max(4, (int)$bytes)));
    } catch (Throwable $e) {
        return substr(hash('sha256', uniqid('', true) . microtime(true)), 0, $bytes * 2);
    }
}

/**
 * Assigns an activity-based support session ID for a new turn without modifying Meow's chatId.
 */
function aisd_assign_session_id($bot, $conversation_hash, $created_utc, $request_id, $timeout_minutes = null) {
    global $wpdb;
    $timeout_min = $timeout_minutes !== null ? max(5, min(240, (int)$timeout_minutes)) : aisd_session_timeout_minutes();
    $timeout_sec = max(60, $timeout_min * 60);

    $safe_bot = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$bot), 0, 24) ?: 'bot';

    if ($conversation_hash === '') {
        $suffix = $request_id !== ''
            ? substr(preg_replace('/[^a-zA-Z0-9]/', '', (string)$request_id), 0, 16)
            : aisd_random_hex(8);
        return 'unlinked:' . $safe_bot . ':' . $suffix;
    }

    $table = aisd_live_table();
    $prev = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT created_utc, analytics_session_id
             FROM `{$table}`
             WHERE data_env = %s AND bot = %s AND conversation = %s AND analytics_session_id != ''
             ORDER BY created_utc DESC, id DESC
             LIMIT 1",
            'live',
            $bot,
            $conversation_hash
        ),
        ARRAY_A
    );

    $cur_ts = strtotime($created_utc . ' UTC');
    if ($prev && !empty($prev['analytics_session_id'])) {
        $prev_ts = strtotime($prev['created_utc'] . ' UTC');
        if ($cur_ts !== false && $prev_ts !== false && ($cur_ts - $prev_ts) >= 0 && ($cur_ts - $prev_ts) <= $timeout_sec) {
            return $prev['analytics_session_id'];
        }
        $seq = 2;
        if (preg_match('/:s(\d+)$/', $prev['analytics_session_id'], $m)) {
            $seq = (int)$m[1] + 1;
        }
        return $safe_bot . ':' . substr($conversation_hash, 0, 16) . ':s' . $seq;
    }

    return $safe_bot . ':' . substr($conversation_hash, 0, 16) . ':s1';
}

function aisd_sessionize_turn_list($turns, $timeout_minutes = 30) {
    $timeout_sec = max(60, (int)$timeout_minutes * 60);
    usort($turns, function ($a, $b) {
        $c = strcmp((string)$a['created_utc'], (string)$b['created_utc']);
        return $c !== 0 ? $c : ((int)$a['id'] <=> (int)$b['id']);
    });

    $sessions = [];
    $turn_to_session = [];
    $last_by_key = [];
    $seq_by_key = [];
    $utc = new DateTimeZone('UTC');
    $jst = new DateTimeZone('Asia/Tokyo');

    foreach ($turns as $t) {
        $id = (int)$t['id'];
        $bot = (string)($t['bot'] ?? '');
        $safe_bot = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $bot), 0, 24) ?: 'bot';
        $conv = (string)($t['conversation'] ?? '');
        $ts_str = (string)$t['created_utc'];
        $dt_utc = new DateTimeImmutable($ts_str, $utc);
        $ts = $dt_utc->getTimestamp();

        if ($conv === '') {
            $sid = 'unlinked:' . $safe_bot . ':' . $id;
            $dt_jst = $dt_utc->setTimezone($jst);
            $sessions[$sid] = [
                'session_id'       => $sid,
                'bot'              => $bot,
                'conversation'     => '',
                'started_utc'      => $ts_str,
                'ended_utc'        => $ts_str,
                'started_date_jst' => $dt_jst->format('Y-m-d'),
                'started_iso_week' => $dt_jst->format('o-\WW'),
                'turn_ids'         => [$id],
            ];
            $turn_to_session[$id] = $sid;
            continue;
        }

        $key = $bot . '|' . $conv;
        if (isset($last_by_key[$key]) && ($ts - $last_by_key[$key]['ts']) <= $timeout_sec) {
            $sid = $last_by_key[$key]['sid'];
            $sessions[$sid]['ended_utc'] = $ts_str;
            $sessions[$sid]['turn_ids'][] = $id;
            $last_by_key[$key]['ts'] = $ts;
            $turn_to_session[$id] = $sid;
        } else {
            $seq = ($seq_by_key[$key] ?? 0) + 1;
            $seq_by_key[$key] = $seq;
            $sid = $safe_bot . ':' . substr($conv, 0, 16) . ':s' . $seq;
            $dt_jst = $dt_utc->setTimezone($jst);
            $sessions[$sid] = [
                'session_id'       => $sid,
                'bot'              => $bot,
                'conversation'     => $conv,
                'started_utc'      => $ts_str,
                'ended_utc'        => $ts_str,
                'started_date_jst' => $dt_jst->format('Y-m-d'),
                'started_iso_week' => $dt_jst->format('o-\WW'),
                'turn_ids'         => [$id],
            ];
            $last_by_key[$key] = ['sid' => $sid, 'ts' => $ts];
            $turn_to_session[$id] = $sid;
        }
    }

    return [
        'sessions'        => array_values($sessions),
        'turn_to_session' => $turn_to_session,
    ];
}
