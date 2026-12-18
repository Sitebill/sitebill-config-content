# Узел сбора контент-фабрики

Эталонный узел: контейнер, который сам забирает материалы с сайтов, лент и API и передаёт их фабрике.
Протокол — [docs/NODE_PROTOCOL.md](../docs/NODE_PROTOCOL.md), формат материалов — [docs/INGEST_API.md](../docs/INGEST_API.md).

Узел ничего не знает о ваших проектах: источники, интервалы, секреты и «честное имя» сборщика задаются в админке фабрики
(«Узлы сбора» → «Подключить узел»). Здесь только запуск.

## Запуск

В админке нажмите «Подключить узел» — получите одноразовый код (живёт 30 минут). Затем:

```bash
docker run -d --restart unless-stopped --name content-node \
  -e FACTORY_URL="https://api.example.org" \
  -e ENROLL_CODE="K7M2-9QXA" \
  -e NODE_NAME="vps-1" \
  -v content-node-data:/data \
  content-node
```

Фабрика на той же машине (локальная разработка): добавьте `--add-host host.docker.internal:host-gateway` и укажите `FACTORY_URL="http://host.docker.internal:8001"`; API для контейнера удобно поднять командой `php artisan serve --host=0.0.0.0 --port=8001` (клиент узла проверяет TLS, самоподписанный сертификат ему не подойдёт).

Код меняется на постоянный ключ, который сохраняется в томе `/data` (файл `node.json`, права 0600). После этого
`ENROLL_CODE` не нужен. Образ собирается из этой папки: `docker build -t content-node .`

| Переменная | Назначение |
|---|---|
| `FACTORY_URL` | адрес API фабрики (корень сайта API) |
| `ENROLL_CODE` | одноразовый код подключения, только для первого запуска |
| `NODE_NAME` | имя узла (по умолчанию `content-node`) |
| `NODE_LABELS` | метки через запятую: `region=eu,egress=dc` |
| `ALLOW_PRIVATE_HOSTS` | `1` — разрешить сбор с адресов во внутренних сетях (по умолчанию узел ходит только на публичные) |
| `LOG_LEVEL` | `INFO` по умолчанию |

## Что умеет

| Адаптер | Источник | Настройки (`adapter_config`) |
|---|---|---|
| `rss` | RSS 2.0, Atom, RDF | `full_text`, `text_selector`, `min_text_chars` |
| `sitemap` | `sitemap.xml` и индекс карт; текст берётся со страницы | `url_pattern`, `text_selector`, `min_text_chars` |
| `html` | страница сама как материал или список ссылок | `links_selector`, `url_pattern`, `text_selector` |
| `jsonfeed` | [JSON Feed](https://www.jsonfeed.org/version/1.1/) | `min_text_chars` |
| `api` | JSON-список | `items_path`, `fields`, `auth`, `since_param`, `origin` |

Правила, которые узел соблюдает всегда: честный `User-Agent` из настроек фабрики, `robots.txt` на каждом адресе и редиректе
(недоступный `robots.txt` считается запретом), пауза между запросами к одному сайту (не меньше заданной и не меньше `Crawl-delay`),
повторы с нарастающей паузой, лимит ответа 5 МБ, отказ ходить на внутренние адреса, XML без внешних сущностей.
Тексты материалов не попадают в логи и в сообщения об ошибках.

## Свой адаптер

Подробное руководство с примером и чек-листом: [docs/NODE_ADAPTERS.md](../docs/NODE_ADAPTERS.md).

Адаптер — функция `fetch(ctx) -> Result` в `content_node/adapters/` (см. `rss.py`) и строка в реестре `adapters()`.
Возвращает материалы (формат приёма), новый курсор и признак `partial`, если собрана не вся порция.

## Разработка

```bash
pip install -r requirements-dev.txt
python -m pytest tests
```

## Telegram (MTProto)

Адаптер `telegram` читает публичные каналы через официальный клиентский API Telegram от имени **отдельного** аккаунта (не личного). В базовый образ он не входит:

```
docker build --build-arg REQUIREMENTS=requirements-telegram.txt -t content-node-telegram .
```

Правила и мастер входа — в [docs/NODE_PROTOCOL.md](../docs/NODE_PROTOCOL.md) §10. Коротко: адаптер только читает; берёт только каналы из источников; свои `api_id`/`api_hash` с my.telegram.org; пауза между запросами; `FloodWait` ждёт и сообщает; защищённые каналы (`noforwards`) не собирает. Вход в аккаунт выполняется из админки («Узлы сбора» → «Подключить Telegram-аккаунт»); сессия сохраняется в фабрике как секрет и на диске узла не лежит.
