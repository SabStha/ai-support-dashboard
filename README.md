# AI Support Dashboard (Evaluation) — lab build

WordPress plugin: Japanese management dashboard for Meow Apps AI Engine chatbots
(管理ダッシュボード · 利用傾向分析 · システム設定).

**Status: tested in a local lab only** (WordPress + AI Engine Pro 4.0.0, chat replies from a local mock).
Not run on a company test environment or production. AI-assisted development.

## This build: v0.9.4 (2026-12-25)
- 回答改善候補ランキング: each row has 会話を見る. The popup lists the conversations that contain that question (any account, selected period), outlines the question and tags replies that contain a 回答不能表現, so reviewers can read before rating. Same masking, permission check and audit log as the account popup.
- 管理ダッシュボード: 頻出質問の下に「回答できなかった質問 TOP N」(dropdown). Lists questions whose reply contained a 回答不能表現, most frequent first.
- Partial match (default): similar questions are grouped (one inside the other and at least half its length, or 75% character-pair overlap). 回答不能表現 match ignores spaces, punctuation and full/half width, and also accepts a continuous piece of at least half the phrase (6+ characters). Switch back to exact match in システム設定 → 分析設定.
- 利用セッション数 is now counted from Discussions (saved question times; a gap of 30 minutes or more in the same conversation starts a new session). Collected data is used only when Discussions cannot be read.
- Includes the 「会話を見る」popup from v0.9.2-history-popup.
- Tech stack and vulnerability check: `docs/tech-stack-security.html` (also at https://sabstha.github.io/ai-support-dashboard/tech.html).

## Download & install
1. Download `ai-support-dashboard-v0.9.4.zip` from **Releases** (or from this repo's file list).
2. WordPress → Plugins → Add New → Upload Plugin → choose the zip → Install → Activate
   (if v0.9.2 is already installed, WordPress offers "Replace current with uploaded").
3. Needs `define('AISD_HMAC_SECRET', '...');` in wp-config.php, and Discussions access allowed in システム設定.

SHA-256 of the zip is in `ai-support-dashboard-v0.9.4.zip.sha256`.

Source of the same build: `plugin/ai-support-dashboard/`.
