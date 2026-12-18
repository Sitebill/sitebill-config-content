"""Клиент протокола узла: всё, что узел говорит фабрике (docs/NODE_PROTOCOL.md)."""
from __future__ import annotations

import httpx

from . import PROTOCOL, VERSION


class Revoked(Exception):
    """Фабрика не признаёт ключ (отозван): узел останавливается."""


class LeaseLost(Exception):
    """Аренда задания потеряна (409): задание отдали другому, его нужно бросить."""


class Upgrade(Exception):
    """Фабрика не поддерживает версию протокола узла (426)."""


class Factory:
    def __init__(self, base: str, key: str | None = None, user_agent: str | None = None, transport: httpx.BaseTransport | None = None):
        self.base = base.rstrip("/")
        self.key = key
        self.ua = user_agent or f"content-node/{VERSION}"
        self._http = httpx.Client(transport=transport, timeout=30)
        self._etag: str | None = None

    def close(self) -> None:
        self._http.close()

    def _headers(self, extra: dict | None = None) -> dict:
        h = {"X-Content-Protocol": str(PROTOCOL), "User-Agent": self.ua, "Accept": "application/json"}
        if self.key:
            h["Authorization"] = f"Bearer {self.key}"
        return {**h, **(extra or {})}

    def _call(self, method: str, path: str, json=None, headers: dict | None = None) -> httpx.Response:
        r = self._http.request(method, f"{self.base}{path}", json=json, headers=self._headers(headers))
        if r.status_code == 401:
            raise Revoked()
        if r.status_code == 426:
            raise Upgrade()
        if r.status_code == 409:
            raise LeaseLost()
        if r.status_code >= 400 and r.status_code != 403:
            r.raise_for_status()
        return r

    def enroll(self, code: str, name: str, capabilities: list[str], labels: dict) -> dict:
        r = self._call("POST", "/enroll", {"code": code, "name": name, "version": VERSION, "capabilities": capabilities, "labels": labels})
        if r.status_code == 403:
            raise PermissionError("the enrollment code is wrong or expired")
        return r.json()

    def heartbeat(self, payload: dict) -> dict:
        return self._call("POST", "/heartbeat", {"version": VERSION, **payload}).json()

    def put_secret(self, name: str, value: str) -> None:
        """Строка сессии Telegram после входа: фабрика примет её только под именем, которое назвал менеджер."""
        self._call("PUT", f"/secrets/{name}", {"value": value})

    def config(self) -> dict | None:
        """None — настройки не менялись (304)."""
        r = self._call("GET", "/config", headers={"If-None-Match": self._etag} if self._etag else None)
        if r.status_code == 304:
            return None
        self._etag = r.headers.get("etag")
        return r.json()

    def forget_etag(self) -> None:
        self._etag = None

    def leases(self, capacity: int, adapters: list[str]) -> list[dict]:
        r = self._call("POST", "/leases", {"capacity": capacity, "adapters": adapters})
        return [] if r.status_code == 204 else r.json().get("runs", [])

    def progress(self, run_id: int, fetched: int, sent: int) -> None:
        self._call("POST", f"/runs/{run_id}/progress", {"fetched": fetched, "sent": sent})

    def ingest(self, run_id: int, items: list[dict]) -> dict:
        return self._call("POST", "/ingest/items", {"items": items}, headers={"X-Run-Id": str(run_id)}).json()

    def complete(self, run_id: int, payload: dict) -> dict:
        return self._call("POST", f"/runs/{run_id}/complete", payload).json()
