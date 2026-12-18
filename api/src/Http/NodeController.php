<?php

namespace App\Configs\Content\Http;

use App\Configs\Content\Ingest\IngestService;
use App\Configs\Content\Models\Node;
use App\Configs\Content\Models\SourceRun;
use App\Configs\Content\Nodes\NodeService;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST узлов сбора (docs/roadmap/CONTENT_NODE_PROTOCOL.md §3). Все запросы идут от узла к фабрике. */
class NodeController
{
    public const REQUESTS_PER_MINUTE = 120;

    public function __construct(private readonly NodeService $nodes) {}

    /** Обмен одноразового кода на ключ. Без авторизации: защита — хэш кода, срок 30 минут и лимит по IP. */
    public function enroll(Request $request): JsonResponse
    {
        $node = Node::findByCode((string) $request->input('code'));
        if (! $node) {
            return response()->json(['error' => 'forbidden', 'message' => 'Код неверен или истёк.'], 403);
        }
        app()->instance('currentTenant', Tenant::query()->findOrFail($node->tenant_id));
        $key = $this->nodes->enroll($node, $request->all());

        return response()->json(['node_id' => $node->id, 'key' => $key, 'heartbeat_every_s' => Node::HEARTBEAT_EVERY, 'protocol' => NodeService::PROTOCOL]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        return response()->json($this->nodes->heartbeat($this->node($request), $this->nodes->normalizeAcks($request->all())));
    }

    /** Узел отдаёт строку сессии Telegram после входа (docs/NODE_PROTOCOL.md §10). Принимается только под ожидаемым именем. */
    public function putSecret(Request $request, string $name): JsonResponse
    {
        $secret = $this->nodes->storeSession($this->node($request), $name, (string) $request->input('value', ''));

        return response()->json(['name' => $secret->name, 'version' => $secret->version]);
    }

    public function config(Request $request): JsonResponse
    {
        $config = $this->nodes->config($this->node($request));
        $etag = '"' . substr(sha1(json_encode($config)), 0, 12) . '"';
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304)->setEtag(trim($etag, '"'));
        }

        return response()->json($config)->setEtag(trim($etag, '"'));
    }

    public function leases(Request $request): JsonResponse
    {
        $adapters = is_array($request->input('adapters')) ? array_values(array_filter($request->input('adapters'), 'is_string')) : null;
        $runs = $this->nodes->lease($this->node($request), max(1, min(32, (int) $request->input('capacity', 1))), $adapters);

        return $runs ? response()->json(['runs' => $runs]) : response()->json(null, 204);
    }

    public function progress(Request $request, int $run): JsonResponse
    {
        $r = $this->ownRun($request, $run);
        if (! $r) {
            return $this->lost();
        }

        return response()->json(['lease_until' => $this->nodes->progress($r, $request->all())->lease_until->toIso8601String()]);
    }

    public function complete(Request $request, int $run): JsonResponse
    {
        $r = $this->ownRun($request, $run);
        if (! $r) {
            return $this->lost();
        }
        $done = $this->nodes->complete($r, $this->node($request), $request->all());

        return response()->json(['run_id' => $done->id, 'status' => $done->status, 'cursor_advanced' => $done->cursor_out !== null]);
    }

    /** Материалы узла: тот же приём, что у любого поставщика, но от имени источника задания и без ключа источника. */
    public function ingest(Request $request, IngestService $ingest): JsonResponse
    {
        $r = $this->ownRun($request, (int) $request->header('X-Run-Id'));
        if (! $r) {
            return $this->lost();
        }
        if (strlen($request->getContent()) > IngestController::MAX_BODY_BYTES) {
            return response()->json(['error' => 'payload_too_large', 'message' => 'Тело запроса больше 2 МБ.'], 413);
        }
        $items = $request->json('items');
        if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > IngestService::MAX_ITEMS) {
            return response()->json(['error' => 'invalid_request', 'message' => 'Нужен массив items от 1 до ' . IngestService::MAX_ITEMS . ' материалов.'], 422);
        }

        $result = $ingest->ingest($r->source()->firstOrFail(), $items);

        // Что фабрика реально приняла: по этому счётчику решается, двигать ли курсор (NodeService::complete).
        $stats = $r->stats ?? [];
        $in = $stats['ingest'] ?? ['sent' => 0, 'accepted' => 0, 'updated' => 0, 'duplicate' => 0, 'stale' => 0, 'rejected' => 0, 'quota' => 0];
        $in['sent'] += count($items);
        foreach ($result['results'] as $x) {
            $in[$x['status']]++;
            if (($x['errors'][0]['code'] ?? null) === 'quota_exceeded') {
                $in['quota']++;
            }
        }
        $stats['ingest'] = $in;
        $r->forceFill(['stats' => $stats, 'status' => 'running'])->save();

        return response()->json($result);
    }

    private function node(Request $request): Node
    {
        return $request->attributes->get('contentNode');
    }

    /** Задание этого узла, которое ещё в аренде. */
    private function ownRun(Request $request, int $id): ?SourceRun
    {
        return SourceRun::query()->whereKey($id)->where('node_id', $this->node($request)->id)->whereIn('status', ['leased', 'running'])->first();
    }

    private function lost(): JsonResponse
    {
        return response()->json(['error' => 'lease_lost', 'message' => 'Аренда задания потеряна или задание не ваше.'], 409);
    }
}
