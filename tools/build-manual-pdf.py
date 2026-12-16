"""Builds the manual (docs/manual) as one PDF: dist/manual/WebGenEngine-manual-<version>.pdf.

The version is the one the manual is for (README.md's 「対象の版」). The chapters go in the order
README → 01… → 20…, each from a new page, with a cover, the outline (bookmarks) from the headings, and
the page numbers. The links between the chapters and within one go to their place in the PDF; a link
to another file of the repository goes to it on GitHub. The pictures are put in the PDF itself, so
that nothing of the machine it was built on (a path) is in it. It stops, writing nothing, on a link
to a file, a heading or a picture that is not there.

  python -B -P tools/build-manual-pdf.py [<output.pdf>]

Needs markdown-it-py and Playwright for Python, with its Chromium (`python -m playwright install
chromium`), or another Chromium at WGE_TEST_CHROMIUM, as the tests of packages/wp-exporter/ take it.
The fonts are Windows' (Yu Gothic, Consolas); elsewhere the browser's own are used.
"""
import base64
import datetime
import html
import os
import re
import subprocess
import sys
from pathlib import Path, PurePosixPath
from urllib.parse import unquote

from markdown_it import MarkdownIt
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent.parent
MANUAL = ROOT / "docs" / "manual"
GITHUB = "https://github.com/MasterMk2/WebGenEngine"
CHAPTER_FILE = re.compile(r"\d\d-[a-z0-9-]+\.md|README\.md")
IMAGE_TYPES = {".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg"}

markdown = MarkdownIt("commonmark", {"html": False}).enable("table").enable("strikethrough")


def github_anchor(text):
    """The id GitHub gives a heading of this text (before the -1, -2 of the same ones again)."""
    return re.sub(r"[^\w\- ]", "", text.strip().lower()).replace(" ", "-")


def heading_text(inline):
    return "".join(child.content for child in inline.children or [] if child.type in ("text", "code_inline"))


def read_chapters():
    """Each chapter's tokens, with its headings given ids of their own (the same heading may be in
    two chapters), and where each GitHub anchor (chapter, anchor) is now."""
    names = ["README.md"] + sorted(p.name for p in MANUAL.glob("[0-9][0-9]-*.md"))
    chapters = []
    anchors = {}
    for number, name in enumerate(names):
        env = {}
        tokens = markdown.parse((MANUAL / name).read_text(encoding="utf-8"), env)
        top = f"c{number}"
        seen = {}
        headings = 0
        for i, token in enumerate(tokens):
            if token.type != "heading_open":
                continue
            headings += 1
            own = f"{top}-h{headings}"
            token.attrSet("id", own)
            anchor = github_anchor(heading_text(tokens[i + 1]))
            again = seen.get(anchor, 0)
            seen[anchor] = again + 1
            anchors[(name, anchor if again == 0 else f"{anchor}-{again}")] = own
        chapters.append({"name": name, "tokens": tokens, "env": env, "top": top})
    return chapters, anchors


def repository_path(relative):
    """docs/manual/<relative> as a path from the repository's root ("../design/x.md" → docs/design/x.md)."""
    parts = []
    for part in PurePosixPath("docs/manual", relative).parts:
        if part == "..":
            parts.pop()
        elif part != ".":
            parts.append(part)
    return "/".join(parts)


