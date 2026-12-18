<?php

/**
 * Настройки конвейера контент-фабрики. Значения можно переопределить в окружении владельца установки
 * (в Community, например, поднять суточный лимит приёма).
 */
return [
    'ingest' => [
        // Сколько НОВЫХ материалов принимает один источник за сутки; лишние получают `quota_exceeded`.
        'max_items_per_source_per_day' => (int) env('CONTENT_INGEST_MAX_PER_SOURCE_DAY', 5000),
    ],
    'telegram' => [
        // Сколько каналов читает один аккаунт (docs/NODE_PROTOCOL.md §10, правило 4): больше — выше риск ограничений со стороны Telegram.
        'max_channels_per_account' => (int) env('CONTENT_TELEGRAM_MAX_CHANNELS', 30),
    ],
    'autopublish' => [
        // Флаг оператора платформы: при инциденте можно выключить автопубликацию всем тенантам, не трогая их настройки.
        'platform_enabled' => (bool) env('CONTENT_AUTOPUBLISH_ENABLED', true),
    ],
    'reports' => [
        // Отчёты в Telegram-группы: общий выключатель и очередь отправки (сбой Telegram не должен тормозить обработку материалов).
        'enabled' => (bool) env('CONTENT_REPORTS_ENABLED', true),
        'queue' => env('CONTENT_REPORTS_QUEUE', 'default'),
        // Минимальный промежуток между правками одного трекера, секунд.
        'min_interval_s' => (int) env('CONTENT_REPORTS_MIN_INTERVAL', 2),
    ],
    'pipeline' => [
        // Обработка принятых материалов (склейка в сюжеты). Выключатель нужен для обслуживания и тестов.
        'enabled' => (bool) env('CONTENT_PIPELINE_ENABLED', true),
        // Очередь шагов 1–5. В Community воркер слушает default; на сервере с очередью content-fast укажите её.
        'queue' => env('CONTENT_PIPELINE_QUEUE', 'default'),
        // Очередь ИИ-шагов (оценка, факты, черновик): долгие запросы к модели лучше держать отдельно от быстрой обработки.
        'ai_queue' => env('CONTENT_PIPELINE_AI_QUEUE', 'default'),
    ],
];
