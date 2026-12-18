import json
import time

import httpx
import pytest

from content_node.agent import Agent
from content_node.config import Settings
from tests.conftest import IDENT, ok

BASE = "https://factory.test/api/v1/content/node"
FEED = """<rss version="2.0"><channel><title>Лента</title>
<item><title>A</title><link>https://s.test/a</link><guid>a</guid><pubDate>Mon, 14 Dec 2026 10:00:00 +0100</pubDate><description>Текст новости A</description></item>
<item><title>B</title><link>https://s.test/b</link><guid>b</guid><pubDate>Tue, 15 Dec 2026 10:00:00 +0100</pubDate><description>Текст новости B</description></item></channel></rss>"""


class FakeFactory:
    """Минимальная фабрика по протоколу: помнит, что ей прислали."""

    def __init__(self, runs):
        self.runs, self.log, self.ingested, self.completed, self.hb = list(runs), [], [], {}, []
        self.commands = []
        self.revoked = False

    def __call__(self, request: httpx.Request) -> httpx.Response:
        path = request.url.path.removeprefix("/api/v1/content/node")
        body = json.loads(request.content) if request.content else {}
        self.log.append((request.method, path, request.headers.get("authorization"), request.headers.get("x-content-protocol")))
        if path == "/enroll":
            return httpx.Response(200 if body["code"] == "K7M2-9QXA" else 403, json={"node_id": 1, "key": "cnk_secret", "heartbeat_every_s": 30, "protocol": 1})
        if self.revoked or request.headers.get("authorization") != "Bearer cnk_secret":
            return httpx.Response(401, json={"error": "unauthenticated"})
        if path == "/heartbeat":
            self.hb.append(body)
            cmds, self.commands = self.commands, []
            return httpx.Response(200, json={"next_in_s": 30, "config_etag": "e1", "commands": cmds})
        if path == "/config":
            if request.headers.get("if-none-match") == '"e1"':
                return httpx.Response(304)
            return httpx.Response(200, headers={"etag": '"e1"'}, json={"protocol": 1, "poll_after_s": 60, "node": {"enabled": True, "concurrency": 2, "adapters": ["rss", "html"]},
                                  "identity": IDENT, "politeness": {"domain_min_interval_s": 1, "retries": 1, "timeout_s": 5, "robots_ttl_s": 60}, "sources": []})
        if path == "/leases":
            if not self.runs:
                return httpx.Response(204)
            return httpx.Response(200, json={"runs": [self.runs.pop(0)]})
        if path.endswith("/progress"):
            return httpx.Response(200, json={"lease_until": "2026-12-18T10:00:00Z"})
        if path == "/ingest/items":
            self.ingested.append((request.headers["x-run-id"], body["items"]))
            return httpx.Response(200, json={"results": [{"external_id": i["external_id"], "status": "accepted"} for i in body["items"]]})
        if path.endswith("/complete"):
            self.completed[int(path.split("/")[2])] = body
            return httpx.Response(200, json={"status": body["status"], "cursor_advanced": body["status"] in ("done", "partial")})
        return httpx.Response(404)


def make_agent(tmp_path, factory, pages, **kw):
    settings = Settings(factory_url="https://factory.test", enroll_code="K7M2-9QXA", data_dir=tmp_path, name="n1", allow_private_hosts=True)
    def web_handler(r):
        status, headers, body = pages.get(str(r.url), (404, {}, b""))
        return httpx.Response(status, headers=headers, content=body)

    web = httpx.MockTransport(web_handler)
    return Agent(settings, transport=httpx.MockTransport(factory), fetch_transport=web, **kw)


def wait_idle(agent, timeout=5):
    end = time.time() + timeout
    while time.time() < end and agent.running:
        time.sleep(0.02)
    agent._pool and agent._pool.shutdown(wait=True)
    agent._pool = None


RUN = {"run_id": 7, "source_id": 5, "adapter": "rss", "url": "https://s.test/feed", "cursor": {}, "limits": {"max_items": 50}}


def test_enroll_saves_the_key_once_and_reuses_it(tmp_path):
    f = FakeFactory([])
    a = make_agent(tmp_path, f, {})
    a.connect()
    assert (tmp_path / "node.json").exists() and a.factory.key == "cnk_secret"
    b = make_agent(tmp_path, f, {})
    b.s.enroll_code = ""
    b.connect()
    assert b.factory.key == "cnk_secret" and sum(1 for m, p, *_ in f.log if p == "/enroll") == 1


