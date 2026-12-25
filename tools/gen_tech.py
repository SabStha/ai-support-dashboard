"""Build tech.html (bilingual JA/EN) from docs-src/tech-content.json and the plugin source.

All text lives in docs-src/tech-content.json and styles in docs-src/tech.css, so the doc can be edited
without touching this script. Code excerpts are read from the plugin at build time and linked to GitHub
at a fixed commit, so links never drift. Also writes docs-src/tech-build.json for make_tech_docx.js.

Usage:  python tools/gen_tech.py <commit-sha>
"""
import html
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "docs-src"
PLUGIN = ROOT / "plugin" / "ai-support-dashboard"
REPO = "https://github.com/SabStha/ai-support-dashboard"
SHA = sys.argv[1] if len(sys.argv) > 1 else "main"
DATA = json.loads((SRC / "tech-content.json").read_text(encoding="utf-8"))
CSS = (SRC / "tech.css").read_text(encoding="utf-8")
VERSION = re.search(r"Version:\s*([\d.]+)", (PLUGIN / "ai-support-dashboard.php").read_text(encoding="utf-8")).group(1)
CHECKED = DATA["checked"]
E = html.escape


def tr(v, lang):
    """Pick the language from {ja, en}, or return a plain value; fill {version} / {checked}."""
    if isinstance(v, dict) and "ja" in v:
        v = v[lang]
    if isinstance(v, str):
        v = v.replace("{version}", VERSION).replace("{checked}", CHECKED)
    return v


def rich(text):
    """Escape text but keep the two allowed tags, <b> and <code>."""
    out = E(text)
    for t in ("b", "code"):
        out = out.replace(f"&lt;{t}&gt;", f"<{t}>").replace(f"&lt;/{t}&gt;", f"</{t}>")
    return out


def excerpt(rel, pattern, max_lines=34):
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
    pad = min((len(l) - len(l.lstrip()) for l in body if l.strip()), default=0)
    return start + 1, end + 1, "\n".join(l[pad:] for l in body), cut


def src_link(rel, a, b):
    return f"{REPO}/blob/{SHA}/plugin/ai-support-dashboard/{rel}#L{a}-L{b}"


# Resolve every code excerpt once.
for f in DATA["features"]:
    for c in f["code"]:
        a, b, code, cut = excerpt(c["file"], c["pattern"], c.get("max", 34))
        c.update(a=a, b=b, text=code, cut=cut, url=src_link(c["file"], a, b))


def page_for(lang):
    u = lambda k: tr(DATA["ui"][k], lang)
    st = {k: tr(v, lang) for k, v in DATA["status"].items()}
    P = lang + "-"
    comps = DATA["components"]
    counts = {k: sum(1 for c in comps if c["st"] == k) for k in st}

    def comp(c):
        name = tr(c["name"], lang)
        vul = ""
        if c["vulns"]:
            th = "".join(f"<th>{E(x)}</th>" for x in u("th_vuln"))
            rows = "".join(f'<tr><th scope="row">{E(tr(v["id"], lang))}</th><td>{rich(tr(v["what"], lang))}</td><td>{rich(tr(v["fix"], lang))}</td></tr>' for v in c["vulns"])
            vul = (f'<h4>{E(u("h_vuln"))}</h4><div class="tbl" tabindex="0" role="region" aria-label="{E(name)}">'
                   f"<table><thead><tr>{th}</tr></thead><tbody>{rows}</tbody></table></div>")
        links = "".join(f'<li><a href="{l["u"]}">{E(tr(l["t"], lang))}</a></li>' for l in c["links"])
        return f'''
<details class="item" id="{P}c-{c["id"]}" data-st="{c["st"]}">
  <summary>
    <span class="nm"><b>{E(name)}</b><small>{E(tr(c["role"], lang))}</small></span>
    <span class="vr"><span class="vl">{E(u("lab"))}</span> {E(tr(c["lab"], lang))}<br><span class="vl">{E(u("latest"))}</span> {E(tr(c["latest"], lang))}</span>
    <span class="badge b-{c["st"]}">{E(st[c["st"]])}</span>
  </summary>
  <div class="more">
    <h4>{E(u("h_tech"))}</h4><p>{rich(tr(c["tech"], lang))}</p>
    <h4>{E(u("h_use"))}</h4><p>{rich(tr(c["use"], lang))}</p>
    {vul}
    <h4>{E(u("h_update"))}</h4><p>{rich(tr(c["update"], lang))}</p>
    {f'<ul class="lk">{links}</ul>' if links else ''}
  </div>
</details>'''

    def feat(f):
        blocks = ""
        for c in f["code"]:
            code = c["text"] + ("\n" + u("code_more") if c["cut"] else "")
            link = u("code_link").format(file=c["file"], a=c["a"], b=c["b"])
            blocks += (f'<figure class="code"><figcaption><span>{E(tr(c["caption"], lang))}</span>'
                       f'<a href="{c["url"]}">{E(link)}</a></figcaption><pre><code>{E(code)}</code></pre></figure>')
        return f'''
<details class="item feat" id="{P}f-{f["id"]}">
  <summary><span class="nm"><b>{E(tr(f["name"], lang))}</b><small>{E(tr(f["short"], lang))}</small></span><span class="open-hint">{E(u("open_hint"))}</span></summary>
  <div class="more"><h4>{E(u("h_tech"))}</h4><p>{rich(tr(f["tech"], lang))}</p>{blocks}</div>
</details>'''

    tiles = "".join(f'<a class="tile t-{c["st"]}" href="#{P}c-{c["id"]}"><span>{E(tr(c["name"], lang).split("（")[0].split(" (")[0])}</span><b>{E(st[c["st"]])}</b></a>' for c in comps)
    nav_ids = ["overview", "stack", "safety", "upkeep", "glossary"]
    nav = "".join(f'<a href="#{P}{i}">{E(t)}</a>' for i, t in zip(nav_ids, u("nav")))
    flow = "".join(f'<div class="row"><b>{E(tr(r["k"], lang))}</b><span>{rich(tr(r["v"], lang))}</span></div>' for r in DATA["flow"])
    upkeep = "".join(f"<li>{rich(tr(x, lang))}</li>" for x in DATA["upkeep"])
    sources = "".join(f'<li><a href="{s["u"]}">{E(s["t"])}</a></li>' for s in DATA["sources"])
    gloss = "".join(f"<div><dt>{E(tr(g['t'], lang))}</dt><dd>{E(tr(g['d'], lang))}</dd></div>" for g in DATA["glossary"])
    other = "en" if lang == "ja" else "ja"
    summary = rich(u("summary").format(up=counts["up"], low=counts["low"], ok=counts["ok"]))
    return f'''
<div data-lang="{lang}" lang="{lang}">
<header class="hero"><div class="wrap">
  <button type="button" class="lang" data-switch="{other}">{E(u("lang_switch"))}</button>
  <p class="kicker">{E(u("kicker"))}</p>
  <h1>{E(u("h1"))}</h1>
  <p class="lead">{E(u("lead"))}</p>
  <div class="strip">{tiles}</div>
  <p class="summary-line">{summary}</p>
</div></header>
<div class="bar"><div class="wrap">
  <nav aria-label="{E(u("h1"))}">{nav}</nav>
  <div class="tools"><button type="button" data-all="1">{E(u("open_all"))}</button><button type="button" data-all="0">{E(u("close_all"))}</button><button type="button" class="lang" data-switch="{other}">{E(u("lang_switch"))}</button></div>
</div></div>
<main class="wrap">
  <section id="{P}overview"><h2>{E(u("s_overview"))}</h2><p class="intro">{E(u("s_overview_intro"))}</p><div class="flow">{flow}</div></section>
  <section id="{P}stack"><h2>{E(u("s_stack"))}</h2><p class="intro">{E(u("s_stack_intro"))}</p>{"".join(comp(c) for c in comps)}</section>
  <section id="{P}safety"><h2>{E(u("s_safety"))}</h2><p class="intro">{E(u("s_safety_intro"))}</p>{"".join(feat(f) for f in DATA["features"])}</section>
  <section id="{P}upkeep"><h2>{E(u("s_upkeep"))}</h2><p class="intro">{E(u("s_upkeep_intro"))}</p><ol class="steps">{upkeep}</ol><ul class="src">{sources}</ul></section>
  <section id="{P}glossary"><h2>{E(u("s_glossary"))}</h2><p class="intro">{E(u("s_glossary_intro"))}</p><dl class="gl">{gloss}</dl></section>
  <footer>{rich(u("footer").format(sha=SHA[:7]))}</footer>
</main>
</div>'''


