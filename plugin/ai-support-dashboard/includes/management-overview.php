<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook === 'toplevel_page_aisd-report' || ($_GET['page'] ?? '') === 'aisd-accounts') {
        wp_enqueue_style('aisd-overview', plugins_url('assets/management-overview.css', dirname(__DIR__) . '/ai-support-dashboard.php'), [], AISD_PLUGIN_VERSION . '.' . filemtime(dirname(__DIR__) . '/assets/management-overview.css'));
        if ($hook === 'toplevel_page_aisd-report') {
            $file = 'assets/dashboard-print.css';
            wp_enqueue_style('aisd-report-print', plugins_url($file, dirname(__DIR__) . '/ai-support-dashboard.php'), ['aisd-overview'], filemtime(dirname(__DIR__) . '/'.$file), 'print');
        }
        wp_enqueue_script('aisd-overview', plugins_url('assets/management-overview.js', dirname(__DIR__) . '/ai-support-dashboard.php'), [], AISD_PLUGIN_VERSION . '.' . filemtime(dirname(__DIR__) . '/assets/management-overview.js'), true);
    }
});

function aisd_dashboard_value($value, $format) {
    return $value === null ? '—' : $format($value);
}

function aisd_dashboard_status_messages($report) {
    $coverage = $report['coverage'] ?? [];
    $cost = $report['cost'];
    $messages = [];
    if (!empty($report['usage_read_failed']) || !empty($coverage['query_failed'])) {
        $messages[] = '利用データの読み取りに失敗しました';
    } elseif ($report['usage_state'] === 'no_data') {
        $messages[] = 'この期間の利用データは取得されていません';
    } else {
        foreach ($coverage['days_map'] ?? [] as $state) {
            if (in_array($state, ['no_data', 'partial'], true)) {
                $messages[] = '一部の期間で利用データが未取得です';
                break;
            }
        }
    }
    if ($cost['state'] !== 'zero' && $cost['est_usd'] === null) {
        $messages[] = 'API費用は未取得です';
    } elseif (!empty($cost['fx_missing_calls'])) {
        if ($cost['est_jpy'] === null) {
            $messages[] = '為替レート未取得のため米ドルのみ表示';
        } else {
            $messages[] = '一部を円換算できません';
        }
        if ($cost['priced_calls'] < $cost['total_calls'] || !empty($cost['missing_call_turns'])) {
            $messages[] = '一部のAPI費用は未取得です';
        }
    } elseif ($cost['state'] === 'partial' && ($cost['priced_calls'] < $cost['total_calls'] || !empty($cost['missing_call_turns']))) {
        $messages[] = '一部のAPI費用は未取得です';
    }
    if (!empty($cost['fx_provisional_dates'])) {
        $messages[] = '円換算の一部に前回公表のECBレートを暫定使用しています';
    }
    return $messages;
}

function aisd_dashboard_chart($title, $bars, $key, $format) {
    if (count($bars) > 35) {
        $grouped = [];
        foreach ($bars as $bar) {
            $date = new DateTimeImmutable($bar['date'], new DateTimeZone('Asia/Tokyo'));
            $week = $date->modify('monday this week')->format('Y-m-d');
            if (!isset($grouped[$week])) {
                $grouped[$week] = ['date' => $bar['date'], $key => null, 'partial' => false];
            }
            if ($bar[$key] !== null) {
                $grouped[$week][$key] = ($grouped[$week][$key] ?? 0) + $bar[$key];
            }
            if ($bar[$key] === null || ($bar['status'] ?? '') !== 'complete' || !empty($bar['pricing_partial'])) {
                $grouped[$week]['partial'] = true;
            }
        }
        $bars = array_values($grouped);
    }
    if (!$bars) { return; }
    $values = array_column($bars, $key);
    $known = array_filter($values, static function ($value) { return $value !== null; });
    $max = max(0.000001, ...array_map(static function ($bar) use ($key) {
        return (float)($bar[$key] ?? 0);
    }, $bars));
    ?>
    <section class="aisd-chart">
      <h3><?php echo esc_html($title); ?></h3>
      <?php if (!$known) { ?><p class="aisd-chart-empty"><?php echo $key === 'count' ? 'この期間の推移データはありません。' : '表示できる費用がありません。'; ?></p>
      <?php } else { ?>
      <div class="aisd-axis" aria-hidden="true"><span><?php echo esc_html($format(max($known))); ?></span><span><?php echo esc_html($format(0)); ?></span></div>
      <div class="aisd-bars" aria-hidden="true">
        <?php foreach ($bars as $bar) {
            $value = $bar[$key];
            $height = $value === null ? 0 : (int)round(100 * $value / $max);
            $label = substr($bar['date'], 5);
            $summary = $label . ' ' . aisd_dashboard_value($value, $format);
            ?>
            <div class="aisd-bar" title="<?php echo esc_attr($summary); ?>">
              <div class="ad-track"><i class="<?php echo $value === null ? 'gap' : ''; ?>" style="--height:<?php echo esc_attr((string)$height); ?>%"></i></div>
              <?php if (count($bars) <= 10) { ?><small><?php echo esc_html($label); ?></small><?php } ?>
            </div>
        <?php } ?>
      </div>
      <small><?php echo esc_html(substr($bars[0]['date'], 5) . ' ～ ' . substr($bars[count($bars) - 1]['date'], 5)); ?></small>
      <?php } ?>
      <details><summary>集計値を見る</summary>
        <table class="widefat"><tbody>
        <?php foreach ($bars as $bar) { ?>
          <tr><th scope="row"><?php echo esc_html($bar['date']); ?></th><td><?php
            echo esc_html(aisd_dashboard_value($bar[$key], $format));
            if (!empty($bar['partial']) || !empty($bar['pricing_partial'])) {
                echo '（一部）';
            }
          ?></td></tr>
        <?php } ?>
        </tbody></table>
      </details>
    </section>
    <?php
}

