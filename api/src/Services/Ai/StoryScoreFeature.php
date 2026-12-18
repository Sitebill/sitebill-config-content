<?php

namespace App\Configs\Content\Services\Ai;

/** Оценка сюжета для проекта: насколько он интересен аудитории и подходит теме. */
final class StoryScoreFeature extends StoryFeature
{
    public function key(): string
    {
        return 'content.story_score';
    }

    protected function task(array $input): string
    {
        return 'Оцени сюжет (несколько материалов об одном событии) для публикации в проекте: подходит ли он теме, будет ли интересен аудитории, '
            . 'есть ли в нём новость и конкретика. Реклама, общие слова и пересказ без нового — низкая оценка.';
    }

    protected function answerFormat(): string
    {
        return 'Ответь ТОЛЬКО JSON-объектом без пояснений: {"score": целое 0-100, "reason": одно предложение почему, "category": одно-два слова рубрика, "city": город или пустая строка}.';
    }

    protected function userBlocks(array $input): array
    {
        return [$this->materialsBlock($input)];
    }

    public function maxTokens(): int
    {
        return 1500;
    }

    public function temperature(): ?float
    {
        return 0.2;
    }
}
