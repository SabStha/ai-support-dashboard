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
        $r=['questions'=>0,'sessions'=>0,'started'=>0,'active'=>0,'prior'=>0,'prior_started'=>0,'missing'=>0,'undated'=>0,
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
                $times=[];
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
                    $times[]=strtotime($ts.' UTC');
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
                                $terms[$hash]=['n'=>0,'text'=>$detail ? wp_html_excerpt($m['text'],100,'…') : '','loose'=>mb_substr(AISD_Native::loose($m['text']),0,200,'UTF-8')];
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
                // Sessions from Discussions: same conversation, a new session after a gap of 30 minutes or more.
                if ($times) {
                    sort($times,SORT_NUMERIC);
                    $sessions=1;
                    for ($k=1;$k<count($times);$k++) if ($times[$k]-$times[$k-1]>=1800) $sessions++;
                    $r['sessions']+=$sessions;
                }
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
            if ($settings['match']!=='exact') $terms=aisd_merge_similar($terms,'n',['n']);
            $terms=array_filter($terms,fn($v)=>$v['n']>=$settings['minimum']);
            uasort($terms,fn($a,$b)=>$b['n']<=>$a['n']);
            $r['faq']=array_map(fn($v)=>array_diff_key($v,['loose'=>1]),array_slice($terms,0,$settings['faq'],true));
            if (isset($quality) && !$quality->limited) $r['unanswered']=$quality->unanswered($settings);
        }
        ksort($r['days']);
        arsort($r['bots']);
        if (isset($quality)) $r['quality']=$quality;
        return $r;
    }
}

/** Character pairs of a loose string, for a similarity score. */
function aisd_pairs(string $s): array {
    $out=[];
    $n=mb_strlen($s,'UTF-8');
    for ($i=0;$i<$n-1;$i++) $out[mb_substr($s,$i,2,'UTF-8')]=true;
    return $out;
}

/**
 * Partial match: merge question groups that say nearly the same thing.
 * Two groups merge when the shorter loose text (4+ characters) is inside the longer one and is at least half
 * its length, or when their character pairs overlap 75% or more (Dice). The most asked wording is kept as the
 * label. Only the 800 largest groups are compared, so the cost stays bounded.
 */
function aisd_merge_similar(array $items,string $key,array $sum): array {
    uasort($items,fn($a,$b)=>$b[$key]<=>$a[$key]);
    $pool=array_slice($items,0,800,true);
    $rest=array_slice($items,800,null,true);
    $roots=[];
    foreach ($pool as $hash=>$item) {
        $l=$item['loose'] ?? '';
        $len=mb_strlen($l,'UTF-8');
        $pairs=aisd_pairs($l);
        $target=null;
        if ($len>=2) foreach ($roots as $rh=>$root) {
            $rl=$root['loose'];
            $rlen=mb_strlen($rl,'UTF-8');
            [$short,$long,$sl,$ll]=$len<=$rlen ? [$l,$rl,$len,$rlen] : [$rl,$l,$rlen,$len];
            if ($sl>=4 && 2*$sl>=$ll && str_contains($long,$short)) { $target=$rh; break; }
            $rp=$root['pairs'];
            if ($pairs && $rp) {
                $common=count(array_intersect_key($pairs,$rp));
                if (2*$common>=0.75*(count($pairs)+count($rp))) { $target=$rh; break; }
            }
        }
        if ($target===null) {
            $roots[$hash]=$item+['pairs'=>$pairs,'variants'=>1];
            continue;
        }
        foreach ($sum as $field) $roots[$target][$field]+=$item[$field];
        $roots[$target]['variants']++;
    }
    foreach ($roots as &$root) unset($root['pairs']);
    unset($root);
    return $roots+$rest;
}
