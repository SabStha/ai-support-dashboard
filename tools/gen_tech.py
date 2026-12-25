"""Build tech.html (使用技術と安全性) from the plugin source.

Code excerpts are read from plugin/ai-support-dashboard at build time and linked to GitHub at a fixed
commit, so the links never drift. Usage:  python tools/gen_tech.py <commit-sha>
"""
import html
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PLUGIN = ROOT / "plugin" / "ai-support-dashboard"
REPO = "https://github.com/SabStha/ai-support-dashboard"
SHA = sys.argv[1] if len(sys.argv) > 1 else "main"
CHECKED = "2026-12-25"
VERSION = re.search(r"Version:\s*([\d.]+)", (PLUGIN / "ai-support-dashboard.php").read_text(encoding="utf-8")).group(1)
E = html.escape


def excerpt(rel, pattern, max_lines=34):
    """Return (start, end, code) for the function/method whose first line matches pattern."""
    lines = (PLUGIN / rel).read_text(encoding="utf-8").splitlines()
    start = next(i for i, l in enumerate(lines) if re.search(pattern, l))
    depth, seen, end = 0, False, start
    for i in range(start, len(lines)):
        depth += lines[i].count("{") - lines[i].count("}")
        seen = seen or "{" in lines[i]
        end = i
        if seen and depth <= 0:
            break
    cut = end - start + 1 > max_lines
    body = lines[start:start + max_lines] if cut else lines[start:end + 1]
    # Strip the common indent so the excerpt reads cleanly.
    pad = min((len(l) - len(l.lstrip()) for l in body if l.strip()), default=0)
    code = "\n".join(l[pad:] for l in body) + ("\n// …（続きは GitHub で表示）" if cut else "")
    return start + 1, end + 1, code


def src_link(rel, a=None, b=None):
    path = f"plugin/ai-support-dashboard/{rel}"
    anchor = f"#L{a}-L{b}" if a else ""
    return f"{REPO}/blob/{SHA}/{path}{anchor}"


def code_block(rel, pattern, caption, max_lines=34):
    a, b, code = excerpt(rel, pattern, max_lines)
    return (f'<figure class="code"><figcaption><span>{E(caption)}</span>'
            f'<a href="{src_link(rel, a, b)}">{E(rel)} : {a}–{b} 行を GitHub で開く</a></figcaption>'
            f'<pre><code>{E(code)}</code></pre></figure>')


# ---------------------------------------------------------------- components
OK, UP, LOW, INFO = "ok", "up", "low", "info"
LABEL = {OK: "最新", UP: "要更新", LOW: "低優先", INFO: "参考"}

