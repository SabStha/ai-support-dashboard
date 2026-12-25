<?php
if (!defined('ABSPATH')) exit;

/** Native reads are independent of turn collection. Never call a title-generating UI route. */
final class AISD_Native {
    private const COLUMNS = [
        'logs' => ['id'=>'int','time'=>'datetime','model'=>'varchar','scope'=>'varchar','price'=>'number','stats'=>'text','feature'=>'varchar','type'=>'varchar','userId'=>'int','accuracy'=>'varchar'],
        'chats'=> ['id'=>'int','created'=>'datetime','updated'=>'datetime','userId'=>'int','chatId'=>'varchar','botId'=>'varchar','title'=>'varchar','messages'=>'text'],
    ];
    public static function rows(string $sql): array {
        global $wpdb;
        $prior = $wpdb->suppress_errors(true);
        try {
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if ($wpdb->last_error || !is_array($rows)) throw new RuntimeException('読取エラー');
            return $rows;
        } finally {
            $wpdb->flush();
            $wpdb->suppress_errors($prior);
        }
    }
    public static function version(): string {
        return defined('MWAI_VERSION') ? (string)MWAI_VERSION : '';
    }
    public static function table(string $key, bool $diagnose = false): string {
        global $wpdb;
        if (!isset(self::COLUMNS[$key]) || !preg_match('/^[a-zA-Z0-9_]+$/D',$wpdb->prefix)) throw new RuntimeException();
        if (aisd_is_kill_switch_active() || !aisd_hmac_constant_valid()) throw new RuntimeException('停止中・外部鍵未設定');
        $version = self::version();
        // chats: wp_mwai_chats columns and message format are identical in 3.8.0, 3.8.9 and 4.0.0 (columns are also checked below).
        // logs (Insights, Pro only): verified on 4.0.0 only.
        if (!($version === '4.0.0' || ($key === 'chats' && version_compare($version, '3.8.0', '>=') && version_compare($version, '4.1', '<')))) throw new RuntimeException('未対応バージョン');
        $opts = get_option('mwai_options',[]);
        if (!in_array($opts[$key === 'logs' ? 'module_statistics':'chatbot_discussions'] ?? null,[true,1,'1'],true)) {
            throw new RuntimeException('機能停止中・設定不明');
        }
        if (!$diagnose && !self::approved($key)) throw new RuntimeException('読取未承認');
        $table = $wpdb->prefix.'mwai_'.$key;
        $cols = array_column(self::rows("SHOW COLUMNS FROM `$table`"),null,'Field');
        foreach (self::COLUMNS[$key] as $field=>$type) {
            $actual = strtolower($cols[$field]['Type'] ?? '');
            $ok = match ($type) {
                'int'=>preg_match('/^(bigint|int)\b/',$actual),
                'text'=>preg_match('/^(longtext|mediumtext|text|json)$/',$actual),
                'number'=>preg_match('/^(float|double|decimal)\b/',$actual),
                default=>str_starts_with($actual,$type),
            };
            if (!$ok) throw new RuntimeException('未対応の列構成');
        }
        if (($cols['id']['Key'] ?? '') !== 'PRI' || count(array_filter($cols,fn($c)=>$c['Key']==='PRI')) !== 1) {
            throw new RuntimeException('主キー未確認');
        }
        return $table;
    }
    public static function approved(string $key): bool {
        $p = get_option('aisd_native_permissions',[]);
        return !empty($p[$key]) && ($p['version'] ?? null) === self::version()
            && user_can((int)($p['actor'] ?? 0),'aisd_manage_settings') && user_can((int)$p['actor'],'manage_options');
    }
    public static function audit(string $event, string $id=''): void {
        $target = $id === '' ? '' : hash_hmac('sha256','native:'.$id,aisd_hmac_secret() ?? '');
        if (aisd_audit_log('native_'.$event,'native',$target) !== 1) throw new RuntimeException('監査記録不可');
    }

