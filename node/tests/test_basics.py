import pytest

from content_node import dates, extract, netguard

HTML = """<html lang="ru"><head><title>Сайт</title><meta property="article:published_time" content="2026-12-16T10:14:00+01:00">
<script type="application/ld+json">{"headline":"Новый отель","datePublished":"2026-12-16T09:00:00Z"}</script></head>
<body><nav>Меню</nav><article><h1>Новый отель в Тивате</h1><p>Первый абзац.</p><p>Второй<br>абзац.</p><script>x()</script></article><footer>Низ</footer></body></html>"""


def test_page_text_has_no_html_and_no_chrome():
    page = extract.page_from_html(HTML)
    assert page.title == "Новый отель в Тивате" and page.language == "ru"
    assert page.text == "Новый отель в Тивате\n\nПервый абзац.\n\nВторой\nабзац."
    assert "<" not in page.text and "Меню" not in page.text and "x()" not in page.text
    assert page.published.startswith("2026-12-16T10:14")


def test_selector_and_fragment():
    page = extract.page_from_html("<body><div class='a'>Нет</div><div class='b'><p>Да</p></div></body>", ".b")
    assert page.text == "Да"
    assert extract.html_to_text("<p>Привет <b>мир</b></p><p>Ещё</p>") == "Привет мир\n\nЕщё"
    assert extract.html_to_text("просто текст") == "просто текст"


def test_dates_are_iso_with_offset_and_future_is_clamped():
    assert dates.iso(dates.parse("Wed, 16 Dec 2026 10:14:00 +0100")) == "2026-12-16T10:14:00+01:00"
    assert dates.parse("2026-12-16").tzinfo is not None
    assert dates.parse("мусор") is None
    assert dates.iso(dates.parse("2999-01-01T00:00:00Z")) < "2999"


@pytest.mark.parametrize("host", ["127.0.0.1", "10.0.0.5", "192.168.1.1", "169.254.169.254", "::1", "172.16.0.1", "100.64.0.1", "::ffff:127.0.0.1"])
def test_private_addresses_are_blocked(host):
    with pytest.raises(netguard.BlockedHost):
        netguard.check_host(host)


def test_public_ok_and_hostname_resolving_to_private_is_blocked():
    netguard.check_host("8.8.8.8")
    netguard.check_host("example.com", resolver=lambda h: ["93.184.216.34"])
    with pytest.raises(netguard.BlockedHost):
        netguard.check_host("evil.example", resolver=lambda h: ["93.184.216.34", "10.0.0.1"])
