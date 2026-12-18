<?php

namespace App\Configs\Content\Pipeline;

use App\Ai\AiException;
use App\Ai\AiGateway;
use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Jobs\RunStoryAiJob;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;
use App\Configs\Content\Services\Ai\JsonObject;
use App\Configs\Content\Services\Ai\StoryDraftFeature;
use App\Configs\Content\Services\Ai\StoryFactsFeature;
use App\Configs\Content\Services\Ai\StoryScoreFeature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ИИ-шаги конвейера над сюжетом (docs/roadmap/CONTENT_PIPELINE.md §4, шаги 6–9): оценка, факты с цитатами, черновик, проверки.
 * Модель вызывается только через общий шлюз ядра (свой ключ тенанта → платформенная модель). Главный принцип: текст пишется
 * только из фактов, которые редактор видит и может выключить или поправить, а каждое число и ссылка в черновике сверяется с фактами.
 */
final class StoryAi
{
    private const MAX_MATERIALS = 6;

    public function __construct(private readonly AiGateway $gateway) {}

    public const STEPS = ['score', 'facts', 'draft'];

    /** Метка «выполняется» считается устаревшей через столько минут (задачу могли убить): дальше кнопки снова доступны. */
    public const STALE_MIN = 10;

    /** Запускает шаг в фоне. Возвращает false, если автозапуск не нужен (нет подключённой модели). */
    public function start(Story $story, string $step, string $locale = 'ru', ?User $user = null, bool $auto = false): bool
    {
        if (! in_array($step, self::STEPS, true)) {
            throw ValidationException::withMessages(['step' => 'Allowed values: score, facts, draft.']);
        }
        if ($auto && ! $this->gateway->resolve(app('currentTenant'))) {
            return false;
        }
        if (self::running($story)) {
            throw ValidationException::withMessages(['story' => 'A step is already running for this story.']);
        }
        $story->forceFill(['ai_task' => $step, 'ai_started_at' => now(), 'ai_error' => null])->save();
        RunStoryAiJob::dispatch((int) $story->tenant_id, $story->id, $step, $locale, $user?->id, $auto)->onQueue(config('content.pipeline.ai_queue', 'default'))->afterCommit();

        return true;
    }

    public static function running(Story $story): bool
    {
        return $story->ai_task !== null && $story->ai_started_at !== null && $story->ai_started_at->gt(now()->subMinutes(self::STALE_MIN));
    }

    /** Шаг 6. Оценка 0–100 с причиной; заодно рубрика и город. */
    public function score(Story $story, ?User $user = null): Story
    {
        [$materials] = $this->materials($story);
        $raw = $this->gateway->runFeature(app('currentTenant'), $user, app(StoryScoreFeature::class), ['project' => $this->project($story), 'materials' => $materials]);
        $data = JsonObject::parse($raw);
        if (! isset($data['score']) || ! is_numeric($data['score'])) {
            throw new AiException('Модель не вернула оценку. Попробуйте ещё раз.');
        }
        $story->forceFill([
            'score' => max(0, min(100, (int) round((float) $data['score']))), 'score_reason' => mb_substr(trim((string) ($data['reason'] ?? '')), 0, 400) ?: null,
            'category' => mb_substr(trim((string) ($data['category'] ?? '')), 0, 60) ?: $story->category, 'city' => mb_substr(trim((string) ($data['city'] ?? '')), 0, 60) ?: $story->city,
            'scored_at' => now(),
        ])->save();
        PipelineEvents::record('story.scored', 'story', $story->id, ['score' => $story->score], 'progress', $story->project_id);

        return $story;
    }

