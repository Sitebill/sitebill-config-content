import json

from content_node.adapters import Context, rss, sitemap
from content_node.adapters import api as api_adapter
from content_node.adapters import html as html_adapter
from tests.conftest import ok

FEED = """<?xml version="1.0" encoding="utf-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>Новости побережья</title>
<item><title>Первая</title><link>https://s.test/1</link><guid>g1</guid><pubDate>Mon, 14 Dec 2026 10:00:00 +0100</pubDate><description>&lt;p&gt;Текст первой новости, достаточно длинный.&lt;/p&gt;</description></item>
<item><title>Вторая</title><link>https://s.test/2</link><guid>g2</guid><pubDate>Tue, 15 Dec 2026 10:00:00 +0100</pubDate><content:encoded><![CDATA[<p>Вторая <b>новость</b>.</p>]]></content:encoded></item>
<item><title>Третья</title><link>https://s.test/3</link><guid>g3</guid><pubDate>Wed, 16 Dec 2026 10:00:00 +0100</pubDate><description></description></item>
<item><title>Четвёртая</title><link>https://s.test/4</link><guid>g4</guid><pubDate>Thu, 17 Dec 2026 10:00:00 +0100</pubDate><description>Четвёртая новость</description></item>
</channel></rss>"""


def ctx(fetcher, url, cursor=None, max_items=50, config=None, secrets=None):
    return Context(url=url, cursor=cursor or {}, max_items=max_items, fetcher=fetcher, config=config or {}, secrets=secrets or {})


def test_rss_builds_valid_items_and_skips_empty(make_fetcher):
    f = make_fetcher({"https://s.test/feed": ok(FEED, "application/rss+xml")})
    res = rss.fetch(ctx(f, "https://s.test/feed"))
    assert [i["external_id"] for i in res.items] == ["g1", "g2", "g4"]
    first = res.items[0]
    assert first["text"] == "Текст первой новости, достаточно длинный." and first["collection_method"] == "feed"
    assert first["origin"] == {"name": "Новости побережья"} and first["published_at"] == "2026-12-14T10:00:00+01:00"
    assert res.stats["skipped"] == 1 and not res.partial
    assert all("<" not in i["text"] for i in res.items)


def test_rss_cursor_makes_second_run_empty_and_partial_continues(make_fetcher):
    f = make_fetcher({"https://s.test/feed": ok(FEED, "application/rss+xml")})
    first = rss.fetch(ctx(f, "https://s.test/feed", max_items=2))
    assert [i["external_id"] for i in first.items] == ["g1", "g2"] and first.partial
    second = rss.fetch(ctx(f, "https://s.test/feed", cursor=first.cursor, max_items=2))
    assert [i["external_id"] for i in second.items] == ["g4"] and not second.partial  # g3 пустой, пропущен
    third = rss.fetch(ctx(f, "https://s.test/feed", cursor=second.cursor))
    assert third.items == []


def test_rss_atom_and_garbage(make_fetcher):
    atom = """<feed xmlns="http://www.w3.org/2005/Atom"><title>A</title><entry><id>urn:1</id><title>T</title><link href="https://s.test/a"/>
    <updated>2026-12-16T10:00:00Z</updated><summary>Атом-текст</summary></entry></feed>"""
    f = make_fetcher({"https://s.test/atom": ok(atom, "application/atom+xml"), "https://s.test/bad": ok("<html><body>not a feed</body></html>")})
    res = rss.fetch(ctx(f, "https://s.test/atom"))
    assert res.items[0]["url"] == "https://s.test/a" and res.items[0]["text"] == "Атом-текст"
    import pytest
    from content_node.fetcher import FetchError
    with pytest.raises(FetchError) as e:
        rss.fetch(ctx(f, "https://s.test/bad"))
    assert e.value.code == "bad_response"


def test_rss_xxe_is_not_expanded(make_fetcher):
    evil = """<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/hostname">]><rss><channel><title>t</title>
    <item><title>a</title><link>https://s.test/x</link><guid>x</guid><description>&x;</description></item></channel></rss>"""
    f = make_fetcher({"https://s.test/f": ok(evil, "application/xml")})
    res = rss.fetch(ctx(f, "https://s.test/f"))
    assert [i["text"] for i in res.items] == ["&x;"]  # сущность осталась буквальной, файл не прочитан


def test_rss_full_text_falls_back_to_feed_text_when_page_is_denied(make_fetcher):
    f = make_fetcher({"https://s.test/feed": ok(FEED, "application/rss+xml"), "https://s.test/robots.txt": ok("User-agent: *\nDisallow: /2\n", "text/plain"),
                      "https://s.test/1": ok("<body><article><p>" + "Полный текст страницы. " * 10 + "</p></article></body>"), "https://s.test/4": ok("<body>x</body>")})
    res = rss.fetch(ctx(f, "https://s.test/feed", config={"full_text": True}))
    by = {i["external_id"]: i for i in res.items}
    assert by["g1"]["text"].startswith("Полный текст страницы") and by["g2"]["text"] == "Вторая новость."


