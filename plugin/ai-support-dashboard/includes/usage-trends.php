<?php
if (!defined('ABSPATH')) exit;

/**
 * 利用傾向分析 (page slug aisd-accounts).
 * Source: authorized AI Engine Discussions only. Never joins collector, network or session data and never reads
 * the native ip or extra columns. Unit of analysis: a user message with its own timestamp ("eligible question").
 * Independent of AISD_Discussions::read(), so Management Dashboard V2 aggregation is untouched.
 */
final class AISD_Usage_Trends {
    const PAGE = 25;
    const MAX_ROWS = 12000;
    const MAX_BYTES = 33554432;
    const SECONDS = 6;

    private static function bucket(): array {
        return ['q'=>0,'conv'=>[],'grid'=>array_fill(0,168,0),'acc'=>[],'pq'=>0,'pconv'=>[],'pacc'=>[]];
    }

    /** One pass over conversations that can hold questions in the selected or the comparison period. */
    public static function scan(string $table, array $win): array {
        global $wpdb;
        $from=$win['from_utc']; $to=$win['to_utc']; $pf=$win['prior_from_utc']; $pt=$win['prior_to_utc'];
        $where=$wpdb->prepare('created < %s AND updated >= %s',$to,$pf);
        $r=['bots'=>[],'seen'=>0,'missing'=>0,'undated'=>0,'limited'=>false,'elapsed'=>0.0];
        $start=microtime(true);
        $deadline=$start+self::SECONDS;
        $last=0;
        $bytes=0;
        do {
            $batch=AISD_Native::rows("SELECT /*+ MAX_EXECUTION_TIME(3000) */ id,userId,botId,
                IF(OCTET_LENGTH(messages)<=131072,messages,NULL) messages FROM `$table`
                WHERE $where AND id>$last ORDER BY id LIMIT 64");
            foreach ($batch as $row) {
                $last=(int)$row['id'];
                $bytes+=strlen($row['messages'] ?? '');
                if ($r['seen']>=self::MAX_ROWS || $bytes>self::MAX_BYTES || microtime(true)>$deadline) {
                    $r['limited']=true;
                    break 2;
                }
                $r['seen']++;
                $messages=AISD_Native::messages($row['messages']);
                if ($messages===null) { $r['missing']++; continue; }
                $bot='b:'.(string)($row['botId'] ?? '');
                $account='a:'.AISD_Native::account($row['userId']);
                $id=$last;
                foreach ($messages as $m) {
                    if ($m['role']!=='user') continue;
                    $ts=$m['utc'];
                    if ($ts===null) { $r['undated']++; continue; }
                    $current=$ts>=$from && $ts<$to;
                    if (!$current && !($ts>=$pf && $ts<$pt)) continue;
                    $r['bots'][$bot]??=self::bucket();
                    $b=&$r['bots'][$bot];
                    if ($current) {
                        $local=strtotime($ts.' UTC')+32400;
                        $day=gmdate('Y-m-d',$local);
                        $b['q']++;
                        $b['conv'][$id]=($b['conv'][$id] ?? 0)+1;
                        $b['grid'][((int)gmdate('N',$local)-1)*24+(int)gmdate('G',$local)]++;
                        $b['acc'][$account]??=['q'=>0,'conv'=>[],'days'=>[],'first'=>$ts,'last'=>$ts];
                        $a=&$b['acc'][$account];
                        $a['q']++;
                        $a['conv'][$id]=true;
                        $a['days'][$day]=true;
                        if ($ts<$a['first']) $a['first']=$ts;
                        if ($ts>$a['last']) $a['last']=$ts;
                        unset($a);
                    } else {
                        $b['pq']++;
                        $b['pconv'][$id]=($b['pconv'][$id] ?? 0)+1;
                        $b['pacc'][$account]=true;
                    }
                    unset($b);
                }
            }
        } while (count($batch)===64);
        $r['elapsed']=microtime(true)-$start;
        return $r;
    }

    /** Combine bot buckets; $bot null = all bots. Keys stay prefixed so numeric IDs never collide. */
    public static function view(array $scan, ?string $bot): array {
        $v=self::bucket();
        foreach ($scan['bots'] as $key=>$b) {
            if ($bot!==null && $key!=='b:'.$bot) continue;
            $v['q']+=$b['q'];
            $v['pq']+=$b['pq'];
            $v['conv']+=$b['conv'];
            $v['pconv']+=$b['pconv'];
            $v['pacc']+=$b['pacc'];
            foreach ($b['grid'] as $i=>$n) $v['grid'][$i]+=$n;
            foreach ($b['acc'] as $k=>$a) {
                if (!isset($v['acc'][$k])) { $v['acc'][$k]=$a; continue; }
                $t=&$v['acc'][$k];
                $t['q']+=$a['q'];
                $t['conv']+=$a['conv'];
                $t['days']+=$a['days'];
                $t['first']=min($t['first'],$a['first']);
                $t['last']=max($t['last'],$a['last']);
                unset($t);
            }
        }
        return $v;
    }

    public static function registered(array $accounts): array {
        return array_values(array_filter(array_keys($accounts),static fn($k)=>!in_array($k,['a:guest','a:unknown'],true)));
    }

    /** Conversation-level summary from per-conversation eligible question counts. */
    public static function conversations(array $counts): array {
        $d=[0,0,0,0];
        foreach ($counts as $n) $d[$n===1?0:($n<=3?1:($n<=5?2:3))]++;
        $c=count($counts);
        $q=array_sum($counts);
        return ['c'=>$c,'q'=>$q,'avg'=>$c?$q/$c:null,'single'=>$c?100*$d[0]/$c:null,'dist'=>$d];
    }

    /** Weekday×hour slots that exist inside the selected period and are not in the future. */
    public static function covered(array $win): array {
        $slots=[];
        $t=strtotime($win['from_utc'].' UTC');
        $end=min(strtotime($win['to_utc'].' UTC'),time());
        for (; $t<$end && count($slots)<168; $t+=3600) {
            $slots[((int)gmdate('N',$t+32400)-1)*24+(int)gmdate('G',$t+32400)]=true;
        }
        return $slots;
    }
}

function aisd_trends_bot_names(): array {
    $names=[];
    foreach ((array)get_option('mwai_chatbots',[]) as $bot) {
        if (is_array($bot) && isset($bot['botId']) && is_scalar($bot['botId'])) {
            $names[(string)$bot['botId']]=is_string($bot['name'] ?? null) && $bot['name']!=='' ? $bot['name'] : (string)$bot['botId'];
        }
    }
    return $names;
}

function aisd_trends_label(string $key): string {
    $id=substr($key,2);
    if ($id==='guest') return 'ゲスト（合算）';
    if ($id==='unknown') return '判別不能（合算）';
    return AISD_Native::label($id);
}

function aisd_trends_number($v,$digits=0,$suffix=''): string {
    return $v===null ? '—' : number_format($v,$digits).$suffix;
}

function aisd_trends_hidden(array $fields): void {
    foreach ($fields as $k=>$v) if ($v!=='') echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';
}

function aisd_trends_screen(): void {
    $page=admin_url('admin.php?page=aisd-accounts');
    $today=wp_date('Y-m-d',null,new DateTimeZone('Asia/Tokyo'));
    $monday=(new DateTimeImmutable($today,new DateTimeZone('Asia/Tokyo')))->modify('monday this week')->format('Y-m-d');
    $start=aisd_native_input('start') ?: $monday;
    $end=aisd_native_input('end') ?: $today;
    $bot=aisd_native_input('bot');
    $login=aisd_native_input('login');
    $kind=aisd_native_input('kind');
    if (!in_array($kind,['staff','guest','unknown'],true)) $kind='';
    $account=aisd_native_input('account');
    if (!preg_match('/^(guest|unknown|[1-9][0-9]*)$/D',$account)) $account='';
    $sorts=['count'=>'質問の多い順','chats'=>'会話の多い順','days'=>'利用日数の多い順','avg'=>'会話あたり質問数の多い順','last'=>'最後の質問が新しい順','first'=>'最初の質問が早い順'];
    $sort=aisd_native_input('sort');
    if (!isset($sorts[$sort])) $sort='count';
    $idx=min(3999,absint(aisd_native_input('idx')));
    $names=aisd_trends_bot_names();
    ?>
    <div class="wrap aisd-trends" lang="ja">
      <header class="at-head">
        <div><div class="at-brand"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> AIサポート管理</div><h1>利用傾向分析</h1></div>
        <span class="at-tag">Discussions · JST</span>
      </header>
      <hr class="wp-header-end">
    <?php
    try {
        $win=aisd_compute_period_window('custom',null,$start,$end);
    } catch (InvalidArgumentException $e) {
        aisd_trends_filters($page,$start,$end,$bot,$names,[]);
        echo '<p role="alert" class="at-msg at-error">期間は本日までの366日以内で、開始日から終了日の順に指定してください。</p></div>';
        return;
    }
    try {
        $table=AISD_Native::table('chats');
        AISD_Native::audit('aisd_accounts');
        $scan=AISD_Usage_Trends::scan($table,$win);
        $first=AISD_Native::rows("SELECT MIN(created) first FROM `$table`")[0]['first'] ?? null;
    } catch (Throwable $e) {
        aisd_trends_filters($page,$start,$end,$bot,$names,[]);
        echo '<p role="alert" class="at-msg at-error">取得不可 · システム設定で Discussions の連携許可・機能・対応版をご確認ください。</p></div>';
        return;
    }
    $seen=[];
    foreach ($scan['bots'] as $k=>$b) $seen[substr($k,2)]=true;
    aisd_trends_filters($page,$start,$end,$bot,$names,array_keys($seen));
    if ($bot!=='' && !isset($seen[$bot]) && !isset($names[$bot])) $bot='';
    $v=AISD_Usage_Trends::view($scan,$bot===''?null:$bot);
    $partial=$scan['limited'] || $scan['missing']>0;
    $comparable=!$partial && $first!==null && $first<=$win['prior_from_utc'];
    $cur=AISD_Usage_Trends::conversations(array_values($v['conv']));
    $pre=AISD_Usage_Trends::conversations(array_values($v['pconv']));
    $reg=AISD_Usage_Trends::registered($v['acc']);
    $preg=AISD_Usage_Trends::registered($v['pacc']);
    $both=count(array_intersect($reg,$preg));
    ?>
      <p class="at-context">選択期間 <?= esc_html($win['start_jst'].' ～ '.$win['end_incl_jst']) ?>（<?= (int)$win['days'] ?>日）　｜　比較期間 <?= esc_html($win['prior_start_jst'].' ～ '.$win['prior_end_incl']) ?>（同じ日数）<?= $bot!==''?' · ボット：'.esc_html($names[$bot] ?? $bot):'' ?> · 管理者のテスト利用を含む · <?= esc_html(AISD_Native::jst(gmdate('Y-m-d H:i:s'))) ?> JST 取得</p>
      <p class="at-msg">区分はログイン状態で決めています：ログインして利用＝社員（ユーザー #番号）、ログインなし＝お客様（ゲスト）。社員がログインせずに使った場合はお客様（ゲスト）に含まれます。共有アカウントは複数人で利用されることがあり、アカウント数は人数を表しません。質問時刻は勤務時間を示すものではありません。</p>
      <?php if ($scan['limited']) { ?><p role="alert" class="at-msg at-error"><strong>部分集計</strong> · 処理上限（<?= number_format(AISD_Usage_Trends::MAX_ROWS) ?>会話・<?= (int)AISD_Usage_Trends::SECONDS ?>秒・32MB）に達したため、一部の会話を読み取っていません。表示値は完全な合計ではありません。期間を短くしてください。</p><?php } ?>
      <?php if ($scan['missing']) { ?><p role="alert" class="at-msg at-error"><strong>部分集計</strong> · 形式またはサイズ（128KB超）により読み取れない会話が <?= number_format($scan['missing']) ?>件あります。</p><?php } ?>
      <?php if ($scan['undated']) { ?><p class="at-msg">日時が記録されていない質問 <?= number_format($scan['undated']) ?>件は期間を判定できないため集計に含めていません。</p><?php } ?>
      <?php if (!$partial && !$comparable) { ?><p class="at-msg">比較期間の一部が保存記録の開始（<?= esc_html($first?AISD_Native::jst($first):'記録なし') ?> JST）より前のため、前期間との比較は表示しません。</p><?php } ?>

      <section aria-labelledby="at-kpi-h">
        <div class="at-label"><h2 id="at-kpi-h">アカウントの利用状況</h2><span>期間内に質問がある会話・アカウントを集計<?= $partial?' · 部分集計':'' ?></span></div>
        <div class="at-kpis">
          <article class="at-card at-kpi at-emphasis"><h3>利用登録アカウント数</h3>
            <div class="at-value" data-metric="registered"><?= number_format(count($reg)) ?><small>件</small></div>
            <p><?php if ($comparable) { $d=count($reg)-count($preg); echo '前期間 '.number_format(count($preg)).'件 · 差 '.($d>=0?'+':'').number_format($d).'件'; } else echo $partial?'部分集計のため比較なし':'前期間：比較不可'; ?><br>アカウント数であり人数ではありません</p></article>
          <article class="at-card at-kpi"><h3>両期間で利用したアカウント</h3>
            <div class="at-value" data-metric="both"><?= $comparable?number_format($both).'<small>件</small>':'—' ?></div>
            <p><?= $comparable?'前期間と選択期間の両方で質問がある登録アカウント':($partial?'部分集計のため算出なし':'前期間の記録が不足') ?></p></article>
          <article class="at-card at-kpi"><h3>会話あたりの平均質問数</h3>
            <div class="at-value" data-metric="avg"><?= $cur['avg']===null?'—':number_format($cur['avg'],2).'<small>問</small>' ?></div>
            <p><?= number_format($cur['q']) ?>問 / <?= number_format($cur['c']) ?>会話<?= $comparable && $pre['avg']!==null ? ' · 前期間 '.number_format($pre['avg'],2).'問':'' ?></p></article>
          <article class="at-card at-kpi"><h3>1問のみの会話割合</h3>
            <div class="at-value" data-metric="single"><?= $cur['single']===null?'—':number_format($cur['single'],1).'<small>%</small>' ?></div>
            <p><?= number_format($cur['dist'][0]) ?> / <?= number_format($cur['c']) ?>会話<?= $comparable && $pre['single']!==null ? ' · 前期間 '.number_format($pre['single'],1).'%':'' ?></p></article>
        </div>
      </section>

      <section class="at-analysis">
        <?php aisd_trends_heatmap($v['grid'],AISD_Usage_Trends::covered($win),$partial); ?>
        <article class="at-card" aria-labelledby="at-dist-h">
          <div class="at-card-head"><div><h2 id="at-dist-h">会話ごとの質問数分布</h2><p>期間内の質問がある会話のみ · 期間外の質問は数えない</p></div></div>
          <div class="at-dist" data-total="<?= (int)$cur['c'] ?>">
          <?php foreach (['1問','2〜3問','4〜5問','6問以上'] as $i=>$label) {
              $n=$cur['dist'][$i];
              $pct=$cur['c']?100*$n/$cur['c']:null; ?>
            <div class="at-dist-row" data-bucket="<?= $i ?>"><span><?= $label ?></span><div class="at-track"><i style="width:<?= esc_attr(number_format($pct ?? 0,2,'.','')) ?>%"></i></div>
              <strong><?= number_format($n) ?>件</strong><small><?= $pct===null?'—':number_format($pct,1).'%' ?></small></div>
          <?php } ?>
          </div>
          <p class="at-foot"><?= $cur['c']?'対象 '.number_format($cur['c']).'会話 · '.number_format($cur['q']).'問':'期間内の質問はありません' ?></p>
          <p class="at-note">質問数や会話の終了は、回答の品質・満足度・解決を示すものではありません。</p>
        </article>
      </section>
    <?php
    aisd_trends_bots($scan,$names,$bot);
    aisd_trends_table($page,$v,$win,compact('start','end','bot','login','account','sort','idx','kind'),$sorts);
    ?>
      <details class="at-card at-method"><summary>集計方法・注意事項</summary>
        <p>質問：日時が記録されたユーザーメッセージのうち、選択期間（JST）内のもの。会話：その質問を1件以上含む会話（管理者の更新のみの会話は含めません）。利用日数：質問があった JST の日付数。比較期間：選択期間の直前の同じ日数。両期間で利用：両期間に質問がある登録アカウント ID の共通部分。</p>
        <p>読み取り元は許可済みの AI Engine Discussions のみです。収集データ（ネットワーク・セッション）とは結合せず、IP アドレスやセッション情報でゲストを区別しません。処理上限は 12,000 会話・6 秒・32MB です。</p>
      </details>
    </div>
    <?php
}

function aisd_trends_filters(string $page,string $start,string $end,string $bot,array $names,array $seen): void {
    $ids=array_unique(array_merge(array_keys($names),array_map('strval',$seen)));
    ?>
      <form method="post" action="<?= esc_url($page) ?>" class="at-card at-filters">
        <?php wp_nonce_field('aisd_native_search'); ?>
        <label>開始日<input type="date" name="start" required value="<?= esc_attr($start) ?>"></label>
        <label>終了日<input type="date" name="end" required value="<?= esc_attr($end) ?>"></label>
        <label>ボット<select name="bot"><option value="">すべてのボット</option>
          <?php foreach ($ids as $id) echo '<option value="'.esc_attr($id).'" '.selected($bot,$id,false).'>'.esc_html($names[$id] ?? ($id===''?'ID なし':$id)).'</option>'; ?>
        </select></label>
        <button class="button button-primary">表示</button>
        <a class="button" href="<?= esc_url($page) ?>">解除</a>
      </form>
    <?php
}

function aisd_trends_heatmap(array $grid,array $covered,bool $partial): void {
    $days=['月','火','水','木','金','土','日'];
    $max=0;
    foreach ($covered as $i=>$_) $max=max($max,$grid[$i]);
    $peaks=[];
    if ($max>0) foreach ($grid as $i=>$n) if ($n===$max) $peaks[]=$days[intdiv($i,24)].' '.($i%24).'時台';
    ?>
        <article class="at-card at-heat-card" aria-labelledby="at-heat-h">
          <div class="at-card-head"><div><h2 id="at-heat-h">曜日・時間帯別の利用傾向</h2><p>全アカウント合計 · 質問時刻（JST）<?= $partial?' · 部分集計':'' ?></p></div>
            <span class="at-muted"><?= $peaks?esc_html('最多：'.$peaks[0].'（'.number_format($max).'問）'.(count($peaks)>1?' 他'.(count($peaks)-1).'枠':'')):'' ?></span></div>
          <div class="at-scroll">
            <table class="at-heat" data-heatmap>
              <caption class="screen-reader-text">曜日・時間帯別の質問数</caption>
              <thead><tr><td></td><?php for ($h=0;$h<24;$h++) echo '<th scope="col">'.sprintf('%02d',$h).'</th>'; ?></tr></thead>
              <tbody>
              <?php foreach ($days as $d=>$day) {
                  echo '<tr><th scope="row">'.$day.'</th>';
                  for ($h=0;$h<24;$h++) {
                      $i=$d*24+$h;
                      $n=$grid[$i];
                      if (!isset($covered[$i])) {
                          $text=$day.'曜日 '.sprintf('%02d',$h).'時台：期間外（データなし）';
                          echo '<td class="na" data-n="" tabindex="-1" title="'.esc_attr($text).'" aria-label="'.esc_attr($text).'"></td>';
                          continue;
                      }
                      $level=$n===0?0:max(1,(int)ceil(4*$n/$max));
                      $text=$day.'曜日 '.sprintf('%02d',$h).'時台：'.number_format($n).'問';
                      echo '<td class="l'.$level.'" data-n="'.$n.'" tabindex="-1" title="'.esc_attr($text).'" aria-label="'.esc_attr($text).'">'.($n?number_format($n):'').'</td>';
                  }
                  echo '</tr>';
              } ?>
              </tbody>
            </table>
          </div>
          <div class="at-legend" aria-hidden="true"><span>0問</span><i class="l0"></i><i class="l1"></i><i class="l2"></i><i class="l3"></i><i class="l4"></i><span><?= $max?'最多 '.number_format($max).'問':'—' ?></span><i class="na"></i><span>期間外</span></div>
          <p class="at-heat-info" role="status" aria-live="polite" data-heat-info>セルにポインターを合わせるか、表内を矢印キーで移動すると質問数を表示します。</p>
          <details><summary>曜日別の合計を見る</summary>
            <table class="widefat at-small"><thead><tr><th>曜日</th><th>質問数</th></tr></thead><tbody>
            <?php foreach ($days as $d=>$day) echo '<tr><td>'.$day.'</td><td>'.number_format(array_sum(array_slice($grid,$d*24,24))).'</td></tr>'; ?>
            </tbody></table>
          </details>
        </article>
    <?php
}

function aisd_trends_bots(array $scan,array $names,string $selected): void {
    $all=AISD_Usage_Trends::view($scan,null);
    $rows=[];
    foreach ($scan['bots'] as $key=>$b) {
        if ($b['q']>0) $rows[substr($key,2)]=AISD_Usage_Trends::conversations(array_values($b['conv']));
    }
    if (count($rows)<2) return;
    uasort($rows,static fn($a,$b)=>$b['q']<=>$a['q']);
    ?>
      <section class="at-card at-bots" aria-labelledby="at-bots-h">
        <div class="at-card-head"><div><h2 id="at-bots-h">ボット別の利用傾向</h2><p>選択期間に複数のボットで質問がある場合のみ表示 · ボットの絞込前の全体に対する割合</p></div></div>
        <div class="at-bot-grid">
        <?php foreach ($rows as $id=>$s) { ?>
          <div class="at-bot<?= $selected===(string)$id?' at-selected':'' ?>" data-bot="<?= esc_attr((string)$id) ?>">
            <span class="at-muted"><?= esc_html($names[$id] ?? ($id===''?'ID なし':(string)$id)) ?></span>
            <strong><?= number_format($s['q']) ?><small>問</small></strong>
            <span class="at-muted"><?= number_format($s['c']) ?>会話 · 全体の <?= number_format(100*$s['q']/max(1,$all['q']),1) ?>% · <?= number_format($s['avg'],2) ?>問 / 会話</span>
          </div>
        <?php } ?>
        </div>
      </section>
    <?php
}

function aisd_trends_table(string $page,array $v,array $win,array $f,array $sorts): void {
    $rows=[];
    foreach ($v['acc'] as $key=>$a) {
        $id=substr($key,2);
        if ($f['account']!=='' && $id!==$f['account']) continue;
        if ($f['kind']!=='' && $f['kind']!==($id==='guest'?'guest':($id==='unknown'?'unknown':'staff'))) continue;
        if ($f['login']!=='') {
            $user=in_array($id,['guest','unknown'],true) ? null : get_userdata((int)$id);
            if (!$user || stripos($user->user_login,$f['login'])===false) continue;
        }
        $c=count($a['conv']);
        $rows[]=['key'=>$key,'id'=>$id,'label'=>aisd_trends_label($key),'class'=>$id==='guest'?'お客様（ゲスト）':($id==='unknown'?'判別不能':'社員'),
            'count'=>$a['q'],'chats'=>$c,'days'=>count($a['days']),'avg'=>$a['q']/max(1,$c),'first'=>$a['first'],'last'=>$a['last']];
    }
    $sort=$f['sort'];
    usort($rows,static function($a,$b) use ($sort) {
        $c=$sort==='first' ? strcmp($a['first'],$b['first']) : ($sort==='last' ? strcmp($b['last'],$a['last']) : $b[$sort]<=>$a[$sort]);
        return $c ?: strcmp($a['label'],$b['label']);
    });
    $total=count($rows);
    $more=$total>($f['idx']+1)*AISD_Usage_Trends::PAGE;
    $rows=array_slice($rows,$f['idx']*AISD_Usage_Trends::PAGE,AISD_Usage_Trends::PAGE);
    $history=class_exists('AISD_Account_History') && AISD_Account_History::can_view();
    $cols=$history?9:8;
    $hist_attr=$history?' data-history data-start="'.esc_attr($f['start']).'" data-end="'.esc_attr($f['end']).'" data-bot="'.esc_attr($f['bot']).'" data-period="'.esc_attr($win['start_jst'].' ～ '.$win['end_incl_jst']).'"':'';
    ?>
      <section class="at-card at-accounts" aria-labelledby="at-acc-h"<?= $hist_attr ?>>
        <div class="at-card-head"><div><h2 id="at-acc-h">アカウント別利用詳細</h2><p>選択期間内の質問を基準に集計 · ゲスト・判別不能は合算<?= $history?' · 行をクリックすると会話の内容を表示します':'' ?></p></div></div>
        <form method="post" action="<?= esc_url($page) ?>">
          <?php wp_nonce_field('aisd_native_search');
          aisd_trends_hidden(['start'=>$f['start'],'end'=>$f['end'],'bot'=>$f['bot'],'account'=>$f['account']]); ?>
          <div class="at-table-controls">
            <label>ユーザー名<input type="search" name="login" value="<?= esc_attr($f['login']) ?>" size="16"></label>
            <label>区分<select name="kind"><?php foreach ([''=>'すべて','staff'=>'社員','guest'=>'お客様（ゲスト）','unknown'=>'判別不能'] as $k=>$label) echo '<option value="'.$k.'" '.selected($f['kind'],$k,false).'>'.esc_html($label).'</option>'; ?></select></label>
            <label>並べ替え<select name="sort"><?php foreach ($sorts as $k=>$label) echo '<option value="'.$k.'" '.selected($sort,$k,false).'>'.esc_html($label).'</option>'; ?></select></label>
            <button class="button">適用</button>
            <?php if ($f['account']!=='') echo '<span class="at-chip">アカウントで絞込中</span>'; ?>
            <span class="at-count"><?= number_format($total) ?>件（アカウント・合算区分）</span>
          </div>
          <div class="at-scroll" tabindex="0" role="region" aria-label="アカウント別利用詳細">
          <table class="widefat at-table">
            <thead><tr><th>アカウント</th><th>区分</th><th class="num">質問数</th><th class="num">会話数</th><th class="num">利用日数</th><th>最初の質問（JST）</th><th>最後の質問（JST）</th><th class="num">会話あたりの質問数</th><?= $history?'<th>会話</th>':'' ?></tr></thead>
            <tbody>
            <?php if (!$rows) echo '<tr><td colspan="'.$cols.'">'.($v['q']?'条件に一致するアカウントはありません。':'選択期間に質問はありません。').'</td></tr>';
            foreach ($rows as $r) {
                $name=esc_html($r['label']);
                echo '<tr data-account="'.esc_attr($r['id']).'"><td>'.$name.'</td><td>'.esc_html($r['class']).'</td><td class="num">'.number_format($r['count']).'</td><td class="num">'.number_format($r['chats']).'</td><td class="num">'.number_format($r['days']).'</td><td>'.esc_html(AISD_Native::jst($r['first'])).'</td><td>'.esc_html(AISD_Native::jst($r['last'])).'</td><td class="num">'.number_format($r['avg'],2).'</td>'.($history?'<td><button type="button" class="button at-view" aria-label="'.esc_attr($r['label'].'の会話を見る').'">会話を見る</button></td>':'').'</tr>';
            } ?>
            </tbody>
          </table>
          </div>
          <p class="at-pager"><?php
            if ($f['idx']) echo '<button class="button" name="idx" value="'.($f['idx']-1).'">前へ</button> ';
            echo '<span>'.($f['idx']+1).' ページ</span>';
            if ($more && $f['idx']<3999) echo ' <button class="button" name="idx" value="'.($f['idx']+1).'">次へ</button>';
          ?></p>
        </form>
        <p class="at-foot">個別アカウントの時間帯プロファイルや、IP アドレス・セッション情報によるゲストの識別は行いません。</p>
      </section>
    <?php
}

add_action('admin_enqueue_scripts', static function () {
    if (($_GET['page'] ?? '') !== 'aisd-accounts' || !current_user_can('aisd_view_accounts')) return;
    $main=dirname(__DIR__).'/ai-support-dashboard.php';
    $dir=dirname(__DIR__).'/assets/';
    wp_enqueue_style('aisd-trends',plugins_url('assets/usage-trends.css',$main),[],AISD_PLUGIN_VERSION.'.'.filemtime($dir.'usage-trends.css'));
    wp_enqueue_script('aisd-trends',plugins_url('assets/usage-trends.js',$main),[],AISD_PLUGIN_VERSION.'.'.filemtime($dir.'usage-trends.js'),true);
});
