<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\ReviewEvent;

/**
 * Автоматический предохранитель (§7.4): при первых признаках проблем проект возвращается из limited/auto в безопасный режим,
 * ожидающие публикации отменяются, критическое событие уходит в отчёты. Возвращать режим обратно может только владелец.
 */
final class Breaker
{
    public function __construct(private readonly PolicyService $policies, private readonly AutoPublisher $auto) {}

    /** @return list<string> причины срабатывания (пусто — всё в порядке); при срабатывании режим проекта уже изменён */
    public function check(int $projectId): array
    {
        $cfg = $this->policies->effective($projectId)['config'];
        if (! in_array($cfg['mode'], ['limited', 'auto'], true)) {
            return [];
        }
        $reasons = [];

        $unpublished = ReviewEvent::query()->where('project_id', $projectId)->where('action', 'unpublished')->where('created_at', '>=', now()->subDay())->count();
        if ($unpublished >= (int) $cfg['breaker_unpublish_count']) {
            $reasons[] = 'editor_unpublished';
        }

        // Автоматически выданное и затем снятое из-за отзыва источника — признак, что система доверилась зря.
        $autoIds = PublishDecision::query()->where('project_id', $projectId)->where('auto_state', 'published')->where('auto_published_at', '>=', now()->subDay())->pluck('publication_id');
        if ($autoIds->isNotEmpty() && PipelineEvent::query()->where('event', 'retracted')->whereIn('subject_id', $autoIds)->where('created_at', '>=', now()->subDay())->exists()) {
            $reasons[] = 'source_retracted_after_publish';
        }

        $last = PublishDecision::query()->where('project_id', $projectId)->latest('id')->limit(20)->get();
        if ($last->count() >= 10 && $last->where('first_try_ok', false)->count() / $last->count() > (float) $cfg['breaker_check_fail_rate']) {
            $reasons[] = 'check_fail_rate';
        }

        $n = (int) $cfg['breaker_delivery_errors'];
        $recent = Delivery::query()->whereIn('publication_id', fn ($q) => $q->select('id')->from('content_publications')->where('project_id', $projectId))->latest('id')->limit($n)->get();
        if ($recent->count() >= $n && $recent->every(fn ($d) => in_array($d->status, ['failed', 'retract_failed'], true))) {
            $reasons[] = 'delivery_errors';
        }

        if ($reasons) {
            $this->trip($projectId, $cfg, $reasons);
        }

        return $reasons;
    }

    private function trip(int $projectId, array $cfg, array $reasons): void
    {
        $this->policies->store($projectId, array_replace((array) $this->policies->latest($projectId)?->config, ['mode' => $cfg['breaker_fallback_mode']]), 'breaker: ' . implode(', ', $reasons), null);
        $cancelled = $this->auto->cancelHeld($projectId, 'breaker');
        PipelineEvents::record('auto.breaker', 'project', $projectId, ['reasons' => $reasons, 'fallback' => $cfg['breaker_fallback_mode'], 'cancelled' => $cancelled], 'critical', $projectId);
    }

    /** Все проекты тенанта, у которых включена автопубликация. */
    public function checkAll(): void
    {
        foreach (Project::query()->pluck('id') as $id) {
            $this->check((int) $id);
        }
    }
}
