<?php
if (!defined('ABSPATH')) {
    exit;
}

function aisd_topic_defaults() {
    return <<<'TOPICS'
製品概要・基本機能 | 製品概要, 基本機能, 機能一覧, どんな製品, 何ができ, できること, product overview, basic features, what does lsc do, what does lsr do, what does lsq do, what is lsc, what is lsr, what is lsq, lscとは, lsrとは, lsqとは
インストール・初期設定 | インストール, 初期設定, 初期構成, 導入手順, installation, install, initial configuration, initial setup, setup, instalation, isntall
ログ収集・転送 | ログ収集, ログ取得, ログ転送, ログ送信, log collection, collect logs, log forwarding, forward logs, log forwading, log fowarding
Syslog・SNMP設定 | syslog, snmp, sysolg, snpm
ライセンス・契約 | ライセンス, 契約, 更新期限, license, licence, licensing, renewal, renew, licnese
バージョンアップ・互換性 | バージョンアップ, アップデート, 互換性, アップグレード, upgrade, update, compatibility, compatible, version, compatability
セキュリティ・脆弱性対応 | 脆弱性, セキュリティ, cve, vulnerability, security, vulnerablity
エラー・障害対応 | エラー, 障害, 不具合, エラーコード, トラブルシューティング, error, failure, troubleshoot, trouble shooting, troublshoot
TOPICS;
}

/** Keep custom rule order. For bundled rules, abstain when the strongest intents tie. */
function aisd_topic_for_question($question, $custom_rules = null) {
    if ($custom_rules !== null) {
        return aisd_topic_for($question, aisd_topic_parse($custom_rules) ?: []);
    }
    $question = aisd_topic_norm($question);
    $scores = [];
    foreach (aisd_topic_parse(aisd_topic_defaults()) as [$label, $phrases]) {
        foreach ($phrases as $phrase) {
            $ascii = preg_match('/^[a-z0-9 ]+$/D', $phrase);
            $matched = $ascii
                ? preg_match('/(?<![a-z0-9])' . preg_quote($phrase, '/') . '(?![a-z0-9])/', $question)
                : strpos($question, $phrase) !== false;
            if ($matched) {
                $weight = $ascii ? str_word_count($phrase) : 2;
                $scores[$label] = max($scores[$label] ?? 0, $weight);
            }
        }
    }
    if (!$scores) {
        return null;
    }
    $best = array_keys($scores, max($scores), true);
    return count($best) === 1 ? $best[0] : null;
}

function aisd_topic_norm($s) {
    if (function_exists('mb_convert_kana')) {
        $s = mb_convert_kana($s, 'as', 'UTF-8');
    }
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    return trim((string)(preg_replace('/\s+/u', ' ', $s) ?? $s));
}

function aisd_topic_parse($raw) {
    $rules = [];
    foreach (preg_split('/\R/u', (string)$raw) ?: [] as $line) {
        if (trim($line) === '') {
            continue;
        }
        $p = explode('|', $line);
        if (count($p) !== 2 || trim($p[0]) === '') {
            return null;
        }
        $keys = array_values(array_filter(array_map('aisd_topic_norm', explode(',', $p[1])), function ($v) {
            return $v !== '';
        }));
        if (!$keys || count($keys) > 30 || count($rules) >= 100) {
            return null;
        }
        $rules[] = [trim($p[0]), $keys];
    }
    return $rules;
}

function aisd_topic_for($q, $rules) {
    $q = aisd_topic_norm($q);
    foreach ($rules as $r) {
        foreach ($r[1] as $k) {
            if (strpos($q, $k) !== false) {
                return $r[0];
            }
        }
    }
    return null;
}

function aisd_topic_rollup($rows, $rules) {
    $groups = [];
    $unknown = 0;
    $covered = 0;
    foreach ($rows as $r) {
        $n = (int)$r['n'];
        $covered += $n;
        $name = aisd_topic_for($r['question'], $rules);
        if ($name === null) {
            $unknown += $n;
            continue;
        }
        $groups[$name] = ($groups[$name] ?? 0) + $n;
    }
    arsort($groups);
    return compact('groups', 'unknown', 'covered');
}

