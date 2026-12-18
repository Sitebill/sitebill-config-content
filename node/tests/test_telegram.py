import asyncio
import json
from datetime import datetime, timedelta, timezone
from types import SimpleNamespace as NS

import pytest

pytest.importorskip("telethon")

from telethon import errors  # noqa: E402

from content_node.adapters import Context, telegram as tg  # noqa: E402
from content_node.fetcher import FetchError  # noqa: E402
from content_node.tglogin import Login  # noqa: E402

NOW = datetime(2026, 12, 18, 10, 0, tzinfo=timezone.utc)
SECRET = {"tg_main": {"value": json.dumps({"api_id": 1, "api_hash": "a" * 32, "session": "S"}), "version": 1}}


def msg(i, text="Текст сообщения", grouped=None, **kw):
    return NS(id=i, message=text, date=NOW + timedelta(minutes=i), grouped_id=grouped, action=kw.get("action"), fwd_from=kw.get("fwd_from"),
              forward=kw.get("forward"), edit_date=kw.get("edit_date"))


class FakeClient:
    def __init__(self, messages, entity=None, authorized=True, flood=None):
        self.messages, self.authorized, self.flood = messages, authorized, list(flood or [])
        self.entity = entity or NS(id=777, title="Новости побережья", broadcast=True, noforwards=False)
        self.calls = []

    async def connect(self): self.calls.append("connect")
    async def disconnect(self): self.calls.append("disconnect")
    async def is_user_authorized(self): return self.authorized
    async def get_entity(self, name):
        self.calls.append(("entity", name))
        return self.entity

    async def iter_messages(self, entity, reverse=True, limit=None, wait_time=None, min_id=0, offset_date=None):
        self.calls.append(("iter", min_id, offset_date, wait_time))
        n = 0
        for m in self.messages:
            if m.id <= min_id or (offset_date and m.date <= offset_date):
                continue
            if self.flood:
                raise errors.FloodWaitError(request=None, capture=self.flood.pop(0))
            if limit is not None and n >= limit:
                return
            n += 1
            yield m


@pytest.fixture
def run(monkeypatch):
    def go(client, cursor=None, config=None, max_items=50):
        monkeypatch.setattr(tg, "make_client", lambda *a, **k: client)
        slept = []

        async def sleep(s): slept.append(s)
        monkeypatch.setattr(tg, "_sleep", sleep)
        ctx = Context(url="https://t.me/news", cursor=cursor or {}, max_items=max_items, fetcher=None, config={"channel": "@news", **(config or {})}, secrets=SECRET)
        result = tg.fetch(ctx)
        return result, slept
    return go


def test_messages_become_posts_with_a_link_and_the_cursor_moves(run):
    c = FakeClient([msg(1, "Первое"), msg(2, ""), msg(3, "Третье", edit_date=NOW)])
    r, _ = run(c, cursor={"last_id": 0}, config={"backfill_days": 7})
    assert [i["text"] for i in r.items] == ["Первое", "Третье"]
    i = r.items[0]
    assert i["url"] == "https://t.me/news/1" and i["kind"] == "post" and i["origin"] == {"name": "Новости побережья", "type": "social"} and i["collection_method"] == "api"
    assert r.items[1]["updated_at"] and r.cursor == {"last_id": 3} and r.stats["skipped"] == 1 and not r.partial
    assert "disconnect" in c.calls and c.calls[-1] == "disconnect"


def test_a_cursor_reads_only_newer_messages_and_the_first_run_uses_the_backfill_window(run):
    c = FakeClient([msg(1), msg(2), msg(3)])
    r, _ = run(c, cursor={"last_id": 2})
    assert [i["url"] for i in r.items] == ["https://t.me/news/3"]
    assert ("iter", 2, None, 3) in c.calls   # min_id курсора и пауза между запросами по умолчанию 3 с

    c2 = FakeClient([msg(1)])
    run(c2, config={"backfill_days": 7, "min_interval_s": 9})
    kind = [x for x in c2.calls if isinstance(x, tuple) and x[0] == "iter"][0]
    assert kind[1] == 0 and kind[2] is not None and kind[3] == 9


