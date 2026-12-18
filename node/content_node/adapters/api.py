"""JSON API: адрес возвращает список материалов. Соответствие полей и авторизация задаются в adapter_config.

  items_path    путь к списку через точку («data.items»), пусто — корень
  fields        {id, title, text, url, published_at, language} → пути внутри элемента (по умолчанию одноимённые)
  auth          {secret: «имя секрета», header: «Authorization», prefix: «Bearer »}
  since_param   имя query-параметра, в который подставляется курсор (дата последнего материала)
  origin        имя источника для поля origin.name
"""
from __future__ import annotations

import json
from urllib.parse import urlencode, urlsplit, urlunsplit

from .. import dates, extract
from ..fetcher import FetchError
from . import Context, Result, build_item, host_of, remember


def dig(data, path: str | None):
    for part in (path or "").split("."):
        if not part:
            continue
        if isinstance(data, list) and part.isdigit():
            data = data[int(part)] if int(part) < len(data) else None
        elif isinstance(data, dict):
            data = data.get(part)
        else:
            return None
    return data


def fetch(ctx: Context) -> Result:
    cfg = ctx.config
    headers = {}
    auth = cfg.get("auth") or {}
    if auth.get("secret"):
        secret = ctx.secrets.get(auth["secret"], {}).get("value")
        if not secret:
            raise FetchError("auth_failed", "the secret for the source is not available")
        headers[auth.get("header", "Authorization")] = f"{auth.get('prefix', 'Bearer ')}{secret}"

    url = ctx.url
    since = ctx.cursor.get("since")
    if cfg.get("since_param") and since:
        p = urlsplit(url)
        url = urlunsplit(p._replace(query="&".join(x for x in (p.query, urlencode({cfg["since_param"]: since})) if x)))

    r = ctx.fetcher.get(url, accept="application/json", headers=headers)
    try:
        data = json.loads(r.content)
    except ValueError as e:
        raise FetchError("bad_response", "the address does not return JSON") from e
    rows = dig(data, cfg.get("items_path"))
    if not isinstance(rows, list):
        raise FetchError("bad_response", "items_path does not point to a list")

    f = {"id": "id", "title": "title", "text": "text", "url": "url", "published_at": "published_at", "language": "language", **(cfg.get("fields") or {})}
    seen = list(ctx.cursor.get("seen", []))
    prepared = []
    for row in rows:
        ext = dig(row, f["id"]) or dig(row, f["url"])
        if ext is None or str(ext) in seen:
            continue
        prepared.append((dates.parse(dig(row, f["published_at"])), str(ext), row))
    prepared.sort(key=lambda x: x[0].timestamp() if x[0] else 0)

    take = prepared[: ctx.max_items]
    items, skipped, newest = [], 0, dates.parse(since)
    for pub, ext, row in take:
        if pub and (newest is None or pub > newest):
            newest = pub
        text = dig(row, f["text"])
        text = extract.html_to_text(text) if isinstance(text, str) else ""
        link = dig(row, f["url"])
        lang = dig(row, f["language"])
        item = build_item(ext=ext, title=dig(row, f["title"]), text=text, url=link if isinstance(link, str) else "", published=pub, method="api",
                          origin=cfg.get("origin") or host_of(ctx.url), language=lang if isinstance(lang, str) else None)
        if item and item["url"]:
            items.append(item)
        else:
            skipped += 1
    cursor = {"since": newest.isoformat() if newest else None, "seen": remember(seen, [x[1] for x in take])}
    return Result(items=items, cursor=cursor, partial=len(prepared) > len(take), stats={"fetched": len(take), "skipped": skipped})
