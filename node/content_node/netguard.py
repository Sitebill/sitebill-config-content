"""Защита от SSRF: узел сходит только на публичные адреса (если владелец не разрешил иное)."""
from __future__ import annotations

import ipaddress
import socket
from typing import Callable, Iterable

Resolver = Callable[[str], Iterable[str]]


class BlockedHost(Exception):
    pass


def _resolve(host: str) -> list[str]:
    return [info[4][0] for info in socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)]


def is_public(ip: str) -> bool:
    addr = ipaddress.ip_address(ip.split("%")[0])
    if getattr(addr, "ipv4_mapped", None):
        addr = addr.ipv4_mapped
    return addr.is_global and not addr.is_multicast


def check_host(host: str, resolver: Resolver = _resolve) -> None:
    """Бросает BlockedHost, если хост (или любой из его адресов) не публичный."""
    host = host.strip("[]")
    try:
        ips = [host] if _is_ip(host) else list(resolver(host))
    except OSError as e:
        raise BlockedHost(f"dns:{host}") from e
    if not ips or not all(is_public(ip) for ip in ips):
        raise BlockedHost(host)


def _is_ip(s: str) -> bool:
    try:
        ipaddress.ip_address(s.split("%")[0])
        return True
    except ValueError:
        return False