function aisd_render_management_overview() {
    if (!aisd_user_can('aisd_view_overview')) {
        return;
    }
    $periods = ['current_week' => '今週（集計中）', 'week' => '先週', 'month' => '月次（先月）', 'custom' => '期間指定'];
    $input = static function ($key) {
        return isset($_GET[$key]) && is_string($_GET[$key]) ? wp_unslash($_GET[$key]) : '';
    };
    $period = sanitize_key($input('period'));
    $period = isset($periods[$period]) ? $period : 'current_week';
    $start = $input('start');
    $end = $input('end');
    $error = false;
    try {
        $report = aisd_build_management_report($period, ['traffic_scope' => 'all', 'custom_start' => $start, 'custom_end' => $end]);
    } catch (InvalidArgumentException $e) {
        $error = true;
        $report = aisd_build_management_report('current_week', ['traffic_scope' => 'all']);
    }
    $win = $report['window'];
    $v = $report['volume'];
    $c = $report['cost'];
    $usage_available = !$error && $report['usage_state'] !== 'no_data' && $report['usage_state'] !== 'zero_partial';
    $zero = $c['state'] === 'zero';
    $yen = static function ($amount) { return '¥' . number_format($amount, $amount > 0 && $amount < 10 ? 4 : 2); };
    $usd = static function ($amount) { return '$' . number_format($amount, $amount > 0 && $amount < 0.001 ? 8 : 4); };
    $integer = static function ($value) { return number_format($value) . '件'; };
    $comparison = static function ($entry) use ($win) {
        if (($win['days'] ?? 0) !== ($win['prior_days'] ?? -1) || empty($entry['comparable'])
            || !is_numeric($entry['pct_change'] ?? null)) {
            return;
        }
        echo '<small>' . esc_html(sprintf('前期間比 %+.1f%%', $entry['pct_change'])) . '</small>';
    };
    $authorization = function_exists('aisd_collection_authorization') ? aisd_collection_authorization() : null;
    $authorization_date = !empty($authorization['at_utc'])
        && strtotime($authorization['at_utc'] . ' UTC') !== false
        ? (new DateTimeImmutable($authorization['at_utc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d')
        : null;
    $all=$input('scope')==='all';
    $native=$error ? [] : aisd_native_overview($win,$all);
    $logs=$native['logs'] ?? null;
    $chats=$native['chats'] ?? null;
    $status = aisd_dashboard_status_messages($report);
    if ($logs || $chats) $status=array_map(fn($s)=>'収集データ · '.$s,$status);
    $status=array_merge($native['notices'] ?? [],$status);
    ?>
    <div class="wrap aisd-overview aisd-app" lang="ja">
      <header class="ad-head">
        <div><div class="ad-brand"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> AIサポート管理</div>
          <h1>管理ダッシュボード</h1>
        </div>
      <form method="get" class="aisd-controls">
        <input type="hidden" name="page" value="aisd-report">
        <label>集計期間 <select name="period">
          <?php foreach ($periods as $key => $label) { ?>
            <option value="<?php echo esc_attr($key); ?>" <?php selected($period, $key); ?>><?php echo esc_html($label); ?></option>
          <?php } ?>
        </select></label>
        <?php if (AISD_Native::approved('logs')) { ?>
        <label>Insights 対象<select name="scope"><option value="chatbot">チャットボット</option><option value="all" <?php selected($all); ?>>全スコープ</option></select></label>
        <?php } ?>
        <fieldset class="aisd-custom-dates" data-aisd-custom <?php if ($period !== 'custom') { echo 'hidden'; } ?>>
        <legend class="screen-reader-text">期間指定</legend>
        <label>開始日 <input type="date" name="start" value="<?php echo esc_attr($start); ?>"></label>
        <label>終了日 <input type="date" name="end" value="<?php echo esc_attr($end); ?>"></label>
        </fieldset>
        <button class="button button-primary" type="submit">表示</button>
        <button class="button" type="button" data-aisd-print><span aria-hidden="true" class="dashicons dashicons-printer"></span> 印刷・PDF</button>
      </form>
      </header>
      <?php if ($error) { ?>
        <p role="alert">期間は開始日から終了日まで366日以内で指定してください。終了日は本日までです。</p>
      <?php } else { ?>
      <div class="ad-meta">
      <p class="aisd-scope"><?php echo esc_html($win['start_jst'] . ' ～ ' . $win['end_incl_jst']); ?>（日本時間・JST）<wbr> · 全記録（管理者テストを含む）<?php if ($period === 'current_week') { ?> · 今週集計中<?php } ?></p>
        <div class="ad-sources">
        <?php foreach (['chats'=>'Discussions','logs'=>'Insights'] as $key=>$source) {
            $present = !empty($native[$key]);
            $state = $present ? '取得済み' : (AISD_Native::approved($key) ? '取得不可' : '連携オフ');
            if (!$present && $key==='logs' && in_array('Insights の対象記録なし。費用は収集データを表示します',$native['notices'],true)) $state='記録なし';
            if ($key==='chats' && $present && empty($chats['active'])) $state='期間内の記録なし'; ?>
            <span class="<?= $present?'ad-ok':'' ?>"><?= esc_html($source.' · '.$state) ?></span>
        <?php } ?>
        </div>
      </div>
      <?php if ($status) { ?><p class="aisd-status" role="status"><?php echo esc_html(implode('。', $status) . '。'); ?></p><?php } ?>
      <?php
      $knowledge = function_exists('aisd_pc_configured') && aisd_pc_configured();
      $performance = AISD_Effectiveness::performance_cards($win,$chats);
        $unit = $c['cost_per_question_jpy'];
        $sample = $unit === null && $usage_available && $v['submitted'] > 0 && $c['est_jpy'] !== null
            && !$c['missing_call_turns'] && $c['priced_calls'] === $c['total_calls'] && !$c['fx_missing_calls'];
        if ($sample) $unit = $c['est_jpy'] / $v['submitted'];
        ?>
      <?php if ($chats) aisd_native_usage($chats,$win); ?>
      <section class="ad-glance">
        <div class="ad-label"><h2>主要指標</h2><span>選択期間の概要</span></div>
        <div class="aisd-kpis ad-primary">
          <?php if ($logs) aisd_native_cost($logs,$native['previous'],$win,$all,$yen,$usd); else { ?>
          <div><span>推定API利用費用（円）<i>収集データ</i></span><strong><?= esc_html($zero || $c['est_jpy'] === null ? 'データなし' : $yen($c['est_jpy'])) ?></strong></div>
          <?php } ?>
          <?php aisd_usage_cards($chats); ?>
          <?php if (!empty($chats['active'])) { ?>
          <div><span>利用セッション数<i>Discussions</i></span><strong><?= number_format($chats['sessions']) ?><em>件</em></strong><small>保存質問の時刻から集計 · 同じ会話で30分以上空くと別セッション</small></div>
          <?php } else { ?>
          <div><span>利用セッション数<i>収集データ</i></span><strong><?php echo esc_html($usage_available ? aisd_dashboard_value($v['sessions'], 'number_format') : '—'); ?></strong><small><?= $chats ? '期間内の会話記録なし · ' : 'Discussions 取得不可 · ' ?>収集データのセッション</small></div>
          <?php } ?>
          <?= $performance[0] ?>
        </div>
        <div class="aisd-kpis ad-secondary">
          <div><span>質問受付件数<i>収集データ</i></span><strong><?php echo esc_html($usage_available ? $integer($v['submitted']) : '—'); ?></strong><?php $comparison($v['comparison'] ?? []);  ?><small>完了・失敗・中断の合計</small></div>
          <div><span>質問1件あたりの推定費用<i>収集データ</i></span><strong><?= esc_html(aisd_dashboard_value($unit,$yen)) ?></strong>
          <?php if ($sample) echo '<small>参考値 · 記録済みの受付分のみ</small>'; ?></div>
          <div><span>APIトークン数（記録分）<i>収集データ</i></span><strong><?= $c['total_calls'] ? number_format($c['in_tokens']+$c['out_tokens']) : '—' ?></strong>
          <?php if ($c['total_calls']) { ?><small>入力 <?= number_format($c['in_tokens']) ?> · 出力 <?= number_format($c['out_tokens']) ?></small><?php } ?></div>
          <?= $performance[1], $performance[6] ?>
          <?php if ($knowledge) aisd_pc_card(); ?>
        </div>
      </section>
      <section>
        <div class="ad-label"><h2>利用状況分析</h2><span>質問の推移と内訳</span></div>
        <div class="ad-split">
          <div class="ad-panel ad-trends">
            <div class="ad-line"><h3>質問の推移</h3>
              <div hidden data-ad-switch role="group" aria-label="表示する質問データ">
                <button type="button" aria-controls="ad-saved" <?= empty($chats['active'])?'disabled':'' ?>>保存質問</button>
                <button type="button" aria-controls="ad-received">質問受付</button>
              </div>
            </div>
            <div id="ad-saved">
            <?php if (!empty($chats['active'])) {
                aisd_dashboard_chart('保存質問の推移',aisd_native_bars($win,$chats['days'],'count'),'count',fn($v)=>number_format($v).'件');
            } else echo '<p>'.($chats?'期間内の会話記録なし':'Discussions 取得不可').'</p>'; ?>
            </div>
            <div id="ad-received"><?php aisd_dashboard_chart('質問受付の推移',$report['trend_bars'],'count',$integer); ?></div>
          </div>
          <div class="ad-panel ad-faq">
          <?php aisd_usage_faq($chats,$win); ?>
        <?php if ($chats) { ?>
          <div class="ad-classes"><b>ログイン状態別の保存質問数</b>
            <?php aisd_native_breakdown($chats['classes']); ?>
          </div>
        <?php } ?>
        <details><summary>受付質問のトピック分類</summary>
          <section class="aisd-topics"><h3>頻出トピック TOP 3</h3>
            <?php $topics = array_slice($report['topics']['groups'], 0, 3, true); ?>
            <?php if ($topics) { ?><ol>
              <?php foreach ($topics as $topic => $count) { ?><li><?php echo esc_html($topic); ?><strong><?php echo esc_html($integer($count)); ?></strong></li><?php } ?>
            </ol><?php } else { ?><p>分類済みトピックなし</p><?php } ?>
            <?php if ($usage_available) { ?><small>未分類 <?php echo esc_html($integer($report['topics']['unknown'])); ?></small><?php } ?>
          </section>
        </details>
          </div>
        </div>
      </section>
        <?php AISD_Effectiveness::render_details($chats); ?>
      <div class="ad-resources">
        <section class="ad-panel">
          <div class="ad-label"><h2>費用内訳</h2><span>選択期間 · <?= $logs?'Insights':'収集データ' ?></span></div>
          <?php if ($logs) { aisd_native_cost_breakdown($logs,$native['previous'],$win,$all,$yen,$usd); ?>
          <details><summary>参考 · ダッシュボード収集データ（合算なし）<?= esc_html($c['cost_per_question_usd']!==null?' · 質問単価 '.$usd($c['cost_per_question_usd']):' · 質問単価は取得不可') ?></summary>
          <div><span>推定API利用費用（円）</span><strong><?= esc_html($zero || $c['est_jpy'] === null ? 'データなし' : $yen($c['est_jpy'])) ?></strong></div>
          <?php } ?>
        <?php
          if (!$zero && $c['est_usd'] !== null && $c['fx_missing_calls'] > 0) {
              aisd_dashboard_chart('費用推移（米ドル）', $report['cost_bars'], 'usd', $usd);
          } else {
              aisd_dashboard_chart('費用推移（円）', $report['cost_bars'], 'jpy', $yen);
          }
        ?>
          <details><summary>モデル別の推定費用（円）</summary>
            <?php if (aisd_user_can('aisd_manage_settings')) { ?>
            <?php if (!$c['by_model']) echo '<p>モデル別の記録なし</p>'; ?>
            <?php foreach ($c['by_model'] as $model) { ?>
              <p class="ad-model"><span><?= esc_html($model['model'] ?? '') ?></span><b><?= esc_html(aisd_dashboard_value(!empty($model['fx_covered']) ? $model['jpy'] : null,$yen)) ?><?= $model['fx_covered'] > 0 && $model['fx_covered'] < $model['calls'] ? '（部分集計）' : '' ?></b></p>
            <?php } ?>
            <?php } else { ?><p>モデル別の詳細は設定管理者のみ閲覧できます。</p><?php } ?>
            <p class="aisd-scope">キャッシュは入力の内数です。円換算には記録日のレートを使用します。</p>
          </details>
          <details><summary>トークン・為替の詳細</summary>
          <p class="aisd-scope">ダッシュボード収集データ · チャットボット受付分 · 本日 <?= esc_html(aisd_lab_fx_label()) ?></p>
          <?php if ($c['total_calls']) { ?>
          <p>入力 <?= number_format($c['in_tokens']) ?>（うちキャッシュ <?= number_format($c['cached_tokens']) ?>） · 出力 <?= number_format($c['out_tokens']) ?></p>
          <?php } ?>
          </details>
        <?php if ($logs) echo '</details>'; ?>
        </section>
        <?php if ($knowledge) { ?>
        <section class="ad-panel ad-knowledge">
          <?php aisd_pc_panel(); ?>
        </section>
        <?php } ?>
      </div>
      <details class="ad-fold"><summary>集計方法・取得状況<span>セッションの定義と為替</span></summary>
        <?php AISD_Effectiveness::methodology(); ?>
        <details><summary>受付・セッションの集計方法</summary>
          <p>利用セッション数は利用者の人数ではありません。Discussions を読み取れる場合は、期間内の保存質問の時刻から集計し、同じ会話で前の質問から30分以上空いたら別のセッションとします。読み取れない場合のみ収集データ（同じ会話で30分以内の利用をまとめる。会話を識別できない記録は1件ずつ、旧版は会話単位で概算）を表示します。</p>
        </details>
        <details><summary>収集範囲・価格の適用状況と為替</summary>
          <p>収集データの費用は、AI Engine 4.0.0 が算出した呼び出しごとの推定額、または AI Engine から毎日取得する単価表（記録日に有効な単価）に基づきます。</p>
          <?php if (has_filter('aisd_report_first_turn_id')) { ?>
          <p>模擬APIの履歴は保存されており、このレポートの集計対象外です。</p>
          <?php } ?>
          <?php if (!empty($report['coverage']['no_data_days']) || !empty($report['coverage']['partial_days'])) { ?>
          <p><?php echo esc_html(sprintf('利用データ未取得 %d 日・一部取得 %d 日。',
              $report['coverage']['no_data_days'] ?? 0, $report['coverage']['partial_days'] ?? 0)); ?>
            <?php if ($authorization_date && $authorization_date > $win['start_jst']) { ?>
            今回の収集許可日（日本時間）は <?php echo esc_html($authorization_date); ?> です。
            <?php } ?>
          </p>
          <?php } ?>
          <?php if (aisd_user_can('aisd_manage_settings')) { ?>
          <p><?php echo esc_html(sprintf('価格適用 %d / %d 呼び出し · 呼び出し記録なし %d 件 · 円換算 %d 件 · 入力 %d / 出力 %d トークン',
              $c['priced_calls'], $c['total_calls'], $c['missing_call_turns'], $c['fx_covered_calls'], $c['in_tokens'], $c['out_tokens'])); ?></p>
          <?php if (!empty($c['table_priced_calls'])) { ?>
          <p><?php echo esc_html(sprintf('うち AI Engine の単価表（記録日に有効な単価）で推定 %d 呼び出し', $c['table_priced_calls'])); ?></p>
          <?php } ?>
          <p><?php echo esc_html(implode('、', $c['fx_sources'])); ?></p>
          <?php if (!empty($c['confirmed_no_call_turns'])) { ?>
          <p><?php echo esc_html(sprintf('API呼び出し前に利用上限で拒否 %d 件', $c['confirmed_no_call_turns'])); ?></p>
          <?php } ?>
          <?php foreach (($c['fx_provisional_dates'] ?? []) as $converted_day => $observation_day) { ?>
          <p><?php echo esc_html(sprintf('%s の暫定換算に使用したECB観測日：%s', $converted_day, $observation_day)); ?></p>
          <?php } ?>
          <?php } ?>
        </details>
      </details>
      <?php } ?>
    </div>
    <?php
}
