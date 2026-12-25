<?php
if (!defined('ABSPATH')) exit;

function aisd_native_overview($win,$all) {
    $out=['logs'=>null,'chats'=>null,'notices'=>[],'previous'=>null];
    if (!current_user_can('aisd_view_overview')) return $out;
    // Use the same number of elapsed calendar days in the previous week.
    if (($win['days'] ?? 7)<7 && ($win['prior_days'] ?? 0)===7) {
        $win['prior_to_utc']=gmdate('Y-m-d H:i:s',strtotime($win['prior_from_utc'].' UTC')+$win['days']*86400);
    }
    $p=get_option('aisd_native_permissions',[]);
    foreach (['logs'=>'Insights','chats'=>'Discussions'] as $key=>$label) {
        if (empty($p[$key])) continue;
        try {
            $table=AISD_Native::table($key);
            if ($key==='chats') {
                AISD_Native::audit('overview');
                $out[$key]=AISD_Discussions::read($table,$win);
            } else {
                $current=AISD_Native::costs($table,$win['from_utc'],$win['to_utc'],$all);
                if ($current['calls']) {
                    $out[$key]=$current;
                    $out['previous']=AISD_Native::costs($table,$win['prior_from_utc'],$win['prior_to_utc'],$all);
                } else $out['notices'][]='Insights の対象記録なし。費用は収集データを表示します';
            }
        } catch (Throwable $e) {
            $out['notices'][]=$label.($e instanceof LengthException ? ' は集計上限を超えました。期間を短くしてください' : ' 取得不可');
        }
    }
    return $out;
}
function aisd_native_bars($win,$data,$key) {
    $out=[];
    $date=new DateTimeImmutable($win['start_jst']);
    for ($i=0;$i<$win['days'];$i++) {
        $day=$date->modify("+$i days")->format('Y-m-d');
        $v=$data[$day] ?? null;
        $out[]=['date'=>$day,$key=>$key==='count' ? $v : ($v[$key] ?? null),'status'=>'complete',
            'pricing_partial'=>is_array($v) && $v['priced']<$v['calls']];
    }
    return $out;
}
function aisd_native_breakdown($data) {
    foreach ($data as $key=>$value) echo '<span class="aisd-count">'.esc_html($key.' '.number_format($value).'件').'</span> ';
}
function aisd_native_usage($r,$win) {
    echo '<p class="aisd-scope">Discussions · 保存中の発話 · '.esc_html(AISD_Native::jst(gmdate('Y-m-d H:i:s'))).' JST 取得</p>';
    if ($r['limited'] || $r['missing'] || $r['undated']) {
        echo '<p class="aisd-status">部分集計 · 日時不明の質問 '.(int)$r['undated'].'件、読取対象外 '.(int)$r['missing'].'会話'.($r['limited']?' · 上限到達。期間を短くしてください。':'').'</p>';
    }
}
function aisd_usage_cards($r) {
    if (empty($r['active'])) {
        $state=$r ? '期間内の会話記録なし' : '取得不可';
        foreach (['保存質問数','会話件数（期間内開始）'] as $label) {
            echo '<div><span>'.esc_html($label).'<i>Discussions</i></span><strong>—</strong><small>'.esc_html($state).'</small></div>';
        }
        return;
    }
    ?>
      <div><span>保存質問数<i>Discussions</i></span><strong><?= number_format($r['questions']) ?><em>件</em></strong>
      <small>前期間 <?= number_format($r['prior']) ?>件 · 利用会話あたり <?= number_format($r['questions']/$r['active'],2) ?>件</small></div>
      <div><span>会話件数（期間内開始）<i>Discussions</i></span><strong><?= number_format($r['started']) ?><em>件</em></strong>
      <small>前期間 <?= number_format($r['prior_started']) ?>件 · 更新を含む利用会話 <?= number_format($r['active']) ?>件</small></div>
    <?php
}
/** data-* attributes that let a TOP N item / ranking row open the conversation popup (empty when not allowed). */
function aisd_popup_attrs(string $hash,array $item,string $title,string $kind,array $stats): string {
    if (!class_exists('AISD_Account_History') || !AISD_Account_History::can_view_question()) return '';
    $members=array_slice(array_values(array_filter($item['members'] ?? [$hash],fn($h)=>is_string($h) && preg_match('/^[a-f0-9]{64}$/D',$h))),0,50);
    return ' data-hashes="'.esc_attr(implode(',',$members)).'" data-title="'.esc_attr($title).'" data-kind="'.esc_attr($kind).'" data-stats="'.esc_attr(wp_json_encode($stats,JSON_UNESCAPED_UNICODE)).'"';
}
/** Question text: a link-style button when the popup is available, plain text otherwise. */
function aisd_popup_text(string $attrs,string $text): string {
    return $attrs!=='' ? '<button type="button" class="ad-q-open aisd-sensitive" title="この質問の会話を見る">'.esc_html($text).'</button>' : '<span class="aisd-sensitive">'.esc_html($text).'</span>';
}
/** Dashboard card: customer (guest) use large, office (社員) use small. Conversations with a question in the period. */
function aisd_usage_audience($r) {
    if (empty($r['active'])) {
        echo '<div><span>お客様（ゲスト）の利用<i>Discussions</i></span><strong>—</strong><small>'.esc_html($r ? '期間内の会話記録なし' : '取得不可').'</small></div>';
        return;
    }
    $c=$r['class_chats']; $q=$r['classes'];
    $other=$c['判別不能'] ? ' · 判別不能 '.number_format($c['判別不能']).'会話' : '';
    echo '<div class="ad-audience"><span>お客様（ゲスト）の利用<i>Discussions</i></span><strong>'.number_format($c['お客様（ゲスト）']).'<em>会話</em></strong>'
        .'<small>質問 '.number_format($q['お客様（ゲスト）']).'件</small>'
        .'<small class="ad-office">社員の利用 '.number_format($c['社員']).'会話 · 質問 '.number_format($q['社員']).'件'.esc_html($other).'</small></div>';
}
function aisd_usage_faq($r,$win) {
    $detail=current_user_can('aisd_view_conversations');
    if (empty($r['active'])) {
        echo '<section class="aisd-topics"><h3>頻出質問</h3><p>'.($r?'期間内の会話記録なし':'Discussions のデータを取得できません。').'</p></section>';
        return;
    }
    ?>
      <section class="aisd-topics"><h3>頻出質問 TOP <?= (int)aisd_lab_settings()['faq'] ?></h3>
        <ol><?php foreach ($r['faq'] as $hash=>$item) { ?>
          <?php $attrs=$detail ? aisd_popup_attrs($hash,$item,$item['text'],'頻出質問',array_filter(['質問数'=>number_format($item['n']).'件','類似表現'=>($item['variants'] ?? 1)>1?(int)$item['variants'].'表現':null])) : ''; ?>
          <li<?= $attrs ?>><?php if ($detail) {
              $more=($item['variants'] ?? 1)>1 ? '<small class="aisd-sensitive"> · 類似 '.(int)$item['variants'].'表現</small>' : '';
              echo '<span>'.aisd_popup_text($attrs,$item['text']).$more.'<span class="aisd-print-only">同一質問</span></span>';
          } else echo '同一質問'; ?><strong><?= number_format($item['n']) ?>件</strong></li>
        <?php } ?></ol>
        <small><?= !$r['faq']?'該当なし · ':'' ?><?= aisd_lab_settings()['match']==='exact'?'表記を整えた完全一致':'部分一致（似た表現をまとめる）' ?>（<?= (int)aisd_lab_settings()['minimum'] ?>回以上）</small>
      </section>
    <?php aisd_usage_unanswered($r); ?>
    <?php
}
function aisd_usage_unanswered($r) {
    $u=$r['unanswered'] ?? null;
    $top=(int)aisd_lab_settings()['faq'];
    $count=$u && $u['enabled'] && $u['detail'] ? ' <span class="ad-unans-n">'.number_format($u['total']).'件</span>' : '';
    echo '<details class="ad-unans" id="aisd-unanswered"><summary>回答できなかった質問 TOP '.$top.$count.'</summary><section class="aisd-topics">';
    if (!$u) echo '<p>会話データを取得できないか集計上限を超えました。期間を短くしてください。</p>';
    elseif (!$u['enabled']) echo '<p>回答不能表現の判定が無効です（システム設定 → 分析設定）。</p>';
    elseif (!$u['detail']) echo '<p>質問の内容は会話の閲覧権限がある場合のみ表示します。</p>';
    elseif (!$u['list']) echo '<p>この期間に回答できなかった質問はありません。</p>';
    else {
        echo '<ol>';
        foreach ($u['list'] as $hash=>$item) {
            $more=($item['variants'] ?? 1)>1 ? '<small> · 類似 '.(int)$item['variants'].'表現</small>' : '';
            $attrs=aisd_popup_attrs((string)$hash,$item,$item['text'],'回答できなかった質問',array_filter(['回答できなかった回数'=>number_format($item['fallback']).'件','質問数'=>number_format($item['n']).'件','類似表現'=>($item['variants'] ?? 1)>1?(int)$item['variants'].'表現':null]));
            echo '<li'.$attrs.'><span>'.aisd_popup_text($attrs,$item['text']).$more.'<span class="aisd-print-only">質問</span></span><strong>'.number_format($item['fallback']).'件</strong></li>';
        }
        echo '</ol>';
    }
    if ($u && $u['enabled']) echo '<small>回答に回答不能表現が含まれた質問 · '.(aisd_lab_settings()['match']==='exact'?'表現の完全一致':'部分一致（記号・空白・全半角を無視、表現の半分以上の連続一致も可）').' · 詳しくは回答改善候補ランキング</small>';
    echo '</section></details>';
}
function aisd_native_cost($r,$prior,$win,$all,$yen,$usd) {
    $partial=$r['priced']<$r['calls'];
    $money=static fn($v)=>$v===null?'取得不可':$usd($v);
    ?>
      <div><span>API推定利用費用<?= $partial?'（部分集計）':'' ?><i>Insights</i></span>
        <strong><?= esc_html($r['jpy']===null?$money($r['usd']):$yen($r['jpy'])) ?></strong>
        <small><?= esc_html($money($r['usd'])) ?> · 前期間 <?= esc_html($money($prior['usd'] ?? null)) ?><?= ($prior && $prior['calls']>$prior['priced'])?'（部分）':'' ?></small>
      </div>
    <?php
}
function aisd_native_cost_breakdown($r,$prior,$win,$all,$yen,$usd) {
    $money=static fn($v)=>$v===null?'取得不可':$usd($v);
    $days=array_keys($r['days']);
    $barKey=$r['jpy']===null?'usd':'jpy';
    ?>
      <div><span>APIリクエスト件数（保存ログ）</span><strong><?= number_format($r['calls']) ?>件</strong>
        <small>価格取得 <?= number_format($r['priced']) ?>件 · 前期間 <?= $prior && $prior['calls']?number_format($prior['calls']).'件':'記録なし' ?></small>
      </div>
    <p class="aisd-scope">AI Engine Insights · <?= $all?'全スコープ（管理処理を含む）':'chatbot のみ' ?> · 記録日 <?= esc_html(reset($days).' ～ '.end($days)) ?> · <?= count($days) ?>/<?= (int)$win['days'] ?>日 · <?= esc_html(AISD_Native::jst(gmdate('Y-m-d H:i:s'))) ?> 取得</p>
    <p><?php foreach (['Chat','Embedding','その他・不明'] as $key) {
        $cat=$r['categories'][$key] ?? null;
        if ($cat) echo '<span class="aisd-count">'.esc_html($key.' '.$money($cat['usd'] ?? null).($cat['calls']>$cat['priced']?'（部分）':'')).'</span> ';
    } ?></p>
    <div class="ad-split ad-native">
    <?php aisd_dashboard_chart('費用推移（'.($barKey==='usd'?'米ドル':'円').'）',aisd_native_bars($win,$r['days'],$barKey),$barKey,$barKey==='usd'?$usd:$yen); ?>
    <details><summary>Insights モデル別内訳</summary>
    <div class="aisd-scroll ad-panel" tabindex="0" role="region" aria-label="Insights モデル別内訳"><table class="widefat striped"><thead><tr><th>区分 / モデル</th><th>件数</th><th>入力</th><th>キャッシュ内数</th><th>出力</th><th>推定 USD</th></tr></thead><tbody>
    <?php foreach ($r['models'] as $key=>$m) { ?>
      <tr><td><?= esc_html($key) ?></td><td><?= number_format($m['calls']) ?></td>
      <?php foreach (['input','cache','output'] as $token) {
          $known=$m[$token.'_known'];
          echo '<td>'.($known?number_format($m[$token.'_n']).($known<$m['calls']?' ※':''):'—').'</td>';
      } ?>
      <td><?= esc_html($money($m['usd'] ?? null)) ?><?= $m['priced']<$m['calls']?' ※':'' ?></td></tr>
    <?php } ?></tbody></table></div></details></div>
    <p class="aisd-scope">※ 部分集計　— 取得不可。保存済みの推定額です。未保存の呼出・失敗は含みません。請求額とは異なる場合があります。
    <?= $r['missing_fx']?'為替未取得のため米ドル表示。':'' ?><?= $r['provisional']?'暫定レートを含みます。':'' ?>
    質問単価には、質問との対応が確認できる収集データのみを使用します。</p>
    <details><summary>日別金額・記録の範囲と精度</summary>
    <table class="widefat"><thead><tr><th>記録日</th><th>API件数</th><th>推定 USD</th></tr></thead><tbody>
    <?php foreach ($r['days'] as $date=>$value) {
        echo '<tr><td>'.esc_html($date).'</td><td>'.(int)$value['calls'].'</td><td>'.esc_html($money($value['usd'] ?? null)).($value['priced']<$value['calls']?' ※':'').'</td></tr>';
    } ?></tbody></table><?php aisd_native_breakdown($r['scopes']); echo '<p>accuracy　'; aisd_native_breakdown($r['accuracy']); echo '</p></details>';
}
