"""Страница сайта. Без links_selector сама страница — материал (изменение текста даёт «updated»);
с links_selector страница — список, а материалы собираются по ссылкам из неё. Курсор: {seen}."""
from __future__ import annotations

from urllib.parse import urljoin

from .. import dates, extract
from ..fetcher import Denied, FetchError
from . import Context, Result, build_item, host_of, matches, remember


def _article(ctx: Context, url: str, config: dict):
    page = extract.page_from_html(ctx.fetcher.get(url, accept="text/html").text, config.get("text_selector"))
    if not page or len(page.text) < max(1, int(config.get("min_text_chars", 0))):
        return None
    return build_item(ext=url, title=page.title, text=page.text, url=url, published=dates.parse(page.published), method="web",
                      origin=config.get("origin") or host_of(url), language=page.language)


def fetch(ctx: Context) -> Result:
    sel = ctx.config.get("links_selector")
    if not sel:
        item = _article(ctx, ctx.url, ctx.config)
        return Result(items=[item] if item else [], cursor=dict(ctx.cursor), stats={"fetched": 1, "skipped": 0 if item else 1})

    listing = extract.parse_html(ctx.fetcher.get(ctx.url, accept="text/html").text)
    if listing is None:
        raise FetchError("bad_response", "the page is empty")
    seen = list(ctx.cursor.get("seen", []))
    pattern = ctx.config.get("url_pattern")
    links: list[str] = []
    for a in listing.cssselect(sel):
        href = a.get("href") or (a.cssselect("a[href]")[0].get("href") if a.cssselect("a[href]") else None)
        if not href:
            continue
        url = urljoin(ctx.url, href).split("#")[0]
        if url not in seen and url not in links and matches(pattern, url):
            links.append(url)

    take = links[: ctx.max_items]
    items, skipped = [], 0
    for url in take:
        try:
            item = _article(ctx, url, ctx.config)
        except (Denied, FetchError):
            item = None
        if item:
            items.append(item)
        else:
            skipped += 1
        ctx.progress(len(items))
    return Result(items=items, cursor={"seen": remember(seen, take, 1000)}, partial=len(links) > len(take), stats={"fetched": len(take), "skipped": skipped})