components = [
    dict(id="wordpress", name="WordPress", role="サイトと管理画面の土台", lab="7.2", latest="7.2（2026-12-08）", st=OK,
         tech="PHP で書かれたコンテンツ管理システム（CMS）。ログイン、ユーザーと権限（ロール・ケーパビリティ）、管理画面のメニュー、"
              "プラグインを読み込む仕組み、データベース操作用の <code>$wpdb</code> を提供します。",
         use="本プラグインは WordPress のプラグインとして動きます。画面は管理メニューに追加し、操作のたびに "
             "<code>current_user_can()</code> で権限を、<code>check_admin_referer()</code> / <code>check_ajax_referer()</code> で nonce を確認します。",
         vulns=[("CVE-2026-119977", "更新処理中の競合で遠隔コード実行（CVSS 8.1）。CISA KEV に登録され、実際の悪用あり。", "7.1.4 で修正。7.2 は修正済み。")],
         update="管理画面 → ダッシュボード → 更新。マイナー更新（7.2.x）は自動更新を有効にしておくと安全です。",
         links=[("WordPress セキュリティニュース", "https://wordpress.org/news/category/security/")]),
    dict(id="aiengine", name="AI Engine Pro（Meow Apps）", role="チャットボット本体・会話の保存", lab="4.0.0", latest="4.0.4（2026-12-22）", st=UP,
         tech="WordPress 用の AI プラグイン。チャットボットを表示し、OpenAI などの API に質問を送って回答を返します。"
              "会話は <b>Discussions</b>（テーブル <code>wp_mwai_chats</code>）、API 利用量は <b>Insights</b> に保存されます。",
         use="本プラグインは AI Engine のテーブルを<b>読み取るだけ</b>で、書き込みません。頻出質問・回答できなかった質問・会話ポップアップ・"
             "お客様／社員の利用はすべて Discussions から集計しています。回答に失敗した質問は Discussions に保存されないため、"
             "失敗件数は本プラグインの収集データから表示します。",
         vulns=[("4.0.2（12-15）", "訪問者が細工した検索で、チャットボットの指示やモデルを変更できる問題（クラシックテーマ）。Patchstack 経由で報告。", "4.0.2 以降で修正"),
                ("4.0.3（12-17）", "チャットボットのショートコードを強化。Patchstack 経由で報告。", "4.0.3 以降で修正"),
                ("2026 年の傾向", "XSS（画面へのスクリプト注入）や権限チェック不足の CVE が多数。主に 3.9.x 以前が対象。", "常に最新版を使う")],
         update="ラボで 4.0.4 に更新 → 自動テストを実行 → 承認後に本番へ。Pro 版はライセンス画面から更新します。",
         links=[("変更履歴（wordpress.org）", "https://wordpress.org/plugins/ai-engine/#developers")]),
    dict(id="php", name="PHP", role="サーバー側のプログラム言語", lab="8.3.37", latest="8.3.38（2026-12-17）", st=UP,
         tech="WordPress と本プラグインを動かす言語です。バージョンごとにサポート期限があり、期限後はセキュリティ修正が出ません。",
         use="本プラグインは PHP 8.1 以上の文法を使いますが、8.1 はサポート終了、8.2 も 2026-12-31 で終了します。"
             "<b>8.3 以上での運用を推奨</b>します（8.3 のセキュリティサポートは 2027-12-31 まで）。",
         vulns=[("2026-12-17 リリース", "サポート中の全ブランチに重大な修正を含む同時セキュリティリリース。", "8.3.38 / 8.4.29 / 8.2.37 で修正")],
         update="Docker の場合は <code>wordpress:apache</code> イメージを取り直して再起動。サーバーの場合は OS のパッケージを更新します。",
         links=[("php.net", "https://www.php.net/"), ("サポート期間", "https://www.php.net/supported-versions.php")]),
    dict(id="apache", name="Apache HTTP Server", role="Web サーバー", lab="2.4.71", latest="2.4.72（2026-12-09）", st=UP,
         tech="ブラウザからの HTTP リクエストを受けて PHP に渡すソフトウェアです。HTTP/2 や SSL などの機能はモジュールとして追加します。",
         use="ラボでは HTTP/2・SSL のモジュールを読み込んでおらず、<code>HostnameLookups Off</code>（逆引き DNS なし）です。"
             "そのため下の重大・重要な CVE はラボには直接該当しませんが、会社の環境は設定が異なる可能性があります。",
         vulns=[("CVE-2026-137827（重大）", "mod_http2：HTTP/2 と逆引き DNS を併用する構成で、遠隔コード実行の可能性。2.4.17〜2.4.71 が対象。", "2.4.72 で修正"),
                ("CVE-2026-121991（重要）", "mod_ssl：クライアント証明書の確認をすり抜けられる場合がある。", "2.4.72 で修正"),
                ("CVE-2026-130807 ほか（重要）", "mod_ssl / mod_http2 のメモリ不具合でクラッシュ（DoS）など。", "2.4.72 で修正")],
         update="Docker イメージの更新で一緒に上がります。単体サーバーなら OS パッケージを更新します。",
         links=[("Apache 2.4 の脆弱性一覧", "https://httpd.apache.org/security/vulnerabilities_24.html")]),
    dict(id="openssl", name="OpenSSL", role="暗号化通信のライブラリ", lab="3.5.9", latest="3.5.11（2026-12-22）", st=LOW,
         tech="HTTPS（TLS）の暗号化に使うライブラリです。PHP が OpenAI・Pinecone・ECB に接続するときに使われます。",
         use="ラボの修正対象はすべて重要度 Low（AES-SIV、DTLS、RFC 3779 の処理など）。急ぎではありませんが、OS イメージ更新時に一緒に上げます。",
         vulns=[("3.5.10（12-01）", "AES-SIV が平文の後の追加データを無視する問題など（Low）。", "3.5.10 で修正"),
                ("3.5.11（12-22）", "DTLS の過剰なメモリ確保、RFC 3779 の検証コスト（Low）。", "3.5.11 で修正")],
         update="OS（Docker イメージ）の更新で上がります。", links=[("OpenSSL 3.5 の脆弱性一覧", "https://openssl-library.org/news/vulnerabilities-3.5/")]),
    dict(id="mysql", name="MySQL", role="データベース", lab="8.4.13 LTS", latest="8.4.13（2026-10）", st=OK,
         tech="WordPress、AI Engine、本プラグインのデータを保存するデータベースです。8.4 は長期サポート（LTS）版です。",
         use="本プラグインは自分のテーブル（<code>aisd_</code> で始まる）に収集データ・監査ログを保存し、AI Engine のテーブルは読み取りのみです。",
         vulns=[("Oracle CPU 2026-10", "8.4.0〜8.4.12 が対象の四半期パッチ。", "8.4.13 で修正済み")],
         update="Oracle の四半期パッチ（1・4・7・10 月）に合わせて更新。8.4 LTS のサポートは 2032 年 4 月まで。",
         links=[]),
    dict(id="docker", name="Docker（ラボ環境）", role="検証用の実行環境", lab="wordpress:apache / mysql:8.4", latest="—", st=INFO,
         tech="アプリをコンテナという箱に入れて動かす仕組みです。PHP・Apache・OpenSSL はイメージに含まれます。",
         use="ラボは WordPress・MySQL・模擬 API の3つのコンテナで動いています（ローカルのみ、外部公開なし）。",
         vulns=[], update="<code>docker compose pull</code> でイメージを取り直し、再起動します。ラボで確認してから本番へ。", links=[]),
    dict(id="apis", name="外部サービス", role="OpenAI / Pinecone / ECB", lab="—", latest="—", st=INFO,
         tech="OpenAI は回答の生成、Pinecone はナレッジ検索（ベクトル検索）、ECB（欧州中央銀行）は円換算の為替レートを提供します。",
         use="OpenAI と Pinecone の API キーは AI Engine 側の設定に保存されます。本プラグインが外部へ通信するのは "
             "ECB の為替 API と Pinecone の利用量の読み取りだけです。漏えいが疑われたら各サービスでキーを再発行します。",
         vulns=[], update="キーは定期的に再発行し、使っていないキーは削除します。", links=[]),
    dict(id="plugin", name="本プラグイン（AI Support Dashboard）", role="管理ダッシュボード", lab=VERSION, latest=VERSION, st=OK,
         tech="PHP と、外部ライブラリを使わない素の JavaScript / CSS だけで作っています。Composer や npm の依存パッケージはありません。",
         use="依存パッケージがないため、他人のライブラリの脆弱性を受け継ぐリスク（サプライチェーンリスク）が小さくなっています。",
         vulns=[], update="GitHub の Releases から最新の ZIP をダウンロードして、WordPress のプラグイン画面からアップロードします。",
         links=[("ソースコード（GitHub）", REPO), ("リリース一覧", REPO + "/releases")]),
]

