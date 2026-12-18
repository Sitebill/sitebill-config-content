<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\PublishDecision;

/**
 * «Проверить на истории» (§7.5): пересчитывает решения последних статей по снимкам входных данных с черновыми настройками.
 * Ничего не публикует, не тратит ИИ и не меняет сохранённые решения.
 */
final class Simulator
{
    public function __construct(private readonly PolicyService $policies) {}

    public function run(?int $projectId, array $changes, int $limit): array
    {
        $cfg = array_replace($this->policies->effective($projectId)['config'], PolicyConfig::normalize($changes));
        $rows = PublishDecision::query()->when($projectId, fn ($q) => $q->where('project_id', $projectId))->latest('id')->limit(max(1, min(200, $limit)))->get()->sortBy('id')->values();
        $titles = Publication::query()->whereIn('id', $rows->pluck('publication_id'))->pluck('title', 'id');

        $out = ['total' => $rows->count(), 'skipped' => 0, 'would_publish' => 0, 'would_human' => 0, 'changed' => 0, 'human_total' => 0, 'agree_old' => 0, 'agree_new' => 0, 'reasons' => [], 'changes' => []];
        $published = [];   // проект → времена «публиковать» в симуляции: суточный лимит считается и здесь
        foreach ($rows as $d) {
            $in = (array) $d->inputs;
            if (! isset($in['checks_total'])) {
                $out['skipped']++;
                continue;
            }
            $times = array_filter($published[$d->project_id] ?? [], fn ($t) => $t >= $d->created_at->copy()->subDay());
            [$decision, , $reasons] = DecisionService::judge($in, $cfg, count($times));
            if ($decision === 'publish') {
                $out['would_publish']++;
                $times[] = $d->created_at;
            } else {
                $out['would_human']++;
                foreach ($reasons as $r) {
                    $out['reasons'][$r] = ($out['reasons'][$r] ?? 0) + 1;
                }
            }
            $published[$d->project_id] = $times;
            if ($decision !== $d->decision) {
                $out['changed']++;
                if (count($out['changes']) < 20) {
                    $out['changes'][] = ['id' => $d->id, 'title' => (string) ($titles[$d->publication_id] ?? ''), 'from' => $d->decision, 'to' => $decision];
                }
            }
            if ($d->human_action) {
                $out['human_total']++;
                $asIs = $d->human_action === 'approved_as_is';
                $out['agree_old'] += ($d->decision === 'publish') === $asIs ? 1 : 0;
                $out['agree_new'] += ($decision === 'publish') === $asIs ? 1 : 0;
            }
        }
        $out['reasons'] = collect($out['reasons'])->map(fn ($n, $code) => ['code' => $code, 'count' => $n])->sortByDesc('count')->values()->all();

        return $out;
    }
}
