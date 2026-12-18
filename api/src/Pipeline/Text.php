<?php

namespace App\Configs\Content\Pipeline;

/** Текстовые приёмы шагов: язык, слова, «основы» для сравнения сюжетов. */
final class Text
{
    /** Частые слова, которые ничего не говорят о событии. Основа ≥ 5 знаков, поэтому короткие служебные отсеиваются длиной. */
    private const STOP = ['который', 'которая', 'которые', 'которого', 'также', 'после', 'когда', 'этого', 'между', 'более', 'через', 'около', 'будет', 'будут', 'были', 'было', 'если',
        'этот', 'этой', 'этих', 'своей', 'своих', 'только', 'которой', 'сообщает', 'сообщил', 'сообщили', 'заявил', 'рассказал',
        'which', 'their', 'there', 'about', 'would', 'could', 'after', 'before', 'while', 'where', 'being', 'other', 'said', 'says', 'with', 'from', 'have', 'that', 'this'];

    /** Язык по алфавиту, если поставщик не указал. null — не уверены. */
    public static function language(string $text): ?string
    {
        $sample = mb_substr($text, 0, 2000);
        $letters = preg_match_all('/\p{L}/u', $sample);
        if ($letters < 20) {
            return null;
        }
        if (preg_match('/[ғӣқӯҳҷ]/u', $sample)) {
            return 'tg';
        }
        $cyr = preg_match_all('/\p{Cyrillic}/u', $sample);
        if ($cyr / $letters > 0.5) {
            return preg_match('/[ђћљњџ]/u', $sample) ? 'sr' : 'ru';
        }
        if (preg_match('/[čćšžđ]/ui', $sample) && preg_match('/\b(je|se|da|u|na|za|su)\b/u', $sample)) {
            return 'sr';
        }

        return preg_match_all('/\p{Latin}/u', $sample) / $letters > 0.8 ? 'en' : null;
    }

    /**
     * Множество «основ» слов (первые 6 знаков) для грубого сравнения похожих новостей без эмбеддингов:
     * работает для русского, сербского и английского без словарей. Числа ≥ 2 знаков ценны — оставляем целиком.
     *
     * @return array<string, true>
     */
    public static function stems(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (ctype_digit($w)) {
                if (strlen($w) >= 2) {
                    $out['#' . $w] = true;
                }
                continue;
            }
            if (mb_strlen($w) < 5 || in_array($w, self::STOP, true)) {
                continue;
            }
            $out[mb_substr($w, 0, 6)] = true;
        }

        return $out;
    }

    /** @param array<string, true> $a @param array<string, true> $b */
    public static function jaccard(array $a, array $b): float
    {
        if (! $a || ! $b) {
            return 0.0;
        }
        $inter = count(array_intersect_key($a, $b));

        return $inter / (count($a) + count($b) - $inter);
    }

    public static function contains(string $haystack, string $needle): bool
    {
        return $needle !== '' && mb_stripos($haystack, $needle) !== false;
    }

    /** Первое предложение (до 160 знаков) — заголовок сюжета, если у материала нет своего. */
    public static function headline(?string $title, string $body): string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            return mb_substr($title, 0, 500);
        }
        $first = preg_split('/(?<=[.!?])\s+|\n/u', trim($body), 2)[0] ?? '';

        return mb_substr($first, 0, 160) ?: '—';
    }
}
