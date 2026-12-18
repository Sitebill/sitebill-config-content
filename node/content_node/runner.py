"""Одно задание: собрать адаптером, передать фабрике пачками, завершить. Тексты материалов в логи не попадают."""
from __future__ import annotations

import json
import logging
import time

from .adapters import Context, adapters
from .client import Factory, LeaseLost
from .fetcher import Denied, FetchError, Fetcher

log = logging.getLogger("content_node.runner")

BATCH_ITEMS = 100
BATCH_BYTES = 1_500_000  # приём отвечает 413 после 2 МБ — оставляем запас на служебные поля


def batches(items: list[dict]):
    cur, size = [], 0
    for it in items:
        n = len(json.dumps(it, ensure_ascii=False).encode())
        if cur and (len(cur) >= BATCH_ITEMS or size + n > BATCH_BYTES):
            yield cur
            cur, size = [], 0
        cur.append(it)
        size += n
    if cur:
        yield cur


def execute(run: dict, factory: Factory, fetcher: Fetcher, counters: dict) -> None:
    """Выполняет задание до конца. LeaseLost пробрасывается наверх: задание бросаем без complete."""
    run_id, name = run["run_id"], run["adapter"]
    started = time.monotonic()
    fetched = {"sent": 0}

    def progress(n: int) -> None:
        factory.progress(run_id, n, fetched["sent"])

    host = None
    try:
        fn = adapters().get(name)
        if fn is None:
            raise FetchError("unsupported_adapter", f"adapter {name} is not available on this node")
        ctx = Context(url=run["url"], cursor=run.get("cursor") or {}, max_items=int((run.get("limits") or {}).get("max_items", 50)), fetcher=fetcher,
                      config=run.get("adapter_config") or {}, secrets=run.get("secrets") or {}, progress=progress)
        result = fn(ctx)

        totals = {"accepted": 0, "updated": 0, "duplicate": 0, "stale": 0, "rejected": 0}
        for chunk in batches(result.items):
            answer = factory.ingest(run_id, chunk)
            fetched["sent"] += len(chunk)
            for r in answer.get("results", []):
                totals[r.get("status", "rejected")] = totals.get(r.get("status", "rejected"), 0) + 1
            factory.progress(run_id, len(result.items), fetched["sent"])
        for k in ("accepted", "duplicate", "rejected"):
            counters[k] = counters.get(k, 0) + totals.get(k, 0)
        counters["sent"] = counters.get("sent", 0) + fetched["sent"]

        status = "partial" if result.partial else "done"
        done = _complete(factory, run_id, fetcher, {
            "status": status, "cursor": result.cursor,
            "stats": {"fetched": result.stats.get("fetched", len(result.items)), "sent": fetched["sent"], "skipped": result.stats.get("skipped", 0),
                      **({"flood_wait_s": result.stats["flood_wait_s"]} if result.stats.get("flood_wait_s") else {}),
                      "duration_ms": int((time.monotonic() - started) * 1000), "http": dict(fetcher.metrics.http)},
        }, host_of(run["url"]))
        log.info("run %s %s: sent=%s accepted=%s duplicate=%s rejected=%s cursor_advanced=%s", run_id, status, fetched["sent"],
                 totals["accepted"], totals["duplicate"], totals["rejected"], done.get("cursor_advanced"))
    except LeaseLost:
        raise
    except Denied as e:
        log.warning("run %s denied by robots.txt of %s", run_id, e.host)
        _complete(factory, run_id, fetcher, {"status": "denied", "stats": {"sent": fetched["sent"]}}, e.host)
    except FetchError as e:
        log.warning("run %s failed: %s", run_id, e.code)
        _complete(factory, run_id, fetcher, {"status": "failed", "stats": {"sent": fetched["sent"]}, "error": {"code": e.code, "message": str(e)[:500]}}, host_of(run["url"]))
    except Exception as e:  # noqa: BLE001 — любое непредвиденное: задание завершается как failed, узел живёт дальше
        log.exception("run %s crashed", run_id)
        _complete(factory, run_id, fetcher, {"status": "failed", "stats": {"sent": fetched["sent"]}, "error": {"code": "internal", "message": type(e).__name__}}, host_of(run["url"]))


def host_of(url: str) -> str:
    from urllib.parse import urlsplit

    return urlsplit(url).netloc


def _complete(factory: Factory, run_id: int, fetcher: Fetcher, payload: dict, host: str) -> dict:
    info = fetcher.robots_info.get(host)
    if info:
        payload["robots"] = info
    return factory.complete(run_id, payload)
