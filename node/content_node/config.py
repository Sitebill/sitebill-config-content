"""Настройки процесса из окружения. Всё остальное узел получает от фабрики по /config."""
from __future__ import annotations

import os
from dataclasses import dataclass, field
from pathlib import Path


def _flag(name: str) -> bool:
    return os.environ.get(name, "").strip().lower() in {"1", "true", "yes", "on"}


@dataclass
class Settings:
    factory_url: str
    enroll_code: str = ""
    data_dir: Path = field(default_factory=lambda: Path("/data"))
    name: str = "content-node"
    labels: dict = field(default_factory=dict)
    # Узел по умолчанию не ходит во внутренние сети: ссылка в ленте не должна открывать доступ к LAN владельца.
    allow_private_hosts: bool = False
    log_level: str = "INFO"

    @classmethod
    def from_env(cls) -> "Settings":
        url = os.environ.get("FACTORY_URL", "").strip().rstrip("/")
        if not url:
            raise SystemExit("FACTORY_URL не задан")
        labels = {}
        for pair in os.environ.get("NODE_LABELS", "").split(","):
            if "=" in pair:
                k, v = pair.split("=", 1)
                labels[k.strip()] = v.strip()
        return cls(
            factory_url=url,
            enroll_code=os.environ.get("ENROLL_CODE", "").strip(),
            data_dir=Path(os.environ.get("DATA_DIR", "/data")),
            name=os.environ.get("NODE_NAME", "content-node"),
            labels=labels,
            allow_private_hosts=_flag("ALLOW_PRIVATE_HOSTS"),
            log_level=os.environ.get("LOG_LEVEL", "INFO").upper(),
        )

    @property
    def base(self) -> str:
        # Допускаем и корень сайта, и уже полный путь к узловому API.
        return self.factory_url if self.factory_url.endswith("/api/v1/content/node") else f"{self.factory_url}/api/v1/content/node"