    /** Aggregate before returning data to PHP. Never join turns or infer a per-call identity. */
    public static function costs(string $table, string $from, string $to, bool $all=false): array {
        global $wpdb;
        $scope = $all ? '' : "AND scope='chatbot'";
        $tokens = [];
        foreach (['in_tokens','cached_tokens','out_tokens'] as $k) {
            $val = "JSON_UNQUOTE(JSON_EXTRACT(doc,'$.$k'))";
            $tokens[] = "CASE WHEN $val REGEXP '^[0-9]{1,12}$' THEN CAST($val AS UNSIGNED) END AS $k";
        }
        $select = implode(',',$tokens);
        $sql = "SELECT /*+ MAX_EXECUTION_TIME(8000) */ DATE(DATE_ADD(time,INTERVAL 9 HOUR)) day_jst,
            model,feature,scope,type,accuracy,COUNT(*) calls,COUNT(usd) priced,SUM(usd) usd,
            SUM(in_tokens) input_n,COUNT(in_tokens) input_known,
            SUM(IF(cached_tokens<=in_tokens,cached_tokens,NULL)) cache_n,
            COUNT(IF(cached_tokens<=in_tokens,cached_tokens,NULL)) cache_known,
            SUM(out_tokens) output_n,COUNT(out_tokens) output_known
            FROM (SELECT time,model,feature,scope,type,accuracy,
                IF(price>=0 AND price<1000000000,CAST(price AS DECIMAL(30,14)),NULL) usd,$select
                FROM (SELECT time,model,feature,scope,type,accuracy,price,
                    CASE WHEN OCTET_LENGTH(stats)<=8192 AND JSON_VALID(stats) THEN stats ELSE '{}' END doc
                    FROM `$table` WHERE time>=%s AND time<%s $scope LIMIT 100001) src LIMIT 100001) priced_rows
            GROUP BY day_jst,model,feature,scope,type,accuracy ORDER BY day_jst LIMIT 5001";
        $rows = self::rows($wpdb->prepare($sql,$from,$to));
        if (count($rows)>5000 || array_sum(array_column($rows,'calls'))>100000) throw new LengthException();
        return self::summarize($rows);
    }
    public static function summarize(array $rows): array {
        $fx = aisd_get_fx_map();
        $result = ['calls'=>0,'priced'=>0,'usd'=>null,'jpy'=>null,'missing_fx'=>0,'provisional'=>false,
            'days'=>[],'models'=>[],'categories'=>[],'scopes'=>[],'accuracy'=>[]];
        foreach ($rows as $r) {
            $day = $r['day_jst'];
            $model = $r['model'] ?: '不明';
            $type = match ($r['feature']) {'completion'=>'Chat','embedding'=>'Embedding',default=>'その他・不明'};
            $result['scopes'][$r['scope'] ?: '不明'] = ($result['scopes'][$r['scope'] ?: '不明'] ?? 0)+(int)$r['calls'];
            $result['accuracy'][$r['accuracy'] ?: '不明'] = ($result['accuracy'][$r['accuracy'] ?: '不明'] ?? 0)+(int)$r['calls'];
            $rate = aisd_lookup_fx_usdjpy($day,$fx);
            if ($r['priced'] && !$rate) $result['missing_fx'] += (int)$r['priced'];
            if (!empty($rate['provisional'])) $result['provisional']=true;
            $add = static function (&$bucket) use ($r,$rate) {
                foreach (['calls','priced','input_known','cache_known','output_known','input_n','cache_n','output_n'] as $k) {
                    $bucket[$k] = ($bucket[$k] ?? 0)+(int)$r[$k];
                }
                if ($r['priced']) {
                    $bucket['usd'] = ($bucket['usd'] ?? 0)+(float)$r['usd'];
                    if ($rate) $bucket['jpy']=($bucket['jpy'] ?? 0)+$rate['rate']*(float)$r['usd'];
                }
            };
            $add($result);
            $add($result['days'][$day]);
            $add($result['models'][$type.' / '.$model]);
            $add($result['categories'][$type]);
        }
        if ($result['missing_fx']) $result['jpy']=null;
        return $result;
    }

    public static function messages(?string $json): ?array {
        if ($json===null || strlen($json)>131072) return null;
        $raw=json_decode($json,true,24);
        if (!is_array($raw) || !array_is_list($raw) || count($raw)>2000) return null;
        $out=[];
        foreach ($raw as $item) {
            $role=$item['role'] ?? '';
            if (!in_array($role,['user','assistant'],true) || !empty($item['deleted'])) continue;
            $body=$item['content'] ?? '';
            if (!is_string($role)) continue;
            if (is_array($body)) {
                $parts=[];
                foreach ($body as $part) {
                    if (in_array($part['type'] ?? '',['text','input_text','output_text'],true) && is_string($part['text'] ?? null)) $parts[]=$part['text'];
                }
                $body=implode("\n",$parts);
            }
            if (!is_string($body) || trim($body)==='') continue;
            $ts=$item['timestamp'] ?? null;
            $out[]=['context'=>!empty($item['extra']['embeddings']),'role'=>$role,'text'=>trim($body),'utc'=>is_numeric($ts) && $ts>=1000000000000 && $ts<4102444800000
                ? gmdate('Y-m-d H:i:s',(int)floor($ts/1000)) : null];
        }
        return $out;
    }
    public static function normalized(string $text): string {
        if (function_exists('mb_convert_kana')) $text=mb_convert_kana($text,'asKV','UTF-8');
        else {
            $text=preg_replace_callback('/[！-～]/u',static fn($m)=>html_entity_decode('&#'.((ord($m[0][1])&63)*64+(ord($m[0][2])&63)-3808).';',ENT_NOQUOTES,'UTF-8'),$text);
        }
        $normalized=preg_replace('/[?？。]+$/u','',trim(preg_replace('/[\s　]+/u',' ',$text)));
        return $normalized!=='' ? $normalized : $text;
    }
    /** Loose form for partial matching: normalized, lower case, no spaces, punctuation or symbols. */
    public static function loose(string $text): string {
        $text=mb_strtolower(self::normalized($text),'UTF-8');
        return (string)preg_replace('/[\s\p{P}\p{S}ー～]+/u','',$text);
    }
    public static function jst(string $utc): string {
        return gmdate('Y-m-d H:i',strtotime($utc.' UTC')+32400);
    }
    public static function account($id): string {
        return $id===null ? 'guest' : ((int)$id>0 ? (string)(int)$id : 'unknown');
    }
    public static function label($id): string {
        if ($id==='guest') return 'ゲスト（合算）';
        if ($id==='unknown') return '判別不能';
        // Same style as AI Engine Discussions (User #1). The login name is not shown.
        return 'ユーザー #'.(int)$id;
    }
    public static function fingerprint(string $text): string {
        return hash_hmac('sha256','faq:'.self::normalized($text),aisd_hmac_secret());
    }
}
