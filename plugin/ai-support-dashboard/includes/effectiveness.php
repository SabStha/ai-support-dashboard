<?php
defined('ABSPATH') || exit;

final class AISD_Effectiveness {
    const DEFAULTS = ['該当する情報が見つかりません','情報が不足しているため回答できません','お答えできません','回答できません','I could not find','I cannot answer'];
    const STATES = ['new'=>'未確認','need'=>'改善必要','ok'=>'問題なし','done'=>'対応済み'];
    private $settings;
    public $groups=[], $counts=[0,0], $repeats=[0,0], $rules, $limited=false;

    function __construct(private array $win, private bool $detail){
        $this->settings=aisd_lab_settings();
        $this->rules=$this->settings['fallback']?get_option('aisd_fallback_terms',self::DEFAULTS):[];
        $this->partial=$this->settings['match']!=='exact';
        $this->loose=array_values(array_filter(array_map([AISD_Native::class,'loose'],$this->rules),'strlen'));
    }
    private $partial=true, $loose=[];

    /** Exact: the phrase appears as written (case ignored). Partial: also ignore spaces/punctuation/width,
     *  and accept a continuous piece of at least half the phrase (6 characters or more). */
    function is_fallback(string $reply): bool {
        foreach($this->rules as $term) if(stripos($reply,$term)!==false) return true;
        if(!$this->partial) return false;
        $text=AISD_Native::loose($reply);
        if($text==='') return false;
        foreach($this->loose as $term){
            if(str_contains($text,$term)) return true;
            $len=mb_strlen($term,'UTF-8');
            $k=max(6,(int)ceil($len/2));
            if($len<$k) continue;
            for($i=0;$i+$k<=$len;$i++) if(str_contains($text,mb_substr($term,$i,$k,'UTF-8'))) return true;
        }
        return false;
    }

    // Pair only the immediately following assistant message. Ignore greetings.
    function scan($messages,$id){
        $seen=[];
        foreach($messages as $i=>$m){
            if($m['role']!=='user' || !$m['utc']) continue;
            $hash=AISD_Native::fingerprint($m['text']);
            $repeat=isset($seen[$hash]);
            $seen[$hash]=true;
            $t=$m['utc'];
            if($t>=$this->win['from_utc'] && $t<$this->win['to_utc']) $p=0;
            elseif($t>=$this->win['prior_from_utc'] && $t<$this->win['prior_to_utc']) $p=1;
            else continue;
            $this->counts[$p]++;
            $this->repeats[$p]+=(int)$repeat;
            if($p || !$this->detail) continue;
            if(!isset($this->groups[$hash])){
                if(count($this->groups)>=20000){$this->limited=true;continue;}
                $this->groups[$hash]=['text'=>wp_html_excerpt($m['text'],90,'…'),'loose'=>mb_substr(AISD_Native::loose($m['text']),0,200,'UTF-8'),'n'=>0,'fallback'=>0,'repeat'=>0,'context'=>0,'answers'=>0,'flags'=>0,'last'=>''];
            }
            $g=&$this->groups[$hash];
            $g['n']++;
            $repeat=$repeat && $this->settings['repeat'];
            $g['repeat']+=(int)$repeat;
            $reply=$messages[$i+1]??[];
            $fallback=false;
            if(($reply['role']??'')==='assistant'){
                $g['answers']++;
                $g['context']+=(int)!empty($reply['context']);
                $fallback=$this->rules && $this->is_fallback((string)$reply['text']);
            }
            $g['fallback']+=(int)$fallback;
            if($repeat || $fallback){
                $g['flags']++;
                $g['last']=max($g['last'],$t."/$id/$i");
            }
            unset($g);
        }
    }

    /** Questions whose reply contained a 回答不能表現, most frequent first (similar wording merged when partial). */
    function unanswered(array $settings): array {
        $items=array_filter($this->groups,fn($g)=>$g['fallback']>0);
        $items=array_map(fn($g)=>['text'=>$g['text'],'loose'=>$g['loose'],'n'=>$g['n'],'fallback'=>$g['fallback']],$items);
        if($this->partial) $items=aisd_merge_similar($items,'fallback',['n','fallback']);
        uasort($items,fn($a,$b)=>[$b['fallback'],$b['n']]<=>[$a['fallback'],$a['n']]);
        $total=array_sum(array_column($items,'fallback'));
        $list=array_map(fn($v)=>array_diff_key($v,['loose'=>1]),array_slice($items,0,$settings['faq'],true));
        return ['enabled'=>(bool)$this->rules,'detail'=>$this->detail,'groups'=>count($items),'total'=>$total,'list'=>$list];
    }

