// Builds editable Word versions of the tech doc (Japanese and English) from docs-src/tech-build.json.
//   python tools/gen_tech.py <commit>   (writes tech-build.json)
//   node tools/make_tech_docx.js        -> docs/AI-Support-Dashboard-tech-ja.docx and -en.docx
// The .docx files are normal Word documents: edit them directly, or edit docs-src/tech-content.json and rebuild.
const fs = require("fs");
const path = require("path");
const {
  Document, Packer, Paragraph, TextRun, HeadingLevel, Table, TableRow, TableCell, WidthType, ShadingType,
  BorderStyle, ExternalHyperlink, LevelFormat, AlignmentType, Footer, PageNumber,
} = require("docx");

const ROOT = path.resolve(__dirname, "..");
const B = JSON.parse(fs.readFileSync(path.join(ROOT, "docs-src", "tech-build.json"), "utf8"));
const D = B.data;
const OUT = path.join(ROOT, "docs");
fs.mkdirSync(OUT, { recursive: true });

const COLORS = { ok: ["1C6B43", "E1F2E7"], up: ["A8251C", "FDE9E6"], low: ["835600", "FDF0CF"], info: ["3D5560", "E6EEF0"] };
const PAGE_W = 11906, MARGIN = 1134, CONTENT_W = PAGE_W - MARGIN * 2; // A4, 2 cm margins