def test_a_wrong_code_does_not_connect(tmp_path):
    a = make_agent(tmp_path, FakeFactory([]), {})
    a.s.enroll_code = "WRONG-CODE"
    with pytest.raises(PermissionError):
        a.connect()
    assert not (tmp_path / "node.json").exists()


def test_a_lease_is_collected_sent_and_completed(tmp_path):
    f = FakeFactory([RUN])
    a = make_agent(tmp_path, f, {"https://s.test/feed": ok(FEED, "application/rss+xml")})
    a.connect()
    a.tick()
    wait_idle(a)
    run_id, items = f.ingested[0]
    assert run_id == "7" and [i["external_id"] for i in items] == ["a", "b"]
    done = f.completed[7]
    assert done["status"] == "done" and done["cursor"]["since"].startswith("2026-12-15") and done["stats"]["sent"] == 2
    assert done["robots"]["decision"] == "allowed"
    assert all(proto == "1" for *_, proto in f.log) and a.fetcher.ua == IDENT["user_agent"]


def test_a_forbidden_robots_run_is_reported_as_denied_without_fetching(tmp_path):
    f = FakeFactory([RUN])
    a = make_agent(tmp_path, f, {"https://s.test/robots.txt": ok("User-agent: *\nDisallow: /\n", "text/plain"), "https://s.test/feed": ok(FEED)})
    a.connect()
    a.tick()
    wait_idle(a)
    assert f.completed[7]["status"] == "denied" and f.ingested == [] and f.completed[7]["robots"]["decision"] == "denied"


def test_a_broken_source_is_reported_as_failed_with_a_code_and_the_node_survives(tmp_path):
    f = FakeFactory([RUN, {**RUN, "run_id": 8, "adapter": "ftp"}])
    a = make_agent(tmp_path, f, {"https://s.test/feed": (503, {}, b"")})
    a.connect()
    a.tick()
    wait_idle(a)
    a.tick()
    wait_idle(a)
    assert f.completed[7]["status"] == "failed" and f.completed[7]["error"]["code"] == "http_503"
    assert f.completed[8]["error"]["code"] == "unsupported_adapter"


def test_pause_resume_and_acks_through_heartbeat(tmp_path):
    f = FakeFactory([RUN])
    f.commands = [{"id": "c1", "type": "pause"}, {"id": "c2", "type": "mystery"}]
    a = make_agent(tmp_path, f, {"https://s.test/feed": ok(FEED, "application/rss+xml")})
    a.connect()
    a.refresh_config()
    a.heartbeat()
    assert a.paused and a.tick() == 5 and f.ingested == []  # на паузе заданий не берёт
    f.commands = [{"id": "c3", "type": "resume"}]
    a.heartbeat()
    assert f.hb[-1]["acked"] == ["c1", "c2"] and not a.paused
    a.tick()
    wait_idle(a)
    assert f.completed[7]["status"] == "done"


def test_without_identity_no_leases_are_requested(tmp_path):
    f = FakeFactory([RUN])
    a = make_agent(tmp_path, f, {})
    a.connect()
    a.refresh_config()
    a.config["identity"] = {}
    a.tick()
    assert not any(p == "/leases" for _, p, *_ in f.log)


def test_revoked_key_stops_the_node(tmp_path):
    f = FakeFactory([])
    a = make_agent(tmp_path, f, {})
    a.connect()
    a.refresh_config()
    f.revoked = True
    from content_node.client import Revoked
    with pytest.raises(Revoked):
        a.heartbeat()
    a._fatal(Revoked())
    assert a.stop.is_set() and a.exit_code == 1


def test_lost_lease_abandons_the_run_quietly(tmp_path):
    f = FakeFactory([RUN])

    def lose(request):
        if request.url.path.endswith("/ingest/items"):
            return httpx.Response(409, json={"error": "lease_lost"})
        return f(request)

    a = make_agent(tmp_path, lose, {"https://s.test/feed": ok(FEED, "application/rss+xml")})
    a.connect()
    a.tick()
    wait_idle(a)
    assert 7 not in f.completed and a.counters["failed"] == 0