    static function metrics($from,$to){
        global $wpdb;
        $table=aisd_live_table();
        $sql=$wpdb->prepare("SELECT status,error_class,server_latency_ms FROM `$table`
          WHERE data_env='live' AND scope='chatbot' AND status IN ('completed','failed','interrupted')
          AND created_utc >= %s AND created_utc < %s LIMIT 50001",$from,$to);
        $rows=$wpdb->get_results($sql,ARRAY_A);
        if(!$rows || count($rows)>50000) return [null,null,null,0,0,0];
        $times=[];$errors=0;
        foreach($rows as $row){
            if($row['status']==='completed' && $row['server_latency_ms']!==null) $times[]=(int)$row['server_latency_ms'];
            if($row['status']==='failed' && in_array($row['error_class'],['provider_error','timeout','rate_limit'],true)) $errors++;
        }
        sort($times,SORT_NUMERIC);
        $n=count($times);
        return [$n?array_sum($times)/$n:null,$n?($times[intdiv($n-1,2)]+$times[intdiv($n,2)])/2:null,100*$errors/count($rows),$n,$errors,count($rows)];
    }

    static function can_edit(){
        return current_user_can('manage_options') && current_user_can('aisd_view_conversations') && current_user_can('aisd_view_overview');
    }

    static function save(){
        if(!self::can_edit() || !AISD_Native::approved('chats')) wp_die('権限がありません。');
        check_admin_referer('aisd_quality');
        $post=wp_unslash($_POST);
        if(isset($post['state'],$post['hash'],$post['mark']) && is_string($post['hash']) &&
            preg_match('/^[a-f0-9]{64}$/D',$post['hash']) && is_string($post['state']) && isset(self::STATES[$post['state']]) &&
            is_string($post['mark']) && preg_match('~^[0-9 :/-]{1,64}$~D',$post['mark'])){
            $map=get_option('aisd_quality_reviews',[]);
            unset($map[$post['hash']]);
            if($post['state']!=='new') $map[$post['hash']]=[$post['state'],$post['mark'],in_array($post['signal']??'', ['repeat','fallback','both'],true)?$post['signal']:''];
            update_option('aisd_quality_reviews',array_slice($map,-2000,null,true),false);
        }
        wp_safe_redirect(remove_query_arg(['_wpnonce'],wp_get_referer()?:admin_url('admin.php?page=aisd-report')).'#aisd-candidates');
        exit;
    }

    static function form(){
        echo '<form class="aisd-sensitive" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="aisd_quality">';
        wp_nonce_field('aisd_quality');
    }

    static function performance_cards($win,$chats){
        $q=$chats['quality']??null;
        if(!empty($chats['limited']) || ($q && $q->limited)) $q=null;
        $end=min($win['prior_to_utc'],gmdate('Y-m-d H:i:s',strtotime($win['prior_from_utc'].' UTC')+$win['days']*86400));
        $a=self::metrics($win['from_utc'],$win['to_utc']);
        $b=self::metrics($win['prior_from_utc'],$end);
        $a[6]=($q->counts[0]??0)?100*$q->repeats[0]/$q->counts[0]:null;
        $b[6]=($q->counts[1]??0)?100*$q->repeats[1]/$q->counts[1]:null;
        $cards=[];
        foreach([0=>'平均回答時間',1=>'回答時間中央値',2=>'APIエラー率（受付単位）',6=>'同一質問再送率'] as $i=>$label){
            $fmt=fn($v)=>$v===null?'—':($i<2?number_format($v/1000,3).'<em>秒</em>':number_format($v,1).'%');
            $sample=$i<2?$a[3].'件':($i===2?$a[4].' / '.$a[5].'件':($q?$q->repeats[0].' / '.$q->counts[0].'件':''));
            $source=$i<2?'収集データ · サーバー処理':($i===2?'収集データ':'Discussions');
            $cards[$i]='<div><span>'.$label.'<i>'.$source.'</i></span><strong>'.$fmt($a[$i]).'</strong><small>'.($a[$i]===null?'取得不可':$sample).' · 前期間 '.$fmt($b[$i]).'</small></div>';
        }
        return $cards;
    }
    static function methodology(){
        echo '<details class="ad-fold"><summary>回答パフォーマンスの計測条件<span>エラーと再送の定義</span></summary><p>再送だけでは誤回答と判断できません。</p><p class="aisd-scope">回答時間は完了分のサーバー処理時間。APIエラーは完了・失敗・中断のうち、提供元エラー、時間切れ、利用制限による失敗です。各期間が5万件を超える場合は時間とエラー率を表示しません。</p>
        <p class="aisd-scope">再送は同じ会話で表記を整えた質問が再び送られた回数 ÷ 保存質問数。期間前の発言も照合します。管理者のテストを含みます。</p></details>';
    }
    static function render_details($chats){
        $q=$chats['quality']??null;
        if(!empty($chats['limited']) || ($q && $q->limited)) $q=null;
        if(!current_user_can('aisd_view_conversations')) return;
        if(!$q){echo '<section class="ad-panel"><h2>回答改善候補ランキング</h2><p>会話データを取得できないか集計上限を超えました。</p></section>';return;}
        $q->ranking();
    }

    function ranked($map){
        $active=$closed=[];
        $votes=[];
        foreach($map as $review){
            $signal=$review[2]??'';
            if(!$signal || !in_array($review[0],['ok','need'],true)) continue;
            $votes[$signal]??=[1,2];
            $votes[$signal][0]+=(int)($review[0]==='need');
            $votes[$signal][1]++;
        }
        foreach($this->groups as $hash=>$g){
            if(!$g['flags']) continue;
            [$state,$mark]=$map[$hash]??['new',''];
            if($state!=='need' && $g['last']>$mark) $state='new';
            $g['state']=$state;
            $g['signal']=$g['fallback']?($g['repeat']?'both':'fallback'):'repeat';
            [$yes,$total]=$votes[$g['signal']]??[1,2];
            $g['weight']=$this->settings['learn']?$yes/$total:0;
            if(in_array($state,['ok','done'],true)) $closed[$hash]=$g;
            else $active[$hash]=$g;
        }
        uasort($active,fn($a,$b)=>[$b['state']==='need',$b['flags'],$b['weight'],$b['last']]<=>[$a['state']==='need',$a['flags'],$a['weight'],$a['last']]);
        return [$active,$closed];
    }

    function ranking(){
        [$active,$closed]=$this->ranked(get_option('aisd_quality_reviews',[]));
        $pop=(class_exists('AISD_Account_History')&&AISD_Account_History::can_view_question())?' data-history data-start="'.esc_attr($this->win['start_jst']??'').'" data-end="'.esc_attr($this->win['end_incl_jst']??'').'" data-period="'.esc_attr(($this->win['start_jst']??'').' ～ '.($this->win['end_incl_jst']??'')).'"':'';
        echo '<section class="ad-panel" id="aisd-candidates"'.$pop.'><div class="ad-label"><h2>回答改善候補ランキング</h2><span>要確認 '.count($active).'件</span></div>';
        echo '<div class="ad-review-head"><p>改善必要を優先し、回答不能表現または再送があった質問の件数順に表示します。両方に該当しても1件です。</p>';
        if(self::can_edit() && current_user_can('aisd_manage_settings')) echo '<a class="button aisd-sensitive" href="'.esc_url(admin_url('admin.php?page=aisd-config&tab=analysis')).'">分析設定を開く</a>';
        echo '</div><p class="aisd-scope">再送 '.($this->settings['repeat']?'有効':'無効').' · 回答不能表現 '.count($this->rules).'件 · 同数時の評価反映 '.($this->settings['learn']?'有効':'無効').'</p>';

        if(!$active) echo '<p>この期間の確認候補はありません。</p>';
        else $this->table($active);
        if($closed){
            echo '<details class="aisd-sensitive"><summary>確認済み '.count($closed).'件</summary>';
            $this->table($closed);
            echo '</details>';
        }
        echo '<p class="aisd-scope">資料添付は参照情報が保存された回答数 / 対応する回答数。添付なしでも検索の失敗とは限りません。確認済みの質問に新たな再送や回答不能表現があれば再表示します。</p></section>';
    }

    function table($items){
        echo '<p class="ad-scroll-help aisd-sensitive">表を横にスクロールして全項目を確認できます →</p><div class="aisd-scroll aisd-sensitive" role="region" aria-label="改善候補の一覧" tabindex="0"><table class="widefat striped"><thead><tr><th>質問</th><th>質問数</th><th>要確認発話</th><th>回答不能表現</th><th>再送</th><th>資料添付</th><th>確認状況</th></tr></thead><tbody>';
        foreach(array_slice($items,0,$this->settings['limit'],true) as $hash=>$g){
            $pop=(class_exists('AISD_Account_History')&&AISD_Account_History::can_view_question());
            echo '<tr'.($pop?' data-hash="'.esc_attr($hash).'"':'').'><td><span class="rc-q">'.esc_html($g['text']).'</span>'.($pop?' <button type="button" class="button rc-view" aria-label="'.esc_attr($g['text'].' の会話を見る').'">会話を見る</button>':'').'</td>';
            foreach(['n','flags','fallback','repeat'] as $field) echo '<td>'.number_format($g[$field]).'</td>';
            echo '<td>'.($g['answers']?$g['context'].' / '.$g['answers']:'—').'</td><td>';
            if(self::can_edit()){
                self::form();
                echo '<input type="hidden" name="signal" value="'.esc_attr($g['signal']).'"><input type="hidden" name="hash"  value="'.esc_attr($hash).'"><input type="hidden" name="mark" value="'.esc_attr($g['last']).'"><select aria-label="確認状況" name="state">';
                foreach(self::STATES as $key=>$label) echo '<option value="'.esc_attr($key).'" '.selected($g['state'],$key,false).'>'.$label.'</option>';
                echo '</select> <button class="button">保存</button></form>';
            } else echo esc_html(self::STATES[$g['state']]);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        if(count($items)>$this->settings['limit']) echo '<p>上位'.$this->settings['limit'].'件を表示しています。期間を絞って確認できます。</p>';
    }
}
add_action('admin_post_aisd_quality',[AISD_Effectiveness::class,'save']);
