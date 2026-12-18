import json

import pytest

from content_node.adapters import Context, jsonfeed
from content_node.fetcher import FetchError
from tests.conftest import ok

FEED = json.dumps({"version": "https://jsonfeed.org/version/1.1", "title": "Новости побережья", "language": "ru", "items": [
    {"id": "1", "url": "https://s.test/1", "title": "Первая", "content_text": "Текст первой новости.", "date_published": "2026-12-14T10:00:00+01:00"},
    {"id": "2", "url": "https://s.test/2", "title": "Вторая", "content_html": "<p>Вторая <b>новость</b>.</p>", "date_published": "2026-12-15T10:00:00+01:00"},
    {"id": "3", "url": "https://s.test/3", "title": "Пустая", "date_published": "2026-12-16T10:00:00+01:00"},
]}, ensure_ascii=False)


def ctx(fetcher, cursor=None, max_items=50, config=None):
    return Context(url="https://s.test/feed.json", cursor=cursor or {}, max_items=max_items, fetcher=fetcher, config=config or {})


def test_jsonfeed_builds_items_and_skips_empty(make_fetcher):
    f = make_fetcher({"https://s.test/feed.json": ok(FEED, "application/feed+json")})
    res = jsonfeed.fetch(ctx(f))
    assert [i["external_id"] for i in res.items] == ["1", "2"]
    assert res.items[1]["text"] == "Вторая новость." and res.items[0]["collection_method"] == "feed"
    assert res.items[0]["origin"] == {"name": "Новости побережья"} and res.stats["skipped"] == 1 and not res.partial


def test_jsonfeed_cursor_continues_and_second_run_is_empty(make_fetcher):
    f = make_fetcher({"https://s.test/feed.json": ok(FEED, "application/feed+json")})
    first = jsonfeed.fetch(ctx(f, max_items=1))
    assert [i["external_id"] for i in first.items] == ["1"] and first.partial
    second = jsonfeed.fetch(ctx(f, cursor=first.cursor))
    assert [i["external_id"] for i in second.items] == ["2"]
    assert jsonfeed.fetch(ctx(f, cursor=second.cursor)).items == []


def test_jsonfeed_rejects_non_feed(make_fetcher):
    f = make_fetcher({"https://s.test/feed.json": ok("<html></html>"), "https://s.test/other": ok('{"a": 1}', "application/json")})
    with pytest.raises(FetchError) as e:
        jsonfeed.fetch(ctx(f))
    assert e.value.code == "bad_response"
