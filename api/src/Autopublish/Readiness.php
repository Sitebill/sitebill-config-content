<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\ReviewEvent;

/**
 * «Система умеет сама»: условия §7.3 по последнему окну статей. Это рекомендация, а не автоматический переход.
 */
final class Readiness
{
    public function __construct(private readonly PolicyService $policies) {}

    /** @return array{ready: bool, count: int, window: int, checks: list<array{key: string, value: ?float, target: float, ok: bool, direction: string}>} */
    public function calculate(?int $projectId): array
    {
        $cfg = $this->policies->effective($projectId)['config'];
        $window = (int) $cfg['readiness_window_articles'];

        $events = ReviewEvent::query()->when($projectId, fn ($q) => $q->where('project_id', $projectId))->latest('id')->limit($window)->get();
        $decisions = PublishDecision::query()->when($projectId, fn ($q) => $q->where('project_id', $projectId))->whereNotNull('human_action')->latest('id')->limit($window)->get();
        $firstTry = PublishDecision::query()->when($projectId, fn ($q) => $q->where('project_id', $projectId))->latest('id')->limit($window)->get();

        $share = fn ($num, $den) => $den > 0 ? round($num / $den, 4) : null;
        $approved = $events->whereIn('action', ['approved_as_is', 'approved_edited']);
        $agree = $decisions->filter(fn ($d) => ($d->decision === 'publish') === ($d->human_action === 'approved_as_is'))->count();

        $checks = [
            ['key' => 'as_is', 'value' => $share($events->where('action', 'approved_as_is')->count(), $events->count()), 'target' => (float) $cfg['readiness_min_as_is'], 'direction' => 'min'],
            ['key' => 'edit_ratio', 'value' => $approved->count() ? round((float) $approved->avg('edit_ratio'), 4) : null, 'target' => (float) $cfg['readiness_max_edit'], 'direction' => 'max'],
            ['key' => 'fact_errors', 'value' => (float) $events->where('reason', 'fact_error')->count(), 'target' => (float) $cfg['readiness_max_fact_errors'], 'direction' => 'max'],
            ['key' => 'unpublished', 'value' => (float) $events->where('action', 'unpublished')->count(), 'target' => (float) $cfg['readiness_max_unpublished'], 'direction' => 'max'],
            ['key' => 'agreement', 'value' => $share($agree, $decisions->count()), 'target' => (float) $cfg['readiness_min_agreement'], 'direction' => 'min'],
            ['key' => 'first_try', 'value' => $share($firstTry->where('first_try_ok', true)->count(), $firstTry->count()), 'target' => (float) $cfg['readiness_min_first_try'], 'direction' => 'min'],
        ];
        foreach ($checks as &$c) {
            $c['ok'] = $c['value'] !== null && ($c['direction'] === 'min' ? $c['value'] >= $c['target'] : $c['value'] <= $c['target']);
        }
        unset($c);

        return ['ready' => $events->count() >= $window && collect($checks)->every(fn ($c) => $c['ok']), 'count' => $events->count(), 'window' => $window, 'checks' => $checks];
    }
}
