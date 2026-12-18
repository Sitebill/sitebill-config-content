<?php

namespace App\Configs\Content\Ingest;

use App\Configs\Content\Models\Item;
use Carbon\CarbonImmutable;

/**
 * Проверка и нормализация одного материала по договору с поставщиками (docs/roadmap/CONTENT_INGEST_SPEC.md §5).
 * Возвращает ошибки в виде [{field, code}] и нормализованный материал. Тексты в ошибки не попадают.
 */
final class ItemValidator
{
    public const MAX_TEXT = 100_000;
    public const MAX_META_BYTES = 16_384;

    /** Параметры ссылок, которые не меняют страницу: срезаются при канонизации адреса. */
    private const TRACKING = ['fbclid', 'gclid', 'yclid', 'mc_cid', 'mc_eid', '_ga', 'igshid', 'ref_src'];

    /** @return array{0: list<array{field: string, code: string}>, 1: array<string, mixed>} */
    public function validate(mixed $raw): array
    {
        $errors = [];
        $fail = function (string $field, string $code) use (&$errors): void {
            $errors[] = ['field' => $field, 'code' => $code];
        };

        if (! is_array($raw) || array_is_list($raw)) {
            return [[['field' => 'item', 'code' => 'bad_value']], []];
        }

        $externalId = $raw['external_id'] ?? null;
        if (! is_string($externalId) || trim($externalId) === '') {
            $fail('external_id', 'required');
            $externalId = null;
        } elseif (mb_strlen($externalId) > 191) {
            $fail('external_id', 'too_long');
        }

        $kind = $raw['kind'] ?? null;
        if (! is_string($kind) || $kind === '') {
            $fail('kind', 'required');
        } elseif (! in_array($kind, Item::KINDS, true)) {
            $fail('kind', 'bad_value');
        }

        $method = $raw['collection_method'] ?? null;
        if (! is_string($method) || $method === '') {
            $fail('collection_method', 'required');
        } elseif (! in_array($method, Item::METHODS, true)) {
            $fail('collection_method', 'bad_value');
        }

        $text = $raw['text'] ?? null;
        $body = '';
        if (! is_string($text)) {
            $fail('text', 'required');
        } else {
            $body = $this->cleanText($text);
            if ($body === '') {
                $fail('text', 'empty_text');
            } elseif (mb_strlen($body) > self::MAX_TEXT) {
                $fail('text', 'too_long');
            } elseif ($this->looksLikeHtml($body)) {
                $fail('text', 'html_not_allowed');
            }
        }

        $title = $raw['title'] ?? null;
        if ($title !== null && ! is_string($title)) {
            $fail('title', 'bad_value');
            $title = null;
        } elseif (is_string($title)) {
            $title = $this->cleanLine($title);
            if (mb_strlen($title) > 500) {
                $fail('title', 'too_long');
            }
            if ($title === '') {
                $title = null;
            }
        }

        $language = $raw['language'] ?? null;
        if ($language !== null && (! is_string($language) || ! preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $language))) {
            $fail('language', 'bad_value');
            $language = null;
        }

        $url = $raw['url'] ?? null;
        if ($url === null || $url === '') {
            if ($method !== 'manual') {
                $fail('url', 'required');
            }
            $url = null;
        } elseif (! $this->validUrl($url, ['http', 'https'])) {
            $fail('url', 'bad_url');
            $url = null;
        }

        $publishedAt = $this->date($raw, 'published_at', $fail);
        $updatedAt = $this->date($raw, 'updated_at', $fail);
        $this->date($raw, 'collected_at', $fail);

        $origin = $raw['origin'] ?? null;
        $originName = null;
        $originType = null;
        if (! is_array($origin) || array_is_list($origin) || ! is_string($origin['name'] ?? null) || trim($origin['name']) === '') {
            $fail('origin.name', 'required');
        } else {
            $originName = $this->cleanLine($origin['name']);
            if (mb_strlen($originName) > 200) {
                $fail('origin.name', 'too_long');
            }
            $originType = $origin['type'] ?? null;
            if ($originType !== null && ! in_array($originType, ['official', 'media', 'social', 'other'], true)) {
                $fail('origin.type', 'bad_value');
                $originType = null;
            }
        }