def test_an_album_is_one_item_with_the_caption_and_forwards_are_marked(run):
    fwd = NS(from_name=None, channel_post=55)
    src = NS(title="Источник", username="origin")
    c = FakeClient([msg(10, "", grouped=5), msg(11, "Подпись к альбому", grouped=5), msg(12, "Репост", fwd_from=fwd, forward=NS(chat=src))])
    r, _ = run(c)
    assert len(r.items) == 2 and r.items[0]["text"] == "Подпись к альбому" and r.items[0]["url"].endswith("/10")
    assert r.items[1]["forwarded_from"] == {"name": "Источник", "url": "https://t.me/origin/55"}


def test_service_messages_are_skipped_and_the_limit_keeps_whole_groups(run):
    c = FakeClient([msg(1, action=object()), *[msg(i, f"П{i}") for i in range(2, 40)]])
    r, _ = run(c, max_items=5)
    assert len(r.items) == 5 and r.partial and r.cursor == {"last_id": 6}      # группы 2..6; остальное — в следующем запуске
    again, _ = run(FakeClient([msg(i, f"П{i}") for i in range(2, 40)]), cursor=r.cursor, max_items=5)
    assert [i["url"].rsplit("/", 1)[1] for i in again.items] == ["7", "8", "9", "10", "11"]


def test_protected_private_and_not_a_channel_are_refused_with_codes(run):
    for entity, code in [(NS(id=1, title="x", broadcast=True, noforwards=True), "protected_channel"), (NS(id=1, title="x", broadcast=False, noforwards=False), "bad_source")]:
        with pytest.raises(FetchError) as e:
            run(FakeClient([msg(1)], entity=entity))
        assert e.value.code == code
    with pytest.raises(FetchError) as e:
        run(FakeClient([msg(1)], authorized=False))
    assert e.value.code == "auth_failed"


def test_a_dead_session_and_a_missing_secret_are_auth_failures(monkeypatch):
    class Dead(FakeClient):
        async def get_entity(self, name): raise errors.AuthKeyUnregisteredError(request=None)

    monkeypatch.setattr(tg, "make_client", lambda *a, **k: Dead([]))
    with pytest.raises(FetchError) as e:
        tg.fetch(Context(url="u", cursor={}, max_items=5, fetcher=None, config={"channel": "news"}, secrets=SECRET))
    assert e.value.code == "auth_failed"
    with pytest.raises(FetchError) as e:
        tg.fetch(Context(url="u", cursor={}, max_items=5, fetcher=None, config={"channel": "news"}, secrets={}))
    assert e.value.code == "auth_failed"


def test_flood_wait_is_waited_out_and_reported_but_never_for_long(run):
    c = FakeClient([msg(1), msg(2)], flood=[30])
    r, slept = run(c)
    assert slept == [30] and r.stats["flood_wait_s"] == 30 and len(r.items) == 2

    c2 = FakeClient([msg(1)], flood=[900])
    r2, slept2 = run(c2)
    assert slept2 == [] and r2.partial and r2.stats["flood_wait_s"] == 900 and r2.items == []


# ---------------------------------------------------------------- вход

class LoginClient:
    def __init__(self, need_password=False, bad_code=False, bot=False):
        self.need_password, self.bad_code, self.bot = need_password, bad_code, bot
        self.session = NS(save=lambda: "SESSION-STRING")
        self.signed = []
        self.closed = False

    async def connect(self): pass
    async def disconnect(self): self.closed = True
    async def send_code_request(self, phone): return NS(phone_code_hash="H1")
    async def get_me(self): return NS(bot=self.bot)

    async def sign_in(self, phone=None, code=None, phone_code_hash=None, password=None):
        self.signed.append((phone, code, phone_code_hash, password))
        if password is None and self.bad_code:
            raise errors.PhoneCodeInvalidError(request=None)
        if password is None and self.need_password:
            raise errors.SessionPasswordNeededError(request=None)
        if password == "wrong":
            raise errors.PasswordHashInvalidError(request=None)


