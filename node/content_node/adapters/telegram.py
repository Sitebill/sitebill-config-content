"""Telegram (MTProto, Telethon): чтение публичного канала от имени отдельного аккаунта (docs/NODE_PROTOCOL.md §10).

Правила, которые код держит сам, а не оставляет настройкам:
  * только чтение: ни одного запроса на запись, вступление, реакцию или ответ;
  * только канал из источника: диалоги аккаунта не обходятся, каналы не ищутся;
  * защищённый канал (noforwards) не собирается — источник встаёт на паузу с кодом protected_channel;
  * между запросами пауза min_interval_s; FloodWait — ждём ровно сколько сказал Telegram и сообщаем в stats.flood_wait_s.

adapter_config: {"channel": "name", "min_interval_s": 3, "backfill_days": 7}; курсор — {"last_id": id последнего прочитанного сообщения}.
Секрет — JSON {"api_id", "api_hash", "session"}, который узел сам сохранил после входа (tglogin.py).
"""
from __future__ import annotations

import asyncio
import json
from datetime import datetime, timedelta, timezone

from ..fetcher import FetchError
from . import Context, Result, external_id

try:  # адаптер включается, только если установлен telethon (образ content-node-telegram)
    from telethon import TelegramClient, errors
    from telethon.sessions import StringSession
except ImportError:  # pragma: no cover
    TelegramClient = errors = StringSession = None

AVAILABLE = TelegramClient is not None
MAX_FLOOD_WAIT_S = 120  # дольше не ждём в рамках одного задания: сообщаем и продолжим в следующем запуске
EXTRA_MESSAGES = 10     # запас, чтобы не разрезать альбом на границе пачки


def make_client(session: str, api_id: int, api_hash: str):
    """Отдельная функция, чтобы тесты подменяли клиента."""
    return TelegramClient(StringSession(session), api_id, api_hash, device_model="content-node", app_version="content-node",
                          flood_sleep_threshold=0)  # FloodWait обрабатываем сами: и ждём, и отчитываемся


async def _sleep(seconds: float) -> None:  # подменяется в тестах
    await asyncio.sleep(seconds)


def _credentials(ctx: Context) -> dict:
    raw = next((s.get("value") for s in ctx.secrets.values() if s.get("value")), None)
    try:
        data = json.loads(raw or "")
        return {"api_id": int(data["api_id"]), "api_hash": str(data["api_hash"]), "session": str(data["session"])}
    except (ValueError, KeyError, TypeError) as e:
        raise FetchError("auth_failed", "the Telegram session secret is missing or malformed") from e


def fetch(ctx: Context) -> Result:
    if not AVAILABLE:
        raise FetchError("unsupported_adapter", "this node image has no Telegram support")
    return asyncio.run(_fetch(ctx))


async def _fetch(ctx: Context) -> Result:
    cfg = ctx.config
    channel = str(cfg.get("channel") or "").lstrip("@")
    if not channel:
        raise FetchError("bad_config", "the channel is not set")
    pause = max(1, min(60, int(cfg.get("min_interval_s", 3))))
    backfill = max(0, min(60, int(cfg.get("backfill_days", 7))))
    cred = _credentials(ctx)
    client = make_client(cred["session"], cred["api_id"], cred["api_hash"])
    stats = {"flood_wait_s": 0}
    try:
        await client.connect()
        if not await client.is_user_authorized():
            raise FetchError("auth_failed", "the Telegram session is no longer valid, log in again")
        entity = await _entity(client, channel)
        if getattr(entity, "noforwards", False):
            raise FetchError("protected_channel", "the channel forbids copying its content")
        if not getattr(entity, "broadcast", False):
            raise FetchError("bad_source", "the address is not a channel")
        messages, partial = await _read(client, entity, ctx, pause, backfill, stats)
    except FetchError:
        raise
    except Exception as e:  # noqa: BLE001
        raise _translate(e) from e
    finally:
        try:
            await client.disconnect()
        except Exception:  # noqa: BLE001
            pass

    items, skipped, last_id, more = _items(messages, entity, channel, ctx.max_items)
    cursor = {"last_id": max(last_id, int(ctx.cursor.get("last_id", 0)))}
    return Result(items=items, cursor=cursor, partial=partial or more, stats={"fetched": len(items), "skipped": skipped, **{k: v for k, v in stats.items() if v}})


async def _entity(client, channel: str):
    try:
        return await client.get_entity(channel)
    except (errors.UsernameNotOccupiedError, errors.UsernameInvalidError, ValueError) as e:
        raise FetchError("not_found", "the channel does not exist") from e


