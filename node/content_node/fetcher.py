"""Вежливый загрузчик чужих страниц: robots.txt, паузы по домену, повторы, защита от SSRF, счётчики для heartbeat."""
from __future__ import annotations

import logging
import re
import threading
import time
from dataclasses import dataclass, field
from datetime import datetime, timezone
from urllib import robotparser
from urllib.parse import urljoin, urlsplit

import httpx

from . import netguard

log = logging.getLogger("content_node.fetcher")

MAX_BYTES = 5 * 1024 * 1024
MAX_REDIRECTS = 5
MAX_CRAWL_DELAY = 60.0
RETRY_STATUS = {429, 502, 503, 504}


class FetchError(Exception):
    """Сбой сбора. code уходит фабрике как error.code (без текстов материалов)."""

    def __init__(self, code: str, message: str = ""):
        super().__init__(message or code)
        self.code = code


class Denied(FetchError):
    """robots.txt запрещает путь: источник встанет на паузу, пока человек не разберётся."""

    def __init__(self, host: str, url: str):
        super().__init__("robots_denied", f"robots.txt of {host} forbids {url}")
        self.host = host


@dataclass
class Fetched:
    url: str
    status: int
    headers: httpx.Headers
    content: bytes

    @property
    def text(self) -> str:
        ctype = self.headers.get("content-type", "")
        enc = "utf-8"
        if "charset=" in ctype:
            enc = ctype.split("charset=")[-1].split(";")[0].strip().strip('"') or "utf-8"
        else:
            # Без charset в заголовке смотрим <meta charset> в начале страницы; иначе считаем UTF-8.
            m = re.search(rb"<meta[^>]+charset=[\"']?([A-Za-z0-9_-]+)", self.content[:4096], re.I)
            if m:
                enc = m.group(1).decode("ascii")
        try:
            return self.content.decode(enc, errors="replace")
        except LookupError:
            return self.content.decode("utf-8", errors="replace")