START = {"secret_name": "tg_main", "api_id": 1, "api_hash": "a" * 32, "phone": "+79991234567"}


def login_with(monkeypatch, client):
    saved = []
    monkeypatch.setattr(tg, "make_client", lambda *a, **k: client)
    lg = Login(lambda name, value: saved.append((name, json.loads(value))))
    return lg, saved


def test_login_without_a_password_saves_the_session_as_a_secret(monkeypatch):
    c = LoginClient()
    lg, saved = login_with(monkeypatch, c)
    assert lg.handle("tg_login_start", START) == ("code_sent", None)
    assert lg.handle("tg_login_code", {"secret_name": "tg_main", "code": "12345"}) == ("ok", None)
    assert c.signed == [("+79991234567", "12345", "H1", None)]
    assert saved == [("tg_main", {"api_id": 1, "api_hash": "a" * 32, "session": "SESSION-STRING"})] and c.closed
    assert lg.handle("tg_login_code", {"secret_name": "tg_main", "code": "1"})[0] == "no_login"   # состояние стёрто
    lg.close()


def test_two_step_verification_and_wrong_answers(monkeypatch):
    c = LoginClient(need_password=True)
    lg, saved = login_with(monkeypatch, c)
    lg.handle("tg_login_start", START)
    assert lg.handle("tg_login_code", {"secret_name": "tg_main", "code": "12345"}) == ("need_password", None)
    assert lg.handle("tg_login_password", {"secret_name": "tg_main", "password": "wrong"}) == ("bad_password", None)
    assert saved == []
    assert lg.handle("tg_login_password", {"secret_name": "tg_main", "password": "right"}) == ("ok", None) and len(saved) == 1
    lg.close()

    lg2, _ = login_with(monkeypatch, LoginClient(bad_code=True))
    lg2.handle("tg_login_start", START)
    assert lg2.handle("tg_login_code", {"secret_name": "tg_main", "code": "00000"}) == ("bad_code", None)
    lg2.close()


def test_a_bot_account_is_refused_and_a_foreign_secret_name_is_not_continued(monkeypatch):
    lg, saved = login_with(monkeypatch, LoginClient(bot=True))
    lg.handle("tg_login_start", START)
    assert lg.handle("tg_login_code", {"secret_name": "other", "code": "12345"})[0] == "no_login"
    assert lg.handle("tg_login_code", {"secret_name": "tg_main", "code": "12345"})[0] == "bot_account" and saved == []
    lg.close()


# ---------------------------------------------------------------- агент

def test_the_agent_runs_a_login_step_once_and_reports_the_result_in_the_next_heartbeat(tmp_path, monkeypatch):
    from tests.test_agent import FakeFactory, make_agent

    f = FakeFactory([])
    cmd = {"id": "c9", "type": "tg_login_start", "payload": START}
    f.commands = [cmd]
    monkeypatch.setattr(tg, "make_client", lambda *a, **k: LoginClient())
    a = make_agent(tmp_path, f, {})
    a.connect()
    a.heartbeat()
    import time as t
    for _ in range(100):
        if a.pending_results:
            break
        t.sleep(0.05)
    f.commands = [cmd]           # фабрика отдаёт команду снова, пока не получила ответ: второй раз узел её не выполняет
    a.heartbeat()
    assert f.hb[-1]["results"] == [{"id": "c9", "result": "code_sent"}] and "c9" not in f.hb[-1]["acked"]
    a.heartbeat()
    assert f.hb[-1]["results"] == [] and a.pending_results == []
    a.login.close()


def test_telegram_is_advertised_only_when_telethon_is_installed(monkeypatch):
    from content_node.adapters import adapters

    assert "telegram" in adapters()
    monkeypatch.setattr(tg, "AVAILABLE", False)
    assert "telegram" not in adapters()
