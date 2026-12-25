AI サポート管理 v0.9.7　社内テスト用評価版
PHP 8.1 以上。保存済み Insights と Discussions を WordPress 内で読み取ります。
設定画面で会社の承認範囲を確認し、必要な連携だけを許可してください。
価格は推定値です。既存の実験用単価計算は指定の Pro 4.0.0 ビルドに限定します。
本番適格性および会社環境の Pro 互換性は未確認です。

=== 変更履歴 ===
= 0.9.8 =
* 「質問の推移」グラフで、目盛りの数字がグラフ内の見出しに重なっていた表示の不具合を修正（0.9.7 でタブを廃止した際の不具合）。
* 使用技術と安全性の資料を日本語・英語の切り替え式に変更。内容は docs-src/tech-content.json で編集でき、Word 版（日本語・英語）も同梱。
= 0.9.7 =
* 頻出質問 TOP N と回答できなかった質問 TOP N の質問をクリックすると、その質問（部分一致でまとめた似た表現を含む）の会話をポップアップで表示。
* 「質問の推移」を1つのグラフ（保存質問）に統一し、タブを廃止。受付件数と失敗・中断件数（回答できず会話に保存されないもの）をグラフの下に小さく表示。Discussions を読めない場合のみ受付件数のグラフを表示。
* アカウント別利用詳細に「区分」フィルター（すべて・社員・お客様（ゲスト）・判別不能）を追加。
= 0.9.6 =
* 会話ポップアップに IP アドレスを表示：通常は一部を伏せて表示（例 192.168.80.xxx）し、クリックすると全体を表示。全体の表示は管理者のみで、表示のたびに監査ログに記録。全体の IP はクリックしたときだけサーバーから送信。
= 0.9.5 =
* 管理ダッシュボードの「利用セッション数」を「お客様（ゲスト）の利用」（会話数）に置き換え。社員の利用（会話数・質問数）は小さく表示。
* アカウントの表示を AI Engine の Discussions と同じ形式に変更：ログイン利用は「ユーザー #番号」（ログイン名は表示しない）、区分は「社員」「お客様（ゲスト）」「判別不能」。社員・お客様の区分に IP アドレスは使いません。
= 0.9.4 =
* 回答改善候補ランキングの各行に「会話を見る」を追加。その質問を含む会話をポップアップで表示し、対象の質問と回答不能表現を含む回答を強調。内容を確認してから確認状況を保存できます（閲覧は監査ログに記録）。
= 0.9.3 =
* 管理ダッシュボードの頻出質問の下に「回答できなかった質問 TOP N」（折りたたみ）を追加。回答に回答不能表現が含まれた質問を件数順に表示。
* 一致方法に「部分一致」（既定）を追加。似た表現の質問をまとめ、回答不能表現は記号・空白・全半角を無視し、表現の半分以上（6文字以上）が連続して含まれれば一致。分析設定で「完全一致」に戻せます。
* 管理ダッシュボードの「利用セッション数」を Discussions（保存質問の時刻）から集計。同じ会話で30分以上空くと別セッション。Discussions を読めない場合のみ収集データを表示。
* 「会話を見る」ポップアップ（アカウント別利用詳細）を同梱。
* 使用技術と脆弱性チェックの資料を docs/tech-stack-security.html に同梱。
= 0.9.2 =
* 画面を3つ（管理ダッシュボード・利用傾向分析・システム設定）に整理。「会話履歴・分析」と「API記録」の画面を削除し、頻出質問・改善候補・アカウント名からのリンクも削除。
* 呼び出しごとの推定額がない場合（AI Engine 3.8 など）、AI Engine から毎日取得する単価表で費用を推定。記録日に有効な単価を使用。
= 0.9.1 =
* Pinecone 利用量の集計をプラグイン本体に移動。インデックスは AI Engine の設定から取得（固定値なし）。月は UTC で集計。
* モデル単価を AI Engine のモデル一覧から毎日取得（固定の単価表を廃止）。過去の記録はその日の単価で計算。
* 費用カードの「検証用モック」表示を削除。データがない場合は「データなし」と表示。
* Discussions の読み取りを AI Engine 3.8.0 以降に拡大（Insights は 4.0.0 のみ）。
= 0.9.0 =
* 保存済みの呼出・価格・トークンと過去の会話を期間別に集計。重複加算を防止。
* アカウント別利用と会話の検索・閲覧を権限別に提供。質問表記の正規化と頻度集計を追加。
* 既存の受付、セッション、円換算、利用元、監査、停止機能を継続。
* AI による追加生成や履歴の複製は行いません。

