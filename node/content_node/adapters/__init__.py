"""Адаптеры сбора. Интерфейс: fetch(ctx) → Result; новые подключаются через ADAPTERS."""
from __future__ import annotations

import hashlib
import re
from dataclasses import dataclass, field
from typing import Callable
from urllib.parse import urlsplit

from .. import dates, extract


@dataclass
class Context:
    url: str
    cursor: dict
    max_items: int
    fetcher: object
    config: dict = field(default_factory=dict)
    secrets: dict = field(default_factory=dict)
    progress: Callable[[int], None] = lambda n: None  # вызывается по мере сбора — продлевает аренду


@dataclass
class Result:
    items: list
    cursor: dict | None
    partial: bool = False
    stats: dict = field(default_factory=dict)


def external_id(raw: str) -> str:
    raw = raw.strip()
    return raw if len(raw) <= 191 else "h:" + hashlib.sha1(raw.encode()).hexdigest()


def host_of(url: str) -> str:
    return (urlsplit(url).hostname or "").removeprefix("www.")


def build_item(*, ext: str, title, text: str, url: str, published, method: str, origin: str, language=None, updated=None) -> dict | None:
    text = (text or "").strip()
    if not text:
        return None
    item = {
        "external_id": external_id(ext), "kind": "article", "title": (title or "").strip()[:500] or None, "text": text[:extract.MAX_TEXT],
        "url": url, "collection_method": method, "origin": {"name": origin[:200] or host_of(url)},
    }
    if language:
        item["language"] = language
    if published:
        item["published_at"] = dates.iso(published)
    if updated:
        item["updated_at"] = dates.iso(updated)
    return item


def remember(seen: list, new: list, keep: int = 300) -> list:
    """Список последних виденных идентификаторов фиксированного размера: курсор остаётся небольшим."""
    out = [*seen, *[x for x in new if x not in seen]]
    return out[-keep:]


def matches(pattern: str | None, value: str) -> bool:
    return not pattern or re.search(pattern, value) is not None


def _registry() -> dict:
    from . import api, html, jsonfeed, rss, sitemap, telegram

    found = {"rss": rss.fetch, "sitemap": sitemap.fetch, "html": html.fetch, "api": api.fetch, "jsonfeed": jsonfeed.fetch}
    if telegram.AVAILABLE:  # в базовом образе telethon нет — адаптер не заявляется
        found["telegram"] = telegram.fetch
    return found


def adapters() -> dict:
    return _registry()
