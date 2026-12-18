<?php

namespace App\Configs\Content\Pipeline;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Story;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Операции над сюжетами: создание, добавление материала, смена статуса, объединение, разделение, отзыв. */
final class StoryService
{
    public function create(int $projectId, Item $item): Story
    {
        $story = Story::query()->create([
            'project_id' => $projectId, 'title' => Text::headline($item->title, (string) $item->body),
            'summary' => mb_substr(trim((string) $item->body), 0, 280), 'status' => 'inbox',
            'first_seen_at' => now(), 'last_item_at' => now(),
        ]);
        $this->link($story, $item, 'auto');
        PipelineEvents::record('story.created', 'story', $story->id, ['item_id' => $item->id], 'progress', $projectId);

        return $story;
    }

    /** Добавляет материал в сюжет. Для сюжета, который уже взяли в работу, ставит «есть обновления» — черновик сам не переписывается. */
    public function add(Story $story, Item $item, string $by = 'auto'): void
    {
        if (! $this->link($story, $item, $by)) {
            return;
        }
        $story->last_item_at = now();
        if ($story->status !== 'inbox') {
            $story->has_updates = true;
        }
        $story->save();
        PipelineEvents::record('story.item_added', 'story', $story->id, ['item_id' => $item->id], 'progress', $story->project_id);
    }

    private function link(Story $story, Item $item, string $by): bool
    {
        $exists = DB::table('content_story_items')->where('story_id', $story->id)->where('item_id', $item->id)->exists();
        if ($exists) {
            return false;
        }
        DB::table('content_story_items')->insert(['tenant_id' => $story->tenant_id, 'story_id' => $story->id, 'item_id' => $item->id, 'added_by' => $by, 'created_at' => now()]);

        return true;
    }

    public function setStatus(Story $story, string $status, ?string $reason = null, ?string $until = null): Story
    {
        if (! in_array($status, ['inbox', 'selected', 'dismissed', 'snoozed'], true)) {
            throw ValidationException::withMessages(['status' => 'Allowed values: inbox, selected, dismissed, snoozed.']);
        }
        if ($status === 'dismissed' && $reason !== null && ! in_array($reason, Story::DISMISS_REASONS, true)) {
            throw ValidationException::withMessages(['reason' => 'Invalid reason.']);
        }
        if ($status === 'snoozed') {
            $until = $until ? \Carbon\Carbon::parse($until) : now()->addDay();
        }
        $story->forceFill([
            'status' => $status, 'dismiss_reason' => $status === 'dismissed' ? $reason : null,
            'snoozed_until' => $status === 'snoozed' ? $until : null, 'has_updates' => $status === 'selected' ? false : $story->has_updates,
        ])->save();
        PipelineEvents::record('story.' . $status, 'story', $story->id, $reason ? ['reason' => $reason] : [], 'info', $story->project_id);

        return $story;
    }

    /** Все материалы второго сюжета переходят в первый; второй удаляется. Сюжеты должны быть одного проекта. */
    public function merge(Story $into, Story $from): Story
    {
        if ($into->id === $from->id || $into->project_id !== $from->project_id) {
            throw ValidationException::withMessages(['ids' => 'Stories must be different and belong to one project.']);
        }
        DB::transaction(function () use ($into, $from) {
            $have = DB::table('content_story_items')->where('story_id', $into->id)->pluck('item_id')->all();
            DB::table('content_story_items')->where('story_id', $from->id)->whereNotIn('item_id', $have)->update(['story_id' => $into->id, 'added_by' => 'user']);
            DB::table('content_story_items')->where('story_id', $from->id)->delete();
            $into->forceFill(['last_item_at' => max($into->last_item_at, $from->last_item_at)])->save();
            $from->delete();
        });
        PipelineEvents::record('story.merged', 'story', $into->id, ['from' => $from->id], 'info', $into->project_id);

        return $into;
    }

    /** Выносит материал в новый сюжет. Единственный материал сюжета вынести нельзя. */
    public function split(Story $story, Item $item): Story
    {
        $count = DB::table('content_story_items')->where('story_id', $story->id)->count();
        if ($count < 2 || ! DB::table('content_story_items')->where('story_id', $story->id)->where('item_id', $item->id)->exists()) {
            throw ValidationException::withMessages(['item_id' => 'The story needs at least two items to split one off.']);
        }
        $new = DB::transaction(function () use ($story, $item) {
            DB::table('content_story_items')->where('story_id', $story->id)->where('item_id', $item->id)->delete();
            $new = Story::query()->create([
                'project_id' => $story->project_id, 'title' => Text::headline($item->title, (string) $item->body), 'summary' => mb_substr(trim((string) $item->body), 0, 280),
                'status' => 'inbox', 'first_seen_at' => now(), 'last_item_at' => now(),
            ]);
            $this->link($new, $item, 'user');

            return $new;
        });
        PipelineEvents::record('story.split', 'story', $new->id, ['from' => $story->id, 'item_id' => $item->id], 'info', $story->project_id);

        return $new;
    }

    /** Материал отозван поставщиком: сюжет без живых материалов в «входящих» закрывается, в работе — помечается для редактора. */
    public function onRetracted(Item $item): void
    {
        $storyIds = DB::table('content_story_items')->where('item_id', $item->id)->pluck('story_id');
        foreach (Story::query()->whereIn('id', $storyIds)->get() as $story) {
            $alive = DB::table('content_story_items as si')->join('content_items as i', 'i.id', '=', 'si.item_id')
                ->where('si.story_id', $story->id)->where('i.state', '!=', 'retracted')->exists();
            if (! $alive && $story->status === 'inbox') {
                $this->setStatus($story, 'dismissed', 'retracted');
            } elseif ($story->status !== 'inbox') {
                $story->forceFill(['has_updates' => true])->save();
                // Опубликованное на основе отозванного материала снимается сразу, критическое событие уходит в отчёты.
                app(\App\Configs\Content\Delivery\DeliveryService::class)->retractForStory($story);
            }
        }
    }

    /** Материал поставщик исправил: у сюжетов, взятых в работу, ставим «есть обновления». */
    public function onUpdated(Item $item): void
    {
        $ids = DB::table('content_story_items')->where('item_id', $item->id)->pluck('story_id');
        Story::query()->whereIn('id', $ids)->where('status', '!=', 'inbox')->update(['has_updates' => true]);
    }
}
