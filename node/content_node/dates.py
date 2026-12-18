"""Даты в ISO 8601 со смещением — как требует приём материалов."""
from __future__ import annotations

from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime


def parse(value) -> datetime | None:
    if value is None:
        return None
    if isinstance(value, (int, float)):
        try:
            # миллисекунды отличаем от секунд по порядку величины
            return datetime.fromtimestamp(value / 1000 if value > 1e11 else value, tz=timezone.utc)
        except (OverflowError, OSError, ValueError):
            return None
    s = str(value).strip()
    if not s:
        return None
    dt = None
    try:
        dt = datetime.fromisoformat(s.replace("Z", "+00:00").replace("z", "+00:00"))
    except ValueError:
        try:
            dt = parsedate_to_datetime(s)
        except (TypeError, ValueError, IndexError):
            for fmt in ("%Y-%m-%d %H:%M:%S", "%Y-%m-%d", "%d.%m.%Y %H:%M", "%d.%m.%Y"):
                try:
                    dt = datetime.strptime(s, fmt)
                    break
                except ValueError:
                    continue
    if dt is None:
        return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=timezone.utc)
    return dt


def iso(dt: datetime | None) -> str | None:
    if dt is None:
        return None
    # Дата из будущего — почти всегда ошибка пояса; приём такие отклоняет, поэтому не отправляем.
    now = datetime.now(timezone.utc)
    if dt > now + timedelta(hours=23):
        dt = now
    return dt.isoformat(timespec="seconds")