# ---------------------------------------------------------------- safety features with code
features = [
    dict(id="mask", name="個人情報のマスク", short="メール・電話・カード番号・パスワード・鍵などは、ブラウザに送る前にサーバーで伏せます。",
         tech="正規表現（文字のパターン）で個人情報や秘密情報を探し、<code>[REDACTED_EMAIL]</code> のような印に置き換えます。"
              "画面ではその印を「メール（非表示）」のような灰色のラベルとして表示します。伏せる前の文字はブラウザに届きません。",
         code=[("includes/privacy.php", r"function aisd_redact_sensitive_text", "秘密情報・メールなどを伏せる関数", 40),
               ("includes/account-history.php", r"public static function mask\(", "電話番号も伏せ、長い文章を切り詰める")]),
    dict(id="perm", name="権限と nonce の確認", short="会話の閲覧は許可された人だけ。全ての操作で、本人の操作かどうかを確認します。",
         tech="<b>ケーパビリティ</b>は WordPress の細かい権限です（例：<code>aisd_view_conversations</code>）。"
              "<b>nonce</b> はページごとに発行される使い捨ての合言葉で、他のサイトから勝手に送られた操作（CSRF）を防ぎます。",
         code=[("includes/account-history.php", r"public static function ajax_question\(", "会話ポップアップの入口：権限 → nonce → 入力チェック → 監査ログの順")]),
    dict(id="ip", name="IP アドレスの表示", short="通常は一部を伏せて表示（例 192.168.80.xxx）。管理者がクリックしたときだけ全体を表示し、記録します。",
         tech="一覧の応答には伏せた IP しか含めません。クリックすると別の API（<code>aisd_conversation_ip</code>）が呼ばれ、"
              "管理者権限と nonce を確認し、監査ログに書いてから、その1件の IP だけを返します。",
         code=[("includes/account-history.php", r"public static function partial_ip\(", "IP の一部を伏せる"),
               ("includes/account-history.php", r"public static function ajax_ip\(", "クリック時：管理者のみ・監査ログ付きで全体を返す")]),
    dict(id="audit", name="監査ログ", short="会話の閲覧や IP の表示は、誰がいつ行ったかを記録します。",
         tech="監査ログは本プラグインのテーブルに保存されます。対象の ID は HMAC で変換してから記録するため、ログから会話 ID を直接読めません。"
              "ログが書けない場合は、閲覧自体を止めます（記録なしの閲覧を許さない）。",
         code=[("includes/native-source.php", r"public static function audit\(", "記録に失敗したら例外で処理を止める")]),
    dict(id="hmac", name="HMAC（質問の照合）", short="同じ質問かどうかを、本文ではなく暗号的な指紋で比べます。",
         tech="<b>HMAC</b> は秘密の鍵を使って文字列から指紋（ハッシュ）を作る方法です。鍵（<code>AISD_HMAC_SECRET</code>）は wp-config.php にあり、"
              "鍵がないと会話データを読みません。表記（全角・半角、空白、末尾の「？」）を整えてから指紋を作ります。",
         code=[("includes/native-source.php", r"public static function normalized\(", "表記を整える"),
               ("includes/native-source.php", r"public static function fingerprint\(", "指紋を作る")]),
    dict(id="fallback", name="回答できなかった質問の判定", short="AI の回答に「回答できません」などの表現があれば、回答できなかった質問として数えます。",
         tech="表現の一覧は分析設定で編集できます。<b>部分一致</b>では、空白・記号・全角半角を無視し、表現の半分以上（6文字以上）が"
              "続けて含まれていれば一致とします（例：「該当する情報<b>は</b>見つかりませんでした」も一致）。",
         code=[("includes/effectiveness.php", r"function is_fallback\(", "回答不能表現の判定（完全一致 → 部分一致）")]),
    dict(id="merge", name="似た質問をまとめる（部分一致）", short="「LSCのログ保存期間は何日ですか？」と「…何日」を1つの質問として数えます。",
         tech="短い方の質問が長い方に含まれ、長さが半分以上なら同じ質問とみなします。または、2文字ずつの組の重なり（Dice 係数）が 75% 以上でも同じとみなします。"
              "計算量を抑えるため、比べるのは件数の多い 800 グループまでです。",
         code=[("includes/native-discussions.php", r"function aisd_merge_similar\(", "似た質問のグループをまとめる", 40)]),
    dict(id="audience", name="お客様と社員の区別", short="ログインして使った人＝社員（ユーザー #番号）、ログインなし＝お客様（ゲスト）。IP では判断しません。",
         tech="AI Engine の会話データの <code>userId</code> で区別します。値がなければゲスト、1 以上なら登録ユーザー、0 以下は判別不能です。"
              "ログイン名は表示せず、AI Engine と同じ「ユーザー #番号」で表示します。",
         code=[("includes/native-source.php", r"public static function account\(", "userId から区分を決める"),
               ("includes/native-reports.php", r"function aisd_usage_audience\(", "ダッシュボードのお客様／社員カード")]),
    dict(id="kill", name="緊急停止スイッチ", short="wp-config.php の設定ひとつで、収集と読み取りをすぐに止められます。",
         tech="停止中は新しいデータの収集も、会話データの読み取りも行いません。管理画面ではなくサーバー側の設定なので、管理画面に入れない状況でも止められます。",
         code=[("includes/schema.php", r"function aisd_is_kill_switch_active\(", "緊急停止の判定")]),
]

