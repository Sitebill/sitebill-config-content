"""Карта сайта (sitemap.xml и индекс карт): новые страницы по lastmod, текст — со страницы. Курсор: {since, seen}."""
from __future__ import annotations

from datetime import datetime, timezone

from lxml import etree

from .. import dates, extract
from ..fetcher import Denied, FetchError
from . import Context, Result, build_item, host_of, matches, remember

MIN = datetime.min.replace(tzinfo=timezone.utc)
MAX_CHILD_MAPS = 5


def _urls(root) -> tuple[list[tuple[str, str]], list[str]]:
    pages, maps = [], []
    for el in root:
        kind = etree.QName(el).localname if isinstance(el.tag, str) else ""
        loc = next((c.text.strip() for c in el if isinstance(c.tag, str) and etree.QName(c).localname == "loc" and c.text), None)
        last = next((c.text.strip() for c in el if isinstance(c.tag, str) and etree.QName(c).localname == "lastmod" and c.text), "")
        if not loc:
            continue
        (maps if kind == "sitemap" else pages).append((loc, last) if kind != "sitemap" else loc)
    return pages, maps


def _load(ctx: Context, url: str):
    r = ctx.fetcher.get(url, accept="application/xml, text/xml;q=0.9, */*;q=0.5")
    parser = etree.XMLParser(resolve_entities=False, no_network=True, recover=True)
    root = etree.fromstring(r.content, parser=parser)
    if root is None:
        raise FetchError("bad_response", "the address does not return a sitemap")
    return _urls(root)


def fetch(ctx: Context) -> Result:
    pages, maps = _load(ctx, ctx.url)
    for child in maps[:MAX_CHILD_MAPS]:
        try:
            sub_pages, _ = _load(ctx, child)
        except (Denied, FetchError):
            continue
        pages += sub_pages
    pattern = ctx.config.get("url_pattern")
    since = dates.parse(ctx.cursor.get("since"))
    seen = list(ctx.cursor.get("seen", []))

    fresh = []
    for loc, last in pages:
        if loc in seen or not matches(pattern, loc):
            continue
        mod = dates.parse(last)
        if mod and since and mod < since:
            continue
        fresh.append((mod, loc))
    fresh.sort(key=lambda x: x[0] or MIN)

    take = fresh[: ctx.max_items]
    items, skipped, newest = [], 0, since
    for mod, loc in take:
        if mod and (newest is None or mod > newest):
            newest = mod
        try:
            page = extract.page_from_html(ctx.fetcher.get(loc, accept="text/html").text, ctx.config.get("text_selector"))
        except Denied:
            skipped += 1  # отдельная страница закрыта в robots.txt — пропускаем её, а не весь источник
            continue
        except FetchError:
            skipped += 1
            continue
        if not page or len(page.text) < max(1, int(ctx.config.get("min_text_chars", 0))):
            skipped += 1
            continue
        item = build_item(ext=loc, title=page.title, text=page.text, url=loc, published=dates.parse(page.published) or mod, method="web",
                          origin=ctx.config.get("origin") or host_of(loc), language=page.language, updated=mod)
        if item:
            items.append(item)
        ctx.progress(len(items))

    cursor = {"since": newest.isoformat() if newest else None, "seen": remember(seen, [loc for _, loc in take], 1000)}
    return Result(items=items, cursor=cursor, partial=len(fresh) > len(take), stats={"skipped": skipped, "fetched": len(take)})