    /** Шаг 7. Факты заменяют прежний набор модели; факты, добавленные или правленные редактором, сохраняются. */
    public function extractFacts(Story $story, ?User $user = null): Story
    {
        [$materials, $texts] = $this->materials($story);
        $raw = $this->gateway->runFeature(app('currentTenant'), $user, app(StoryFactsFeature::class), ['project' => $this->project($story), 'materials' => $materials]);
        $list = JsonObject::parse($raw, '[');

        $rows = [];
        foreach ($list as $f) {
            $text = is_array($f) ? trim((string) ($f['text'] ?? '')) : '';
            if ($text === '') {
                continue;
            }
            $quote = trim((string) ($f['quote'] ?? ''));
            $n = (int) ($f['material'] ?? 0);
            $itemId = $materials[$n - 1]['id'] ?? null;
            // Факт «подтверждён», если цитата действительно есть в тексте названного материала (или, если номер перепутан, в любом из них).
            $verified = $quote !== '' && $this->quoteFound($quote, $itemId ? [$texts[$itemId]] : $texts);
            $rows[] = ['item_id' => $itemId, 'text' => mb_substr($text, 0, 600), 'quote' => $quote !== '' ? mb_substr($quote, 0, 600) : null, 'verified' => $verified, 'included' => $verified];
            if (count($rows) >= 12) {
                break;
            }
        }

        DB::transaction(function () use ($story, $rows) {
            StoryFact::query()->where('story_id', $story->id)->where('edited', false)->delete();
            $pos = (int) StoryFact::query()->where('story_id', $story->id)->max('position');
            foreach ($rows as $r) {
                $fact = new StoryFact($r + ['story_id' => $story->id, 'position' => ++$pos]);
                $fact->tenant_id = $story->tenant_id;
                $fact->save();
            }
            $story->forceFill(['facts_at' => now()])->save();
        });
        PipelineEvents::record('story.facts', 'story', $story->id, ['count' => count($rows), 'verified' => count(array_filter($rows, fn ($r) => $r['verified']))], 'progress', $story->project_id);

        return $story;
    }