def point_links(chapters, anchors, problems):
    """Every link to its place in the PDF or on GitHub, every picture into the page as data."""
    tops = {chapter["name"]: chapter["top"] for chapter in chapters}
    counts = {"in the PDF": 0, "to GitHub": 0, "elsewhere": 0}

    def link(name, href):
        if re.match(r"^(https?|mailto):", href):
            counts["elsewhere"] += 1
            return href
        path, _, fragment = href.partition("#")
        path, fragment = unquote(path), unquote(fragment)
        if path and not CHAPTER_FILE.fullmatch(path):
            target = repository_path(path)
            if not (ROOT / target).exists():
                problems.append(f"{name}: no file {href}")
            counts["to GitHub"] += 1
            return f"{GITHUB}/blob/main/{target}" + (f"#{fragment}" if fragment else "")
        chapter = path or name
        counts["in the PDF"] += 1
        if chapter not in tops:
            problems.append(f"{name}: no chapter {href}")
            return "#"
        if not fragment:
            return "#" + tops[chapter]
        if (chapter, fragment) not in anchors:
            problems.append(f"{name}: no heading {href}")
            return "#"
        return "#" + anchors[(chapter, fragment)]

    def picture(name, src):
        file = (MANUAL / unquote(src)).resolve()
        if MANUAL not in file.parents or not file.is_file() or file.suffix.lower() not in IMAGE_TYPES:
            problems.append(f"{name}: no picture {src}")
            return ""
        return f"data:{IMAGE_TYPES[file.suffix.lower()]};base64," + base64.b64encode(file.read_bytes()).decode("ascii")

    for chapter in chapters:
        for token in chapter["tokens"]:
            for child in token.children or []:
                if child.type == "link_open":
                    child.attrSet("href", link(chapter["name"], child.attrGet("href")))
                elif child.type == "image":
                    child.attrSet("src", picture(chapter["name"], child.attrGet("src")))
    return counts


def chapter_html(chapter):
    rendered = markdown.renderer.render(chapter["tokens"], markdown.options, chapter["env"])
    # A picture alone in its paragraph is a figure, its words under it.
    rendered = re.sub(
        r'<p><img src="([^"]*)" alt="([^"]*)" ?/?></p>',
        r'<figure><img src="\1" alt="\2"><figcaption>\2</figcaption></figure>',
        rendered,
    )
    return f'<section class="chapter" id="{chapter["top"]}">\n{rendered}\n</section>'


STYLE = """
@page { size: A4; margin: 18mm 16mm 20mm 16mm; }
html { font-family: "Yu Gothic", "Meiryo", sans-serif; font-weight: 500; font-size: 10pt; line-height: 1.7; color: #1a1a1a; }
body { margin: 0; }
strong, b, th { font-weight: 700; }
h1, h2, h3, h4 { font-weight: 700; line-height: 1.4; break-after: avoid; }
h1 { font-size: 20pt; margin: 0 0 14pt; padding-bottom: 6pt; border-bottom: 2pt solid #2b5797; color: #12305c; }
h2 { font-size: 14pt; margin: 20pt 0 8pt; padding-left: 7pt; border-left: 4pt solid #2b5797; }
h3 { font-size: 11.5pt; margin: 16pt 0 6pt; }
h4 { font-size: 10.5pt; margin: 12pt 0 4pt; }
p { margin: 0 0 7pt; }
.chapter { break-before: page; }
a { color: #1f4e9c; text-decoration: none; }
code { font-family: "Consolas", "Yu Gothic", "Meiryo", monospace; font-size: 0.92em; background: #f1f3f6; padding: 0 2pt; border-radius: 2pt; overflow-wrap: break-word; }
pre { background: #f4f6f8; border: 0.6pt solid #d5dbe3; border-radius: 3pt; padding: 6pt 8pt; white-space: pre-wrap; overflow-wrap: anywhere; word-break: break-all; font-size: 8.6pt; line-height: 1.5; }
pre code { background: none; padding: 0; font-size: 1em; }
table { border-collapse: collapse; width: 100%; margin: 6pt 0 10pt; font-size: 9pt; line-height: 1.55; }
th, td { border: 0.6pt solid #b9c2cf; padding: 3pt 5pt; vertical-align: top; text-align: left; overflow-wrap: break-word; }
th { background: #e8edf4; }
tr { break-inside: avoid; }
thead { display: table-header-group; }
blockquote { margin: 8pt 0; padding: 5pt 9pt; border-left: 3pt solid #d4a017; background: #fdf8e8; break-inside: avoid; }
blockquote p:last-child { margin-bottom: 0; }
ul, ol { margin: 0 0 7pt; padding-left: 18pt; }
li { margin: 1pt 0; }
figure { margin: 8pt 0 12pt; text-align: center; break-inside: avoid; }
figure img { max-width: 100%; max-height: 120mm; border: 0.6pt solid #c9d1dc; }
figcaption { font-size: 8.5pt; color: #555; margin-top: 3pt; }
img { max-width: 100%; }
.cover { height: 240mm; display: flex; flex-direction: column; justify-content: center; }
.cover h1 { border: none; font-size: 30pt; margin-bottom: 4pt; }
.cover .sub { font-size: 14pt; color: #2b5797; margin-bottom: 28pt; }
.cover dl { display: grid; grid-template-columns: 26mm 1fr; gap: 4pt 8pt; }
.cover dt { color: #555; }
.cover dd { margin: 0; }
"""


