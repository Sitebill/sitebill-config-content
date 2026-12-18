<?php

namespace App\Configs\Content\Pipeline;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\Story;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Шаги 1–5 конвейера (docs/roadmap/CONTENT_PIPELINE.md §4): normalize → dedup → filter → route → cluster.
 * Всё детерминированно и без ИИ; оценка, факты и черновик подключаются следующими шагами к уже собранным сюжетам.
 * Шаг не вызывает следующий снаружи: цепочку ведёт этот класс. Повторный вызов безопасен (идемпотентно по состоянию материала).
 */
final class ItemProcessor
{
    /** Состояния, из которых материал можно (пере)обработать. Для «routed» и «duplicate» повтор не нужен. */
    public const REPROCESSABLE = ['received', 'unrouted', 'skipped'];

    public function __construct(private readonly StoryService $stories) {}

    /** @return string итоговое состояние материала */
    public function process(Item $item): string
    {
        if ($item->is_test || ! in_array($item->state, self::REPROCESSABLE, true)) {
            return $item->state;
        }
        $source = Source::query()->find($item->source_id);
        $rules = Rules::forTenant();

        $this->normalize($item);
        if ($dupOf = $this->duplicateOf($item)) {
            return $this->markDuplicate($item, $dupOf);
        }
        if ($reason = $this->rejectReason($item, $source, $rules)) {
            $item->forceFill(['state' => 'skipped', 'skip_reason' => $reason, 'duplicate_of_id' => null])->save();
            PipelineEvents::record('item.skipped', 'item', $item->id, ['reason' => $reason], 'info', $source?->default_project_id);

            return 'skipped';
        }

        $projects = $this->route($item, $source);
        if (! $projects) {
            $item->forceFill(['state' => 'unrouted', 'skip_reason' => null, 'duplicate_of_id' => null])->save();
            PipelineEvents::record('item.unrouted', 'item', $item->id, [], 'info');

            return 'unrouted';
        }
        foreach ($projects as $project) {
            $this->cluster($item, $project);
        }
        $item->forceFill(['state' => 'routed', 'skip_reason' => null, 'duplicate_of_id' => null])->save();

        return 'routed';
    }

    // ------------------------------------------------------------------ 1. normalize

    /** Приём уже очистил текст, канонизировал адрес и посчитал хэши; здесь — то, что зависит от содержания: язык. */
    private function normalize(Item $item): void
    {
        if (! $item->language) {
            $lang = Text::language(trim($item->title . "\n" . $item->body));
            if ($lang) {
                $item->forceFill(['language' => $lang])->save();
            }
        }
    }

    // ------------------------------------------------------------------ 2. dedup

    private function duplicateOf(Item $item): ?Item
    {
        if (! $item->url_hash && ! $item->content_hash) {
            return null;
        }
        $original = Item::query()->where('id', '<', $item->id)->where('is_test', false)->whereNotIn('state', ['retracted', 'error'])
            ->where(fn ($q) => $q->when($item->url_hash, fn ($w) => $w->orWhere('url_hash', $item->url_hash))
                ->when($item->content_hash, fn ($w) => $w->orWhere('content_hash', $item->content_hash)))
            ->orderBy('id')->first();

        // Дубль дубля указывает на корень: так «источники» сюжета считаются от одного материала.
        return $original?->duplicate_of_id ? (Item::query()->find($original->duplicate_of_id) ?? $original) : $original;
    }

    private function markDuplicate(Item $item, Item $original): string
    {
        $item->forceFill(['state' => 'duplicate', 'duplicate_of_id' => $original->id, 'skip_reason' => null])->save();
        PipelineEvents::record('item.duplicate', 'item', $item->id, ['of' => $original->id], 'info');
        // Источник дубля остаётся виден в сюжете оригинала.
        $storyIds = DB::table('content_story_items')->where('item_id', $original->id)->pluck('story_id');
        foreach (Story::query()->whereIn('id', $storyIds)->get() as $story) {
            $this->stories->add($story, $item);
        }

        return 'duplicate';
    }

    // ------------------------------------------------------------------ 3. filter

