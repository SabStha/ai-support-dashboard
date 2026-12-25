# AI Support Dashboard (Evaluation) — lab build

WordPress plugin: Japanese management dashboard for Meow Apps AI Engine chatbots
(管理ダッシュボード · 利用傾向分析 · システム設定).

**Status: tested in a local lab only** (WordPress + AI Engine Pro 4.0.0, chat replies from a local mock).
Not run on a company test environment or production. AI-assisted development.

## This build: v0.9.8 (2026-12-25)
- Fix: in 質問の推移 the y-axis label overlapped the chart's inner title (a v0.9.7 regression from removing the tabs).
- Tech & security doc is now bilingual (日本語 / English switch) and editable: all text lives in `docs-src/tech-content.json`, styles in `docs-src/tech.css`. Build with `python tools/gen_tech.py <commit>` and `node tools/make_tech_docx.js` (Word versions in `docs/`).
- Guide slides (19 slides, every section, card and dropdown): `docs/AI-Support-Dashboard-guide-ja.pptx` / `docs/AI-Support-Dashboard-guide-en.pptx`, built with `deck/build_deck.js`.

## v0.9.7 (2026-12-25)
- 頻出質問 TOP N and 回答できなかった質問 TOP N: click a question to open its conversations (all similar wordings merged by partial match).
- 質問の推移 is one chart (保存質問). Received and failed/interrupted counts (failed questions are not saved by AI Engine) are shown in small text under it; the tabs are gone.
- アカウント別利用詳細: 区分 filter (すべて / 社員 / お客様（ゲスト） / 判別不能).
- Tech doc rebuilt (tools/gen_tech.py): status first, click for the technical meaning, CVEs and source code excerpts linked to GitHub lines.
- Conversation popups show the IP address partly hidden (e.g. 192.168.80.xxx). Clicking it loads the full IP for that one conversation: administrators only (manage_options + aisd_view_conversations), nonce-checked, and every reveal is written to the audit log. The full IP is never in the list response.
- 管理ダッシュボード: the 利用セッション数 card is replaced by 「お客様（ゲスト）の利用」 (conversations with a question in the period, guests combined), with 社員の利用 (conversations and questions) in small text.
- Accounts are labelled like AI Engine Discussions: logged-in users as 「ユーザー #番号」 (login name no longer shown); 区分 is 社員 / お客様（ゲスト） / 判別不能, decided by login state only. IP is not used to decide 社員 / お客様.
- 回答改善候補ランキング: each row has 会話を見る. The popup lists the conversations that contain that question (any account, selected period), outlines the question and tags replies that contain a 回答不能表現, so reviewers can read before rating. Same masking, permission check and audit log as the account popup.
- 管理ダッシュボード: 頻出質問の下に「回答できなかった質問 TOP N」(dropdown). Lists questions whose reply contained a 回答不能表現, most frequent first.
- Partial match (default): similar questions are grouped (one inside the other and at least half its length, or 75% character-pair overlap). 回答不能表現 match ignores spaces, punctuation and full/half width, and also accepts a continuous piece of at least half the phrase (6+ characters). Switch back to exact match in システム設定 → 分析設定.
- Includes the 「会話を見る」popup from v0.9.2-history-popup.
- Tech stack and vulnerability check: `docs/tech-stack-security.html` (also at https://sabstha.github.io/ai-support-dashboard/tech.html).

## Download & install
1. Download `ai-support-dashboard-v0.9.8.zip` from **Releases** (or from this repo's file list).
2. WordPress → Plugins → Add New → Upload Plugin → choose the zip → Install → Activate
   (if v0.9.2 is already installed, WordPress offers "Replace current with uploaded").
3. Needs `define('AISD_HMAC_SECRET', '...');` in wp-config.php, and Discussions access allowed in システム設定.

SHA-256 of the zip is in `ai-support-dashboard-v0.9.8.zip.sha256`.

Source of the same build: `plugin/ai-support-dashboard/`.
