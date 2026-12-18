"""RSS 2.0, Atom и RDF. Курсор: {since, seen} — дата самого свежего взятого материала и последние идентификаторы."""
from __future__ import annotations

from datetime import datetime, timezone

from lxml import etree

from .. import dates, extract
from ..fetcher import Denied, FetchError
from . import Context, Result, build_item, host_of, remember

MIN = datetime.min.replace(tzinfo=timezone.utc)


def _local(el) -> str:
    return etree.QName(el).localname if isinstance(el.tag, str) else ""


def _child(el, *names: str):
    for c in el:
        if _local(c) in names:
            return c
    return None


def _text(el, *names: str) -> str:
    c = _child(el, *names)
    return (c.text or "").strip() if c is not None else ""


def parse_feed(content: bytes):
    parser = etree.XMLParser(resolve_entities=False, no_network=True, recover=True, huge_tree=False)
    root = etree.fromstring(content, parser=parser)
    if root is None:
        raise FetchError("bad_response", "the address does not return a feed")
    entries = [e for e in root.iter() if _local(e) in ("item", "entry")]
    if not entries and _local(root) not in ("rss", "feed", "RDF"):
        raise FetchError("bad_response", "the address does not return a feed")
    channel = _child(root, "channel")
    if channel is None or _local(root) == "feed":
        channel = root
    return _text(channel, "title"), entries


def _link(entry) -> str:
    for c in entry:
        if _local(c) == "link":
            href = c.get("href")
            if href and c.get("rel", "alternate") == "alternate":
                return href.strip()
            if c.text and c.text.strip():
                return c.text.strip()
    return _text(entry, "guid", "id") if _text(entry, "guid", "id").startswith("http") else ""


def _body(entry) -> str:
    for names in (("encoded",), ("content",), ("description", "summary")):
        c = _child(entry, *names)
        if c is None:
            continue
        raw = (c.text or "") if len(c) == 0 else "".join(etree.tostring(x, encoding="unicode") for x in c)
        text = extract.html_to_text(raw)
        if text:
            return text
    return ""


def fetch(ctx: Context) -> Result:
    r = ctx.fetcher.get(ctx.url, accept="application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.5")
    feed_title, entries = parse_feed(r.content)
    since = dates.parse(ctx.cursor.get("since"))
    seen = list(ctx.cursor.get("seen", []))
    min_chars = int(ctx.config.get("min_text_chars", 0))

    fresh = []
    for e in entries:
        link = _link(e)
        ext = _text(e, "guid", "id") or link
        if not ext or ext in seen:
            continue
        pub = dates.parse(_text(e, "pubDate", "published", "updated", "date"))
        if pub and since and pub < since:
            continue
        fresh.append((pub, ext, link, e))
    fresh.sort(key=lambda x: x[0] or MIN)

    take = fresh[: ctx.max_items]
    items, skipped, newest = [], 0, since
    for pub, ext, link, e in take:
        if pub and (newest is None or pub > newest):
            newest = pub
        text = _body(e)
        if ctx.config.get("full_text") and link:
            try:
                page = extract.page_from_html(ctx.fetcher.get(link, accept="text/html").text, ctx.config.get("text_selector"))
                if page and len(page.text) > len(text) * 1.2:
                    text = page.text
            except (Denied, FetchError):
                pass  # полный текст — приятное дополнение; без него берём то, что есть в ленте
        if not link or len(text) < max(1, min_chars):
            skipped += 1
            continue
        item = build_item(ext=ext, title=_text(e, "title"), text=text, url=link, published=pub, method="feed", origin=feed_title or host_of(ctx.url))
        if item:
            items.append(item)
        else:
            skipped += 1
        ctx.progress(len(items))

    cursor = {"since": newest.isoformat() if newest else None, "seen": remember(seen, [x[1] for x in take])}
    return Result(items=items, cursor=cursor, partial=len(fresh) > len(take), stats={"skipped": skipped, "fetched": len(take)})