SITEMAP = """<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://s.test/n/1</loc><lastmod>2026-12-14</lastmod></url>
<url><loc>https://s.test/n/2</loc><lastmod>2026-12-16</lastmod></url><url><loc>https://s.test/about</loc></url></urlset>"""
PAGE = "<html lang='en'><head><title>T</title></head><body><article><h1>Page %s</h1><p>Body text of the page %s.</p></article></body></html>"


def test_sitemap_filters_by_pattern_and_moves_cursor(make_fetcher):
    f = make_fetcher({"https://s.test/sitemap.xml": ok(SITEMAP, "application/xml"), "https://s.test/n/1": ok(PAGE % (1, 1)), "https://s.test/n/2": ok(PAGE % (2, 2))})
    res = sitemap.fetch(ctx(f, "https://s.test/sitemap.xml", config={"url_pattern": "/n/"}))
    assert [i["url"] for i in res.items] == ["https://s.test/n/1", "https://s.test/n/2"]
    assert res.items[0]["collection_method"] == "web" and res.items[0]["language"] == "en" and res.items[0]["title"] == "Page 1"
    again = sitemap.fetch(ctx(f, "https://s.test/sitemap.xml", cursor=res.cursor, config={"url_pattern": "/n/"}))
    assert again.items == []


def test_sitemap_skips_a_page_closed_by_robots_without_failing_the_run(make_fetcher):
    f = make_fetcher({"https://s.test/sitemap.xml": ok(SITEMAP, "application/xml"), "https://s.test/robots.txt": ok("User-agent: *\nDisallow: /n/1\n", "text/plain"),
                      "https://s.test/n/2": ok(PAGE % (2, 2))})
    res = sitemap.fetch(ctx(f, "https://s.test/sitemap.xml", config={"url_pattern": "/n/"}))
    assert [i["url"] for i in res.items] == ["https://s.test/n/2"] and res.stats["skipped"] == 1


def test_html_page_is_one_material_and_listing_follows_links(make_fetcher):
    listing = "<body><ul><li><a class='t' href='/a/1'>1</a></li><li><a class='t' href='/a/2'>2</a></li><li><a class='x' href='/other'>x</a></li></ul></body>"
    f = make_fetcher({"https://s.test/one": ok(PAGE % (0, 0)), "https://s.test/list": ok(listing), "https://s.test/a/1": ok(PAGE % (1, 1)), "https://s.test/a/2": ok(PAGE % (2, 2))})
    one = html_adapter.fetch(ctx(f, "https://s.test/one"))
    assert len(one.items) == 1 and one.items[0]["external_id"] == "https://s.test/one"
    res = html_adapter.fetch(ctx(f, "https://s.test/list", config={"links_selector": "a.t"}, max_items=1))
    assert [i["url"] for i in res.items] == ["https://s.test/a/1"] and res.partial
    nxt = html_adapter.fetch(ctx(f, "https://s.test/list", cursor=res.cursor, config={"links_selector": "a.t"}))
    assert [i["url"] for i in nxt.items] == ["https://s.test/a/2"]


def test_api_maps_fields_sends_secret_and_since(make_fetcher):
    seen = {}

    def handler(request):
        seen["auth"], seen["url"] = request.headers.get("authorization"), str(request.url)
        import httpx
        return httpx.Response(200, content=json.dumps({"data": {"rows": [
            {"id": 7, "headline": "Сделка", "body": "<p>Текст сделки</p>", "link": "https://s.test/d/7", "ts": 1765879200},
            {"id": 8, "headline": "Без ссылки", "body": "Текст", "ts": 1765879300}]}}).encode())

    f = make_fetcher({"https://api.test/deals?x=1*": handler})
    cfg = {"items_path": "data.rows", "fields": {"title": "headline", "text": "body", "url": "link", "published_at": "ts"},
           "auth": {"secret": "tok", "header": "X-Key", "prefix": ""}, "since_param": "since"}
    res = api_adapter.fetch(ctx(f, "https://api.test/deals?x=1", config=cfg, secrets={"tok": {"value": "S3CRET", "version": 1}}))
    assert seen["auth"] is None and "x=1" in seen["url"]
    assert [i["external_id"] for i in res.items] == ["7"] and res.items[0]["text"] == "Текст сделки" and res.items[0]["collection_method"] == "api"
    assert res.stats["skipped"] == 1
    again = api_adapter.fetch(ctx(f, "https://api.test/deals?x=1", cursor=res.cursor, config=cfg, secrets={"tok": {"value": "S3CRET", "version": 1}}))
    assert "since=" in seen["url"] and again.items == []


def test_api_without_secret_fails_as_auth(make_fetcher):
    import pytest
    from content_node.fetcher import FetchError
    f = make_fetcher({"https://api.test/x": ok("[]", "application/json")})
    with pytest.raises(FetchError) as e:
        api_adapter.fetch(ctx(f, "https://api.test/x", config={"auth": {"secret": "tok"}}))
    assert e.value.code == "auth_failed"