glossary = [
    ("CVE", "公開された脆弱性につけられる世界共通の番号（例 CVE-2026-119977）。"),
    ("CVSS", "脆弱性の深刻さを 0〜10 で表す点数。9.0 以上が「重大」。サイトによって点数が違うことがあります。"),
    ("CISA KEV", "米国 CISA が公開する「実際に悪用されている脆弱性」の一覧。ここに載ったら最優先で更新します。"),
    ("セキュリティリリース", "脆弱性の修正を目的に出る更新版。機能追加の更新とは別に出ることがあります。"),
    ("LTS / EOL", "LTS は長期サポート版、EOL はサポート終了。EOL の版にはセキュリティ修正が出ません。"),
    ("XSS", "画面に悪意のあるスクリプトを埋め込む攻撃。本プラグインは表示する文字をすべてエスケープしています。"),
    ("CSRF", "ログイン中の人に、別のサイトから気づかないうちに操作をさせる攻撃。nonce で防ぎます。"),
    ("RCE", "遠隔コード実行。サーバー上で攻撃者のプログラムを動かされる、最も深刻な種類の脆弱性。"),
    ("nonce", "ページごとに発行される使い捨ての合言葉。正規の画面からの操作かを確認します。"),
    ("ケーパビリティ", "WordPress の細かい権限。役割（管理者など）にまとめて割り当てます。"),
    ("HMAC", "秘密の鍵を使って作る指紋（ハッシュ）。鍵を知らない人は同じ指紋を作れません。"),
    ("マスク", "個人情報を伏せ字に置き換えて表示すること。"),
    ("監査ログ", "誰が・いつ・何を見たかの記録。後から確認できるようにします。"),
    ("HTTP/2・逆引き DNS", "HTTP/2 は新しい通信方式、逆引き DNS は IP アドレスからホスト名を調べる処理。Apache の重大 CVE はこの2つを併用した場合のみ。"),
    ("TLS", "HTTPS の暗号化のしくみ。OpenSSL が担当します。"),
    ("Dice 係数", "2つの文字列がどれだけ似ているかを 0〜1 で表す値。2文字ずつの組の重なりで計算します。"),
]

