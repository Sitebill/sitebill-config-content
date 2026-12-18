<?php

namespace App\Configs\Content\Http;

use App\Configs\Content\Ingest\IngestService;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Source;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST приём материалов для поставщиков (docs/roadmap/CONTENT_INGEST_SPEC.md §4–7). */
class IngestController
{
    public const MAX_BODY_BYTES = 2_097_152;
    public const REQUESTS_PER_MINUTE = 60;

    public function ping(Request $request): JsonResponse
    {
        $source = $this->source($request);

        return response()->json([
            'source' => ['id' => $source->id, 'name' => $source->name],
            'mode' => $source->mode,
            'limits' => [
                'requests_per_minute' => self::REQUESTS_PER_MINUTE,
                'max_items_per_request' => IngestService::MAX_ITEMS,
                'max_body_bytes' => self::MAX_BODY_BYTES,
            ],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function store(Request $request, IngestService $ingest): JsonResponse
    {
        $source = $this->source($request);

        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return response()->json(['error' => 'payload_too_large', 'message' => 'Тело запроса больше 2 МБ.'], 413);
        }

        $items = $request->json('items');
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            return response()->json(['error' => 'invalid_request', 'message' => 'Нужен непустой массив items.'], 422);
        }
        if (count($items) > IngestService::MAX_ITEMS) {
            return response()->json(['error' => 'invalid_request', 'message' => 'В одном запросе не больше ' . IngestService::MAX_ITEMS . ' материалов.'], 422);
        }

        return response()->json($ingest->ingest($source, $items));
    }

    public function show(Request $request, string $externalId): JsonResponse
    {
        $item = Item::query()->where('source_id', $this->source($request)->id)->where('external_id', $externalId)->first();
        if (! $item) {
            return response()->json(['error' => 'not_found', 'message' => 'Материал не найден.'], 404);
        }

        return response()->json([
            'external_id' => $item->external_id,
            'state' => $item->state,
            'reason' => $item->skip_reason,
            'received_at' => $item->received_at?->toIso8601String(),
        ]);
    }

    public function retract(Request $request, IngestService $ingest, string $externalId): JsonResponse
    {
        $item = $ingest->retract($this->source($request), $externalId);
        if (! $item) {
            return response()->json(['error' => 'not_found', 'message' => 'Материал не найден.'], 404);
        }

        return response()->json(['external_id' => $item->external_id, 'state' => $item->state]);
    }

    private function source(Request $request): Source
    {
        return $request->attributes->get('contentSource');
    }
}
