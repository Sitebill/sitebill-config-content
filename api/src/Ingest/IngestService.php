<?php

namespace App\Configs\Content\Ingest;

use App\Configs\Content\Models\IngestBatch;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\ItemMedia;
use App\Configs\Content\Jobs\ProcessItemJob;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Pipeline\StoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Приём материалов: единственная точка входа для REST API поставщиков, ручного ввода и (позже) импорта файлов.
 * Один набор проверок и один журнал для всех способов (docs/roadmap/CONTENT_PIPELINE.md §1).
 * Тенант уже определён вызывающим (по ключу источника или сессии), задачи и консоль биндят его явно.
 */
final class IngestService
{
    public const MAX_ITEMS = 100;

    public function __construct(private readonly ItemValidator $validator = new ItemValidator()) {}

    /**
     * @param list<mixed> $rawItems
     * @return array{request_id: string, mode: string, results: list<array<string, mixed>>}
     */
    public function ingest(Source $source, array $rawItems, ?string $requestId = null): array
    {
        $requestId ??= (string) Str::ulid();
        $results = [];
        $counts = ['accepted' => 0, 'updated' => 0, 'duplicate' => 0, 'stale' => 0, 'rejected' => 0];
        $errorSummary = [];
        $dailyLeft = max(0, $this->dailyCap() - $this->receivedToday($source));

        foreach ($rawItems as $raw) {
            [$errors, $item] = $this->validator->validate($raw);
            $externalId = is_array($raw) && is_string($raw['external_id'] ?? null) ? $raw['external_id'] : null;

            if ($errors) {
                $results[] = ['external_id' => $externalId, 'status' => 'rejected', 'errors' => $errors];
                $counts['rejected']++;
                foreach ($errors as $e) {
                    $errorSummary[$e['code']] = ($errorSummary[$e['code']] ?? 0) + 1;
                }

                continue;
            }

            $outcome = DB::transaction(fn () => $this->store($source, $item, $dailyLeft));
            if ($outcome['status'] === 'accepted') {
                $dailyLeft--;
            }
            $results[] = ['external_id' => $item['external_id']] + $outcome;
            $counts[$outcome['status']]++;
            if ($outcome['status'] === 'rejected') {
                foreach ($outcome['errors'] as $e) {
                    $errorSummary[$e['code']] = ($errorSummary[$e['code']] ?? 0) + 1;
                }
            }
        }

        $this->closeBatch($source, $requestId, $counts, $errorSummary);

        return ['request_id' => $requestId, 'mode' => $source->mode, 'results' => $results];
    }

    /** Отзыв материала: поставщик (или редактор) сообщает, что он удалён или исправлен по требованию. */
    public function retract(Source $source, string $externalId, string $reason = 'supplier'): ?Item
    {
        $item = Item::query()->where('source_id', $source->id)->where('external_id', $externalId)->first();
        if (! $item) {
            return null;
        }
        if ($item->state !== 'retracted') {
            $item->forceFill(['state' => 'retracted', 'retracted_at' => now()])->save();
            // warn: по отозванному материалу может быть черновик или публикация (фазы 3+ добавят предупреждение редактору).
            PipelineEvents::record('item.retracted', 'item', $item->id, ['source_id' => $source->id, 'reason' => $reason], 'warn');
            app(StoryService::class)->onRetracted($item);
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function store(Source $source, array $item, int $dailyLeft): array
    {
        $existing = Item::query()->where('source_id', $source->id)->where('external_id', $item['external_id'])->lockForUpdate()->first();
        $changeHash = $this->validator->changeHash($item);

        if ($existing) {
            if ($existing->state === 'retracted') {
                return ['status' => 'rejected', 'errors' => [['field' => 'external_id', 'code' => 'retracted']]];
            }
            $storedAt = $existing->supplier_updated_at;
            if ($storedAt && $item['supplier_updated_at'] && $item['supplier_updated_at']->lessThan($storedAt)) {
                return ['status' => 'stale'];
            }
            if ($existing->change_hash === $changeHash) {
                return ['status' => 'duplicate'];
            }
            $existing->fill($this->columns($item, $changeHash))->save();
            $this->replaceMedia($existing, $item['media']);
            PipelineEvents::record('item.updated', 'item', $existing->id, ['source_id' => $source->id]);
            app(StoryService::class)->onUpdated($existing);

            return ['status' => 'updated'];
        }

        if ($dailyLeft <= 0) {
            return ['status' => 'rejected', 'errors' => [['field' => 'item', 'code' => 'quota_exceeded']]];
        }

        $model = new Item($this->columns($item, $changeHash));
        $model->forceFill([
            'source_id' => $source->id,
            'external_id' => $item['external_id'],
            'received_at' => now(),
            'is_test' => $source->mode !== 'live',
        ])->save();
        $this->replaceMedia($model, $item['media']);
        $source->forceFill(['last_item_at' => now()])->save();
        PipelineEvents::record('item.received', 'item', $model->id, ['source_id' => $source->id, 'test' => $model->is_test], 'progress', $source->default_project_id);
        if (! $model->is_test && config('content.pipeline.enabled', true)) {
            // После коммита: задача не должна увидеть материал раньше, чем он записан. Очередь настраивается (в Community — default).
            ProcessItemJob::dispatch((int) $model->tenant_id, $model->id)->onQueue((string) config('content.pipeline.queue', 'default'))->afterCommit();
        }

        return ['status' => 'accepted'];
    }

    /** @param array<string, mixed> $item */
    private function columns(array $item, string $changeHash): array
    {
        return [
            'kind' => $item['kind'],
            'title' => $item['title'],
            'body' => $item['body'],
            'language' => $item['language'],
            'url' => $item['url'],
            'url_hash' => $item['url_hash'],
            'content_hash' => $item['content_hash'],
            'change_hash' => $changeHash,
            'origin_name' => $item['origin_name'],
            'origin_type' => $item['origin_type'],
            'collection_method' => $item['collection_method'],
            'published_at' => $item['published_at'],
            'supplier_updated_at' => $item['supplier_updated_at'],
            'payload' => $item['payload'] ?: null,
        ];
    }

    /** @param list<array<string, mixed>> $media */
    private function replaceMedia(Item $item, array $media): void
    {
        ItemMedia::query()->where('item_id', $item->id)->delete();
        foreach ($media as $m) {
            ItemMedia::query()->create($m + ['item_id' => $item->id]);
        }
    }

    /** @param array<string, int> $counts @param array<string, int> $errors */
    private function closeBatch(Source $source, string $requestId, array $counts, array $errors): void
    {
        IngestBatch::query()->create($counts + [
            'source_id' => $source->id,
            'request_id' => $requestId,
            'errors' => $errors ?: null,
            'received_at' => now(),
        ]);
        PipelineEvents::record('ingest.batch', 'source', $source->id, ['request_id' => $requestId] + $counts, $counts['rejected'] > 0 ? 'warn' : 'info', $source->default_project_id);
    }

    private function dailyCap(): int
    {
        return (int) config('content.ingest.max_items_per_source_per_day', 5000);
    }

    private function receivedToday(Source $source): int
    {
        return Item::query()->where('source_id', $source->id)->where('received_at', '>=', now()->startOfDay())->count();
    }
}