upkeep = [
    "<b>月に1回</b>、下の公式ページで新しいセキュリティリリースがないか確認する。",
    "<b>CISA KEV に載った（実際に悪用されている）もの</b>は、その日のうちに確認する。",
    "更新は<b>まずラボ</b>に入れ、自動テスト（ダッシュボード・ポップアップ・IP 表示など）を実行する。",
    "テストが通ったら、<b>承認を得て</b>本番に入れる。",
    "このページの「ラボのバージョン」と「確認日」を更新する。",
]
sources = [("WordPress", "https://wordpress.org/news/category/security/"), ("AI Engine", "https://wordpress.org/plugins/ai-engine/#developers"),
           ("PHP", "https://www.php.net/supported-versions.php"), ("Apache", "https://httpd.apache.org/security/vulnerabilities_24.html"),
           ("OpenSSL", "https://openssl-library.org/news/vulnerabilities-3.5/"), ("CISA KEV", "https://www.cisa.gov/known-exploited-vulnerabilities-catalog")]


# ---------------------------------------------------------------- render
def comp_html(c):
    vul = ""
    if c["vulns"]:
        rows = "".join(f"<tr><th scope=\"row\">{E(a)}</th><td>{E(b)}</td><td>{E(d)}</td></tr>" for a, b, d in c["vulns"])
        vul = (f'<h4>脆弱性と対応</h4><div class="tbl" tabindex="0" role="region" aria-label="{E(c["name"])} の脆弱性">'
               f'<table><thead><tr><th>番号・版</th><th>内容</th><th>対応</th></tr></thead><tbody>{rows}</tbody></table></div>')
    links = "".join(f'<li><a href="{u}">{E(t)}</a></li>' for t, u in c["links"])
    return f'''
<details class="item" id="c-{c["id"]}" data-st="{c["st"]}">
  <summary>
    <span class="nm"><b>{E(c["name"])}</b><small>{E(c["role"])}</small></span>
    <span class="vr"><span class="vl">ラボ</span> {E(c["lab"])}<br><span class="vl">最新</span> {E(c["latest"])}</span>
    <span class="badge b-{c["st"]}">{LABEL[c["st"]]}</span>
  </summary>
  <div class="more">
    <h4>技術的には</h4><p>{c["tech"]}</p>
    <h4>このシステムでの使い方</h4><p>{c["use"]}</p>
    {vul}
    <h4>更新のしかた</h4><p>{c["update"]}</p>
    {f'<ul class="lk">{links}</ul>' if links else ''}
  </div>
</details>'''


def feat_html(f):
    blocks = "".join(code_block(rel, pat, cap, *rest) for rel, pat, cap, *rest in f["code"])
    return f'''
<details class="item feat" id="f-{f["id"]}">
  <summary><span class="nm"><b>{E(f["name"])}</b><small>{E(f["short"])}</small></span><span class="open-hint">しくみとコード</span></summary>
  <div class="more"><h4>技術的には</h4><p>{f["tech"]}</p>{blocks}</div>
</details>'''


counts = {k: sum(1 for c in components if c["st"] == k) for k in (OK, UP, LOW, INFO)}
tiles = "".join(f'<a class="tile t-{c["st"]}" href="#c-{c["id"]}" data-open="c-{c["id"]}"><span>{E(c["name"].split("（")[0])}</span>'
                f'<b>{LABEL[c["st"]]}</b></a>' for c in components)