= 0.8.0 development =
* Japanese management dashboard and system settings. Current JST week and all recorded activity by default, with weekly, monthly and custom ranges.
* Scheduled opt-in ECB reference rates or approved internal snapshots. Historical costs remain available. New costs are unavailable until a supported native or automatic pricing source is verified.
* New collection is metadata-only. Review screens and sampling are retired. Existing rows, retention, targeted erasure and collection protections are preserved.
* Requires PHP 8.1 or later. Configure the existing HMAC secret and grant collection permission. When AI Engine Discussions is enabled, review shared-account history visibility before granting AISD metadata collection. AISD does not change that visibility.
* Under システム設定 → 利用元の判定設定, register approved office and corporate VPN egress CIDRs and the trusted proxy peer ranges. Confirm that the edge removes inbound forwarded headers and records the observed client in X-Forwarded-For. Enable external classification only if the company approves that definition. A trusted proxy with unverified or missing client evidence is unknown. Legacy proxy settings require separate forwarding confirmation.
* Sessions for the reporting cohort are counted at their first qualifying turn and attributed to that turn's origin. API expenses use each question's origin. Existing network and topic labels are not rewritten.
* This build is pending licensed runtime and security regression gates.

= 0.7.0 =
* Management dashboard redesigned around two sections: 利用状況分析 (usage analysis) and 費用分析 (estimated API cost analysis). Answer-quality evaluation, stability reporting, AI recommendations and advanced support operations are removed from the management view (deferred); the reviewer Live Log & Reviews page is unchanged.
* Usage: questions received, sessions, daily and JST hourly charts, week / current week (in progress) / 4-week / month periods, prior-period comparison for questions AND sessions, keyword topic TOP 3 (labelled as keyword categories, not exact FAQs), internal / external / undetermined origin breakdown, day-level data-collection status.
* Cost: estimated JPY with cached-input pricing, input / cached input / output tokens, cost per question, per-model cost table, daily / weekly / monthly (last 6 months + current) trends, pricing-coverage rate, prior-period cost comparison only when both periods are fully collected AND fully priced, explicit partial-cost warning naming unpriced models, missing-token calls and missing-FX calls.
* Data states: explicit distinction between actual zero usage, no data collected, partial collection (incl. past days with records but no finalized heartbeat, previously shown as "no data"), and missing pricing / FX.
* Engine: cost aggregation and session counting factored into reusable bounded functions (same SQL as v0.6.0); report cache key versioned so v0.6.0 cached arrays are never served after upgrade.
* HMAC: only an externally configured AISD_HMAC_SECRET (wp-config.php; >= 32 chars, >= 12 distinct characters, not a documentation placeholder) is accepted. The v0.6.0 DB-generated key is no longer created or read (left in place so a rollback to v0.6.0 still works). Without a valid secret hashing fails closed and collection is blocked.
* Explicit collection authorization: collection runs only after an administrator with aisd_manage_settings explicitly enables it while every mandatory check passes (fresh installs start disabled; a bare option write or the legacy aisd_live_enabled flag no longer enables collection; the configured mode can narrow but not widen the authorized mode). A failing check, disabling, deactivation or uninstall revokes the authorization, so fixing an unsafe configuration or reactivating never resumes collection by itself. Authorizations, revocations and refused attempts are audit-logged. Enabling reports success only after the authorization is verified as stored in the database (another request may have revoked it after this one cached the options).
* Fix: administrators received HTTP 403 on Analytics Settings, Live Log & Reviews and Topic Rules. The submenus were registered before their parent menu, so WordPress stored a page hook name that its own access check never matches. The parent menu is now registered first; capabilities and RBAC are unchanged (also present in v0.6.0).
* Fix: report-cache invalidation always takes effect (previously two invalidations within the same second left a report cached in that second stale). Upgrade impact: after updating from v0.6.0, collection is off until the secret is configured and an administrator enables it again. New Japanese "導入前チェック・システム状態" table on the settings page (schema, AI Engine, Discussions, HMAC source, content mode, effective vs. configured collection mode, network ranges, cron, unpriced models in the last 30 days, FX freshness, WordPress core avatar / Gravatar external requests). All checks are read-only and local.
* No schema change (schema 6). No new outbound requests, AI calls, paid services or test/demo switches. All v0.6.0 security controls retained. Rollback = reinstall v0.6.0 files.

