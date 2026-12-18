import httpx
import pytest

from content_node.fetcher import Denied, FetchError
from tests.conftest import ok

ROBOTS_DENY = "User-agent: *\nDisallow: /private/\nCrawl-delay: 20\n"


def test_robots_forbidden_path_is_denied_and_allowed_one_is_fetched(make_fetcher):
    f = make_fetcher({"https://s.test/robots.txt": ok(ROBOTS_DENY, "text/plain"), "https://s.test/open": ok("a"), "https://s.test/private/x": ok("b")})
    assert f.get("https://s.test/open").text == "a"
    with pytest.raises(Denied) as e:
        f.get("https://s.test/private/x")
    assert e.value.code == "robots_denied" and e.value.host == "s.test"
    assert f.metrics.robots == {"allowed": 1, "denied": 1, "unavailable": 0}
    assert f.robots_info["s.test"]["decision"] == "denied"
    assert "https://s.test/private/x" not in f.calls


def test_missing_robots_allows_but_broken_robots_does_not(make_fetcher):
    f = make_fetcher({"https://a.test/x": ok("1")})
    assert f.get("https://a.test/x").text == "1"
    g = make_fetcher({"https://b.test/robots.txt": (503, {}, b""), "https://b.test/x": ok("1")}, politeness={"retries": 0})
    with pytest.raises(FetchError) as e:
        g.get("https://b.test/x")
    assert e.value.code == "robots_unavailable" and g.metrics.robots["unavailable"] == 1


def test_crawl_delay_and_interval_throttle_per_host(make_fetcher):
    clock = [100.0]
    f = make_fetcher({"https://s.test/robots.txt": ok(ROBOTS_DENY, "text/plain"), "https://s.test/1": ok("1"), "https://s.test/2": ok("2"), "https://o.test/1": ok("3")},
                     clock=lambda: clock[0])
    f.get("https://s.test/1")
    f.get("https://s.test/2")
    assert max(f.sleeps) >= 20  # Crawl-delay сайта больше нашего интервала в 5 с (часы стоят, поэтому очередь копится)
    n = len(f.sleeps)
    f.get("https://o.test/1")
    assert max(f.sleeps[n:]) <= 5  # другой домен не наследует 20-секундную паузу первого


def test_retries_on_503_then_succeeds_and_gives_up(make_fetcher):
    state = {"n": 0}

    def flaky(request):
        state["n"] += 1
        return httpx.Response(503 if state["n"] < 3 else 200, content=b"ok")

    f = make_fetcher({"https://s.test/x": flaky})
    assert f.get("https://s.test/x").text == "ok" and state["n"] == 3
    g = make_fetcher({"https://s.test/y": lambda r: httpx.Response(503)}, politeness={"retries": 1})
    with pytest.raises(FetchError) as e:
        g.get("https://s.test/y")
    assert e.value.code == "http_503"


def test_status_codes_map_to_error_codes(make_fetcher):
    f = make_fetcher({"https://s.test/401": (401, {}, b""), "https://s.test/404": (404, {}, b"")})
    with pytest.raises(FetchError) as e:
        f.get("https://s.test/401")
    assert e.value.code == "auth_failed"
    with pytest.raises(FetchError) as e:
        f.get("https://s.test/404")
    assert e.value.code == "http_404"


def test_redirects_are_followed_checked_and_limited(make_fetcher):
    f = make_fetcher({"https://s.test/a": (301, {"location": "/b"}, b""), "https://s.test/b": ok("done"), "https://s.test/loop": (302, {"location": "/loop"}, b"")})
    assert f.get("https://s.test/a").text == "done"
    with pytest.raises(FetchError) as e:
        f.get("https://s.test/loop")
    assert e.value.code == "too_many_redirects"


def test_redirect_to_a_private_host_is_refused_and_so_is_file_scheme(make_fetcher):
    f = make_fetcher({"https://s.test/a": (302, {"location": "http://127.0.0.1/admin"}, b"")}, allow_private=False, resolver=lambda h: ["93.184.216.34"])
    with pytest.raises(FetchError) as e:
        f.get("https://s.test/a")
    assert e.value.code == "blocked_host"
    with pytest.raises(FetchError) as e:
        f.get("file:///etc/passwd")
    assert e.value.code == "bad_url"


def test_huge_response_is_refused(make_fetcher):
    f = make_fetcher({"https://s.test/big": ok(b"x" * (5 * 1024 * 1024 + 10))})
    with pytest.raises(FetchError) as e:
        f.get("https://s.test/big")
    assert e.value.code == "too_large"


def test_metrics_snapshot_resets(make_fetcher):
    f = make_fetcher({"https://s.test/x": ok("1")})
    f.get("https://s.test/x")
    snap = f.metrics.snapshot_and_reset()
    assert snap["http"]["4xx"] == 1 and snap["http"]["2xx"] == 1 and snap["robots"]["allowed"] == 1  # robots.txt 404 + страница 200
    assert f.metrics.snapshot_and_reset()["http"]["2xx"] == 0