async def _read(client, entity, ctx: Context, pause: int, backfill: int, stats: dict):
    """Сообщения после курсора (или за backfill_days), от старых к новым; FloodWait ждём, но не дольше MAX_FLOOD_WAIT_S."""
    last_id = int(ctx.cursor.get("last_id", 0))
    limit = ctx.max_items + EXTRA_MESSAGES
    kw = {"min_id": last_id} if last_id else {"offset_date": datetime.now(timezone.utc) - timedelta(days=backfill)}
    out: list = []
    for attempt in (1, 2):
        try:
            async for m in client.iter_messages(entity, reverse=True, limit=limit - len(out), wait_time=pause, **({"min_id": out[-1].id} if out else kw)):
                out.append(m)
                ctx.progress(len(out))
            return out, False
        except errors.FloodWaitError as e:
            stats["flood_wait_s"] += int(e.seconds)
            if attempt == 2 or e.seconds > MAX_FLOOD_WAIT_S:
                return out, True  # то, что успели прочитать, отдаём; остальное — в следующем запуске
            await _sleep(e.seconds)
    return out, True


def _items(messages: list, entity, channel: str, max_items: int) -> tuple[list, int, int, bool]:
    """Сообщение → материал; альбом (общий grouped_id) — один материал. Лишнее сверх max_items отсекается по границе группы."""
    groups: list[list] = []
    for m in messages:
        if getattr(m, "action", None) is not None:  # служебное сообщение
            continue
        if groups and m.grouped_id and groups[-1][0].grouped_id == m.grouped_id:
            groups[-1].append(m)
        else:
            groups.append([m])
    # Прочитали всё, что было после курсора, или упёрлись в предел? Во втором случае последний альбом мог оборваться — его не берём.
    truncated = len(messages) >= max_items + EXTRA_MESSAGES
    if truncated and len(groups) <= max_items and groups and groups[-1][0].grouped_id:
        groups.pop()
    kept = groups[:max_items]
    more = truncated or len(groups) > max_items
    # Курсор — по последнему принятому сообщению; если всё прочитано, то по последнему вообще (пустые и служебные не тормозят).
    last_id = kept[-1][-1].id if (kept and more) else (messages[-1].id if messages else 0)
    items, skipped = [], 0
    title = (getattr(entity, "title", None) or channel)[:200]
    for g in kept:
        text = next((m.message for m in g if (m.message or "").strip()), "")
        if not text.strip():
            skipped += 1
            continue
        first = g[0]
        item = {
            "external_id": external_id(f"tg:{entity.id}:{first.id}"), "kind": "post", "text": text.strip(), "url": f"https://t.me/{channel}/{first.id}",
            "collection_method": "api", "origin": {"name": title, "type": "social"},
        }
        if first.date:
            item["published_at"] = first.date.astimezone(timezone.utc).isoformat()
        edited = max((m.edit_date for g2 in [g] for m in g2 if m.edit_date), default=None)
        if edited:
            item["updated_at"] = edited.astimezone(timezone.utc).isoformat()
        fwd = _forwarded(first)
        if fwd:
            item["forwarded_from"] = fwd
        items.append(item)
    return items, skipped, last_id, more


def _forwarded(m) -> dict | None:
    f = getattr(m, "fwd_from", None)
    if f is None:
        return None
    src = getattr(getattr(m, "forward", None), "chat", None)
    name = getattr(f, "from_name", None) or getattr(src, "title", None)
    if not name:
        return None
    out = {"name": str(name)[:200]}
    username, post = getattr(src, "username", None), getattr(f, "channel_post", None)
    if username and post:
        out["url"] = f"https://t.me/{username}/{post}"
    return out


def _translate(e: Exception) -> FetchError:
    """Ошибки Telegram → коды фабрики. Тексты ошибок Telegram не передаём: в них бывают номера и идентификаторы."""
    if errors is not None and isinstance(e, (errors.AuthKeyUnregisteredError, errors.SessionRevokedError, errors.SessionExpiredError,
                                             errors.UserDeactivatedError, errors.UserDeactivatedBanError, errors.AuthKeyDuplicatedError)):
        return FetchError("auth_failed", "the Telegram session was ended, log in again")
    if errors is not None and isinstance(e, (errors.ChannelPrivateError, errors.ChannelInvalidError)):
        return FetchError("forbidden", "the channel is private or not available to the account")
    return FetchError("bad_response", f"Telegram error: {type(e).__name__}")
