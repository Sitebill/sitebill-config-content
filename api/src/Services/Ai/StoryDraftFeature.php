<?php

namespace App\Configs\Content\Services\Ai;

/** Черновик публикации только из включённых фактов: всего, чего нет в списке фактов, в тексте быть не должно. */
final class StoryDraftFeature extends StoryFeature
{
    public const TITLE_MARK = 'ЗАГОЛОВОК:';

    public function key(): string
    {
        return 'content.story_draft';
    }

    protected function task(array $input): string
    {
        return 'Напиши публикацию-новость строго по списку фактов: ясное начало с главным, затем детали, без домыслов, оценок и общих слов. '
            . 'Каждую цифру, имя и дату бери только из фактов. Если площадка задана — учитывай её формат и предел длины.';
    }

    protected function answerFormat(): string
    {
        return 'Ответь так: первая строка «' . self::TITLE_MARK . ' короткий заголовок», дальше с новой строки текст простыми абзацами (без markdown, без пояснений и вариантов).';
    }

    protected function userBlocks(array $input): array
    {
        $lines = [];
        foreach ($input['facts'] ?? [] as $i => $f) {
            $lines[] = ($i + 1) . '. ' . mb_substr((string) $f, 0, 600);
        }

        return ['ФАКТЫ (единственный источник сведений):' . "\n" . implode("\n", $lines), PlatformHints::block($input['platform'] ?? [])];
    }

    public function maxTokens(): int
    {
        return 3000;
    }

    public function temperature(): ?float
    {
        return 0.4;
    }
}