= 0.6.0 =
* F-01 Privacy by Design: defaults strictly to `metadata_only` collection (in-memory topic classification, fallback & keyed-hash repeat detection without storing customer text); opt-in `sanitized_text` requires explicit authorization and runs pre-storage secret/PII redaction; bounded retention TTL (default 30d text scrub / 365d metadata purge) across all tables; per-turn manual redact & delete controls.
* F-02 Coverage & Scalability: fixed `heartbeat_hours` per-turn inflation (hourly WP-Cron only with hourly idempotency guard); replaced unbounded monthly full-text SELECT and unbounded SQL IN (...) lists with SQL-level aggregates, NOT EXISTS session counting, SQL-grouped API call cost JOINs, 5-min transient caching, and soft hourly write cap.
* F-03 Production Test-Code Exclusion: physically removed all test headers, test user-prefix bypasses, test-dataset / date-override query parameters, and test helpers from the production package; added `AISD_COLLECTION_KILL_SWITCH` constant support.
* F-04 Shared-Login Privacy Guardrail: added runtime high-severity admin alert whenever Meow `chatbot_discussions` is enabled (reading only that single boolean, never credentials) and explicit production verification status panel.
* F-05 Client Metadata Validation: validates `botId` against configured Meow bots, strict `chatId` format validation, structured error-code priority, and hourly flagged-queue cap per conversation.
* F-06 Strict Input Validation: added `checkdate()` calendar date validator across pricing, FX, and reporting; capped FX saves (<=400 rows, 10..1000 JPY/USD) with explicit error on malformed lines; constrained `aisd_review_save` to `data_env = 'live'`.
* F-07 Fail-Closed Proxy Validation: rejects malformed X-Forwarded-For hops immediately (never falls through leftward into spoofable headers), enforces narrower trusted proxy CIDRs (/16../32 IPv4, /48../128 IPv6), and updates settings placeholder away from 10.0.0.0/8.
* F-08 Granular Capabilities: introduced `aisd_view_overview`, `aisd_review_quality`, and `aisd_manage_settings` separating management, QA reviewers, and site admins.
* F-09 HMAC Secret Hardening: eliminated hardcoded fallback literal; prefers externally injected `AISD_HMAC_SECRET` (+ optional `AISD_HMAC_KEY_ID` rotation); fails closed cleanly to unlinked CSPRNG sessions if unset.
* F-10/F-11/F-12/F-13: centralized table allowlist, 100% `$wpdb->prepare()`, metadata-only administrative audit log (`wp_aisd_audit_log`), CSP-compatible external JS (`assets/management-overview.js`), rate-limited fail-open error logging, deactivation hook, and opt-in `uninstall.php`.
