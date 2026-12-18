<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Jobs\ProcessItemJob;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\PipelineRules;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;
use App\Configs\Content\Pipeline\ItemProcessor;
use App\Configs\Content\Pipeline\Rules;
use App\Configs\Content\Pipeline\StoryAi;
use App\Configs\Content\Pipeline\StoryService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Админский GraphQL обработки: сюжеты («Входящие» в смысле макета §5.1), действия над ними и правила конвейера.
 * Права проверяет @guard + @can (content.manage) в схеме, тенант — глобальный скоуп моделей.
 */
final class StoryResolver
{
    public function __construct(private readonly StoryService $stories, private readonly ItemProcessor $processor, private readonly StoryAi $ai) {}

    // ------------------------------------------------------------------ сюжеты

    public function stories(mixed $root, array $args): array
    {
        $this->wakeSnoozed();
        $perPage = max(1, min(100, (int) ($args['per_page'] ?? 30)));
        $page = max(1, (int) ($args['page'] ?? 1));
        $q = Story::query()
            ->when(! empty($args['status']), fn ($w) => $args['status'] === 'selected' ? $w->whereIn('status', Story::TAKEN) : $w->where('status', $args['status']), fn ($w) => $w->whereNotIn('status', ['dismissed', 'snoozed']))
            ->when(! empty($args['project_id']), fn ($w) => $w->where('project_id', $args['project_id']))
            ->when(! empty($args['updated_only']), fn ($w) => $w->where('has_updates', true))
            ->when(! empty($args['search']), function ($w) use ($args) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($args['search'])) . '%';
                $w->where(fn ($s) => $s->where('title', 'like', $like)->orWhere('summary', 'like', $like));
            });
        $total = (clone $q)->count();
        $rows = $q->orderByRaw('score is null')->orderByDesc('score')->orderByDesc('last_item_at')->orderByDesc('id')->forPage($page, $perPage)->get();

        return ['total' => $total, 'data' => $this->rows($rows)];
    }

    public function story(mixed $root, array $args): array
    {
        $story = Story::query()->findOrFail($args['id']);

        return $this->rows(collect([$story]), true)[0];
    }

    public function counters(): array
    {
        $this->wakeSnoozed();
        $by = Story::query()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');

        return [
            'inbox' => (int) ($by['inbox'] ?? 0), 'selected' => (int) collect(Story::TAKEN)->sum(fn ($s) => $by[$s] ?? 0), 'snoozed' => (int) ($by['snoozed'] ?? 0), 'dismissed' => (int) ($by['dismissed'] ?? 0),
            'updated' => Story::query()->where('has_updates', true)->whereNotIn('status', ['dismissed'])->count(),
            'unrouted' => Item::query()->where('state', 'unrouted')->where('is_test', false)->count(),
            'skipped' => Item::query()->where('state', 'skipped')->where('is_test', false)->count(),
        ];
    }

    public function setStatus(mixed $root, array $args): array
    {
        $story = Story::query()->findOrFail($args['id']);
        $this->stories->setStatus($story, $args['status'], $args['reason'] ?? null, $args['snoozed_until'] ?? null);

        return $this->rows(collect([$story->refresh()]))[0];
    }

    public function merge(mixed $root, array $args): array
    {
        $into = $this->stories->merge(Story::query()->findOrFail($args['into_id']), Story::query()->findOrFail($args['from_id']));

        return $this->rows(collect([$into->refresh()]), true)[0];
    }

    public function split(mixed $root, array $args): array
    {
        $new = $this->stories->split(Story::query()->findOrFail($args['story_id']), Item::query()->findOrFail($args['item_id']));

        return $this->rows(collect([$new]), true)[0];
    }

    // ------------------------------------------------------------------ ИИ-шаги

    /** Запускает шаг в фоне и сразу возвращает сюжет с меткой «выполняется»; интерфейс опрашивает contentStory, пока метка не снимется. */
    public function runAi(mixed $root, array $args): array
    {
        $story = Story::query()->findOrFail($args['id']);
        $this->ai->start($story, (string) $args['step'], (string) ($args['locale'] ?? 'ru'), Auth::user());

        return $this->rows(collect([$story->refresh()]), true)[0];
    }

    public function score(mixed $root, array $args): array
    {
        return $this->rows(collect([$this->ai->score(Story::query()->findOrFail($args['id']), Auth::user())->refresh()]), true)[0];
    }

    public function extractFacts(mixed $root, array $args): array
    {
        return $this->rows(collect([$this->ai->extractFacts(Story::query()->findOrFail($args['id']), Auth::user())->refresh()]), true)[0];
    }

    public function saveFacts(mixed $root, array $args): array
    {
        return $this->rows(collect([$this->ai->saveFacts(Story::query()->findOrFail($args['story_id']), $args['facts'])->refresh()]), true)[0];
    }

    public function draft(mixed $root, array $args): array
    {
        return $this->rows(collect([$this->ai->draft(Story::query()->findOrFail($args['id']), $args['locale'] ?? 'ru', Auth::user())->refresh()]), true)[0];
    }

    /** Повторно пускает через конвейер материалы, которые не нашли проект или были отсеяны (после правки правил). */
    public function reprocess(mixed $root, array $args): int
    {
        $state = $args['state'];
        if (! in_array($state, ['unrouted', 'skipped'], true)) {
            throw ValidationException::withMessages(['state' => 'Allowed values: unrouted, skipped.']);
        }
        $n = 0;
        foreach (Item::query()->where('state', $state)->where('is_test', false)->orderBy('id')->limit(500)->get() as $item) {
            $item->forceFill(['state' => 'received'])->save();
            $this->processor->process($item);
            $n++;
        }
        PipelineEvents::record('items.reprocessed', 'tenant', 0, ['state' => $state, 'count' => $n]);

        return $n;
    }

    // ------------------------------------------------------------------ правила

    public function rules(mixed $root, array $args): array
    {
        $pid = $args['project_id'] ?? null;
        if ($pid !== null) {
            Project::query()->findOrFail($pid);
        }

        return $this->rulesRow($pid);
    }

    public function saveRules(mixed $root, array $args): array
    {
        $pid = $args['project_id'] ?? null;
        if ($pid !== null) {
            Project::query()->findOrFail($pid);
        }
        $input = $args['input'];
        // Фильтры — на уровне тенанта, маршрутизация — проекта: чужие для уровня ключи не принимаем, чтобы не плодить двусмысленность.
        $allowed = $pid === null ? ['min_chars', 'stop_words', 'stop_sources', 'ad_filter', 'cluster_window_h', 'cluster_threshold'] : ['include_words', 'exclude_words', 'auto_score', 'cluster_window_h', 'cluster_threshold'];
        $merged = array_merge(Rules::current($pid), array_intersect_key($input, array_flip($allowed)));
        Rules::save($pid, $merged, $args['reason'] ?? null, Auth::user());
        PipelineEvents::record('rules.changed', 'project', (int) $pid, ['version' => PipelineRules::query()->where('project_id', $pid)->max('version')], 'info', $pid);

        return $this->rulesRow($pid);
    }

    private function rulesRow(?int $pid): array
    {
        $rules = $pid === null ? Rules::forTenant() : Rules::forProject($pid);
        $all = $rules->all();
        $cur = PipelineRules::query()->where('project_id', $pid)->where('is_current', true)->first();
        $history = PipelineRules::query()->where('project_id', $pid)->orderByDesc('version')->limit(20)->get()->map(fn ($r) => [
            'version' => $r->version, 'created_at' => $r->created_at?->toDateTimeString(), 'reason' => $r->change_reason, 'is_current' => $r->is_current,
        ])->all();

        return [
            'project_id' => $pid, 'version' => $cur?->version ?? 0, 'min_chars' => $all['min_chars'], 'stop_words' => $all['stop_words'], 'stop_sources' => $all['stop_sources'],
            'ad_filter' => $all['ad_filter'], 'cluster_window_h' => $all['cluster_window_h'], 'cluster_threshold' => (float) $all['cluster_threshold'],
            'auto_score' => (bool) $all['auto_score'], 'include_words' => $all['include_words'], 'exclude_words' => $all['exclude_words'], 'history' => $history,
        ];
    }

    // ------------------------------------------------------------------ строки

    /** Отложенные сюжеты, срок которых вышел, возвращаются во «входящие» с пометкой «есть обновления», если что-то пришло. */
    private function wakeSnoozed(): void
    {
        Story::query()->where('status', 'snoozed')->where('snoozed_until', '<=', now())->update(['status' => 'inbox', 'snoozed_until' => null]);
    }

    /** @param \Illuminate\Support\Collection<int, Story> $stories */
    private function rows($stories, bool $detail = false): array
    {
        $ids = $stories->pluck('id');
        $counts = DB::table('content_story_items as si')->join('content_items as i', 'i.id', '=', 'si.item_id')->whereIn('si.story_id', $ids)->where('i.state', '!=', 'retracted')
            ->selectRaw('si.story_id, count(*) as items, count(distinct i.source_id) as sources')->groupBy('si.story_id')->get()->keyBy('story_id');
        $projects = Project::query()->whereIn('id', $stories->pluck('project_id')->unique())->pluck('name', 'id');

        return $stories->map(function (Story $s) use ($counts, $projects, $detail) {
            $row = [
                'id' => $s->id, 'project_id' => $s->project_id, 'project_name' => $projects[$s->project_id] ?? '', 'title' => $s->title, 'summary' => $s->summary,
                'category' => $s->category, 'city' => $s->city, 'score' => $s->score, 'status' => $s->status, 'dismiss_reason' => $s->dismiss_reason,
                'has_updates' => $s->has_updates, 'first_seen_at' => $s->first_seen_at?->toDateTimeString(), 'last_item_at' => $s->last_item_at?->toDateTimeString(),
                'snoozed_until' => $s->snoozed_until?->toDateTimeString(),
                'items_count' => (int) ($counts[$s->id]->items ?? 0), 'sources_count' => (int) ($counts[$s->id]->sources ?? 0), 'items' => null,
                'ai_task' => StoryAi::running($s) ? $s->ai_task : null, 'ai_error' => $s->ai_error, 'score_reason' => $s->score_reason, 'publication_id' => $s->publication_id, 'checks' => $s->checks ?? [], 'facts' => null,
            ];
            if ($detail) {
                $row['facts'] = StoryFact::query()->where('story_id', $s->id)->orderBy('position')->get()->map(fn ($f) => [
                    'id' => $f->id, 'item_id' => $f->item_id, 'text' => $f->text, 'quote' => $f->quote, 'verified' => $f->verified, 'included' => $f->included, 'edited' => $f->edited,
                ])->all();
                $row['items'] = Item::query()->join('content_story_items as si', 'si.item_id', '=', 'content_items.id')->leftJoin('content_sources as src', 'src.id', '=', 'content_items.source_id')
                    ->where('si.story_id', $s->id)->orderBy('content_items.published_at')->orderBy('content_items.id')
                    ->get(['content_items.id', 'content_items.title', 'content_items.body', 'content_items.url', 'content_items.published_at', 'content_items.received_at',
                        'content_items.origin_name', 'content_items.state', 'content_items.duplicate_of_id', 'src.name as source_name'])
                    ->map(fn ($i) => [
                        'id' => $i->id, 'source_name' => $i->source_name ?? '', 'title' => $i->title, 'excerpt' => mb_substr(trim((string) $i->body), 0, 400), 'url' => $i->url,
                        'published_at' => $i->published_at, 'received_at' => $i->received_at, 'origin_name' => $i->origin_name, 'is_duplicate' => $i->duplicate_of_id !== null,
                        'retracted' => $i->state === 'retracted',
                    ])->all();
            }

            return $row;
        })->all();
    }
}