    /**
     * Ручная правка набора фактов: включить/выключить, поправить текст, добавить свой, убрать лишний (не пришёл в списке — удаляется).
     *
     * @param  list<array{id?: ?int, text: string, included?: bool}>  $input
     */
    public function saveFacts(Story $story, array $input): Story
    {
        $existing = StoryFact::query()->where('story_id', $story->id)->get()->keyBy('id');
        DB::transaction(function () use ($story, $input, $existing) {
            $keep = [];
            foreach (array_values($input) as $i => $row) {
                $text = trim((string) ($row['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $fact = isset($row['id']) ? $existing->get((int) $row['id']) : null;
                if (isset($row['id']) && ! $fact) {
                    throw ValidationException::withMessages(['facts' => 'Fact not found.']);
                }
                $fact ??= new StoryFact(['story_id' => $story->id, 'verified' => true, 'edited' => true]);
                $fact->tenant_id = $story->tenant_id;
                $changed = $fact->exists && $fact->text !== mb_substr($text, 0, 600);
                $fact->fill(['text' => mb_substr($text, 0, 600), 'included' => (bool) ($row['included'] ?? true), 'position' => $i + 1]);
                if ($changed) {
                    $fact->edited = true;
                    $fact->verified = true; // правку сделал человек: он отвечает за текст, сверка с цитатой уже не нужна
                }
                $fact->save();
                $keep[] = $fact->id;
            }
            StoryFact::query()->where('story_id', $story->id)->whereNotIn('id', $keep)->delete();
        });

        return $story;
    }

    /** Шаг 8–9. Черновик по включённым фактам + проверки; результат — публикация в статусе «черновик» и сюжет в «на согласовании». */
    public function draft(Story $story, string $locale = 'ru', ?User $user = null): Story
    {
        if ($story->status === 'dismissed') {
            throw ValidationException::withMessages(['story' => 'The story is dismissed.']);
        }
        $facts = StoryFact::query()->where('story_id', $story->id)->where('included', true)->orderBy('position')->pluck('text')->all();
        if (! $facts) {
            throw ValidationException::withMessages(['facts' => 'No included facts: extract facts first.']);
        }
        $pub = $story->publication_id ? Publication::query()->find($story->publication_id) : null;
        if ($pub && ! in_array($pub->status, ['idea', 'draft'], true)) {
            throw ValidationException::withMessages(['story' => 'The publication is already in work.']);
        }

        $raw = $this->gateway->runFeature(app('currentTenant'), $user, app(StoryDraftFeature::class), [
            'project' => $this->project($story), 'facts' => $facts, 'locale' => in_array($locale, ['ru', 'en', 'sr', 'tg'], true) ? $locale : 'ru',
        ]);
        [$title, $body] = $this->splitTitle($raw, $story->title);
        $checks = $this->checks($body, $facts);

        DB::transaction(function () use ($story, $pub, $title, $body, $checks) {
            $pub ??= new Publication(['project_id' => $story->project_id, 'kind' => 'post', 'sphere' => 'other', 'status' => 'draft']);
            $pub->tenant_id = $story->tenant_id;
            $pub->fill(['title' => mb_substr($title, 0, 200), 'body' => $body])->save();
            $story->forceFill(['publication_id' => $pub->id, 'checks' => $checks, 'has_updates' => false, 'status' => in_array($story->status, ['inbox', 'selected', 'snoozed'], true) ? 'review' : $story->status])->save();
        });
        // Решение «публиковала бы система сама» пишется рядом с черновиком — редактор по-прежнему решает сам.
        if ($saved = Publication::query()->find($story->publication_id)) {
            app(\App\Configs\Content\Autopublish\DecisionService::class)->recordDraft($story, $saved, $checks, $body);
        }
        PipelineEvents::record('story.drafted', 'story', $story->id, ['publication_id' => $story->publication_id, 'checks_failed' => count(array_filter($checks, fn ($c) => ! $c['ok']))], 'progress', $story->project_id);

        return $story;
    }

    // ------------------------------------------------------------------ проверки (без ИИ)

    /**
     * Детерминированные проверки черновика: числа и ссылки/почты/телефоны только из фактов, нормальная длина, нет разметки.
     *
     * @return list<array{code: string, ok: bool, detail: ?string}>
     */
    public function checks(string $body, array $facts): array
    {
        $factText = implode("\n", $facts);
        $out = [];

        $num = fn (string $s) => array_values(array_unique(array_map(fn ($n) => str_replace([' ', ','], ['', '.'], $n), preg_match_all('/\d+(?:[ \x{00A0}]\d{3})*(?:[.,]\d+)?/u', $s, $m) ? $m[0] : [])));
        $known = $num($factText);
        $foreign = array_values(array_diff($num($body), $known));
        $out[] = ['code' => 'numbers', 'ok' => ! $foreign, 'detail' => $foreign ? implode(', ', array_slice($foreign, 0, 6)) : null];

        $contacts = fn (string $s) => array_values(array_unique(preg_match_all('~https?://\S+|[\w.+-]+@[\w-]+\.[\w.-]+|\+?\d[\d\s().-]{8,}\d~u', $s, $m) ? array_map(fn ($c) => rtrim($c, '.,;)'), $m[0]) : []));
        $foreignLinks = array_values(array_filter($contacts($body), fn ($c) => ! str_contains($factText, $c)));
        $out[] = ['code' => 'links', 'ok' => ! $foreignLinks, 'detail' => $foreignLinks ? implode(', ', array_slice($foreignLinks, 0, 4)) : null];

        $len = mb_strlen(trim($body));
        $out[] = ['code' => 'length', 'ok' => $len >= 200, 'detail' => $len >= 200 ? null : (string) $len];
        $out[] = ['code' => 'markup', 'ok' => ! preg_match('/^\s*(#{1,6}\s|[*-]\s)|\*\*/mu', $body), 'detail' => null];

        return $out;
    }

    // ------------------------------------------------------------------ вспомогательное

    /** @return array{0: list<array{n: int, id: int, source: string, title: ?string, text: string}>, 1: array<int, string>} материалы для промпта и тексты по id */
    private function materials(Story $story): array
    {
        $items = Item::query()->join('content_story_items as si', 'si.item_id', '=', 'content_items.id')->leftJoin('content_sources as src', 'src.id', '=', 'content_items.source_id')
            ->where('si.story_id', $story->id)->where('content_items.state', '!=', 'retracted')->whereNull('content_items.duplicate_of_id')
            ->orderBy('content_items.published_at')->orderBy('content_items.id')->limit(self::MAX_MATERIALS)
            ->get(['content_items.id', 'content_items.title', 'content_items.body', 'src.name as source_name']);
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['story' => 'The story has no materials.']);
        }
        $list = [];
        $texts = [];
        foreach ($items->values() as $i => $it) {
            $list[] = ['n' => $i + 1, 'id' => $it->id, 'source' => $it->source_name ?? '', 'title' => $it->title, 'text' => trim((string) $it->body)];
            $texts[$it->id] = trim($it->title . "\n" . $it->body);
        }

        return [$list, $texts];
    }

    private function project(Story $story): array
    {
        return Project::query()->find($story->project_id)?->only(['name', 'topic', 'audience', 'tone', 'keywords', 'competitors']) ?? [];
    }

    private function quoteFound(string $quote, array $texts): bool
    {
        $norm = fn (string $s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)) ?? '');
        $q = $norm($quote);
        if (mb_strlen($q) < 12) {
            return false;
        }
        foreach ($texts as $t) {
            if (str_contains($norm($t), $q)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string} */
    private function splitTitle(string $raw, string $fallback): array
    {
        $raw = trim($raw);
        $title = $fallback;
        if (preg_match('/^\s*' . preg_quote(StoryDraftFeature::TITLE_MARK, '/') . '\s*(.+?)\s*\R(.*)$/usi', $raw, $m)) {
            $title = trim($m[1], " \t\"«»*#");
            $raw = $m[2];
        }
        $body = trim(preg_replace('/[*#`]+/u', '', $raw) ?? $raw);

        return [$title !== '' ? $title : $fallback, $body];
    }
}
