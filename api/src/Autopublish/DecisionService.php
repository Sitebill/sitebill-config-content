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
            $row->forceFill($attrs + ['attempts' => $row->attempts + 1, 'auto_state' => null, 'hold_until' => null, 'auto_reason' => null])->save();
        } else {
            $row = PublishDecision::query()->create($attrs + ['attempts' => 1, 'first_try_ok' => $allOk]);
        }
        // Решение «публиковать» в режиме limited/auto ставится в ожидание: окно отмены, потом повторная проверка и выдача.
        if ($decision === 'publish') {
            app(AutoPublisher::class)->hold($row, $eff['config'], $story->category);
        }

        return $row;
    }

    /** @return array{0: string, 1: int, 2: list<string>, 3: array} решение, оценка 0–100, стоп-факторы, снимок входных данных */
    public function evaluate(Story $story, array $checks, array $cfg): array
    {
        $items = Item::query()->whereIn('id', fn ($q) => $q->select('item_id')->from('content_story_items')->where('story_id', $story->id))->get(['id', 'source_id', 'retracted_at']);
        $trusts = Source::query()->whereIn('id', $items->pluck('source_id')->unique())->pluck('trust')->values()->all();
        $facts = StoryFact::query()->where('story_id', $story->id)->where('included', true)->get(['verified']);
        $passed = count(array_filter($checks, fn ($c) => ! empty($c['ok'])));

        // Снимок хранит всё, что нужно для пересчёта («что если») без обращения к живым данным.
        $inputs = [
            'checks_passed' => $passed, 'checks_total' => count($checks), 'independent_sources' => $items->pluck('source_id')->unique()->count(), 'trusts' => $trusts,
            'facts_verified_share' => $facts->count() ? round($facts->where('verified', true)->count() / $facts->count(), 3) : 0.0, 'unverified_facts' => $facts->contains(fn ($f) => ! $f->verified),
            'history_share' => round($this->historyShare((int) $story->project_id), 3), 'category' => $story->category, 'has_updates' => (bool) $story->has_updates,
            'retracted' => $items->contains(fn ($i) => $i->retracted_at !== null),
        ];
        $today = PublishDecision::query()->where('project_id', $story->project_id)->where('decision', 'publish')->where('created_at', '>=', now()->subDay())->count();
        [$decision, $verdict, $reasons] = self::judge($inputs, $cfg, $today);

        return [$decision, $verdict, $reasons, $inputs + ['verdict_min' => (int) $cfg['verdict_min']]];
    }

    /**
     * Чистая функция решения по снимку входных данных и настройкам — на ней же считается симуляция «что если».
     * $today — сколько решений «публиковать» у проекта уже было за сутки.
     *
     * @return array{0: string, 1: int, 2: list<string>}
     */
    public static function judge(array $in, array $cfg, int $today): array
    {
        $trusts = (array) ($in['trusts'] ?? []);
        $best = collect($trusts)->map(fn ($t) => self::TRUST_WEIGHT[$t] ?? 0.3)->max() ?? 0.3;
        $total = (int) ($in['checks_total'] ?? 0);
        $checksShare = $total ? (int) $in['checks_passed'] / $total : 0.0;
        $independent = (int) ($in['independent_sources'] ?? 0);
        $sourcesScore = min(1.0, $independent / max(1, (int) $cfg['min_independent_sources'])) * $best;
        $w = ['checks' => (float) $cfg['w_checks'], 'sources' => (float) $cfg['w_sources'], 'facts' => (float) $cfg['w_facts'], 'history' => (float) $cfg['w_history']];
        $sum = array_sum($w) ?: 1.0;
        $verdict = (int) round(100 * ($w['checks'] * $checksShare + $w['sources'] * $sourcesScore + $w['facts'] * (float) ($in['facts_verified_share'] ?? 0) + $w['history'] * (float) ($in['history_share'] ?? 0.5)) / $sum);

        $reasons = [];
        if (! $total || (int) $in['checks_passed'] < $total) {
            $reasons[] = 'checks_failed';
        }
        if (! empty($in['has_updates'])) {
            $reasons[] = 'has_updates';
        }
        if (! empty($in['retracted'])) {
            $reasons[] = 'source_retracted';
        }
        if (! empty($in['unverified_facts'])) {
            $reasons[] = 'unverified_facts';
        }
        if ($independent < (int) $cfg['min_independent_sources'] && ! collect($trusts)->contains(fn ($t) => in_array($t, (array) $cfg['single_source_trusts'], true))) {
            $reasons[] = 'single_source_untrusted';
        }
        $cat = mb_strtolower((string) ($in['category'] ?? ''));
        if ($cat !== '' && collect((array) $cfg['blocked_categories'])->contains(fn ($c) => mb_strtolower($c) === $cat)) {
            $reasons[] = 'blocked_category';
        }
        if ($today >= (int) $cfg['daily_limit']) {
            $reasons[] = 'daily_limit';
        }
        if ($verdict < (int) $cfg['verdict_min']) {
            $reasons[] = 'low_verdict';
        }

        return [$reasons ? 'human' : 'publish', $verdict, $reasons];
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
        $row?->forceFill(['human_action' => $action, 'human_at' => now()] + ($row->auto_state === 'held' ? ['auto_state' => 'cancelled', 'auto_reason' => 'human_decided'] : []))->save();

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
