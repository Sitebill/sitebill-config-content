"""JSON Feed (https://www.jsonfeed.org/version/1.1/): лента в виде JSON — аналог RSS для сайтов, которые её отдают.

Настройки (adapter_config):
  min_text_chars   материалы короче пропускаются (по умолчанию 0)

Это учебный адаптер: на нём построено руководство docs/NODE_ADAPTERS.md.
"""
from __future__ import annotations

import json

from .. import dates, extract
from ..fetcher import FetchError
from . import Context, Result, build_item, host_of, remember


def fetch(ctx: Context) -> Result:
    r = ctx.fetcher.get(ctx.url, accept="application/feed+json, application/json;q=0.9, */*;q=0.5")
    try:
        feed = json.loads(r.content)
    except ValueError as e:
        raise FetchError("bad_response", "the address does not return JSON") from e
    rows = feed.get("items") if isinstance(feed, dict) else None
    if not isinstance(rows, list):
        raise FetchError("bad_response", "this is not a JSON Feed: no items list")

    origin = str(feed.get("title") or "") or host_of(ctx.url)
    seen = list(ctx.cursor.get("seen", []))
    since = dates.parse(ctx.cursor.get("since"))
    min_chars = int(ctx.config.get("min_text_chars", 0))

    fresh = []
    for row in rows:
        if not isinstance(row, dict):
            continue
        ext = str(row.get("id") or row.get("url") or "")
        pub = dates.parse(row.get("date_published"))
        if not ext or ext in seen or (pub and since and pub < since):
            continue
        fresh.append((pub, ext, row))
    fresh.sort(key=lambda x: x[0].timestamp() if x[0] else 0)

    take = fresh[: ctx.max_items]
    items, skipped, newest = [], 0, since
    for pub, ext, row in take:
        if pub and (newest is None or pub > newest):
            newest = pub
        text = row.get("content_text") or extract.html_to_text(row.get("content_html") or "")
        link = row.get("url") or row.get("external_url") or ""
        item = build_item(ext=ext, title=row.get("title"), text=str(text), url=str(link), published=pub, method="feed", origin=origin,
                          language=row.get("language") or feed.get("language"), updated=dates.parse(row.get("date_modified")))
        if item and item["url"] and len(item["text"]) >= max(1, min_chars):
            items.append(item)
        else:
            skipped += 1
        ctx.progress(len(items))

    cursor = {"since": newest.isoformat() if newest else None, "seen": remember(seen, [x[1] for x in take])}
    return Result(items=items, cursor=cursor, partial=len(fresh) > len(take), stats={"fetched": len(take), "skipped": skipped})