def cover_html(version, commit):
    today = datetime.date.today()
    source = "GitHub のリポジトリの docs/manual" + (f"（コミット {html.escape(commit)}）" if commit else "")
    latest = f"{GITHUB}/tree/main/docs/manual"
    return f"""<div class="cover">
<h1>WebGenEngine マニュアル</h1>
<div class="sub">設置から日々の運用、WordPress からの移行、開発まで</div>
<dl>
<dt>対象の版</dt><dd>{html.escape(version)}</dd>
<dt>作成日</dt><dd>{today.year} 年 {today.month} 月 {today.day} 日</dd>
<dt>元にした文書</dt><dd>{source}</dd>
<dt>最新の版</dt><dd><a href="{latest}">{latest}</a></dd>
</dl>
</div>"""


def write_pdf(document, title, output):
    footer = (
        '<div style="width:100%; padding:0 16mm; display:flex; justify-content:space-between; '
        "font-family:'Yu Gothic', 'Meiryo', sans-serif; font-weight:500; font-size:7.5pt; color:#666;\">"
        f"<span>{html.escape(title)}</span>"
        '<span><span class="pageNumber"></span> / <span class="totalPages"></span></span></div>'
    )
    with sync_playwright() as playwright:
        chromium = os.environ.get("WGE_TEST_CHROMIUM", "")
        browser = playwright.chromium.launch(executable_path=chromium) if chromium else playwright.chromium.launch()
        page = browser.new_page()
        # Given as content, not opened as a file: the page has no address of this machine to put in.
        page.set_content(document, wait_until="load")
        unread = page.evaluate("Array.from(document.images).filter((i) => !(i.naturalWidth > 0)).length")
        if unread:
            sys.exit(f"{unread} pictures could not be read")
        output.parent.mkdir(parents=True, exist_ok=True)
        page.pdf(
            path=str(output),
            format="A4",
            print_background=True,
            prefer_css_page_size=True,
            display_header_footer=True,
            # Empty, not left out: Chromium's own header prints the page's address and the date.
            header_template="<span></span>",
            footer_template=footer,
            outline=True,
            tagged=True,
        )
        browser.close()


def main():
    readme = (MANUAL / "README.md").read_text(encoding="utf-8")
    found = re.search(r"対象の版：\*\*(v[0-9][0-9A-Za-z.\-]*)\*\*", readme)
    if found is None:
        sys.exit("docs/manual/README.md says no version (「対象の版：**v…**」)")
    version = found.group(1)
    output = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else ROOT / "dist" / "manual" / f"WebGenEngine-manual-{version}.pdf"
    try:
        commit = subprocess.run(["git", "rev-parse", "--short", "HEAD"], cwd=ROOT, capture_output=True, text=True, check=True).stdout.strip()
    except (OSError, subprocess.CalledProcessError):
        commit = ""  # From a source archive: no commit to name.

    chapters, anchors = read_chapters()
    problems = []
    counts = point_links(chapters, anchors, problems)
    if problems:
        sys.exit("\n".join(problems))
    body = "\n".join(chapter_html(chapter) for chapter in chapters)
    targets = set(re.findall(r'id="([^"]*)"', body))
    for href in re.findall(r'href="([^"]*)"', body):
        inside = href.startswith("#")
        if (inside and href[1:] not in targets) or not (inside or re.match(r"^(https?|mailto):", href)):
            sys.exit(f"a link that would not work in the PDF: {href}")

    title = f"WebGenEngine マニュアル（{version}）"
    document = f"""<!DOCTYPE html>
<html lang="ja"><head><meta charset="utf-8"><title>{html.escape(title)}</title><style>{STYLE}</style></head>
<body>
{cover_html(version, commit)}
{body}
</body></html>"""
    write_pdf(document, title, output)
    links = ", ".join(f"{n} {where}" for where, n in counts.items())
    print(f"{output.relative_to(ROOT) if output.is_relative_to(ROOT) else output}: {len(chapters)} chapters; links: {links}")


if __name__ == "__main__":
    main()
