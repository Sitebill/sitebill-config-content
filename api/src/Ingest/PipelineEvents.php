<?php

namespace App\Configs\Content\Ingest;

use App\Configs\Content\Models\PipelineEvent;

/**
 * Запись событий конвейера. Единственное место, где они создаются: так проще проследить, что именно попадает в журнал.
 * В payload — только id, счётчики и коды; тексты материалов и секреты сюда передавать нельзя.
 */
final class PipelineEvents
{
    public static function record(string $event, string $subjectType, ?int $subjectId = null, array $payload = [], string $level = 'info', ?int $projectId = null): void
    {
        PipelineEvent::query()->create([
            'project_id' => $projectId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'event' => $event,
            'level' => $level,
            'payload' => $payload ?: null,
        ]);
    }
}
