<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\ReviewEvent;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;

/**
 * Решение «публиковала бы система сама» и разбор действий редактора (docs/roadmap/CONTENT_PIPELINE.md §7.2–7.3).
 * Сейчас ничего не публикует: решение пишется рядом с черновиком, редактор решает сам, а расхождения копятся в статистике готовности.
 */
final class DecisionService
{
    /** Доля правок, ниже которой статья считается одобренной «как есть» (пробел, запятая). */
    public const AS_IS_MAX_EDIT = 0.02;

    private const TRUST_WEIGHT = ['official' => 1.0, 'media' => 0.8, 'social' => 0.4, 'unknown' => 0.3];

    public function __construct(private readonly PolicyService $policies) {}

    /** Вызывается после каждого нового черновика сюжета; повторный черновик той же публикации — следующая попытка. */
    public function recordDraft(Story $story, Publication $pub, array $checks, string $body): PublishDecision
    {
        $eff = $this->policies->effective((int) $story->project_id);
        [$decision, $verdict, $reasons, $inputs] = $this->evaluate($story, $checks, $eff['config']);
        $allOk = collect($checks)->every(fn ($c) => ! empty($c['ok']));

        $row = PublishDecision::query()->where('publication_id', $pub->id)->whereNull('human_action')->latest('id')->first();
        $attrs = [
            'project_id' => $story->project_id, 'story_id' => $story->id, 'publication_id' => $pub->id, 'policy_version' => $eff['version'], 'mode' => $eff['config']['mode'],
            'decision' => $decision, 'verdict' => $verdict, 'reasons' => $reasons, 'inputs' => $inputs, 'draft_body' => $body,
        ];
        if ($row) {
            $row->forceFill($attrs + ['attempts' => $row->attempts + 1])->save();

            return $row;
        }

        return PublishDecision::query()->create($attrs + ['attempts' => 1, 'first_try_ok' => $allOk]);
    }

    /** @return array{0: string, 1: int, 2: list<string>, 3: array} решение, оценка 0–100, стоп-факторы, снимок входных данных */
    public function evaluate(Story $story, array $checks, array $cfg): array
    {
        $items = Item::query()->whereIn('id', fn ($q) => $q->select('item_id')->from('content_story_items')->where('story_id', $story->id))->get(['id', 'source_id', 'retracted_at']);
        $trusts = Source::query()->whereIn('id', $items->pluck('source_id')->unique())->pluck('trust', 'id');
        $independent = $items->pluck('source_id')->unique()->count();
        $bestTrust = $trusts->map(fn ($t) => self::TRUST_WEIGHT[$t] ?? 0.3)->max() ?? 0.3;
        $facts = StoryFact::query()->where('story_id', $story->id)->where('included', true)->get(['verified']);
        $factsOk = $facts->count() ? $facts->where('verified', true)->count() / $facts->count() : 0.0;
        $passed = count(array_filter($checks, fn ($c) => ! empty($c['ok'])));
        $checksShare = $checks ? $passed / count($checks) : 0.0;
        $history = $this->historyShare((int) $story->project_id);

        $sourcesScore = min(1.0, $independent / max(1, (int) $cfg['min_independent_sources'])) * $bestTrust;
        $w = ['checks' => (float) $cfg['w_checks'], 'sources' => (float) $cfg['w_sources'], 'facts' => (float) $cfg['w_facts'], 'history' => (float) $cfg['w_history']];
        $sum = array_sum($w) ?: 1.0;
        $verdict = (int) round(100 * ($w['checks'] * $checksShare + $w['sources'] * $sourcesScore + $w['facts'] * $factsOk + $w['history'] * $history) / $sum);

        $reasons = [];
        if ($passed < count($checks) || ! $checks) {
            $reasons[] = 'checks_failed';
        }
        if ($story->has_updates) {
            $reasons[] = 'has_updates';
        }
        if ($items->contains(fn ($i) => $i->retracted_at)) {
            $reasons[] = 'source_retracted';
        }
        if ($facts->contains(fn ($f) => ! $f->verified)) {
            $reasons[] = 'unverified_facts';
        }
        if ($independent < (int) $cfg['min_independent_sources'] && ! $trusts->contains(fn ($t) => in_array($t, (array) $cfg['single_source_trusts'], true))) {
            $reasons[] = 'single_source_untrusted';
        }
        if ($story->category && collect((array) $cfg['blocked_categories'])->contains(fn ($c) => mb_strtolower($c) === mb_strtolower($story->category))) {
            $reasons[] = 'blocked_category';
        }
        $today = PublishDecision::query()->where('project_id', $story->project_id)->where('decision', 'publish')->where('created_at', '>=', now()->subDay())->count();
        if ($today >= (int) $cfg['daily_limit']) {
            $reasons[] = 'daily_limit';
        }
        if ($verdict < (int) $cfg['verdict_min']) {
            $reasons[] = 'low_verdict';
        }

        $inputs = [
            'checks' => ['passed' => $passed, 'total' => count($checks)], 'independent_sources' => $independent, 'best_trust' => array_search($bestTrust, self::TRUST_WEIGHT, true) ?: 'unknown',
            'facts_verified_share' => round($factsOk, 3), 'history_share' => round($history, 3), 'category' => $story->category, 'verdict_min' => (int) $cfg['verdict_min'],
        ];

        return [$reasons ? 'human' : 'publish', $verdict, $reasons, $inputs];
    }

    /** Доля «одобрено без правок» среди последних 20 действий редактора по проекту; пока данных мало — нейтральные 0,5. */
    private function historyShare(int $projectId): float
    {
        $last = ReviewEvent::query()->where('project_id', $projectId)->whereIn('action', ['approved_as_is', 'approved_edited', 'rejected'])->latest('id')->limit(20)->pluck('action');

        return $last->count() < 5 ? 0.5 : $last->where(fn ($a) => $a === 'approved_as_is')->count() / $last->count();
    }

    // ------------------------------------------------------------------ действия редактора

    /** Решение редактора по публикации («согласовано» или «вернуть»): пишет событие и сверяет его с решением системы. */
    public function onHumanDecision(Publication $pub, string $decision, ?string $reason, ?int $userId): ?ReviewEvent
    {
        $row = PublishDecision::query()->where('publication_id', $pub->id)->whereNull('human_action')->latest('id')->first();
        $ratio = null;
        if ($decision === 'approve') {
            $ratio = $row && $row->draft_body !== null ? $this->editRatio((string) $row->draft_body, (string) $pub->body) : null;
            $action = $ratio !== null && $ratio <= self::AS_IS_MAX_EDIT ? 'approved_as_is' : 'approved_edited';
        } else {
            $action = 'rejected';
        }
        $row?->forceFill(['human_action' => $action, 'human_at' => now()])->save();

        return ReviewEvent::query()->create([
            'project_id' => $pub->project_id, 'publication_id' => $pub->id, 'story_id' => $row?->story_id, 'action' => $action,
            'edit_ratio' => $ratio, 'reason' => in_array($reason, ['fact_error', 'style', 'other'], true) ? $reason : null, 'user_id' => $userId,
        ]);
    }

    /** Доля изменений между черновиком системы и итоговым текстом, 0–1 (по символам, similar_text; длинные тексты обрезаются). */
    public function editRatio(string $draft, string $final): float
    {
        $a = mb_substr(trim($draft), 0, 6000);
        $b = mb_substr(trim($final), 0, 6000);
        if ($a === $b) {
            return 0.0;
        }
        if ($a === '' || $b === '') {
            return 1.0;
        }
        similar_text($a, $b, $percent);

        return round(1 - $percent / 100, 4);
    }
}