    private function rejectReason(Item $item, ?Source $source, Rules $rules): ?string
    {
        if ($source && in_array($source->id, (array) $rules->get('stop_sources'), true)) {
            return 'source_stopped';
        }
        $body = (string) $item->body;
        if (mb_strlen($body) < (int) $rules->get('min_chars')) {
            return 'too_short';
        }
        $haystack = $item->title . "\n" . $body;
        foreach ((array) $rules->get('stop_words') as $w) {
            if (Text::contains($haystack, $w)) {
                return 'stop_word';
            }
        }
        if ($rules->get('ad_filter')) {
            foreach (Rules::AD_MARKERS as $m) {
                if (Text::contains($haystack, $m)) {
                    return 'advert';
                }
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ 4. route

    /** @return list<Project> проекты, которым материал подходит: по источнику «по умолчанию» и по ключевым словам проекта */
    private function route(Item $item, ?Source $source): array
    {
        $haystack = $item->title . "\n" . $item->body;
        $hit = [];
        foreach (Project::query()->get() as $project) {
            $rules = Rules::forProject($project->id);
            foreach ((array) $rules->get('exclude_words') as $w) {
                if (Text::contains($haystack, $w)) {
                    continue 2;
                }
            }
            $isDefault = $source && (int) $source->default_project_id === (int) $project->id;
            if ($isDefault || $this->keywordHit($project, $rules, $haystack)) {
                $hit[] = $project;
            }
        }

        return $hit;
    }

    private function keywordHit(Project $project, Rules $rules, string $haystack): bool
    {
        $words = array_merge(preg_split('/[,;\n]+/u', (string) $project->keywords, -1, PREG_SPLIT_NO_EMPTY), (array) $rules->get('include_words'));
        foreach ($words as $w) {
            if (Text::contains($haystack, trim($w))) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ 5. cluster

    private function cluster(Item $item, Project $project): void
    {
        // Параллельные материалы одного события не должны породить два сюжета: замок на проект.
        Cache::lock("content-cluster:{$item->tenant_id}:{$project->id}", 15)->block(10, function () use ($item, $project) {
            if (DB::table('content_story_items as si')->join('content_stories as s', 's.id', '=', 'si.story_id')
                ->where('si.item_id', $item->id)->where('s.project_id', $project->id)->exists()) {
                return;
            }
            $rules = Rules::forProject($project->id);
            $story = $this->findStory($item, $project->id, (int) $rules->get('cluster_window_h'), (float) $rules->get('cluster_threshold'));
            if ($story) {
                $this->stories->add($story, $item);

                return;
            }
            $new = $this->stories->create($project->id, $item);
            if ($rules->get('auto_score')) {
                try {
                    app(StoryAi::class)->start($new, 'score', 'ru', null, true);
                } catch (\Throwable $e) {
                    report($e); // автооценка не должна ломать обработку материала
                }
            }
        });
    }

    private function findStory(Item $item, int $projectId, int $windowH, float $threshold): ?Story
    {
        $mine = Text::stems($item->title . ' ' . mb_substr((string) $item->body, 0, 600));
        $mineTitle = Text::stems((string) $item->title);
        $best = null;
        $bestScore = 0.0;
        $candidates = Story::query()->where('project_id', $projectId)->whereIn('status', Story::OPEN)
            ->where('last_item_at', '>=', now()->subHours($windowH))->orderByDesc('last_item_at')->limit(200)->get();
        foreach ($candidates as $story) {
            $others = Item::query()->join('content_story_items as si', 'si.item_id', '=', 'content_items.id')->where('si.story_id', $story->id)
                ->orderByDesc('content_items.id')->limit(20)->get(['content_items.title', 'content_items.body']);
            foreach ($others as $o) {
                $theirs = Text::stems($o->title . ' ' . mb_substr((string) $o->body, 0, 600));
                $score = Text::jaccard($mine, $theirs);
                $shared = count(array_intersect_key($mine, $theirs));
                $titleScore = Text::jaccard($mineTitle, Text::stems((string) $o->title));
                $match = ($score >= $threshold && $shared >= 4) || ($titleScore >= 0.6 && count($mineTitle) >= 3);
                $score = max($score, $titleScore);
                if ($match && $score > $bestScore) {
                    $best = $story;
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }
}
