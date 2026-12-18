<?php

namespace App\Configs\Content\Services\Ai;

/** Факты сюжета: короткие утверждения, каждое с дословной цитатой из материала. По цитате сервис проверяет, что факт не выдуман. */
final class StoryFactsFeature extends StoryFeature
{
    public function key(): string
    {
        return 'content.story_facts';
    }

    protected function task(array $input): string
    {
        return 'Выпиши из материалов проверяемые факты: кто, что, где, когда, сколько. Один факт — одно утверждение, коротко и нейтрально, без оценок. '
            . 'К каждому факту приложи ДОСЛОВНУЮ цитату из материала (скопируй фрагмент без изменений) и номер материала. Если в материалах нет конкретики, верни пустой список.';
    }

    protected function answerFormat(): string
    {
        return 'Ответь ТОЛЬКО JSON-массивом без пояснений: [{"text": "факт", "quote": "дословная цитата из материала", "material": номер материала}]. Не больше 12 фактов.';
    }

    protected function userBlocks(array $input): array
    {
        return [$this->materialsBlock($input)];
    }

    public function maxTokens(): int
    {
        return 4000;
    }

    public function temperature(): ?float
    {
        return 0.1;
    }
}
