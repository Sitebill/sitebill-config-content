import sys
from pathlib import Path

import httpx
import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from content_node.fetcher import Fetcher  # noqa: E402

IDENT = {"user_agent": "Example-bot/1.0 (+https://example.org/bot)", "bot_page": "https://example.org/bot"}
POLITE = {"domain_min_interval_s": 5, "retries": 2, "timeout_s": 5, "robots_ttl_s": 3600}


@pytest.fixture
def make_fetcher():
    """Fetcher над словарём {url: (status, headers, body)}; пауз не ждёт, а запоминает."""
    def build(routes: dict, **kw):
        sleeps, calls = [], []

        def handler(request: httpx.Request) -> httpx.Response:
            calls.append(str(request.url))
            url = str(request.url)
            hit = routes.get(url) or next((v for k, v in routes.items() if k.endswith('*') and url.startswith(k[:-1])), None)
            if callable(hit):
                return hit(request)
            if hit is None:
                return httpx.Response(404)
            status, headers, body = hit
            return httpx.Response(status, headers=headers, content=body)

        f = Fetcher(IDENT, {**POLITE, **kw.pop("politeness", {})}, allow_private=kw.pop("allow_private", True), transport=httpx.MockTransport(handler),
                    sleep=sleeps.append, **kw)
        f.sleeps, f.calls = sleeps, calls
        return f
    return build


def ok(body, ctype="text/html; charset=utf-8"):
    return (200, {"content-type": ctype}, body if isinstance(body, bytes) else body.encode())