function build(lang) {
  const FONT = lang === "ja" ? "BIZ UDPGothic" : "Calibri";
  const MONO = "Consolas";
  const tr = (v) => {
    if (v && typeof v === "object" && !Array.isArray(v) && "ja" in v) v = v[lang];
    if (typeof v === "string") v = v.replace(/\{version\}/g, B.version).replace(/\{checked\}/g, B.checked);
    return v;
  };
  const u = (k) => tr(D.ui[k]);
  // <b> and <code> inside text become bold / monospace runs.
  const runs = (text, base = {}) => {
    const out = []; let bold = false, code = false;
    for (const part of String(text).split(/(<\/?(?:b|code)>)/)) {
      if (part === "<b>") bold = true; else if (part === "</b>") bold = false;
      else if (part === "<code>") code = true; else if (part === "</code>") code = false;
      else if (part) out.push(new TextRun({ text: part, bold: bold || base.bold, font: code ? MONO : undefined, size: code ? 19 : base.size, color: base.color }));
    }
    return out;
  };
  const p = (text, opts = {}) => new Paragraph({ children: runs(text, opts), spacing: { after: 100 }, ...opts.para });
  const h = (text, level) => new Paragraph({ heading: level, children: [new TextRun(text)] });
  const label = (text) => new Paragraph({ children: [new TextRun({ text, bold: true, color: "0D6670" })], spacing: { before: 140, after: 40 }, keepNext: true });
  const link = (text, url) => new ExternalHyperlink({ link: url, children: [new TextRun({ text, style: "Hyperlink" })] });
  const border = { style: BorderStyle.SINGLE, size: 4, color: "D3DFDD" };
  const borders = { top: border, bottom: border, left: border, right: border };
  const cell = (children, w, fill) => new TableCell({
    children: Array.isArray(children) ? children : [p(children)], width: { size: w, type: WidthType.DXA }, borders,
    shading: fill ? { type: ShadingType.CLEAR, color: "FFFFFF", fill } : undefined, margins: { top: 60, bottom: 60, left: 100, right: 100 },
  });
  const table = (cols, rows, headFill = "F0F4F3") => new Table({
    width: { size: CONTENT_W, type: WidthType.DXA }, columnWidths: cols,
    rows: rows.map((r, i) => new TableRow({ tableHeader: i === 0, children: r.map((c, j) => cell(typeof c === "string" ? [p(c, i === 0 ? { bold: true } : {})] : c, cols[j], i === 0 ? headFill : (c && c.bg))) })),
  });
  const status = (st) => new Paragraph({ children: [new TextRun({ text: tr(D.status[st]), bold: true, color: COLORS[st][0] })] });

  const kids = [];
  kids.push(new Paragraph({ heading: HeadingLevel.TITLE, children: [new TextRun(u("h1"))] }));
  kids.push(p(u("kicker"), { color: "4B6067" }));
  kids.push(p(u("lead_doc")));
  const counts = { up: 0, low: 0, ok: 0 }; D.components.forEach((c) => { if (c.st in counts) counts[c.st]++; });
  kids.push(p(u("summary").replace("{up}", counts.up).replace("{low}", counts.low).replace("{ok}", counts.ok)));

  // Summary table: status first, then details below.
  const sw = [2600, 2900, 1500, 1800, CONTENT_W - 2600 - 2900 - 1500 - 1800];
  const head = lang === "ja" ? ["名前", "役割", "ラボ", "最新", "状態"] : ["Name", "Role", "Lab", "Latest", "Status"];
  const srows = [head].concat(D.components.map((c) => {
    const st = [status(c.st)]; st.bg = COLORS[c.st][1];
    return [[p(tr(c.name), { bold: true })], [p(tr(c.role))], [p(tr(c.lab))], [p(tr(c.latest))], st];
  }));
  kids.push(table(sw, srows));

  kids.push(h(u("s_overview"), HeadingLevel.HEADING_1));
  kids.push(p(u("s_overview_intro"), { color: "4B6067" }));
  D.flow.forEach((r) => kids.push(new Paragraph({ children: [new TextRun({ text: tr(r.k) + (lang === "ja" ? "：" : ": "), bold: true, color: "0D6670" }), ...runs(tr(r.v))], spacing: { after: 80 } })));

  kids.push(h(u("s_stack"), HeadingLevel.HEADING_1));
  kids.push(p(u("s_stack_intro"), { color: "4B6067" }));
  for (const c of D.components) {
    kids.push(h(`${tr(c.name)} — ${tr(D.status[c.st])}`, HeadingLevel.HEADING_2));
    kids.push(p(`${u("lab")} ${tr(c.lab)}  ·  ${u("latest")} ${tr(c.latest)}  ·  ${tr(c.role)}`, { color: "4B6067" }));
    kids.push(label(u("h_tech"))); kids.push(p(tr(c.tech)));
    kids.push(label(u("h_use"))); kids.push(p(tr(c.use)));
    if (c.vulns.length) {
      kids.push(label(u("h_vuln")));
      const vw = [2500, 4700, CONTENT_W - 7200];
      kids.push(table(vw, [u("th_vuln")].concat(c.vulns.map((v) => [[p(tr(v.id), { bold: true })], [p(tr(v.what))], [p(tr(v.fix))]]))));
    }
    kids.push(label(u("h_update"))); kids.push(p(tr(c.update)));
    c.links.forEach((l) => kids.push(new Paragraph({ numbering: { reference: "bullets", level: 0 }, children: [link(tr(l.t), l.u)] })));
  }

  kids.push(h(u("s_safety"), HeadingLevel.HEADING_1));
  kids.push(p(u("s_safety_intro"), { color: "4B6067" }));
  for (const f of D.features) {
    kids.push(h(tr(f.name), HeadingLevel.HEADING_2));
    kids.push(p(tr(f.short), { bold: true }));
    kids.push(label(u("h_tech"))); kids.push(p(tr(f.tech)));
    for (const c of f.code) {
      kids.push(new Paragraph({ keepNext: true, spacing: { before: 120, after: 40 }, children: [
        new TextRun({ text: tr(c.caption) + "  ", bold: true }), link(u("code_link").replace("{file}", c.file).replace("{a}", c.a).replace("{b}", c.b), c.url)] }));
      const lines = (c.text + (c.cut ? "\n" + u("code_more") : "")).split("\n");
      lines.forEach((ln, i) => kids.push(new Paragraph({
        children: [new TextRun({ text: ln || " ", font: MONO, size: 16, color: "10232A" })],
        shading: { type: ShadingType.CLEAR, color: "FFFFFF", fill: "EEF3F2" }, spacing: { after: 0, line: 240 },
        keepLines: true, keepNext: i < lines.length - 1 && lines.length < 30,
        border: i === 0 ? { top: { style: BorderStyle.SINGLE, size: 4, color: "C5D5D4", space: 2 } } : (i === lines.length - 1 ? { bottom: { style: BorderStyle.SINGLE, size: 4, color: "C5D5D4", space: 2 } } : undefined),
      })));
    }
  }

  kids.push(h(u("s_upkeep"), HeadingLevel.HEADING_1));
  kids.push(p(u("s_upkeep_intro"), { color: "4B6067" }));
  D.upkeep.forEach((x) => kids.push(new Paragraph({ numbering: { reference: "steps", level: 0 }, children: runs(tr(x)) })));
  D.sources.forEach((s) => kids.push(new Paragraph({ numbering: { reference: "bullets", level: 0 }, children: [link(s.t, s.u)] })));

  kids.push(h(u("s_glossary"), HeadingLevel.HEADING_1));
  kids.push(table([2600, CONTENT_W - 2600], [[lang === "ja" ? "用語" : "Term", lang === "ja" ? "意味" : "Meaning"]].concat(D.glossary.map((g) => [[p(tr(g.t), { bold: true })], [p(tr(g.d))]]))));
  kids.push(new Paragraph({ spacing: { before: 300 }, children: runs(u("footer").replace("{sha}", B.sha.slice(0, 7)), { color: "4B6067", size: 18 }) }));

  const heading = (size, before, after) => ({ run: { font: FONT, size, bold: true, color: "10232A" }, paragraph: { spacing: { before, after }, keepNext: true } });
  const doc = new Document({
    creator: "Sabin Shrestha", title: u("title"),
    styles: {
      default: { document: { run: { font: { ascii: FONT, hAnsi: FONT, eastAsia: lang === "ja" ? FONT : "Yu Gothic", cs: FONT }, size: 21 } } },
      paragraphStyles: [
        { id: "Title", name: "Title", basedOn: "Normal", next: "Normal", run: { font: FONT, size: 44, bold: true, color: "10232A" }, paragraph: { spacing: { before: 0, after: 120 }, keepNext: true } },
        { id: "Heading1", name: "Heading 1", basedOn: "Normal", next: "Normal", quickFormat: true, ...heading(32, 360, 120), paragraph: { spacing: { before: 360, after: 120 }, keepNext: true, outlineLevel: 0 } },
        { id: "Heading2", name: "Heading 2", basedOn: "Normal", next: "Normal", quickFormat: true, ...heading(26, 260, 80), paragraph: { spacing: { before: 260, after: 80 }, keepNext: true, outlineLevel: 1 } },
      ],
    },
    numbering: { config: [
      { reference: "bullets", levels: [{ level: 0, format: LevelFormat.BULLET, text: "•", alignment: AlignmentType.LEFT, style: { paragraph: { indent: { left: 540, hanging: 270 } } } }] },
      { reference: "steps", levels: [{ level: 0, format: LevelFormat.DECIMAL, text: "%1.", alignment: AlignmentType.LEFT, style: { paragraph: { indent: { left: 540, hanging: 360 } } } }] },
    ] },
    sections: [{
      properties: { page: { size: { width: PAGE_W, height: 16838 }, margin: { top: MARGIN, bottom: MARGIN, left: MARGIN, right: MARGIN } } },
      footers: { default: new Footer({ children: [new Paragraph({ alignment: AlignmentType.RIGHT, children: [
        new TextRun({ text: `AI Support Dashboard v${B.version} · `, size: 16, color: "6B7C85" }), new TextRun({ children: [PageNumber.CURRENT], size: 16, color: "6B7C85" })] })] }) },
      children: kids,
    }],
  });
  return Packer.toBuffer(doc).then((buf) => {
    const file = path.join(OUT, `AI-Support-Dashboard-tech-${lang}.docx`);
    fs.writeFileSync(file, buf);
    fs.writeFileSync(path.join(ROOT, "plugin", "ai-support-dashboard", "docs", path.basename(file)), buf); // also shipped in the plugin zip
    console.log("wrote", file);
  });
}

(async () => { await build("ja"); await build("en"); })().catch((e) => { console.error(e); process.exit(1); });