        $payload = [];

        $forwarded = $raw['forwarded_from'] ?? null;
        if ($forwarded !== null) {
            if (! is_array($forwarded) || array_is_list($forwarded) || ! is_string($forwarded['name'] ?? null)) {
                $fail('forwarded_from', 'bad_value');
            } else {
                $payload['forwarded_from'] = ['name' => mb_substr($this->cleanLine($forwarded['name']), 0, 200)];
                if (isset($forwarded['url'])) {
                    if ($this->validUrl($forwarded['url'], ['http', 'https'])) {
                        $payload['forwarded_from']['url'] = $forwarded['url'];
                    } else {
                        $fail('forwarded_from.url', 'bad_url');
                    }
                }
            }
        }

        $links = $raw['links'] ?? [];
        if (! is_array($links) || ! array_is_list($links) || count($links) > 50) {
            $fail('links', is_array($links) && count($links) > 50 ? 'too_long' : 'bad_value');
        } else {
            foreach ($links as $i => $link) {
                if (! $this->validUrl($link, ['http', 'https'])) {
                    $fail("links.$i", 'bad_url');
                }
            }
            $payload['links'] = array_values(array_filter($links, fn ($l) => $this->validUrl($l, ['http', 'https'])));
        }

        $media = [];
        $rawMedia = $raw['media'] ?? [];
        if (! is_array($rawMedia) || ! array_is_list($rawMedia) || count($rawMedia) > 10) {
            $fail('media', is_array($rawMedia) && count($rawMedia) > 10 ? 'too_long' : 'bad_value');
        } else {
            foreach ($rawMedia as $i => $m) {
                if (! is_array($m) || ! in_array($m['type'] ?? null, ['image', 'video', 'file'], true)) {
                    $fail("media.$i.type", 'bad_value');
                } elseif (! $this->validUrl($m['url'] ?? null, ['https'])) {
                    $fail("media.$i.url", 'bad_url');
                } else {
                    $media[] = [
                        'type' => $m['type'],
                        'url' => $m['url'],
                        'caption' => is_string($m['caption'] ?? null) ? mb_substr($this->cleanLine($m['caption']), 0, 500) : null,
                        'license' => is_string($m['license'] ?? null) ? mb_substr($this->cleanLine($m['license']), 0, 200) : null,
                        'position' => $i,
                    ];
                }
            }
        }

        $geo = $raw['geo'] ?? null;
        if ($geo !== null) {
            if (! is_array($geo) || array_is_list($geo)) {
                $fail('geo', 'bad_value');
            } else {
                if (isset($geo['country']) && (! is_string($geo['country']) || ! preg_match('/^[A-Za-z]{2}$/', $geo['country']))) {
                    $fail('geo.country', 'bad_value');
                } else {
                    $payload['geo'] = array_filter([
                        'country' => isset($geo['country']) ? strtoupper($geo['country']) : null,
                        'city' => is_string($geo['city'] ?? null) ? mb_substr($this->cleanLine($geo['city']), 0, 120) : null,
                    ]);
                }
            }
        }

        $tags = $raw['tags'] ?? [];
        if (! is_array($tags) || ! array_is_list($tags) || count($tags) > 30) {
            $fail('tags', is_array($tags) && count($tags) > 30 ? 'too_long' : 'bad_value');
        } else {
            $payload['tags'] = array_values(array_unique(array_filter(array_map(
                fn ($t) => is_string($t) ? mb_substr($this->cleanLine($t), 0, 60) : null, $tags
            ))));
        }

        if (isset($raw['author']['name']) && is_string($raw['author']['name'])) {
            $payload['author'] = mb_substr($this->cleanLine($raw['author']['name']), 0, 200);
        }