page = f'''<!DOCTYPE html>
<html lang="ja" data-show="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{E(tr(DATA["ui"]["title"], "ja"))} / {E(tr(DATA["ui"]["title"], "en"))}</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=BIZ+UDPGothic:wght@400;700&display=swap" rel="stylesheet">
<script>(function(){{var q=new URLSearchParams(location.search).get('lang'),s=null;try{{s=localStorage.getItem('aisd-tech-lang')}}catch(e){{}}
var l=(q==='en'||q==='ja')?q:(s==='en'||s==='ja')?s:'ja';document.documentElement.setAttribute('data-show',l);document.documentElement.lang=l;}}());</script>
<style>
{CSS}
</style>
</head>
<body>
{page_for("ja")}
{page_for("en")}
<script>
(function () {{
  var root = document.documentElement;
  function setLang(l) {{
    root.setAttribute('data-show', l); root.lang = l;
    try {{ localStorage.setItem('aisd-tech-lang', l); }} catch (e) {{}}
    var url = new URL(location.href); url.searchParams.set('lang', l); history.replaceState(null, '', url);
  }}
  document.querySelectorAll('[data-switch]').forEach(function (b) {{ b.addEventListener('click', function () {{ setLang(b.getAttribute('data-switch')); }}); }});
  function visible() {{ return document.querySelectorAll('[data-lang="' + root.getAttribute('data-show') + '"] details.item'); }}
  document.querySelectorAll('[data-all]').forEach(function (b) {{
    b.addEventListener('click', function () {{ var o = b.getAttribute('data-all') === '1'; visible().forEach(function (d) {{ d.open = o; }}); }});
  }});
  window.addEventListener('beforeprint', function () {{ visible().forEach(function (d) {{ d.open = true; }}); }});
  function openHash() {{
    var d = location.hash && document.getElementById(location.hash.slice(1));
    if (d && d.tagName === 'DETAILS') {{ var l = d.closest('[data-lang]').getAttribute('data-lang'); if (l !== root.getAttribute('data-show')) setLang(l); d.open = true; }}
  }}
  window.addEventListener('hashchange', openHash); openHash();
}}());
</script>
</body>
</html>
'''
(ROOT / "tech.html").write_text(page, encoding="utf-8", newline="\n")
(PLUGIN / "docs" / "tech-stack-security.html").write_text(page, encoding="utf-8", newline="\n")
build = {"version": VERSION, "checked": CHECKED, "sha": SHA, "repo": REPO, "data": DATA}
(SRC / "tech-build.json").write_text(json.dumps(build, ensure_ascii=False, indent=1), encoding="utf-8", newline="\n")
print("wrote tech.html", len(page), "bytes; components", len(DATA["components"]), "features", len(DATA["features"]))
