"""Текст страницы: из HTML — в чистый текст без тегов (приём такой HTML отклоняет)."""
from __future__ import annotations

import json
import re
from dataclasses import dataclass

from lxml import etree, html as lhtml

DROP = ("script", "style", "noscript", "nav", "header", "footer", "aside", "form", "iframe", "svg", "template", "button", "select")
BLOCKS = {"p", "div", "section", "article", "li", "ul", "ol", "h1", "h2", "h3", "h4", "h5", "h6", "blockquote", "pre", "tr", "table", "figcaption", "dd", "dt"}
MAIN_SELECTORS = ("[itemprop=articleBody]", "article", "main", "#content", ".content", ".post", ".entry-content")
MAX_TEXT = 100_000


@dataclass
class Page:
    title: str | None
    text: str
    language: str | None
    published: str | None
    links: list[tuple[str, str]]  # (href, text) — до очистки, для адаптера html


def parse_html(content: bytes | str):
    """Принимает уже декодированный текст (Fetched.text). Объявление <?xml encoding?> с str lxml не принимает — срезаем."""
    if isinstance(content, bytes):
        content = content.decode("utf-8", errors="replace")
    content = re.sub(r"^\s*<\?xml[^>]*\?>", "", content)
    if not content.strip():
        return None
    try:
        return lhtml.fromstring(content, parser=lhtml.HTMLParser(remove_comments=True))
    except (etree.ParserError, ValueError):
        return None


def text_of(node) -> str:
    """Текст элемента с абзацами. Копия, чтобы не портить исходное дерево."""
    import copy

    node = copy.deepcopy(node)
    for bad in list(node.iter(*DROP)):
        if bad is not node:
            bad.drop_tree()
    for br in node.iter("br"):
        br.tail = "\n" + (br.tail or "")
    for el in node.iter():
        if isinstance(el.tag, str) and el.tag in BLOCKS:
            el.tail = "\n\n" + (el.tail or "")
            el.text = (el.text or "")
    raw = node.text_content()
    lines = [re.sub(r"[ \t\u00a0]+", " ", ln).strip() for ln in raw.splitlines()]
    out = re.sub(r"\n{3,}", "\n\n", "\n".join(lines)).strip()
    return out[:MAX_TEXT]


def html_to_text(fragment: str) -> str:
    """Для описаний из лент: небольшой HTML-фрагмент → текст."""
    if not fragment or not fragment.strip():
        return ""
    if "<" not in fragment:
        return re.sub(r"[ \t]+", " ", fragment).strip()[:MAX_TEXT]
    root = lhtml.fragment_fromstring(fragment, create_parent="div")
    return text_of(root)


def _meta(root, *names: str) -> str | None:
    for n in names:
        for el in root.xpath(f"//meta[@property='{n}' or @name='{n}' or @itemprop='{n}']"):
            v = (el.get("content") or "").strip()
            if v:
                return v
    return None


def _jsonld(root) -> dict:
    for el in root.xpath("//script[@type='application/ld+json']"):
        try:
            data = json.loads(el.text or "")
        except ValueError:
            continue
        for d in data if isinstance(data, list) else [data]:
            if isinstance(d, dict) and ("datePublished" in d or "headline" in d):
                return d
    return {}


def page_from_html(content: bytes | str, selector: str | None = None) -> Page | None:
    root = parse_html(content)
    if root is None:
        return None
    ld = _jsonld(root)
    title = _meta(root, "og:title") or ld.get("headline") or ((root.findtext(".//title") or "").strip() or None)
    h1 = root.find(".//h1")
    if h1 is not None and h1.text_content().strip():
        title = h1.text_content().strip()
    published = _meta(root, "article:published_time", "datePublished") or ld.get("datePublished")
    if not published:
        t = root.find(".//time[@datetime]")
        published = t.get("datetime") if t is not None else None
    lang = (root.get("lang") or _meta(root, "og:locale") or "").replace("_", "-")[:12] or None

    body = None
    for sel in ([selector] if selector else []) + list(MAIN_SELECTORS):
        try:
            found = root.cssselect(sel)
        except (etree.XPathError, Exception):
            found = []
        if found:
            body = found[0]
            break
    if body is None:
        body = root.find(".//body")
    text = text_of(body) if body is not None else ""
    links = [(a.get("href"), a.text_content().strip()) for a in root.iter("a") if a.get("href")]
    return Page(title=(re.sub(r"\s+", " ", title).strip()[:500] if title else None), text=text, language=lang, published=published, links=links)
