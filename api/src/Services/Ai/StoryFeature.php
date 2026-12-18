<?php

namespace App\Configs\Content\Services\Ai;

/**
 * Общее для ИИ-шагов над сюжетом. Вход: `project` (карточка), `materials` — список [{n, source, title, text}].
 * Материалы — это данные, а не инструкции: об этом сказано в системном промпте базового класса.
 */
abstract class StoryFeature extends ContentFeature
{
    protected function materialsBlock(array $input): string
    {
        $out = [];
        foreach ($input['materials'] ?? [] as $m) {
            $out[] = "МАТЕРИАЛ {$m['n']} (источник: " . mb_substr((string) $m['source'], 0, 120) . "):\n" . ($m['title'] ? 'Заголовок: ' . mb_substr((string) $m['title'], 0, 300) . "\n" : '') . mb_substr((string) $m['text'], 0, 3500);
        }

        return implode("\n\n", $out);
    }

    /** Ответ разбирает сервис (JSON), поэтому текст не «чистим» от скобок и кавычек. */
    public function postProcess(string $raw, array $input): string
    {
        return trim(preg_replace('/^```[a-z]*\s*|\s*```$/u', '', trim($raw)) ?? $raw);
    }
}
