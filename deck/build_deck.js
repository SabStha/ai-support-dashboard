// Builds the feature guide deck in Japanese and English from one source.
//   node build_deck.js            -> out/AI-Support-Dashboard-guide-ja.pptx and -en.pptx
// Every text is a [ja, en] pair. To add something later, add an item to the slide's list and rebuild,
// or simply edit the .pptx in PowerPoint (all text is normal, editable text boxes).
const pptxgen = require("pptxgenjs");
const fs = require("fs");
const path = require("path");
const sizeOf = require("image-size");
const React = require("react");
const ReactDOMServer = require("react-dom/server");
const sharp = require("sharp");
const md = require("react-icons/md");
const { applyTheme } = require(path.join(process.env.PPTX_SKILL, "scripts/apply_theme.js"));

const VERSION = "0.9.8";
const DATE = "2026-12-25";
const IMG = path.join(__dirname, "img");
const OUT = path.join(__dirname, "out");
fs.mkdirSync(OUT, { recursive: true });

const THEME_BASE = {
  colors: { dk1: "10232A", lt1: "FFFFFF", dk2: "3E5560", lt2: "F1F5F7", accent1: "1A5BC4", accent2: "0D6670",
            accent3: "A8251C", accent4: "B07A00", accent5: "1C6B43", accent6: "6B7C85", hlink: "1A5BC4", folHlink: "5B3E96" },
};
const HEX = THEME_BASE.colors;

async function icon(name, color = "FFFFFF") {
  const svg = ReactDOMServer.renderToStaticMarkup(React.createElement(md[name], { color: "#" + color, size: 256 }));
  const buf = await sharp(Buffer.from(svg)).resize(256, 256).png().toBuffer();
  return "image/png;base64," + buf.toString("base64");
}

