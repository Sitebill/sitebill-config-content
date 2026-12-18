"""Цикл узла: подключение, heartbeat, настройки, аренда заданий, команды администратора."""
from __future__ import annotations

import json
import logging
import os
import threading
import time
from concurrent.futures import ThreadPoolExecutor

import httpx

from . import VERSION
from .adapters import adapters
from .client import Factory, LeaseLost, Revoked, Upgrade
from .config import Settings
from .fetcher import Fetcher
from .runner import execute
from .tglogin import Login

log = logging.getLogger("content_node.agent")


class Agent:
    def __init__(self, settings: Settings, transport: httpx.BaseTransport | None = None, fetch_transport: httpx.BaseTransport | None = None,
                 resolver=None, sleep=time.sleep):
        self.s = settings
        self.transport, self.fetch_transport, self.resolver, self.sleep = transport, fetch_transport, resolver, sleep
        self.capabilities = sorted(adapters())
        self.stop = threading.Event()
        self.paused = False
        self.draining = False
        self.config: dict = {}
        self.fetcher: Fetcher | None = None
        self._retired: list[Fetcher] = []   # прежние сборщики: их нельзя закрывать, пока идут задания с ними
        self.factory: Factory | None = None
        self.running = 0
        self.counters = {"done": 0, "failed": 0}
        self.items = {}
        self.pending_acks: list[str] = []
        self.pending_results: list[dict] = []
        self.login: Login | None = None
        self.tg_seen: set[str] = set()  # команда входа приходит в каждом heartbeat, пока фабрика не получила ответ: второй раз её не выполняем
        self.last_error: dict[int, dict] = {}
        self.started = time.monotonic()
        self.lock = threading.Lock()
        self.exit_code = 0
        self._pool: ThreadPoolExecutor | None = None
        self._config_stale = True

    # ------------------------------------------------------------------ подключение

    @property
    def key_file(self):
        return self.s.data_dir / "node.json"

    def _load_key(self) -> str | None:
        try:
            return json.loads(self.key_file.read_text())["key"]
        except (OSError, ValueError, KeyError):
            return None

    def _save_key(self, key: str) -> None:
        self.s.data_dir.mkdir(parents=True, exist_ok=True)
        tmp = self.key_file.with_suffix(".tmp")
        tmp.write_text(json.dumps({"key": key}))
        os.chmod(tmp, 0o600)
        tmp.replace(self.key_file)

    def connect(self) -> None:
        key = self._load_key()
        self.factory = Factory(self.s.base, key, transport=self.transport)
        if key:
            return
        if not self.s.enroll_code:
            raise SystemExit("нет ключа узла и не задан ENROLL_CODE")
        try:
            answer = self.factory.enroll(self.s.enroll_code, self.s.name, self.capabilities, self.s.labels)
        except httpx.HTTPError as e:
            # Фабрика недоступна: выходим с понятным текстом, перезапуск (restart policy) повторит попытку, пока код жив.
            raise SystemExit(f"не удалось связаться с фабрикой ({type(e).__name__}); проверьте FACTORY_URL") from e
        except PermissionError as e:
            raise SystemExit(str(e)) from e
        self.factory.key = answer["key"]
        self._save_key(answer["key"])
        log.info("узел подключён, ключ сохранён в %s", self.key_file)

    # ------------------------------------------------------------------ настройки и команды

    def refresh_config(self, force: bool = False) -> None:
        if force:
            self.factory.forget_etag()
        cfg = self.factory.config()
        if cfg is None and self.fetcher:
            return
        if cfg is None:
            self.factory.forget_etag()
            cfg = self.factory.config()
        self.config = cfg or {}
        ident = self.config.get("identity") or {}
        if ident.get("user_agent"):
            self.factory.ua = ident["user_agent"]
        old = self.fetcher
        self.fetcher = Fetcher(ident, self.config.get("politeness") or {}, allow_private=self.s.allow_private_hosts,
                               transport=self.fetch_transport, resolver=self.resolver)
        if old:
            # Задания, начатые со старым сборщиком, ещё используют его соединение: закроем, когда узел освободится.
            self._retired.append(old)
        self._config_stale = False

    def _apply(self, commands: list[dict]) -> None:
        for c in commands:
            t, cid = c.get("type"), c.get("id")
            if t == "pause":
                self.paused = True
            elif t == "resume":
                self.paused = self.draining = False
            elif t == "drain":
                self.draining = True
            elif t == "reload_config":
                self._config_stale = True
            elif t == "shutdown":
                self.draining = True
                self.stop.set()
            elif t in ("tg_login_start", "tg_login_code", "tg_login_password"):
                # Ответ придёт отдельно (results): шаг входа идёт в сети, heartbeat его не ждёт. Подтверждения «ок» тут нет.
                if cid in self.tg_seen:
                    continue
                self.tg_seen.add(cid)
                threading.Thread(target=self._tg_step, args=(cid, t, c.get("payload") or {}), name="tg-step", daemon=True).start()
                continue
            else:
                log.warning("неизвестная команда %s — игнорируется", t)
            if cid:
                self.pending_acks.append(cid)

    def _tg_step(self, cid: str, type_: str, payload: dict) -> None:
        if self.login is None:
            self.login = Login(self.factory.put_secret)
        result, detail = self.login.handle(type_, payload)
        with self.lock:
            self.pending_results.append({"id": cid, "result": result, **({"detail": detail} if detail else {})})

    # ------------------------------------------------------------------ heartbeat

    def heartbeat(self) -> int:
        with self.lock:
            run_snapshot = dict(self.counters)
            self.counters.update(done=0, failed=0)
            items = dict(self.items)
            self.items = {}
        metrics = self.fetcher.metrics.snapshot_and_reset() if self.fetcher else {}
        metrics.update(window_s=30, runs=run_snapshot, items=items, queue_depth=0)
        acks, self.pending_acks = self.pending_acks, []
        with self.lock:
            results, self.pending_results = self.pending_results, []
        payload = {"uptime_s": int(time.monotonic() - self.started), "concurrency": self._concurrency(), "running": self.running,
                   "capabilities": self.capabilities, "metrics": metrics, "acked": acks, "results": results}
        try:
            answer = self.factory.heartbeat(payload)
        except Exception:
            self.pending_acks = acks + self.pending_acks  # подтверждения не теряем, если связи не было
            with self.lock:
                self.pending_results = results + self.pending_results
            raise
        self._apply(answer.get("commands", []))
        self._touch_health()
        return int(answer.get("next_in_s", 30))

    def _touch_health(self) -> None:
        try:
            (self.s.data_dir / "alive").write_text(str(int(time.time())))
        except OSError:
            pass

    def _heartbeat_loop(self) -> None:
        delay = 0
        while not self.stop.wait(delay):
            try:
                delay = max(15, min(120, self.heartbeat()))
            except (Revoked, Upgrade) as e:
                self._fatal(e)
            except Exception as e:  # noqa: BLE001
                log.warning("heartbeat не прошёл: %s", type(e).__name__)
                delay = 30

    def _fatal(self, e: Exception) -> None:
        log.error("фабрика не принимает узел (%s): останавливаюсь", type(e).__name__)
        self.exit_code = 1
        self.stop.set()

    # ------------------------------------------------------------------ задания

    def _concurrency(self) -> int:
        return int((self.config.get("node") or {}).get("concurrency", 1))

    def _allowed_adapters(self) -> list[str]:
        allowed = (self.config.get("node") or {}).get("adapters") or self.capabilities
        return [a for a in allowed if a in self.capabilities]

    def _work(self, run: dict) -> None:
        try:
            execute(run, self.factory, self.fetcher, self.items)
            with self.lock:
                self.counters["done"] += 1
        except LeaseLost:
            log.warning("run %s: аренда потеряна, задание брошено", run.get("run_id"))
        except (Revoked, Upgrade) as e:
            self._fatal(e)
        except Exception:  # noqa: BLE001
            log.exception("run %s: не удалось завершить", run.get("run_id"))
            with self.lock:
                self.counters["failed"] += 1
        finally:
            with self.lock:
                self.running -= 1

    def tick(self) -> int:
        """Один проход основного цикла. Возвращает, сколько секунд ждать до следующего."""
        if self._config_stale or self.fetcher is None:
            self.refresh_config(force=self._config_stale and self.fetcher is not None)
        if self._retired and not self.running:
            for f in self._retired:
                f.close()
            self._retired.clear()
        node = self.config.get("node") or {}
        ident = self.config.get("identity") or {}
        free = max(0, self._concurrency() - self.running)
        if not node.get("enabled", True) or self.paused or self.draining or not ident.get("user_agent") or not free:
            return 5
        runs = self.factory.leases(free, self._allowed_adapters())
        for run in runs:
            with self.lock:
                self.running += 1
            if self._pool is None:
                self._pool = ThreadPoolExecutor(max_workers=max(1, self._concurrency()), thread_name_prefix="run")
            self._pool.submit(self._work, run)
        return 1 if runs else 10

    def run(self) -> int:
        self.connect()
        threading.Thread(target=self._heartbeat_loop, daemon=True, name="heartbeat").start()
        last_cfg = 0.0
        while not self.stop.is_set():
            try:
                if time.monotonic() - last_cfg > int(self.config.get("poll_after_s", 60)):
                    self.refresh_config()
                    last_cfg = time.monotonic()
                wait = self.tick()
            except (Revoked, Upgrade) as e:
                self._fatal(e)
                break
            except Exception as e:  # noqa: BLE001
                log.warning("цикл заданий: %s", type(e).__name__)
                wait = 15
            self.stop.wait(wait)
        if self._pool:
            self._pool.shutdown(wait=True, cancel_futures=False)
        return self.exit_code
