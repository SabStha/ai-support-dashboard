<?php
defined('ABSPATH') || exit;
function aisd_lab_settings(){
    return (array)get_option('aisd_lab_settings',[])+[
        'faq'=>3,'minimum'=>2,'limit'=>20,'match'=>'partial','fallback'=>1,'repeat'=>1,'learn'=>1,
        'ru'=>1000000,'wu'=>2000000,'gb'=>2,'alert'=>80,'plan'=>'Starter'
    ];
}
function aisd_lab_source($key){
    try {AISD_Native::table($key,true);}
    catch(Throwable $e){
        return [false,match($e->getMessage()){
            '機能停止中・設定不明'=>$key==='logs'?'Insights が無効です。AI Engine の Modules で有効にしてください。':'会話履歴が無効です。AI Engine の Discussions 設定を確認してください。',
            '停止中・外部鍵未設定'=>aisd_is_kill_switch_active()?'緊急停止中です。':'外部鍵の設定を確認してください。',
            '未対応バージョン'=>'AI Engine のバージョンが対象外です。',
            default=>'記録テーブルが見つからないか、形式を確認できません。'
        }];
    }
    return [true,AISD_Native::approved($key)?'読み取り中':'利用可能 · 未許可'];
}
function aisd_lab_fx_label(){
    $x=aisd_lookup_fx_usdjpy(wp_date('Y-m-d',null,new DateTimeZone('Asia/Tokyo')));
    return $x?'1 USD = '.number_format($x['rate'],4).' 円 · '.$x['published_date'].' · '.(['demo'=>'検証用','manual'=>'手動','ecb'=>'ECB'][$x['source']]??'参考値'):'適用できるレートなし';
}
function aisd_lab_save($op){
    $s=aisd_lab_settings();
    $data=wp_unslash($_POST);
    if($op==='rate'){
        $rate=$data['rate']??'';
        $day=wp_date('Y-m-d',null,new DateTimeZone('Asia/Tokyo'));
        if(get_option('aisd_fx_sync_mode','off')!=='off'|| !is_string($rate) || !preg_match('/^\d{1,4}(\.\d{1,4})?$/D',$rate) || empty($data['confirm_rate'])) wp_die('自動同期を停止し、円換算レートと確認欄を確認してください。');
        return aisd_upsert_fx_rate($day,$rate,null,false,'manual');
    }
    $analysis=$op==='analysis';
    $bounds=$analysis?['faq'=>[1,20],'minimum'=>[2,100],'limit'=>[1,100]]:['ru'=>[1,1000000000],'wu'=>[1,1000000000],'gb'=>[1,1000000],'alert'=>[1,100]];
    foreach($bounds as $key=>[$min,$max]){
        $n=filter_var($data[$key]??null,FILTER_VALIDATE_INT);
        if($n===false || $n<$min || $n>$max) wp_die('数値が設定範囲外です。');
        $s[$key]=$n;
    }
    if($analysis){
        if(!AISD_Effectiveness::can_edit() || !is_string($data['terms']??null)) wp_die('権限または入力を確認してください。');
        foreach(['fallback','repeat','learn'] as $key) $s[$key]=(int)(($data[$key]??'')==='1');
        $s['match']=($data['match']??'')==='exact'?'exact':'partial';
        $rules=array_values(array_unique(array_filter(array_map('trim',explode("\n",sanitize_textarea_field($data['terms']))),'strlen')));
        if(count($rules)>40 || strlen(implode('',$rules))>4000) wp_die('40行、合計4,000バイト以内で入力してください。');
        update_option('aisd_fallback_terms',$rules,false);
    } else {
        $s['plan']=($data['plan']??'')==='Starter'?'Starter':'カスタム';
    }
    update_option('aisd_lab_settings',$s,false);
    return aisd_lab_settings()===$s;
}
function aisd_lab_form($op){
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="aisd_config_save"><input type="hidden" name="operation" value="'.esc_attr($op).'">';
    wp_nonce_field('aisd_config_save');
}
function aisd_lab_number($key,$label,$min,$max){
    echo '<label class="setting">'.esc_html($label).'<input required type="number" min="'.$min.'" max="'.$max.'" name="'.$key.'" value="'.(int)aisd_lab_settings()[$key].'"></label>';
}
function aisd_lab_state($label,$value,$tone,$sub=''){
    echo '<div class="aisd-set-state" data-tone="'.esc_attr($tone).'"><dt>'.esc_html($label).'</dt><dd><strong>'.esc_html($value).'</strong>'.($sub!==''?'<small>'.esc_html($sub).'</small>':'').'</dd></div>';
}
function aisd_lab_home($mode,$runtime,$health){
    $collecting=$mode!=='disabled';
    [$chats_ok,$chats_state]=aisd_lab_source('chats');
    [$logs_ok,$logs_state]=aisd_lab_source('logs');
    $engine=aisd_ai_engine_status();
    $adapter=has_filter('aisd_api_call_usd_estimate')?'費用：AI Engine 4.0.0 の価格計算（取得できない場合は単価表で推定）':'費用：AI Engine の単価表で推定';
    if($logs_ok && AISD_Native::approved('logs')){
        $cost=['AI Engine Insights','ok','保存額（米ドル）を参照 · '.$adapter];
    }elseif($collecting){
        $cost=['ダッシュボード収集データ','ok',($logs_ok?'Insights 連携は未許可（任意）':'Insights は無効（任意機能）').' · '.$adapter];
    }else{
        $cost=['取得元なし','warn','収集が停止中で Insights も利用できません · '.$adapter];
    }
    // Critical conditions stay visible above the summary.
    if($health['kill_switch_active']) echo '<p role="alert" class="aisd-set-msg aisd-set-error">緊急停止が発動中です。収集は停止しています（wp-config.php で管理）。</p>';
    aisd_render_security_banners('ja');
    echo '<dl class="aisd-set-states">';
    aisd_lab_state('AI Engine',$engine,str_contains($engine,'有効になっていません')?'crit':'ok',(($u=wp_parse_url((string)apply_filters('mwai_openai_endpoint','https://api.openai.com/v1',[]),PHP_URL_HOST))&&$u!=='api.openai.com')?'チャット生成の接続先：'.$u:'');
    aisd_lab_state('利用情報の収集',$collecting?'収集中':'停止中',$collecting?'ok':'warn',(aisd_collection_authorization()?'許可済み':'未許可').' · 本文は保存しません');
    aisd_lab_state('Discussions',$chats_state,$chats_ok?'ok':'warn');
    aisd_lab_state('API 費用の集計元',$cost[0],$cost[1],$cost[2]);
    aisd_lab_state('円換算',aisd_lab_fx_label(),'info');
    aisd_lab_state('最後のチャット記録',$runtime?aisd_settings_jst_time($runtime):'記録なし','info');
    foreach(['query'=>'Pinecone 検索','embedding'=>'OpenAI 埋め込み'] as $key=>$label){
        $r=get_option('aisd_pc_last_'.$key);
        if($key==='query' && !aisd_pc_configured()) aisd_lab_state($label,'AI Engine に Pinecone 環境なし','info');
        elseif(!$r) aisd_lab_state($label,'データなし','info');
        else aisd_lab_state($label,$r['code']===200?'前回通信成功':'前回通信失敗（HTTP '.(int)$r['code'].'）',$r['code']===200?'ok':'warn',$r['time'].' JST');
    }
    echo '</dl>';
    // Existing protected start/stop form (operation authorize|pause, nonce aisd_config_save).
    echo '<form class="aisd-set-collect" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="aisd_config_save">';
    wp_nonce_field('aisd_config_save');
    if(!$collecting){
        echo '<p>収集を開始すると、管理者テストを含むチャットボット利用のメタデータを記録します。</p>';
        if($health['discussions_enabled']===true) echo '<p><label><input type="checkbox" name="discussions_acknowledged" value="1" required> 共有アカウントで誰が会話履歴を閲覧できるかを確認し、利用メタデータの収集を許可する</label></p>';
        echo '<button class="button button-primary" name="operation" value="authorize">記録を許可して収集開始</button>';
    }else{
        echo '<button class="button" name="operation" value="pause">収集を停止</button>';
    }
    echo '</form>';
}
function aisd_lab_analysis(){
    if(!AISD_Effectiveness::can_edit()){echo '<p class="aisd-set-sub">分析設定の編集には管理権限と会話の閲覧権限が必要です。</p>';return;}
    $s=aisd_lab_settings();
    aisd_lab_form('analysis');
    echo '<div class="aisd-set-two"><div class="aisd-set-card"><h3>頻出質問</h3>';
    aisd_lab_number('faq','表示件数（1～20）',1,20);
    aisd_lab_number('minimum','最低出現回数（2～100）',2,100);
    echo '<label class="setting">質問・回答不能表現の一致方法<select name="match"><option value="partial">部分一致（似た表現をまとめる）</option><option value="exact" '.selected($s['match'],'exact',false).'>完全一致</option></select></label>';
    echo '</div><div class="aisd-set-card"><h3>改善候補ランキング</h3>';
    aisd_lab_number('limit','表示件数（1～100）',1,100);
    foreach(['repeat'=>'同じ会話での再送を候補に含める','fallback'=>'回答に回答不能表現が含まれる場合に候補に加える','learn'=>'同数の候補を並べるときに過去の評価を使う'] as $key=>$title)
        echo '<p class="aisd-set-check"><label><input type="checkbox" name="'.$key.'" value="1" '.checked($s[$key],1,false).'> '.$title.'</label></p>';
    echo '<details class="aisd-set-terms"><summary>回答不能表現を編集</summary><label>1行に1つ、最大40行・合計4,000バイト<textarea class="large-text" name="terms" rows="7">'.esc_textarea(implode("\n",get_option('aisd_fallback_terms',AISD_Effectiveness::DEFAULTS))).'</textarea></label></details>';
    echo '</div></div><p class="aisd-set-actions"><button class="button button-primary">分析設定を保存</button> <a class="button" href="'.esc_url(admin_url('admin.php?page=aisd-report#aisd-candidates')).'">ランキングを見る</a></p></form>';
}
function aisd_lab_cost(){
    aisd_render_price_table();
    echo '<p>本日の参考レート：<strong>'.esc_html(aisd_lab_fx_label()).'</strong></p>';
    if(get_option('aisd_fx_sync_mode','off')==='off'){
        echo '<details class="aisd-set-sub-group"><summary>本日のレートを手動で登録</summary>';
        aisd_lab_form('rate');
        echo '<p><label>1 USD = <input type="number" required min="10" max="1000" step="0.0001" name="rate"> 円</label></p><p><label><input type="checkbox" required name="confirm_rate" value="1">本日分を上書きし、円換算額を再計算します</label></p><button class="button">レートを登録</button></form></details>';
    }
}
function aisd_lab_limits(){
    echo '<p class="aisd-set-sub">このサイトで記録した検索量を表示するための目安です。旧環境や他のアプリの利用は含みません。契約内容は変更されません。</p>';
    aisd_lab_form('limits');
    aisd_lab_number('ru','月間の読み取り上限（RU）',1,1000000000);
    aisd_lab_number('alert','読み取り量の警告を表示する割合（%）',1,100);
    echo '<details class="aisd-set-sub-group"><summary>プラン・書き込み・ストレージの目安</summary><p class="aisd-set-sub">書き込みと保存容量は上限表示のみです。</p>';
    echo '<label class="setting">プラン表示<select name="plan"><option>Starter</option><option '.selected(aisd_lab_settings()['plan'],'カスタム',false).'>カスタム</option></select></label>';
    aisd_lab_number('wu','月間の書き込み上限（WU）',1,1000000000);
    aisd_lab_number('gb','ストレージ上限（GB）',1,1000000);
    echo '</details><p><button class="button button-primary">利用目安を保存</button></p></form>';
}
