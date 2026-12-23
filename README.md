# AI Support Dashboard (Evaluation) — lab build

WordPress plugin: Japanese management dashboard for Meow Apps AI Engine chatbots
(管理ダッシュボード · 利用傾向分析 · システム設定).

**Status: tested in a local lab only** (WordPress + AI Engine Pro 4.0.0, chat replies from a local mock).
Not run on a company test environment or production. AI-assisted development.

## This build: v0.9.2 + 「会話を見る」popup (2026-12-24)
On 利用傾向分析 → アカウント別利用詳細, click an account row (or 会話を見る) to read that account's
conversations for the selected period in a popup: conversation list, chat view, search, copy, phone layout.
- Text is masked on the server (email, phone, card number, passwords/keys/tokens, IPv4) before it is sent to the browser.
- No IP addresses or session data are shown; guests stay combined.
- Needs the `aisd_view_conversations` capability; every view is written to the audit log.
- Newest 30 conversations per account are shown (the total count is displayed).

## Download & install
1. Download `ai-support-dashboard-v0.9.2-history-popup.zip` from **Releases** (or from this repo's file list).
2. WordPress → Plugins → Add New → Upload Plugin → choose the zip → Install → Activate
   (if v0.9.2 is already installed, WordPress offers "Replace current with uploaded").
3. Needs `define('AISD_HMAC_SECRET', '...');` in wp-config.php, and Discussions access allowed in システム設定.

SHA-256 of the zip is in `ai-support-dashboard-v0.9.2-history-popup.zip.sha256`.

Source of the same build: `plugin/ai-support-dashboard/`.
