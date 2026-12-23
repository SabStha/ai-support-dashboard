<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/effectiveness.php';

/** The creation window counts conversations. Individual question timestamps drive usage. */
final class AISD_Discussions {
    public static function read(string $table,array $win,array $filter=[],string $mode='overview'): array {
        global $wpdb;
        $detail=current_user_can('aisd_view_conversations');
        $from=$win['from_utc'];
        $to=$win['to_utc'];
        $start=$mode==='overview' ? $win['prior_from_utc'] : $from;
        $where=$wpdb->prepare('created < %s AND updated >= %s',$to,$start);
        if (($filter['account'] ?? '') !== '') {
            $key=$filter['account'];
            $where.=match ($key) {
                'guest'=>' AND userId IS NULL',
                'unknown'=>' AND userId IS NOT NULL AND userId<=0',
                default=>$wpdb->prepare(' AND userId=%d',(int)$key),
            };
        }
        if (($filter['bot'] ?? '') !== '') $where.=$wpdb->prepare(' AND botId=%s',$filter['bot']);
        if (($filter['login'] ?? '') !== '') {
            $match='%'.$wpdb->esc_like($filter['login']).'%';
            $where.=$wpdb->prepare(" AND userId IN (SELECT ID FROM `{$wpdb->users}` WHERE user_login LIKE %s)",$match);
        }
        $r=['questions'=>0,'started'=>0,'active'=>0,'prior'=>0,'prior_started'=>0,'missing'=>0,'undated'=>0,
            'days'=>[],'hours'=>array_fill(0,24,0),'bots'=>[],'accounts'=>[],'list'=>[],'faq'=>[],
            'classes'=>['登録'=>0,'ゲスト'=>0,'判別不能'=>0],'seen'=>0,'limited'=>false];
        $last=0;
        $bytes=0;
        $terms=[];
        if ($mode==='overview') $quality=new AISD_Effectiveness($win,$detail);
        $deadline=microtime(true)+6;
        do {
            $batch=AISD_Native::rows("SELECT /*+ MAX_EXECUTION_TIME(3000) */ id,userId,botId,created,updated,title,
                IF(OCTET_LENGTH(messages)<=131072,messages,NULL) messages FROM `$table`
                WHERE $where AND id>$last ORDER BY id LIMIT 64");
            foreach ($batch as $row) {
                $last=(int)$row['id'];
                $bytes+=strlen($row['messages'] ?? '');
                if ($r['seen']>=12000 || $bytes>33554432 || microtime(true)>$deadline) {
                    $r['limited']=true;
                    break 2;
                }
                $r['seen']++;
                $messages=AISD_Native::messages($row['messages']);
                $isNew=$row['created']>=$from;
                if ($messages===null) $r['missing']++;
                $messages??=[];
                if (isset($quality)) $quality->scan($messages,$last);
                $account=AISD_Native::account($row['userId']);
                $bot=$row['botId'] ?: '不明';
                $count=0;
                $all=0;
                $hit=empty($filter['faq']);
                $search=$filter['search'] ?? '';
                $found=$search==='' || stripos((string)$row['title'],$search)!==false;
                $byDay=[];
                foreach ($messages as $m) {
                    if (!$found && stripos($m['text'],$search)!==false) $found=true;
                    if ($m['role']!=='user') continue;
                    $all++;
                    $ts=$m['utc'];
                    if (!$ts) { $r['undated']++; continue; }
                    if ($ts<$from) {
                        if ($ts>=$win['prior_from_utc'] && $ts<$win['prior_to_utc']) $r['prior']++;
                        continue;
                    }
                    if ($ts>=$to) continue;
                    $count++;
                    $local=AISD_Native::jst($ts);
                    $day=substr($local,0,10);
                    $byDay[$day]=($byDay[$day] ?? 0)+1;
                    $r['days'][$day]=($r['days'][$day] ?? 0)+1;
                    $r['hours'][(int)substr($local,11,2)]++;
                    if ($mode==='overview' || !$hit) {
                        $hash=AISD_Native::fingerprint($m['text']);
                        if (!$hit && hash_equals($hash,$filter['faq'])) $hit=true;
                        if ($mode==='overview') {
                            if (!isset($terms[$hash])) {
                                if (count($terms)>=20000) { $r['limited']=true; break 3; }
                                $terms[$hash]=['n'=>0,'text'=>$detail ? wp_html_excerpt($m['text'],100,'…') : ''];
                            }
                            $terms[$hash]['n']++;
                        }
                    }
                }
                if ($row['created']>=$win['prior_from_utc'] && $row['created']<$win['prior_to_utc']) $r['prior_started']++;
                if (!$found || !$hit) continue;
                if (!$isNew && !$count && ($row['updated']<$from || $row['updated']>=$to)) continue;
                if ($isNew) $r['started']++;
                $r['active']++;
                $r['questions']+=$count;
                $class=match ($account) {'guest'=>'ゲスト','unknown'=>'判別不能',default=>'登録'};
                $r['classes'][$class]+=$count;
                $r['bots'][$bot]=($r['bots'][$bot] ?? 0)+$count;
                if ($mode==='accounts') {
                    $r['accounts'][$account]??=['class'=>$class,'count'=>0,'chats'=>0,'first'=>$row['created'],'last'=>$row['updated'],'trend'=>[]];
                    $a=&$r['accounts'][$account];
                    $a['count']+=$count;
                    $a['chats']++;
                    $a['first']=min($a['first'],$row['created']);
                    $a['last']=max($a['last'],$row['updated']);
                    foreach ($byDay as $date=>$n) $a['trend'][$date]=($a['trend'][$date] ?? 0)+$n;
                    unset($a);
                }
                if ($mode==='history') {
                    unset($row['messages']);
                    $r['list'][]=$row+['count'=>$count,'total'=>count($messages),'all'=>$all,'account'=>$account];
                }
            }
        } while (count($batch)===64);
        if ($mode==='overview' && !$r['limited']) {
            $settings=aisd_lab_settings();
            $terms=array_filter($terms,fn($v)=>$v['n']>=$settings['minimum']);
            uasort($terms,fn($a,$b)=>$b['n']<=>$a['n']);
            $r['faq']=array_slice($terms,0,$settings['faq'],true);
        }
        ksort($r['days']);
        arsort($r['bots']);
        if (isset($quality)) $r['quality']=$quality;
        return $r;
    }
}