upkeep_html = "".join(f"<li>{x}</li>" for x in upkeep)
source_html = "".join(f'<li><a href="{u}">{E(t)}</a></li>' for t, u in sources)
gloss_html = "".join(f"<div><dt>{E(t)}</dt><dd>{E(d)}</dd></div>" for t, d in glossary)

page = f'''<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI Support Dashboard 使用技術と安全性</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=BIZ+UDPGothic:wght@400;700&display=swap" rel="stylesheet">
<style>
  :root {{ --mist:#edf2f1; --ink:#10232a; --sub:#4b6067; --panel:#fff; --line:#d3dfdd; --teal:#0d6670;
          --ok:#1c6b43; --ok-bg:#e1f2e7; --up:#a8251c; --up-bg:#fde9e6; --low:#835600; --low-bg:#fdf0cf; --info:#3d5560; --info-bg:#e6eef0; }}
  * {{ box-sizing:border-box; }}
  body {{ margin:0; background:var(--mist); color:var(--ink); font:16px/1.8 "BIZ UDPGothic","Yu Gothic UI","Hiragino Sans","Noto Sans JP",sans-serif; }}
  a {{ color:var(--teal); }}
  a:focus-visible, summary:focus-visible, button:focus-visible {{ outline:3px solid #f2b705; outline-offset:2px; border-radius:6px; }}
  .wrap {{ max-width:980px; margin:0 auto; padding:0 20px; }}
  header.hero {{ background:var(--ink); color:#fff; padding:44px 0 30px; }}
  .hero p.kicker {{ margin:0 0 6px; color:#9fc6c9; font-size:.9rem; }}
  .hero h1 {{ margin:0; font-size:clamp(1.6rem,3.6vw,2.3rem); line-height:1.35; letter-spacing:.02em; }}
  .hero .lead {{ margin:10px 0 24px; color:#d6e4e5; max-width:46em; }}
  .strip {{ display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:8px; }}
  .tile {{ display:flex; justify-content:space-between; align-items:center; gap:8px; padding:10px 12px; border-radius:8px;
          text-decoration:none; color:var(--ink); background:#fff; border-left:6px solid var(--info); font-size:.88rem; line-height:1.35; }}
  .tile b {{ font-size:.78rem; white-space:nowrap; }}
  .tile.t-ok {{ border-color:var(--ok); }} .tile.t-ok b {{ color:var(--ok); }}
  .tile.t-up {{ border-color:var(--up); }} .tile.t-up b {{ color:var(--up); }}
  .tile.t-low {{ border-color:#c48a00; }} .tile.t-low b {{ color:var(--low); }}
  .tile:hover {{ background:#f3f8f8; }}
  .summary-line {{ margin:14px 0 0; color:#d6e4e5; font-size:.92rem; }}
  .summary-line b {{ color:#fff; }}
  .bar {{ position:sticky; top:0; z-index:5; background:rgba(237,242,241,.95); backdrop-filter:blur(4px); border-bottom:1px solid var(--line); }}
  .bar .wrap {{ display:flex; flex-wrap:wrap; gap:6px 18px; align-items:center; padding-top:8px; padding-bottom:8px; font-size:.9rem; }}
  .bar nav a {{ text-decoration:none; margin-right:14px; }}
  .bar .tools {{ margin-left:auto; display:flex; gap:6px; }}
  .bar button {{ font:inherit; font-size:.85rem; padding:3px 12px; border-radius:999px; border:1px solid var(--line); background:#fff; color:var(--ink); cursor:pointer; }}
  main section {{ padding:34px 0 8px; }}
  h2 {{ font-size:1.35rem; margin:0 0 4px; }}
  .intro {{ color:var(--sub); margin:0 0 16px; max-width:46em; }}
  .flow {{ background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:18px 20px; display:grid; gap:10px; }}
  .flow .row {{ display:grid; grid-template-columns:150px 1fr; gap:12px; align-items:baseline; }}
  .flow .row b {{ color:var(--teal); }}
  .item {{ background:var(--panel); border:1px solid var(--line); border-radius:12px; margin-bottom:10px; scroll-margin-top:64px; }}
  td:last-child {{ min-width:8.5em; }}
  .item > summary {{ list-style:none; cursor:pointer; display:grid; grid-template-columns:1fr auto auto; gap:14px; align-items:center; padding:14px 18px; }}
  .item > summary::-webkit-details-marker {{ display:none; }}
  .item > summary::after {{ content:"＋"; color:var(--teal); font-weight:700; }}
  .item[open] > summary::after {{ content:"－"; }}
  .item > summary {{ grid-template-columns:1fr auto auto 18px; }}
  .feat > summary {{ grid-template-columns:1fr auto 18px; }}
  .nm b {{ display:block; font-size:1.02rem; }}
  .nm small {{ display:block; color:var(--sub); font-size:.86rem; line-height:1.6; }}
  .vr {{ font-size:.84rem; color:var(--sub); line-height:1.6; text-align:right; white-space:nowrap; }}
  .vl {{ display:inline-block; min-width:2.6em; color:#7b8f95; }}
  .badge {{ font-size:.8rem; font-weight:700; padding:2px 10px; border-radius:999px; white-space:nowrap; }}
  .b-ok {{ background:var(--ok-bg); color:var(--ok); }} .b-up {{ background:var(--up-bg); color:var(--up); }}
  .b-low {{ background:var(--low-bg); color:var(--low); }} .b-info {{ background:var(--info-bg); color:var(--info); }}
  .open-hint {{ font-size:.8rem; color:var(--teal); white-space:nowrap; }}
  .more {{ border-top:1px dashed var(--line); padding:6px 18px 16px; }}
  .more h4 {{ margin:14px 0 2px; font-size:.92rem; color:var(--teal); }}
  .more p {{ margin:0; }}
  .tbl {{ overflow-x:auto; }}
  table {{ border-collapse:collapse; width:100%; font-size:.88rem; margin-top:4px; min-width:560px; }}
  th, td {{ text-align:left; vertical-align:top; padding:7px 9px; border-bottom:1px solid #e5ecea; }}
  thead th {{ color:var(--sub); font-weight:700; background:#f5f8f7; }}
  tbody th {{ white-space:nowrap; font-weight:700; }}
  ul.lk {{ margin:12px 0 0; padding-left:1.2em; }}
  code {{ font-family:ui-monospace,"Cascadia Mono",Consolas,monospace; font-size:.86em; background:#eef3f2; padding:1px 5px; border-radius:4px; word-break:break-all; }}
  figure.code {{ margin:14px 0 0; border:1px solid #23383f; border-radius:10px; overflow:hidden; }}
  figure.code figcaption {{ display:flex; flex-wrap:wrap; justify-content:space-between; gap:4px 12px; padding:7px 12px; background:#1a2e35; color:#d7e6e7; font-size:.82rem; }}
  figure.code figcaption a {{ color:#8fd3d8; }}
  figure.code pre {{ margin:0; padding:12px 14px; background:#0f2026; color:#e4eeef; overflow-x:auto; font:13px/1.6 ui-monospace,"Cascadia Mono",Consolas,monospace; }}
  figure.code pre code {{ background:none; padding:0; font-size:inherit; word-break:normal; }}
  ol.steps {{ background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:16px 20px 16px 2.4em; margin:0; }}
  ol.steps li + li {{ margin-top:6px; }}
  ul.src {{ display:flex; flex-wrap:wrap; gap:8px; list-style:none; padding:0; margin:12px 0 0; }}
  ul.src a {{ display:inline-block; background:#fff; border:1px solid var(--line); border-radius:999px; padding:3px 12px; text-decoration:none; font-size:.9rem; }}
  dl.gl {{ display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:10px; margin:0; }}
  dl.gl div {{ background:var(--panel); border:1px solid var(--line); border-radius:10px; padding:10px 14px; }}
  dl.gl dt {{ font-weight:700; color:var(--teal); }} dl.gl dd {{ margin:2px 0 0; font-size:.92rem; }}
  footer {{ color:var(--sub); font-size:.85rem; padding:30px 0 50px; }}
  @media (max-width:640px) {{
    .item > summary, .feat > summary {{ grid-template-columns:1fr auto 18px; }}
    .vr {{ grid-column:1 / -1; grid-row:2; text-align:left; }}
    .flow .row {{ grid-template-columns:1fr; gap:0; }}
    .bar nav {{ display:none; }}
  }}
  @media print {{ .bar {{ display:none; }} body {{ background:#fff; }} .item {{ break-inside:avoid; }} header.hero {{ background:#fff; color:var(--ink); }} .hero .lead,.summary-line {{ color:var(--ink); }} }}
  @media (prefers-reduced-motion:reduce) {{ html {{ scroll-behavior:auto; }} }}
  html {{ scroll-behavior:smooth; }}
</style>
</head>
<body>
<header class="hero">
  <div class="wrap">
    <p class="kicker">AI Support Dashboard v{E(VERSION)} · {CHECKED} 確認 · ローカルラボ環境</p>
    <h1>使用技術と安全性</h1>
    <p class="lead">何を使って動いているか、それぞれが最新かどうか、どう守っているかを1ページにまとめました。項目をクリックすると、技術的な意味・脆弱性・ソースコードを表示します。</p>
    <div class="strip">{tiles}</div>
    <p class="summary-line">要更新 <b>{counts[UP]}</b> · 低優先 <b>{counts[LOW]}</b> · 最新 <b>{counts[OK]}</b>　— 要更新はラボの版が古いもの。会社の環境は別途確認が必要です。</p>
  </div>
</header>
<div class="bar"><div class="wrap">
  <nav aria-label="ページ内"><a href="#overview">全体の構成</a><a href="#stack">使用技術</a><a href="#safety">安全のしくみ</a><a href="#upkeep">最新を保つ</a><a href="#glossary">用語集</a></nav>
  <div class="tools"><button type="button" id="openAll">すべて開く</button><button type="button" id="closeAll">すべて閉じる</button></div>
</div></div>
<main class="wrap">
  <section id="overview">
    <h2>全体の構成</h2>
    <p class="intro">お客様の質問がどこを通り、ダッシュボードがどこからデータを読むかの流れです。</p>
    <div class="flow">
      <div class="row"><b>利用者のブラウザ</b><span>サイトのチャットボットで質問する（お客様はログインなし、社員はログインして利用）</span></div>
      <div class="row"><b>WordPress</b><span>Apache と PHP で動くサイト。データは MySQL に保存</span></div>
      <div class="row"><b>AI Engine Pro</b><span>質問を OpenAI に送って回答を返す。ナレッジは Pinecone で検索。会話を Discussions、API 利用を Insights に保存</span></div>
      <div class="row"><b>本プラグイン</b><span>上の保存データを<b>読み取るだけ</b>で集計し、管理画面に表示。外部への通信は ECB（為替）と Pinecone（利用量）のみ</span></div>
    </div>
  </section>
  <section id="stack">
    <h2>使用技術とバージョン</h2>
    <p class="intro">赤は更新が必要、黄は急ぎではない更新、緑は最新です。クリックで技術的な説明と脆弱性の詳細を開きます。</p>
    {''.join(comp_html(c) for c in components)}
  </section>
  <section id="safety">
    <h2>安全のしくみ（ソースコード付き）</h2>
    <p class="intro">本プラグインに組み込んだ守りの仕組みです。開くと説明と実際のコードを表示し、GitHub の該当行に移動できます。</p>
    {''.join(feat_html(f) for f in features)}
  </section>
  <section id="upkeep">
    <h2>最新の状態を保つ</h2>
    <p class="intro">脆弱性は毎月のように見つかります。次の手順で確認します。</p>
    <ol class="steps">{upkeep_html}</ol>
    <ul class="src">{source_html}</ul>
  </section>
  <section id="glossary">
    <h2>用語集</h2>
    <p class="intro">このページに出てくる技術用語の意味です。</p>
    <dl class="gl">{gloss_html}</dl>
  </section>
  <footer>
    バージョンはローカルラボ（Docker）のものです。CVE 番号と修正版は {CHECKED} に各公式ページで確認しました（AI Engine は wordpress.org の変更履歴）。
    重要度の点数はサイトによって異なる場合があります。ソースコードの行番号はコミット <code>{E(SHA[:7])}</code> 時点のものです。AI を利用して作成。
  </footer>
</main>
<script>
(function () {{
  var items = document.querySelectorAll('details.item');
  function all(open) {{ items.forEach(function (d) {{ d.open = open; }}); }}
  document.getElementById('openAll').addEventListener('click', function () {{ all(true); }});
  document.getElementById('closeAll').addEventListener('click', function () {{ all(false); }});
  window.addEventListener('beforeprint', function () {{ all(true); }});
  // Status tiles and #links open the item they point to.
  function openHash() {{ var d = location.hash && document.getElementById(location.hash.slice(1)); if (d && d.tagName === 'DETAILS') d.open = true; }}
  window.addEventListener('hashchange', openHash); openHash();
  document.querySelectorAll('[data-open]').forEach(function (a) {{
    a.addEventListener('click', function () {{ var d = document.getElementById(a.getAttribute('data-open')); if (d) d.open = true; }});
  }});
}}());
</script>
</body>
</html>
'''
out = ROOT / "tech.html"
out.write_text(page, encoding="utf-8", newline="\n")
(PLUGIN / "docs" / "tech-stack-security.html").write_text(page, encoding="utf-8", newline="\n")
print("wrote", out, len(page), "bytes; features", len(features), "components", len(components))