        if (isset($raw['meta'])) {
            if (! is_array($raw['meta']) || strlen((string) json_encode($raw['meta'], JSON_UNESCAPED_UNICODE)) > self::MAX_META_BYTES) {
                $fail('meta', is_array($raw['meta']) ? 'too_long' : 'bad_value');
            } else {
                $payload['meta'] = $raw['meta'];
            }
        }

        if ($errors) {
            return [$errors, []];
        }

        $canonical = $url !== null ? $this->canonicalUrl($url) : null;

        return [[], [
            'external_id' => $externalId,
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'language' => $language ? $this->normalizeLanguage($language) : null,
            'url' => $url,
            'url_hash' => $canonical !== null ? sha1($canonical) : null,
            'content_hash' => sha1($this->fingerprintText($body)),
            'origin_name' => $originName,
            'origin_type' => $originType,
            'collection_method' => $method,
            'published_at' => $publishedAt,
            'supplier_updated_at' => $updatedAt,
            'payload' => $payload,
            'media' => $media,
        ]];
    }

    /** Хэш значимых полей: если он не изменился, повторная передача — `duplicate`, иначе — `updated`. */
    public function changeHash(array $item): string
    {
        return sha1(json_encode([
            $item['kind'], $item['title'], $item['body'], $item['language'], $item['url'], $item['origin_name'],
            $item['origin_type'], $item['published_at']?->toIso8601String(), $item['payload'], $item['media'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Убирает нулевые байты и управляющие символы, приводит переводы строк к \n. */
    private function cleanText(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim($text);
    }

    private function cleanLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->cleanText($text)) ?? '');
    }

    /** Теги разметки в тексте — признак HTML-страницы вместо материала. Markdown и угловые скобки в формулах проходят. */
    private function looksLikeHtml(string $text): bool
    {
        return (bool) preg_match('/<\s*\/?\s*(html|head|body|div|span|p|a|br|img|table|tr|td|ul|ol|li|h[1-6]|script|style|iframe|nav|footer|header|section|article|form|input|button)\b[^>]*>/i', $text);
    }

    /** @param list<string> $schemes */
    private function validUrl(mixed $url, array $schemes): bool
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2000) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)
            && ! empty($parts['host'])
            && ! preg_match('/\s/', $url);
    }

    private function canonicalUrl(string $url): string
    {
        $p = parse_url($url);
        $host = strtolower($p['host']);
        $path = rtrim($p['path'] ?? '/', '/') ?: '/';
        $query = '';
        if (! empty($p['query'])) {
            parse_str($p['query'], $params);
            foreach (array_keys($params) as $k) {
                if (str_starts_with(strtolower((string) $k), 'utm_') || in_array(strtolower((string) $k), self::TRACKING, true)) {
                    unset($params[$k]);
                }
            }
            ksort($params);
            $query = $params ? '?' . http_build_query($params) : '';
        }

        return strtolower($p['scheme']) . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '') . $path . $query;
    }

    /** Текст для поиска дублей: без регистра, пунктуации и повторных пробелов. */
    private function fingerprintText(string $body): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($body)) ?? '') ?? '');
    }

    private function normalizeLanguage(string $language): string
    {
        $parts = explode('-', $language);
        $parts[0] = strtolower($parts[0]);

        return implode('-', $parts);
    }

    /** ISO 8601 обязательно со смещением (или Z): время без часового пояса неоднозначно. */
    private function date(array $raw, string $field, callable $fail): ?CarbonImmutable
    {
        $value = $raw[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
            $fail($field, 'bad_date');

            return null;
        }
        try {
            $date = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            $fail($field, 'bad_date');

            return null;
        }
        if ($date->greaterThan(now()->addDay())) {
            $fail($field, 'bad_date'); // дата из будущего — почти всегда ошибка часового пояса

            return null;
        }

        return $date->utc();
    }
}