async function build(L) {
  const T = (pair) => (Array.isArray(pair) ? pair[L === "ja" ? 0 : 1] : pair);
  const FONT = L === "ja" ? "BIZ UDPGothic" : "Calibri";
  const THEME = { ...THEME_BASE, name: "AI Support Guide", headFontFace: FONT, bodyFontFace: FONT };
  const pres = new pptxgen();
  pres.layout = "LAYOUT_WIDE"; // 13.333 x 7.5 in
  pres.theme = { headFontFace: FONT, bodyFontFace: FONT };
  pres.title = T(["AI Support Dashboard 機能説明書", "AI Support Dashboard feature guide"]);
  pres.author = "Sabin Shrestha";
  const C = pres.SchemeColor;

  // ---------------------------------------------------------------- layouts
  pres.defineSlideMaster({
    title: "TITLE_DARK", background: { color: HEX.dk1 },
    objects: [
      { placeholder: { options: { name: "title", type: "title", x: 0.8, y: 2.0, w: 11.7, h: 1.6, fontSize: 40, bold: true, color: C.background1, valign: "bottom", align: "left", margin: 0 }, text: "" } },
      { placeholder: { options: { name: "body", type: "body", x: 0.8, y: 3.8, w: 11.7, h: 1.8, fontSize: 18, color: "C8D9DC", valign: "top", align: "left", margin: 0 }, text: "" } },
    ],
  });
  pres.defineSlideMaster({
    title: "SECTION_DARK", background: { color: HEX.dk1 },
    objects: [
      { placeholder: { options: { name: "title", type: "title", x: 0.8, y: 2.6, w: 11.7, h: 1.1, fontSize: 36, bold: true, color: C.background1, valign: "bottom", align: "left", margin: 0 }, text: "" } },
      { placeholder: { options: { name: "body", type: "body", x: 0.8, y: 3.85, w: 10.5, h: 1.6, fontSize: 18, color: "C8D9DC", valign: "top", align: "left", margin: 0 }, text: "" } },
    ],
    slideNumber: { x: 12.3, y: 6.95, w: 0.6, h: 0.3, fontSize: 10, color: "8FA6AB", align: "right" },
  });
  pres.defineSlideMaster({
    title: "CONTENT", background: { color: HEX.lt2 },
    objects: [
      { placeholder: { options: { name: "title", type: "title", x: 0.6, y: 0.3, w: 12.1, h: 0.75, fontSize: 28, bold: true, color: C.text1, valign: "middle", align: "left", margin: 0 }, text: "" } },
      { text: { text: `AI Support Dashboard v${VERSION}     ` + T(["▾ ドロップダウン（選択）   ▸ 開閉パネル（クリックで詳細）", "▾ dropdown (select)   ▸ fold-out panel (click to open)"]),
                options: { x: 0.6, y: 6.98, w: 10, h: 0.3, fontSize: 10, color: "6B7C85", margin: 0 } } },
    ],
    slideNumber: { x: 12.3, y: 6.95, w: 0.6, h: 0.3, fontSize: 10, color: "6B7C85", align: "right" },
  });

  // ---------------------------------------------------------------- helpers
  const sections = {};
  function slide(master, sec) {
    if (!sections[sec]) { pres.addSection({ title: sec }); sections[sec] = true; }
    return pres.addSlide({ masterName: master, sectionTitle: sec });
  }
  // Screenshot in a white card with a soft shadow (the deck's one visual motif).
  function shot(s, file, x, y, maxW, maxH, name) {
    const d = sizeOf(path.join(IMG, file));
    const r = Math.min(maxW / d.width, maxH / d.height);
    const w = d.width * r, h = d.height * r;
    s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x: x - 0.08, y: y - 0.08, w: w + 0.16, h: h + 0.16, rectRadius: 0.08,
      fill: { color: C.background1 }, line: { color: "D5DEE2", width: 0.75 },
      shadow: { type: "outer", color: "10232A", opacity: 0.12, blur: 6, offset: 2, angle: 90 }, objectName: name + " frame" });
    s.addImage({ path: path.join(IMG, file), x, y, w, h, altText: name, objectName: name });
    return { w, h };
  }
  // List of [label, description]. Label bold in the accent color, description below it.
  function items(s, list, x, y, w, h, fs = 12, name = "items") {
    const runs = [];
    list.forEach(([label, desc], i) => {
      runs.push({ text: T(label), options: { bold: true, color: C.accent1, fontSize: fs + 1, breakLine: true } });
      runs.push({ text: T(desc), options: { color: C.text1, fontSize: fs, paraSpaceAfter: 7, breakLine: i < list.length - 1 } });
    });
    s.addText(runs, { x, y, w, h, valign: "top", margin: 0, isTextBox: true, objectName: name, fit: "none" });
  }
  function head(s, text) { s.addText(T(text), { placeholder: "title" }); }
  function note(s, text) { if (text) s.addNotes(T(text)); }

  // ================================================================ slides
  // 1 Title
  let s = slide("TITLE_DARK", T(["表紙", "Cover"]));
  s.addText(T(["AI Support Dashboard\n機能説明書", "AI Support Dashboard\nfeature guide"]), { placeholder: "title" });
  s.addText(T([`v${VERSION} · 管理ダッシュボード・利用傾向分析・システム設定の全項目 · ${DATE}`,
               `v${VERSION} · every section of Dashboard, Usage trends and Settings · ${DATE}`]) + "\n\n" +
            T(["ローカルラボで検証（AI Engine Pro 4.0.0 + 模擬 API）· 本番環境には未導入 · AI を利用して作成",
               "Tested in a local lab (AI Engine Pro 4.0.0 + mock API) · not yet in production · made with AI assistance"]),
            { placeholder: "body" });
  note(s, ["AIサポートの管理画面の各項目を説明します。画面はラボ環境のテストデータです。", "This deck walks through every part of the admin screens. Screens show lab test data."]);

  // 2 How it works — data sources -> plugin -> three screens
  s = slide("CONTENT", T(["全体像", "Overview"]));
  head(s, ["データの流れと3つの画面", "Where the data comes from, and the three screens"]);
  const src = [
    [["Discussions（AI Engine）", "Discussions (AI Engine)"], ["保存された会話と質問", "Saved conversations and questions"]],
    [["Insights（AI Engine）", "Insights (AI Engine)"], ["API 利用量と推定費用", "API usage and estimated cost"]],
    [["収集データ（本プラグイン）", "Collector (this plugin)"], ["受付件数・回答時間・失敗（本文なし）", "Requests, response time, failures (no text)"]],
  ];
  src.forEach(([t, d], i) => {
    const y = 1.45 + i * 1.75;
    s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x: 0.6, y, w: 3.6, h: 1.35, rectRadius: 0.1, fill: { color: C.background1 }, line: { color: "D5DEE2", width: 0.75 }, objectName: "source " + (i + 1) });
    s.addText([{ text: T(t), options: { bold: true, fontSize: 15, color: C.accent2, breakLine: true } }, { text: T(d), options: { fontSize: 12, color: C.text1 } }],
      { x: 0.8, y: y + 0.12, w: 3.25, h: 1.1, margin: 0, valign: "middle", isTextBox: true, objectName: "source text " + (i + 1) });
    s.addShape(pres.shapes.LINE, { x: 4.25, y: y + 0.675, w: 0.75, h: 0, line: { color: "8FA6AB", width: 1.5, endArrowType: "triangle" }, objectName: "arrow in " + (i + 1) });
  });
  s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x: 5.1, y: 1.45, w: 3.0, h: 4.85, rectRadius: 0.12, fill: { color: C.accent1 }, line: { type: "none" }, objectName: "plugin box" });
  s.addText([{ text: T(["本プラグイン", "This plugin"]), options: { bold: true, fontSize: 20, color: C.background1, breakLine: true } },
             { text: T(["読み取って集計するだけ", "Reads and summarises only"]), options: { fontSize: 13, color: "DCE7F7", breakLine: true } },
             { text: " ", options: { fontSize: 8, breakLine: true } },
             { text: T(["・会話本文は保存しない\n・個人情報は表示前に伏せる\n・閲覧は権限のある人だけ\n・閲覧は監査ログに記録", "• Never stores chat text\n• Masks personal data before display\n• Only permitted users can view\n• Viewing is audit-logged"]), options: { fontSize: 13, color: C.background1 } }],
    { x: 5.35, y: 1.7, w: 2.55, h: 4.3, margin: 0, valign: "middle", isTextBox: true, objectName: "plugin text" });
  const scr = [
    ["MdDashboard", ["管理ダッシュボード", "Dashboard"], ["費用・質問・回答できなかった質問・改善候補", "Cost, questions, unanswered questions, review list"]],
    ["MdInsights", ["利用傾向分析", "Usage trends"], ["誰がいつ使ったか・アカウント別の利用", "Who used it and when, per account"]],
    ["MdSettings", ["システム設定", "Settings"], ["稼働状況・分析の調整・詳細設定", "Status, analysis options, advanced setup"]],
  ];
  for (let i = 0; i < scr.length; i++) {
    const [ic, t, d] = scr[i]; const y = 1.45 + i * 1.75;
    s.addShape(pres.shapes.LINE, { x: 8.15, y: y + 0.675, w: 0.7, h: 0, line: { color: "8FA6AB", width: 1.5, endArrowType: "triangle" }, objectName: "arrow out " + (i + 1) });
    s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x: 8.95, y, w: 3.75, h: 1.35, rectRadius: 0.1, fill: { color: C.background1 }, line: { color: "D5DEE2", width: 0.75 }, objectName: "screen " + (i + 1) });
    s.addShape(pres.shapes.OVAL, { x: 9.1, y: y + 0.37, w: 0.6, h: 0.6, fill: { color: C.accent2 }, line: { type: "none" }, objectName: "screen icon bg " + (i + 1) });
    s.addImage({ data: await icon(ic), x: 9.22, y: y + 0.49, w: 0.36, h: 0.36, objectName: "screen icon " + (i + 1) });
    s.addText([{ text: T(t), options: { bold: true, fontSize: 15, color: C.text1, breakLine: true } }, { text: T(d), options: { fontSize: 12, color: C.text2 } }],
      { x: 9.85, y: y + 0.12, w: 2.7, h: 1.1, margin: 0, valign: "middle", isTextBox: true, objectName: "screen text " + (i + 1) });
  }
  note(s, ["回答に失敗した質問は Discussions に保存されないため、受付・失敗の件数は本プラグインの収集データから出しています。", "Failed questions are not saved by AI Engine, so the received/failed counts come from the plugin's own collector."]);

  // 3 What's new
  s = slide("CONTENT", T(["変更点", "What's new"]));
  head(s, ["前回の資料（v0.9.2）からの変更点", "Changes since the last deck (v0.9.2)"]);
  const news = [
    ["MdTouchApp", ["TOP 3 をクリックで会話表示", "Click a TOP 3 question to see chats"], ["頻出質問・回答できなかった質問から、実際の会話を開けます", "Open the real conversations behind frequent and unanswered questions"]],
    ["MdJoinInner", ["部分一致（似た表現をまとめる）", "Partial match (group similar wording)"], ["「何日ですか？」と「何日」を同じ質問として数えます", "Counts near-identical wordings as one question"]],
    ["MdReportProblem", ["回答できなかった質問 TOP 3", "Unanswered questions TOP 3"], ["回答に「見つかりません」などがあった質問を表示", "Questions whose answer said it could not help"]],
    ["MdRateReview", ["評価の前に内容を確認", "Read before you rate"], ["回答改善候補ランキングにも会話ポップアップ", "The review list now opens the conversation too"]],
    ["MdPeople", ["社員／お客様（ゲスト）", "Staff / customer (guest)"], ["AI Engine と同じ表示。ログイン＝社員、なし＝お客様", "Same labels as AI Engine: signed in = staff, not = guest"]],
    ["MdGroups", ["お客様の利用を大きく表示", "Customer use shown first"], ["ダッシュボードはお客様の会話数を大きく、社員は小さく", "Dashboard card: customer chats large, staff small"]],
    ["MdShowChart", ["質問の推移を1つのグラフに", "One chart for questions"], ["受付・失敗の件数はグラフの下に小さく表示", "Received and failed counts shown in small text below"]],
    ["MdFilterAlt", ["区分フィルターと IP 表示", "Type filter and IP address"], ["アカウント別に社員・お客様で絞り込み。IP は一部表示、クリックで全体", "Filter accounts by staff/guest. IP partly hidden; click to reveal"]],
  ];
  for (let i = 0; i < news.length; i++) {
    const [ic, t, d] = news[i]; const col = i % 2, row = Math.floor(i / 2);
    const x = 0.6 + col * 6.15, y = 1.35 + row * 1.35;
    s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x, y, w: 5.95, h: 1.15, rectRadius: 0.1, fill: { color: C.background1 }, line: { color: "D5DEE2", width: 0.75 }, objectName: "new card " + (i + 1) });
    s.addShape(pres.shapes.OVAL, { x: x + 0.2, y: y + 0.27, w: 0.6, h: 0.6, fill: { color: C.accent1 }, line: { type: "none" }, objectName: "new icon bg " + (i + 1) });
    s.addImage({ data: await icon(ic), x: x + 0.32, y: y + 0.39, w: 0.36, h: 0.36, objectName: "new icon " + (i + 1) });
    s.addText([{ text: T(t), options: { bold: true, fontSize: 14, color: C.text1, breakLine: true } }, { text: T(d), options: { fontSize: 12, color: C.text2 } }],
      { x: x + 0.95, y: y + 0.1, w: 4.85, h: 0.95, margin: 0, valign: "middle", isTextBox: true, objectName: "new text " + (i + 1) });
  }

  // ---------------------------------------------------------------- Section 1: Dashboard
  const S1 = T(["1 管理ダッシュボード", "1 Dashboard"]);
  s = slide("SECTION_DARK", S1);
  s.addText(S1, { placeholder: "title" });
  s.addText(T(["費用・質問の量・よくある質問・回答できなかった質問・改善が必要な回答を1画面で確認します。", "One screen for cost, question volume, frequent and unanswered questions, and answers that need improving."]), { placeholder: "body" });

  s = slide("CONTENT", S1);
  head(s, ["画面上部：期間とデータの選択", "Top bar: choose the period and data"]);
  shot(s, "dash-top.png", 0.7, 1.5, 7.4, 4.6, "Dashboard top bar");
  shot(s, "dash-kpi.png", 0.7, 3.4, 7.4, 3.2, "Key metrics below the top bar");
  items(s, [
    [["▾ 集計期間", "▾ Period (集計期間)"], ["今週（集計中）／先週／月次（先月）／期間指定", "This week (in progress) / last week / last month / custom range"]],
    [["▾ Insights 対象", "▾ Insights scope (Insights 対象)"], ["チャットボット（チャットの費用のみ）／全スコープ（AI Engine の全利用）", "Chatbot (chat cost only) / all scopes (all AI Engine use)"]],
    [["開始日・終了日", "Start / end date"], ["「期間指定」のときに入力", "Used with the custom range"]],
    [["表示・印刷・PDF", "Show · Print / PDF"], ["選んだ条件で再表示／印刷用レイアウトで出力", "Reload with the chosen settings / print-friendly output"]],
    [["取得状況の表示", "Data status line"], ["Discussions・Insights を取得できたか、未取得の期間があるかを表示", "Shows whether Discussions and Insights were read, and any gaps"]],
  ], 8.5, 1.4, 4.2, 5.4);

  s = slide("CONTENT", S1);
  head(s, ["主要指標：11 枚のカード", "Key metrics: 11 cards"]);
  shot(s, "dash-kpi.png", 0.7, 1.35, 11.9, 2.3, "Key metric cards");
  const kpi = [
    [["API推定利用費用", "Estimated API cost"], ["AI Engine が保存した推定額を円換算。請求額とは異なる場合あり", "AI Engine's saved estimate in yen; may differ from the bill"]],
    [["保存質問数", "Saved questions"], ["会話に保存された質問の数", "Questions saved in conversations"]],
    [["会話件数（期間内開始）", "Conversations started"], ["期間内に始まった会話の数", "Conversations that began in the period"]],
    [["お客様（ゲスト）の利用", "Customer (guest) use"], ["ログインなしの会話数（大）、社員の会話数（小）", "Chats without sign-in (large), staff chats (small)"]],
    [["平均回答時間", "Average response time"], ["完了した回答のサーバー処理時間の平均", "Mean server time for completed answers"]],
    [["質問受付件数", "Questions received"], ["完了・失敗・中断の合計", "Completed + failed + interrupted"]],
    [["質問1件あたりの推定費用", "Estimated cost per question"], ["質問と費用を対応づけられる場合のみ表示", "Shown only when cost can be matched to questions"]],
    [["APIトークン数（記録分）", "API tokens (recorded)"], ["入力と出力のトークン数", "Input and output tokens"]],
    [["回答時間中央値", "Median response time"], ["真ん中の値。極端な遅れに左右されにくい", "Middle value; not skewed by a few slow answers"]],
    [["同一質問再送率", "Same-question resend rate"], ["同じ会話で同じ質問が再び送られた割合（不満のサイン）", "Share of questions asked again in the same chat (a dissatisfaction sign)"]],
    [["Pinecone 読み取り量", "Pinecone reads"], ["今月のナレッジ検索で読み取った量（RU）", "Knowledge-search reads this month (RU)"]],
  ];
  [kpi.slice(0, 4), kpi.slice(4, 8), kpi.slice(8)].forEach((col, i) => items(s, col, 0.7 + i * 4.05, 4.0, 3.85, 2.9, 11, "metrics column " + (i + 1)));

  s = slide("CONTENT", S1);
  head(s, ["利用状況分析：質問の推移と TOP 3", "Usage analysis: question trend and TOP 3"]);
  shot(s, "dash-usage.png", 0.7, 1.4, 7.4, 5.3, "Usage analysis section");
  items(s, [
    [["質問の推移", "Question trend (質問の推移)"], ["日別の保存質問数。▸ 集計値を見る で日別の表", "Saved questions per day. ▸ shows the daily table"]],
    [["受付・失敗の行", "Received / failed line"], ["受付 N 件・うち失敗・中断 M 件（会話には保存されない）", "Received N, of which M failed or stopped (not saved in chats)"]],
    [["頻出質問 TOP 3", "Frequent questions TOP 3"], ["クリックで会話を表示。「類似 N 表現」は部分一致でまとめた数", "Click to open chats. \"類似 N\" = wordings merged by partial match"]],
    [["▸ 回答できなかった質問 TOP 3", "▸ Unanswered questions TOP 3"], ["回答に回答不能表現があった質問。赤い数字は件数", "Answers containing a \"cannot answer\" phrase; red badge = count"]],
    [["ログイン状態別の保存質問数", "Saved questions by sign-in"], ["社員／お客様（ゲスト）／判別不能", "Staff / customer (guest) / unknown"]],
    [["▸ 受付質問のトピック分類", "▸ Topic breakdown"], ["頻出トピック TOP 3 と未分類の件数", "Top 3 topics and the unclassified count"]],
  ], 8.6, 1.4, 4.15, 5.4);

  s = slide("CONTENT", S1);
  head(s, ["会話ポップアップ：質問の中身を確認", "Conversation pop-up: see what was asked"]);
  shot(s, "popup-faq.png", 0.7, 1.4, 7.6, 5.3, "Conversation pop-up");
  items(s, [
    [["開き方", "How to open"], ["TOP 3 の質問、改善候補の「会話を見る」、アカウント表の「会話を見る」", "A TOP 3 question, or \"会話を見る\" in the review list or account table"]],
    [["上部の数字", "Summary numbers"], ["質問数・会話数・利用日数・最初と最後の質問", "Questions, chats, active days, first and last question"]],
    [["左：会話一覧", "Left: chat list"], ["日時と質問数。▸ 会話内を検索 で絞り込み", "Time and question count; search box to filter"]],
    [["右：会話の内容", "Right: the chat"], ["対象の質問を枠で強調。回答不能表現があればタグ表示", "The matching question is outlined; a tag marks \"cannot answer\" replies"]],
    [["個人情報と IP", "Personal data and IP"], ["メール・電話などは伏せ字。IP は一部表示、クリックで全体（管理者のみ・記録）", "Emails, phones etc. masked. IP partly hidden; click to reveal (admins only, logged)"]],
    [["閉じる", "Close"], ["× ボタンまたは Esc キー", "× button or the Esc key"]],
  ], 8.75, 1.4, 4.0, 5.4);

  s = slide("CONTENT", S1);
  head(s, ["回答改善候補ランキング：直すべき回答を評価", "Answer review list: rate answers that need work"]);
  shot(s, "dash-rank.png", 0.7, 1.4, 7.6, 3.4, "Answer review ranking");
  items(s, [
    [["並び順", "Order"], ["「改善必要」を優先し、回答不能表現・再送の多い順", "\"Needs improvement\" first, then by unanswered phrases and resends"]],
    [["列の意味", "Columns"], ["質問数／要確認発話／回答不能表現／再送／資料添付（参照付きの回答数 ÷ 回答数）", "Questions / items to check / cannot-answer phrases / resends / sources (answers with references ÷ answers)"]],
    [["会話を見る", "View chat (会話を見る)"], ["評価する前に実際の会話を確認", "Read the real conversation before rating"]],
    [["▾ 確認状況 → 保存", "▾ Status → Save"], ["未確認／改善必要／問題なし／対応済み", "Unchecked / needs improvement / OK / fixed"]],
    [["再表示のルール", "When it comes back"], ["確認済みでも、新しい再送や回答不能表現があれば再び表示", "A checked item returns if new resends or cannot-answer replies appear"]],
  ], 8.75, 1.4, 4.0, 5.4);
  s.addText(T(["右上の「要確認 N 件」は未確認の数、「分析設定を開く」で候補の条件を変更できます。", "\"要確認 N\" (top right) counts unchecked items; \"分析設定を開く\" opens the ranking options."]),
    { x: 0.7, y: 5.1, w: 7.6, h: 0.8, fontSize: 12, color: C.text2, margin: 0, isTextBox: true, objectName: "ranking hint" });

  s = slide("CONTENT", S1);
  head(s, ["費用内訳とナレッジ検索", "Cost breakdown and knowledge search"]);
  shot(s, "dash-cost.png", 0.7, 1.4, 3.6, 5.3, "Cost breakdown");
  shot(s, "dash-knowledge.png", 4.6, 1.4, 3.6, 5.3, "Knowledge search");
  items(s, [
    [["費用内訳", "Cost breakdown (費用内訳)"], ["API リクエスト件数、費用推移（円）、▸ 集計値を見る", "API requests, cost trend in yen, ▸ daily values"]],
    [["▸ Insights モデル別内訳", "▸ Cost by model"], ["モデルごとの件数・トークン・推定 USD", "Calls, tokens and estimated USD per model"]],
    [["▸ 日別金額・記録の範囲と精度", "▸ Daily amounts and accuracy"], ["日別の件数・金額と、推定の精度", "Calls and amount per day, and how exact the estimate is"]],
    [["▸ 参考・ダッシュボード収集データ", "▸ Reference: collector data"], ["本プラグインの計測による別の推定（合算しない）", "A separate estimate from the plugin's own data (not added up)"]],
    [["ナレッジ検索", "Knowledge search (ナレッジ検索)"], ["Pinecone 読み取り量（月の上限に対する割合）と OpenAI 埋め込みトークン", "Pinecone reads (share of monthly limit) and OpenAI embedding tokens"]],
    [["▸ 利用上限・直近の通信結果", "▸ Limits · latest calls"], ["上限の目安と、各サービスの最後の通信（HTTP 200 など）", "Limit guide and each service's last call (HTTP 200 etc.)"]],
    [["▸ 集計方法・取得状況", "▸ How it is counted"], ["回答時間・エラー・再送・利用者区分・為替の定義（ページ最下部）", "Definitions of time, errors, resends, user types, exchange rate (page bottom)"]],
  ], 8.6, 1.4, 4.15, 5.45, 11);

  // ---------------------------------------------------------------- Section 2: Usage trends
  const S2 = T(["2 利用傾向分析", "2 Usage trends"]);
  s = slide("SECTION_DARK", S2);
  s.addText(S2, { placeholder: "title" });
  s.addText(T(["誰が・いつ・どのくらい使ったかを、アカウント単位と時間帯で確認します。", "See who used the chatbot, when, and how much — per account and by time of day."]), { placeholder: "body" });

  s = slide("CONTENT", S2);
  head(s, ["アカウントの利用状況と時間帯", "Account usage and time of day"]);
  shot(s, "tr-kpi.png", 0.7, 1.4, 7.4, 1.3, "Account usage cards");
  shot(s, "tr-heat.png", 0.7, 3.05, 7.4, 3.7, "Day and hour heatmap");
  items(s, [
    [["利用登録アカウント数", "Signed-in accounts"], ["ログインして使ったアカウントの数（前期間との比較つき）", "Accounts that used it signed in (vs. previous period)"]],
    [["両期間で利用したアカウント", "Returning accounts"], ["今期間と前期間の両方で使ったアカウント", "Accounts active in both this and the previous period"]],
    [["会話あたりの平均質問数／1問のみの会話割合", "Questions per chat / one-question chats"], ["1回で終わる会話が多いか、やり取りが続くか", "Whether chats end after one question or continue"]],
    [["曜日・時間帯別の利用傾向", "Day × hour heatmap"], ["濃いほど質問が多い。ポインターか矢印キーで数値を表示", "Darker = more questions. Hover or use arrow keys for values"]],
    [["▸ 曜日別の合計を見る", "▸ Totals by weekday"], ["曜日ごとの合計の表", "A table of totals per weekday"]],
  ], 8.6, 1.4, 4.15, 5.4);

  s = slide("CONTENT", S2);
  head(s, ["アカウント別利用詳細と質問数の分布", "Per-account detail and questions per chat"]);
  shot(s, "tr-table.png", 0.7, 1.4, 7.6, 2.6, "Per-account table");
  shot(s, "tr-dist.png", 0.7, 4.35, 3.4, 2.4, "Questions per chat");
  s.addText(T(["会話ごとの質問数分布：1問／2〜3問／4〜5問／6問以上の会話数と割合。質問数は回答の品質や満足度を示すものではありません。",
               "Questions per chat: number and share of chats with 1, 2–3, 4–5 and 6+ questions. Question count does not measure answer quality or satisfaction."]),
    { x: 4.45, y: 4.35, w: 3.85, h: 2.3, fontSize: 12, color: C.text1, margin: 0, valign: "top", isTextBox: true, objectName: "distribution note" });
  items(s, [
    [["ユーザー名", "User name"], ["名前で検索", "Search by name"]],
    [["▾ 区分（新）", "▾ Type (区分, new)"], ["すべて／社員／お客様（ゲスト）／判別不能", "All / staff / customer (guest) / unknown"]],
    [["▾ 並べ替え", "▾ Sort"], ["質問・会話・利用日数・会話あたり質問数の多い順、最後の質問が新しい順、最初の質問が早い順", "Most questions, chats, active days or questions per chat; latest or earliest question"]],
    [["▾ ボット", "▾ Bot"], ["ボットが複数あるとき：すべて／各ボット", "When there are several bots: all / each bot"]],
    [["会話を見る", "View chat"], ["そのアカウントの会話をポップアップで表示", "Open that account's chats in the pop-up"]],
    [["ゲスト（合算）", "Guests (combined)"], ["ゲストは1行にまとめて表示（人数ではない）", "Guests share one row (not a head count)"]],
  ], 8.75, 1.4, 4.0, 5.4);

  // ---------------------------------------------------------------- Section 3: Settings
  const S3 = T(["3 システム設定", "3 Settings"]);
  s = slide("SECTION_DARK", S3);
  s.addText(S3, { placeholder: "title" });
  s.addText(T(["初回設定後は通常変更不要です。稼働状況の確認と、分析の調整に使います。", "Usually set once. Use it to check that everything runs and to tune the analysis."]), { placeholder: "body" });

  s = slide("CONTENT", S3);
  head(s, ["稼働状況：正しく動いているか", "Status: is everything working?"]);
  shot(s, "cf-status.png", 0.7, 1.4, 7.6, 3.2, "System status");
  items(s, [
    [["AI Engine", "AI Engine"], ["有効か、チャットの接続先", "Enabled, and where chats are sent"]],
    [["利用情報の収集", "Usage collection"], ["収集中か（本文は保存しない）。「収集を停止」で止める", "Running or not (no text stored). \"収集を停止\" stops it"]],
    [["Discussions／API 費用の集計元", "Discussions / cost source"], ["会話の読み取り状態と、費用の取得元（Insights）", "Whether chats are read, and where cost comes from (Insights)"]],
    [["円換算", "Yen conversion"], ["使用中の為替レートと日付（ECB）", "Exchange rate in use and its date (ECB)"]],
    [["最後のチャット記録／Pinecone／OpenAI", "Last chat / Pinecone / OpenAI"], ["最後の記録時刻と、前回の通信の結果", "Last record time and the result of the last call"]],
  ], 8.75, 1.4, 4.0, 5.4);
  s.addText(T(["上部の注意：共有アカウントでは、同じアカウントの利用者同士で会話が見える場合があります（AI Engine の設定）。",
               "Note at the top: with shared accounts, users of the same account may see each other's chats (an AI Engine setting)."]),
    { x: 0.7, y: 4.95, w: 7.6, h: 0.9, fontSize: 12, color: C.text2, margin: 0, isTextBox: true, objectName: "status note" });

  s = slide("CONTENT", S3);
  head(s, ["分析設定：数え方を調整", "Analysis options: tune how things are counted"]);
  shot(s, "cf-analysis.png", 0.7, 1.4, 7.6, 3.7, "Analysis settings");
  items(s, [
    [["頻出質問", "Frequent questions"], ["表示件数（1〜20）、最低出現回数（2〜100）", "How many to show (1–20), minimum repeats (2–100)"]],
    [["▾ 一致方法", "▾ Match method"], ["部分一致（似た表現をまとめる）／完全一致。回答不能表現の判定にも使う", "Partial (group similar wording) / exact. Also used to detect cannot-answer phrases"]],
    [["改善候補ランキング", "Answer review list"], ["表示件数（1〜100）と3つのチェック：再送を含める・回答不能表現で候補に加える・同数時に過去の評価を使う", "How many (1–100) and three options: include resends, add cannot-answer replies, use past ratings for ties"]],
    [["▸ 回答不能表現を編集", "▸ Edit cannot-answer phrases"], ["1行に1つ、最大40行", "One per line, up to 40 lines"]],
    [["分析設定を保存", "Save analysis settings"], ["保存すると選択期間の過去の会話にも反映", "Applies to past chats in the selected period too"]],
  ], 8.75, 1.4, 4.0, 5.4);

  s = slide("CONTENT", S3);
  head(s, ["▸ 詳細設定（初回導入時・運用変更時のみ）", "▸ Advanced settings (first setup or changes only)"]);
  const adv = [
    ["MdLink", ["データ連携・収集許可", "Data access"], ["Insights と Discussions の読み取りを個別に許可。両方外すと読み取り停止", "Allow reading Insights and Discussions separately; untick both to stop"]],
    ["MdCurrencyYen", ["費用・為替", "Cost and exchange rate"], ["単価は AI Engine から毎日取得。▾ 為替の取得元：取得しない／ECB 参考為替レート", "Prices synced daily from AI Engine. ▾ Rate source: none / ECB reference rate"]],
    ["MdStorage", ["Pinecone 利用上限", "Pinecone limits"], ["月間読み取り上限・警告の割合・▾ プラン表示（Starter／カスタム）", "Monthly read limit, warning %, ▾ plan (Starter / custom)"]],
    ["MdLan", ["利用元の判定", "Network ranges"], ["社内・VPN・プロキシの IP 範囲（任意）。収集データの社内／社外の判定用", "Office, VPN and proxy IP ranges (optional), for the collector's in/out-of-office split"]],
    ["MdSecurity", ["セキュリティ・システム診断", "Security check"], ["緊急停止の状態（wp-config.php で管理）と導入前チェックの一覧", "Kill-switch state (set in wp-config.php) and the pre-launch checklist"]],
    ["MdDeleteForever", ["元に戻せない操作", "Irreversible actions"], ["記録 ID を指定してデータを消去。実行前に必ず確認", "Erase data by record ID. Always double-check first"]],
  ];
  for (let i = 0; i < adv.length; i++) {
    const [ic, t, d] = adv[i]; const col = i % 3, row = Math.floor(i / 3);
    const x = 0.6 + col * 4.1, y = 1.45 + row * 2.6;
    const danger = ic === "MdDeleteForever";
    s.addShape(pres.shapes.ROUNDED_RECTANGLE, { x, y, w: 3.9, h: 2.35, rectRadius: 0.1, fill: { color: C.background1 }, line: { color: danger ? "E7B6B1" : "D5DEE2", width: 0.75 }, objectName: "advanced card " + (i + 1) });
    s.addShape(pres.shapes.OVAL, { x: x + 0.25, y: y + 0.25, w: 0.65, h: 0.65, fill: { color: danger ? C.accent3 : C.accent2 }, line: { type: "none" }, objectName: "advanced icon bg " + (i + 1) });
    s.addImage({ data: await icon(ic), x: x + 0.385, y: y + 0.385, w: 0.38, h: 0.38, objectName: "advanced icon " + (i + 1) });
    s.addText(T(t), { x: x + 1.05, y: y + 0.25, w: 2.7, h: 0.65, fontSize: 15, bold: true, color: C.text1, margin: 0, valign: "middle", isTextBox: true, objectName: "advanced title " + (i + 1) });
    s.addText(T(d), { x: x + 0.25, y: y + 1.05, w: 3.45, h: 1.15, fontSize: 12, color: C.text1, margin: 0, valign: "top", isTextBox: true, objectName: "advanced text " + (i + 1) });
  }

  // ---------------------------------------------------------------- Safety
  const S4 = T(["4 安全とまとめ", "4 Safety and summary"]);
  s = slide("CONTENT", S4);
  head(s, ["安全と個人情報の守り方", "How data and privacy are protected"]);
  const safe = [
    ["MdNoteAlt", ["本文を保存しない", "No chat text stored"], ["本プラグインは会話本文を保存せず、AI Engine のデータを読むだけ", "The plugin stores no chat text; it only reads AI Engine's data"]],
    ["MdVisibilityOff", ["個人情報を伏せる", "Personal data masked"], ["メール・電話・カード番号・パスワード・鍵は、ブラウザに送る前に伏せ字", "Emails, phones, card numbers, passwords and keys are masked on the server"]],
    ["MdAdminPanelSettings", ["権限で制限", "Permission checks"], ["会話を見られるのは許可された人だけ。全操作で nonce を確認", "Only permitted users can view chats; every action checks a nonce"]],
    ["MdRouter", ["IP は一部表示", "IP partly hidden"], ["全体の表示は管理者がクリックしたときだけ", "Full IP only when an admin clicks"]],
    ["MdHistory", ["監査ログ", "Audit log"], ["会話の閲覧や IP の表示を記録。記録できなければ表示しない", "Chat views and IP reveals are logged; no log, no view"]],
    ["MdPowerSettingsNew", ["緊急停止", "Kill switch"], ["wp-config.php の設定1つで収集と読み取りを停止", "One wp-config.php setting stops collecting and reading"]],
  ];
  for (let i = 0; i < safe.length; i++) {
    const [ic, t, d] = safe[i]; const col = i % 3, row = Math.floor(i / 3);
    const x = 0.6 + col * 4.1, y = 1.4 + row * 2.2;
    s.addShape(pres.shapes.OVAL, { x, y: y + 0.05, w: 0.7, h: 0.7, fill: { color: C.accent1 }, line: { type: "none" }, objectName: "safety icon bg " + (i + 1) });
    s.addImage({ data: await icon(ic), x: x + 0.15, y: y + 0.2, w: 0.4, h: 0.4, objectName: "safety icon " + (i + 1) });
    s.addText([{ text: T(t), options: { bold: true, fontSize: 15, color: C.text1, breakLine: true } }, { text: T(d), options: { fontSize: 12, color: C.text1 } }],
      { x: x + 0.9, y, w: 2.95, h: 1.9, margin: 0, valign: "top", isTextBox: true, objectName: "safety text " + (i + 1) });
  }
  s.addText([{ text: T(["使用技術・脆弱性・ソースコードの詳細：", "Technology, vulnerabilities and source code: "]), options: { color: C.text2 } },
             { text: "sabstha.github.io/ai-support-dashboard/tech.html", options: { color: C.accent1, hyperlink: { url: "https://sabstha.github.io/ai-support-dashboard/tech.html" } } }],
    { x: 0.6, y: 6.15, w: 12.1, h: 0.4, fontSize: 13, margin: 0, isTextBox: true, objectName: "tech doc link" });

  // Closing
  s = slide("TITLE_DARK", S4);
  s.addText(T(["まとめと次のステップ", "Summary and next steps"]), { placeholder: "title" });
  s.addText(T([
    "・ラボで検証済み。会社環境への導入は承認後に行います\n・導入前に AI Engine を 4.0.4 以降、PHP を 8.3 以降に更新\n・ダウンロード：github.com/SabStha/ai-support-dashboard/releases/latest\n・この資料はすべて編集できます。新しい機能はスライドを複製して追加してください",
    "• Tested in the lab. Company rollout only after approval\n• Before rollout: update AI Engine to 4.0.4+ and PHP to 8.3+\n• Download: github.com/SabStha/ai-support-dashboard/releases/latest\n• This deck is fully editable: duplicate a slide to add new features"]), { placeholder: "body" });

  const file = path.join(OUT, `AI-Support-Dashboard-guide-${L}.pptx`);
  await pres.writeFile({ fileName: file });
  await applyTheme(file, THEME);
  console.log("wrote", file);
}

(async () => { await build("ja"); await build("en"); })().catch((e) => { console.error(e); process.exit(1); });
