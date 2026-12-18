"""Вход в Telegram-аккаунт по командам фабрики (docs/NODE_PROTOCOL.md §10): код из Telegram, при необходимости пароль.

Состояние между шагами держим в памяти (клиент Telethon живёт в отдельном потоке с event loop). Сессия на диск не пишется:
после входа строка сессии уходит фабрике как секрет, а клиент закрывается. Телефон, код и пароль в логи не попадают.
"""
from __future__ import annotations

import asyncio
import json
import logging
import threading

from .adapters import telegram as tg

log = logging.getLogger("content_node.tglogin")
STEP_TIMEOUT_S = 40


class Login:
    def __init__(self, put_secret):
        self.put_secret = put_secret  # (name, json_value) → None
        self._loop: asyncio.AbstractEventLoop | None = None
        self._thread: threading.Thread | None = None
        self._lock = threading.Lock()
        self.client = None
        self.state: dict = {}

    # ------------------------------------------------------------------ поток с event loop

    def _run(self, coro):
        with self._lock:
            if self._loop is None:
                self._loop = asyncio.new_event_loop()
                self._thread = threading.Thread(target=self._loop.run_forever, name="tg-login", daemon=True)
                self._thread.start()
        return asyncio.run_coroutine_threadsafe(coro, self._loop).result(STEP_TIMEOUT_S)

    def close(self) -> None:
        if self._loop:
            try:
                self._run(self._drop())
            except Exception:  # noqa: BLE001
                pass
            self._loop.call_soon_threadsafe(self._loop.stop)

    # ------------------------------------------------------------------ шаги

    def handle(self, type_: str, payload: dict) -> tuple[str, str | None]:
        """→ (result, detail). Исключения наружу не уходят: любой сбой превращается в код ответа."""
        if not tg.AVAILABLE:
            return "unsupported", "this node image has no Telegram support"
        try:
            return self._run(self._step(type_, payload))
        except TimeoutError:
            return "timeout", None
        except Exception as e:  # noqa: BLE001
            return self._translate(e)

    async def _step(self, type_: str, p: dict) -> tuple[str, str | None]:
        e = tg.errors
        if type_ == "tg_login_start":
            await self._drop()
            self.client = tg.make_client("", int(p["api_id"]), str(p["api_hash"]))
            await self.client.connect()
            sent = await self.client.send_code_request(str(p["phone"]))
            self.state = {"name": p["secret_name"], "phone": p["phone"], "hash": sent.phone_code_hash, "api_id": int(p["api_id"]), "api_hash": str(p["api_hash"])}
            return "code_sent", None
        if not self.client or self.state.get("name") != p.get("secret_name"):
            return "no_login", "start the login again"
        if type_ == "tg_login_code":
            try:
                await self.client.sign_in(self.state["phone"], str(p["code"]), phone_code_hash=self.state["hash"])
            except e.SessionPasswordNeededError:
                return "need_password", None
            return await self._finish()
        if type_ == "tg_login_password":
            await self.client.sign_in(password=str(p["password"]))
            return await self._finish()
        return "unknown_step", None

    async def _finish(self) -> tuple[str, str | None]:
        me = await self.client.get_me()
        if getattr(me, "bot", False):
            await self._drop()
            return "bot_account", "use a user account, not a bot"
        value = json.dumps({"api_id": self.state["api_id"], "api_hash": self.state["api_hash"], "session": self.client.session.save()})
        name = self.state["name"]
        await asyncio.get_running_loop().run_in_executor(None, self.put_secret, name, value)
        await self._drop()
        log.info("Telegram login finished, the session is saved as the secret %s", name)
        return "ok", None

    async def _drop(self) -> None:
        client, self.client, self.state = self.client, None, {}
        if client is not None:
            try:
                await client.disconnect()
            except Exception:  # noqa: BLE001
                pass

    @staticmethod
    def _translate(exc: Exception) -> tuple[str, str | None]:
        e = tg.errors
        table = [("PhoneCodeInvalidError", "bad_code"), ("PhoneCodeExpiredError", "code_expired"), ("PasswordHashInvalidError", "bad_password"),
                 ("PhoneNumberInvalidError", "bad_phone"), ("ApiIdInvalidError", "bad_api"), ("PhoneNumberBannedError", "phone_banned"),
                 ("SessionPasswordNeededError", "need_password")]
        for name, code in table:
            cls = getattr(e, name, None)
            if cls is not None and isinstance(exc, cls):
                return code, None
        if isinstance(exc, e.FloodWaitError):
            return "flood_wait", str(int(exc.seconds))
        log.warning("Telegram login failed: %s", type(exc).__name__)
        return "error", type(exc).__name__