@dataclass
class Metrics:
    http: dict = field(default_factory=lambda: {"2xx": 0, "3xx": 0, "4xx": 0, "5xx": 0, "timeouts": 0})
    robots: dict = field(default_factory=lambda: {"allowed": 0, "denied": 0, "unavailable": 0})
    latencies: list = field(default_factory=list)

    def snapshot_and_reset(self) -> dict:
        lat = sorted(self.latencies)
        snap = {
            "http": dict(self.http), "robots": dict(self.robots),
            "latency_ms": {"p50": lat[len(lat) // 2] if lat else 0, "p95": lat[min(len(lat) - 1, int(len(lat) * 0.95))] if lat else 0},
        }
        self.__init__()
        return snap


@dataclass
class _Robots:
    parser: robotparser.RobotFileParser | None  # None — «разрешено всё» (robots.txt нет)
    delay: float | None
    fetched_at: float


class Fetcher:
    def __init__(self, identity: dict, politeness: dict, allow_private: bool = False, transport: httpx.BaseTransport | None = None,
                 sleep=time.sleep, clock=time.monotonic, resolver=None):
        self.ua = identity.get("user_agent") or "content-node"
        self.token = self.ua.split("/")[0].split()[0]
        self.interval = float(politeness.get("domain_min_interval_s", 5))
        self.retries = int(politeness.get("retries", 3))
        self.timeout = float(politeness.get("timeout_s", 20))
        self.robots_ttl = float(politeness.get("robots_ttl_s", 86400))
        self.allow_private = allow_private
        self.metrics = Metrics()
        self._client = httpx.Client(transport=transport, timeout=self.timeout, follow_redirects=False,
                                    headers={"User-Agent": self.ua, "Accept-Encoding": "gzip, deflate"})
        self._sleep, self._clock, self._resolver = sleep, clock, resolver
        self._robots: dict[str, _Robots] = {}
        self._next_at: dict[str, float] = {}
        self._lock = threading.Lock()
        self.robots_info: dict[str, dict] = {}

    def close(self) -> None:
        self._client.close()

    # ------------------------------------------------------------------ robots

    def _origin(self, url: str) -> str:
        p = urlsplit(url)
        return f"{p.scheme}://{p.netloc}"

    def _robots_for(self, url: str) -> _Robots:
        origin = self._origin(url)
        cached = self._robots.get(origin)
        if cached and self._clock() - cached.fetched_at < self.robots_ttl:
            return cached
        host = urlsplit(url).netloc
        try:
            r = self._request(f"{origin}/robots.txt", accept="text/plain,*/*;q=0.5", for_robots=True)
        except FetchError as e:
            if e.code.startswith("http_5") or e.code in {"timeout", "network"}:
                self.metrics.robots["unavailable"] += 1
                self.robots_info[host] = {"host": host, "decision": "unavailable", "checked_at": _now()}
                # RFC 9309: при недоступном robots.txt считаем всё запрещённым, но это не «запрет сайта» — источник не встаёт на паузу.
                raise FetchError("robots_unavailable", f"robots.txt of {host} is unavailable") from e
            raise
        if 400 <= r.status < 500:
            entry = _Robots(None, None, self._clock())  # файла нет — можно всё
        else:
            rp = robotparser.RobotFileParser()
            rp.parse(r.text.splitlines())
            delay = rp.crawl_delay(self.token)
            entry = _Robots(rp, float(delay) if delay else None, self._clock())
        self._robots[origin] = entry
        return entry

    def allowed(self, url: str) -> bool:
        entry = self._robots_for(url)
        host = urlsplit(url).netloc
        ok = entry.parser is None or entry.parser.can_fetch(self.token, url)
        self.metrics.robots["allowed" if ok else "denied"] += 1
        self.robots_info[host] = {"host": host, "decision": "allowed" if ok else "denied", "crawl_delay_s": entry.delay, "checked_at": _now()}
        return ok

    # ------------------------------------------------------------------ запросы

    def get(self, url: str, accept: str = "*/*", headers: dict | None = None, check_robots: bool = True) -> Fetched:
        """GET с проверкой robots.txt на каждом шаге редиректа. Denied — путь запрещён; FetchError — сбой."""
        current = url
        for _ in range(MAX_REDIRECTS + 1):
            self._check_scheme(current)
            if check_robots and not self.allowed(current):
                raise Denied(urlsplit(current).netloc, current)
            r = self._request(current, accept=accept, headers=headers)
            if r.status in (301, 302, 303, 307, 308) and r.headers.get("location"):
                current = urljoin(current, r.headers["location"])
                continue
            if r.status == 401:
                raise FetchError("auth_failed", "the source rejected the credentials")
            if r.status >= 400:
                raise FetchError(f"http_{r.status}")
            return r
        raise FetchError("too_many_redirects")

    def _check_scheme(self, url: str) -> None:
        if urlsplit(url).scheme not in ("http", "https") or not urlsplit(url).hostname:
            raise FetchError("bad_url", "only http and https addresses are allowed")

    def _throttle(self, host: str, delay: float | None) -> None:
        # Пауза по домену общая для всех потоков узла: резервируем слот под замком, ждём вне него.
        with self._lock:
            now = self._clock()
            wait = max(0.0, self._next_at.get(host, 0.0) - now)
            gap = min(MAX_CRAWL_DELAY, max(self.interval, delay or 0.0))
            self._next_at[host] = now + wait + gap
        if wait:
            self._sleep(wait)

    def _request(self, url: str, accept: str, headers: dict | None = None, for_robots: bool = False) -> Fetched:
        parts = urlsplit(url)
        host = parts.netloc
        if not self.allow_private:
            try:
                kwargs = {"resolver": self._resolver} if self._resolver else {}
                netguard.check_host(parts.hostname or "", **kwargs)
            except netguard.BlockedHost as e:
                raise FetchError("blocked_host", f"{parts.hostname} is not a public address") from e
        cached = self._robots.get(self._origin(url))
        delay = cached.delay if cached else None
        last: FetchError | None = None
        for attempt in range(self.retries + 1):
            self._throttle(host, delay)
            started = self._clock()
            try:
                r = self._stream(url, accept, headers)
            except httpx.TimeoutException:
                self.metrics.http["timeouts"] += 1
                last = FetchError("timeout")
            except httpx.HTTPError:
                last = FetchError("network")
            else:
                self.metrics.latencies.append(int((self._clock() - started) * 1000))
                self.metrics.http[f"{r.status // 100}xx"] = self.metrics.http.get(f"{r.status // 100}xx", 0) + 1
                if r.status not in RETRY_STATUS:
                    return r
                last = FetchError(f"http_{r.status}")
                retry_after = r.headers.get("retry-after", "")
                if retry_after.isdigit():
                    self._sleep(min(60, int(retry_after)))
            if attempt < self.retries:
                self._sleep(min(30, 2 ** attempt))
        assert last is not None
        raise last

    def _stream(self, url: str, accept: str, headers: dict | None) -> Fetched:
        h = {"Accept": accept, **(headers or {})}
        with self._client.stream("GET", url, headers=h) as resp:
            chunks, size = [], 0
            for chunk in resp.iter_bytes():
                size += len(chunk)
                if size > MAX_BYTES:
                    raise FetchError("too_large", "response is larger than 5 MB")
                chunks.append(chunk)
            return Fetched(url=str(resp.url), status=resp.status_code, headers=resp.headers, content=b"".join(chunks))


def _now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")
