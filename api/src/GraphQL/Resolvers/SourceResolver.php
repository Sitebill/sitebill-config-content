<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Ingest\IngestService;
use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Source;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Админский GraphQL приёма внешних материалов: источники, «Входящие» (фаза 1: список принятого), ручной ввод.
 * Права проверяет @guard + @can в схеме (content.manage), тенант — глобальный скоуп моделей.
 */
final class SourceResolver
{
    // ------------------------------------------------------------------ чтение

    public function sources(): array
    {
        $counts = Item::query()->selectRaw('source_id, count(*) as total, sum(case when received_at >= ? then 1 else 0 end) as today', [now()->startOfDay()])
            ->groupBy('source_id')->get()->keyBy('source_id');

        return Source::query()->orderByRaw("channel = 'manual' desc")->orderBy('name')->get()
            ->map(fn (Source $s) => $this->sourceRow($s, (int) ($counts[$s->id]->total ?? 0), (int) ($counts[$s->id]->today ?? 0)))->all();
    }

    public function items(mixed $root, array $args): array
    {
        $perPage = max(1, min(100, (int) ($args['per_page'] ?? 30)));
        $page = max(1, (int) ($args['page'] ?? 1));

        $q = Item::query()->with('source:id,name')->withCount('media')
            ->when(! empty($args['state']), fn ($w) => $w->where('state', $args['state']))
            ->when(! empty($args['source_id']), fn ($w) => $w->where('source_id', $args['source_id']))
            ->when(isset($args['is_test']), fn ($w) => $w->where('is_test', (bool) $args['is_test']))
            ->when(! empty($args['search']), function ($w) use ($args) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($args['search'])) . '%';
                $w->where(fn ($s) => $s->where('title', 'like', $like)->orWhere('origin_name', 'like', $like));
            });

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('received_at')->orderByDesc('id')->forPage($page, $perPage)->get();

        return ['total' => $total, 'data' => $rows->map(fn (Item $i) => $this->itemRow($i))->all()];
    }

    public function item(mixed $root, array $args): array
    {
        return $this->itemRow(Item::query()->with('source:id,name')->withCount('media')->findOrFail($args['id']), true);
    }

    public function counters(): array
    {
        $sources = Source::query()->get();

        return [
            'received' => Item::query()->where('state', 'received')->where('is_test', false)->count(),
            'test' => Item::query()->where('is_test', true)->count(),
            'sources_active' => $sources->where('active', true)->count(),
            'sources_silent' => $sources->filter(fn (Source $s) => $this->silent($s))->count(),
        ];
    }

    // ------------------------------------------------------------------ источники

    public function createSource(mixed $root, array $args): array
    {
        $in = $args['input'];
        $source = new Source($this->sourceFields($in) + ['channel' => 'api', 'mode' => 'test']);
        $source->save();
        $key = $source->issueKey();
        PipelineEvents::record('source.created', 'source', $source->id, ['channel' => $source->channel]);

        return ['source' => $this->sourceRow($source, 0, 0), 'key' => $key];
    }

    public function saveSource(mixed $root, array $args): array
    {
        $source = Source::query()->findOrFail($args['id']);
        $source->fill($this->sourceFields($args['input'], $source))->save();

        return $this->sourceRow($source, $source->items()->count(), 0);
    }

    public function setSourceMode(mixed $root, array $args): array
    {
        $source = Source::query()->findOrFail($args['id']);
        if (! in_array($args['mode'], Source::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Allowed values: test, live.']);
        }
        if ($source->mode !== $args['mode']) {
            $source->forceFill(['mode' => $args['mode']])->save();
            PipelineEvents::record('source.mode_changed', 'source', $source->id, ['mode' => $source->mode]);
        }

        return $this->sourceRow($source, $source->items()->count(), 0);
    }

    public function rotateSourceKey(mixed $root, array $args): array
    {
        $source = Source::query()->findOrFail($args['id']);
        if ($source->channel !== 'api') {
            throw ValidationException::withMessages(['id' => 'Only a supplier source has a key.']);
        }
        $key = $source->issueKey();
        PipelineEvents::record('source.key_rotated', 'source', $source->id, [], 'warn');

        return ['source' => $this->sourceRow($source, $source->items()->count(), 0), 'key' => $key];
    }

    public function deleteSource(mixed $root, array $args): bool
    {
        $source = Source::query()->findOrFail($args['id']);
        if ($source->channel === 'manual') {
            throw ValidationException::withMessages(['id' => 'The built-in manual source cannot be deleted.']);
        }
        if ($source->items()->exists()) {
            throw ValidationException::withMessages(['id' => 'The source has received items: disable it instead of deleting it.']);
        }
        $source->delete();
        PipelineEvents::record('source.deleted', 'source', (int) $args['id']);

        return true;
    }

    // ------------------------------------------------------------------ материалы

    public function addManualItem(mixed $root, array $args, mixed $context = null): array
    {
        $in = $args['input'];
        $source = Source::query()->where('channel', 'manual')->first()
            ?? Source::query()->create(['name' => Source::MANUAL_NAME, 'channel' => 'manual', 'mode' => 'live', 'trust' => 'unknown']);

        $user = Auth::user();
        $origin = trim((string) ($in['origin_name'] ?? '')) ?: ($user?->name ?: 'Editorial');
        $externalId = 'manual:' . Str::ulid();

        $result = app(IngestService::class)->ingest($source, [array_filter([
            'external_id' => $externalId,
            'kind' => $in['kind'] ?? 'note',
            'title' => $in['title'] ?? null,
            'text' => $in['text'],
            'language' => $in['language'] ?? null,
            'url' => $in['url'] ?? null,
            'published_at' => $in['published_at'] ?? null,
            'collection_method' => 'manual',
            'origin' => ['name' => $origin, 'type' => $in['origin_type'] ?? 'other'],
        ], fn ($v) => $v !== null && $v !== '')]);

        $r = $result['results'][0];
        if ($r['status'] === 'rejected') {
            $messages = [];
            foreach ($r['errors'] as $e) {
                $messages[$e['field']] = $this->errorText($e['code']);
            }
            throw ValidationException::withMessages($messages);
        }

        return $this->itemRow(Item::query()->with('source:id,name')->withCount('media')->where('source_id', $source->id)->where('external_id', $externalId)->firstOrFail());
    }

    public function retractItem(mixed $root, array $args): array
    {
        $item = Item::query()->findOrFail($args['id']);
        app(IngestService::class)->retract($item->source()->firstOrFail(), $item->external_id, 'editor');

        return $this->itemRow($item->refresh()->loadMissing('source:id,name')->loadCount('media'));
    }

    // ------------------------------------------------------------------ строки ответа

    private function sourceFields(array $in, ?Source $current = null): array
    {
        $f = [];
        if (array_key_exists('name', $in)) {
            $name = trim((string) $in['name']);
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withMessages(['name' => 'The name must be 1 to 120 characters.']);
            }
            if (Source::query()->where('name', $name)->when($current, fn ($q) => $q->whereKeyNot($current->id))->exists()) {
                throw ValidationException::withMessages(['name' => 'A source with this name already exists.']);
            }
            $f['name'] = $name;
        }
        if (! empty($in['trust'])) {
            if (! in_array($in['trust'], Source::TRUSTS, true)) {
                throw ValidationException::withMessages(['trust' => 'Invalid value.']);
            }
            $f['trust'] = $in['trust'];
        }
        foreach (['active', 'expected_interval_min'] as $k) {
            if (array_key_exists($k, $in)) {
                $f[$k] = $in[$k];
            }
        }
        if (array_key_exists('default_project_id', $in)) {
            $pid = $in['default_project_id'];
            if ($pid !== null && ! Project::query()->whereKey($pid)->exists()) {
                throw ValidationException::withMessages(['default_project_id' => 'Project not found.']);
            }
            $f['default_project_id'] = $pid;
        }
        if (isset($f['expected_interval_min']) && $f['expected_interval_min'] < 1) {
            $f['expected_interval_min'] = null;
        }

        return $f;
    }

    private function sourceRow(Source $s, int $total, int $today): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'channel' => $s->channel,
            'trust' => $s->trust,
            'mode' => $s->mode,
            'active' => $s->active,
            'default_project_id' => $s->default_project_id,
            'expected_interval_min' => $s->expected_interval_min,
            'last_item_at' => $s->last_item_at?->toDateTimeString(),
            'key_prefix' => $s->key_prefix,
            'items_total' => $total,
            'items_today' => $today,
            'silent' => $this->silent($s),
            'adapter' => $s->adapter,
            'url' => $s->url,
            'fetch_interval_min' => $s->fetch_interval_min,
            'max_items_per_run' => $s->max_items_per_run,
            'secret_ref' => $s->secret_ref,
            'secret_mode' => $s->secret_mode,
            'paused_reason' => $s->paused_reason,
            'next_run_at' => $s->next_run_at?->toDateTimeString(),
            'node_selector' => collect($s->node_selector ?? [])->map(fn ($v, $k) => ['key' => (string) $k, 'value' => (string) $v])->values()->all(),
        ];
    }

    /** Источник «молчит»: ждём материалы раз в N минут, а их нет дольше двух интервалов. */
    private function silent(Source $s): bool
    {
        if (! $s->active || $s->channel !== 'api' || $s->mode !== 'live' || ! $s->expected_interval_min) {
            return false;
        }
        $since = $s->last_item_at ?? $s->key_rotated_at ?? $s->created_at;

        return $since && $since->lt(now()->subMinutes($s->expected_interval_min * 2));
    }

    private function itemRow(Item $i, bool $full = false): array
    {
        $payload = $i->payload ?? [];

        return [
            'id' => $i->id,
            'source_id' => $i->source_id,
            'source_name' => $i->source?->name ?? '',
            'external_id' => $i->external_id,
            'kind' => $i->kind,
            'title' => $i->title,
            'excerpt' => Str::limit(trim(preg_replace('/\s+/u', ' ', $i->body) ?? ''), 240),
            'body' => $full ? $i->body : null,
            'language' => $i->language,
            'url' => $i->url,
            'origin_name' => $i->origin_name,
            'origin_type' => $i->origin_type,
            'collection_method' => $i->collection_method,
            'published_at' => $i->published_at?->toDateTimeString(),
            'received_at' => $i->received_at?->toDateTimeString(),
            'state' => $i->state,
            'skip_reason' => $i->skip_reason,
            'is_test' => $i->is_test,
            'media_count' => (int) ($i->media_count ?? 0),
            'tags' => $payload['tags'] ?? [],
            'forwarded_from' => $payload['forwarded_from']['name'] ?? null,
        ];
    }

    private function errorText(string $code): string
    {
        return [
            'required' => 'The field is required.',
            'too_long' => 'Too long.',
            'empty_text' => 'The text is empty.',
            'bad_date' => 'Use ISO 8601 with an offset (2026-12-16T10:14:00+01:00).',
            'bad_url' => 'An absolute http(s) URL is required.',
            'bad_value' => 'Invalid value.',
            'html_not_allowed' => 'HTML is not accepted: paste plain text only.',
            'quota_exceeded' => 'The daily intake limit is reached.',
        ][$code] ?? 'Invalid value.';
    }
}
