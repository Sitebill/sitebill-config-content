<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Node;
use App\Configs\Content\Models\NodeCommand;
use App\Configs\Content\Models\Secret;
use App\Configs\Content\Models\Setting;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\SourceRun;
use App\Configs\Content\Nodes\NodeService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Админский GraphQL узлов сбора, секретов и источников-«узловых» (docs/roadmap/CONTENT_PIPELINE.md §9).
 * Узлы и секреты — только владелец (content.team): они дают доступ к чужим учёткам и серверам.
 * Источники узлового канала правит редактор (content.manage). Значения секретов наружу не отдаются.
 */
final class NodeResolver
{
    public function __construct(private readonly NodeService $nodes) {}

    // ------------------------------------------------------------------ узлы

    public function nodes(): array
    {
        $running = SourceRun::query()->whereIn('status', ['leased', 'running'])->selectRaw('node_id, count(*) c')->groupBy('node_id')->pluck('c', 'node_id');

        return Node::query()->orderBy('name')->get()->map(fn (Node $n) => $this->nodeRow($n, (int) ($running[$n->id] ?? 0)))->all();
    }

    public function createNode(mixed $root, array $args): array
    {
        $in = $args['input'];
        $this->assertNodeName($in['name'] ?? '');
        [$node, $code] = $this->nodes->createNode($this->nodeFields($in) + ['name' => trim($in['name'])]);
        PipelineEvents::record('node.created', 'node', $node->id);

        return ['node' => $this->nodeRow($node, 0), 'code' => $code];
    }

    public function saveNode(mixed $root, array $args): array
    {
        $node = Node::query()->findOrFail($args['id']);
        if (isset($args['input']['name'])) {
            $this->assertNodeName($args['input']['name'], $node);
            $node->name = trim($args['input']['name']);
        }
        $node->fill($this->nodeFields($args['input']))->save();

        return $this->nodeRow($node, 0);
    }

    /** Новый одноразовый код: только пока узел ещё не подключён. */
    public function regenerateNodeCode(mixed $root, array $args): array
    {
        $node = Node::query()->findOrFail($args['id']);
        if ($node->status !== 'pending') {
            throw ValidationException::withMessages(['id' => 'The node is already connected.']);
        }

        return ['node' => $this->nodeRow($node, 0), 'code' => $node->issueCode()];
    }

    public function nodeCommand(mixed $root, array $args): array
    {
        $node = Node::query()->findOrFail($args['id']);
        if (! in_array($args['type'], Node::COMMANDS, true)) {
            throw ValidationException::withMessages(['type' => 'Allowed values: ' . implode(', ', Node::COMMANDS) . '.']);
        }
        if (in_array($node->status, ['pending', 'revoked'], true)) {
            throw ValidationException::withMessages(['id' => 'The node is not connected.']);
        }
        $this->nodes->command($node, $args['type'], Auth::id());
        PipelineEvents::record('node.command', 'node', $node->id, ['type' => $args['type']]);

        return $this->nodeRow($node->refresh(), 0);
    }

    /** Шаг входа в Telegram-аккаунт: команда узлу с данными шага (стираются, когда узел ответил). */
    public function telegramLogin(mixed $root, array $args): array
    {
        $node = Node::query()->findOrFail($args['id']);
        $cmd = $this->nodes->telegramLogin($node, (string) $args['step'], $args, Auth::id());
        PipelineEvents::record('node.tg_login', 'node', $node->id, ['step' => $args['step'], 'secret' => $cmd->ref]);

        return ['command_id' => $cmd->id, 'status' => 'pending', 'result' => null, 'detail' => null];
    }

    public function telegramLoginResult(mixed $root, array $args): array
    {
        $cmd = NodeCommand::query()->whereIn('type', NodeCommand::TG_TYPES)->findOrFail($args['command_id']);

        return ['command_id' => $cmd->id, 'status' => $cmd->acked_at ? 'done' : 'pending', 'result' => $cmd->result, 'detail' => $cmd->result_detail];
    }

    public function telegramConsent(): bool
    {
        return (bool) Setting::get('telegram_consent');
    }

    public function acceptTelegramConsent(): bool
    {
        Setting::put('telegram_consent', ['user_id' => Auth::id(), 'at' => now()->toDateTimeString()]);
        PipelineEvents::record('telegram.consent', 'tenant', 0, ['user_id' => Auth::id()], 'warn');

        return true;
    }

    public function revokeNode(mixed $root, array $args): array
    {
        $node = Node::query()->findOrFail($args['id']);
        $this->nodes->revoke($node);

        return $this->nodeRow($node->refresh(), 0);
    }

    /** Удалить можно только неподключённый или отозванный узел: у остальных есть история заданий. */
    public function deleteNode(mixed $root, array $args): bool
    {
        $node = Node::query()->findOrFail($args['id']);
        if (! in_array($node->status, ['pending', 'revoked'], true)) {
            throw ValidationException::withMessages(['id' => 'Revoke the node first.']);
        }
        $node->delete();

        return true;
    }

    // ------------------------------------------------------------------ секреты

    public function secrets(): array
    {
        $used = Source::query()->whereNotNull('secret_ref')->get(['id', 'name', 'secret_ref'])->groupBy('secret_ref');

        return Secret::query()->orderBy('name')->get()->map(fn (Secret $s) => [
            'id' => $s->id, 'name' => $s->name, 'type' => $s->type, 'last4' => $s->last4, 'version' => $s->version, 'note' => $s->note,
            'rotated_at' => $s->rotated_at?->toDateTimeString(),
            'used_by' => ($used[$s->name] ?? collect())->pluck('name')->values()->all(),
        ])->all();
    }

    /** Создаёт секрет или меняет значение у существующего (имя то же, версия растёт). Значение обратно не возвращается. */
    public function saveSecret(mixed $root, array $args): array
    {
        $in = $args['input'];
        $name = trim((string) ($in['name'] ?? ''));
        if (! preg_match('/^[a-z0-9_.-]{1,120}$/i', $name)) {
            throw ValidationException::withMessages(['name' => 'Use letters, digits, dot, dash and underscore.']);
        }
        $type = $in['type'] ?? 'token';
        if (! in_array($type, Secret::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Invalid value.']);
        }
        $value = (string) ($in['value'] ?? '');
        $secret = Secret::query()->where('name', $name)->first();
        if (! $secret && $value === '') {
            throw ValidationException::withMessages(['value' => 'The value is required.']);
        }
        $secret ??= new Secret(['name' => $name]);
        $secret->fill(['type' => $type, 'note' => isset($in['note']) ? mb_substr($in['note'], 0, 200) : $secret->note]);
        $changed = $value !== '';
        if ($changed) {
            $secret->setValue($value, Auth::id());
        }
        $secret->save();
        // В журнал — только факт и версия: ни значения, ни его кусков (кроме last4 в самой записи).
        PipelineEvents::record($changed ? 'secret.rotated' : 'secret.updated', 'secret', $secret->id, ['name' => $name, 'version' => $secret->version], 'warn');

        return collect($this->secrets())->firstWhere('id', $secret->id);
    }

    public function deleteSecret(mixed $root, array $args): bool
    {
        $secret = Secret::query()->findOrFail($args['id']);
        if (Source::query()->where('secret_ref', $secret->name)->exists()) {
            throw ValidationException::withMessages(['id' => 'The secret is used by a source.']);
        }
        $secret->delete();
        PipelineEvents::record('secret.deleted', 'secret', (int) $args['id'], ['name' => $secret->name], 'warn');

        return true;
    }

    // ------------------------------------------------------------------ настройки сбора

    public function collectionSettings(): array
    {
        return ['identity' => $this->nodes->identity(), 'politeness' => $this->nodes->politeness()];
    }

    public function saveCollectionSettings(mixed $root, array $args): array
    {
        $in = $args['input'];
        $ua = trim((string) ($in['user_agent'] ?? ''));
        $page = trim((string) ($in['bot_page'] ?? ''));
        if ($ua !== '' && (mb_strlen($ua) > 200 || ! preg_match('/https?:\/\//i', $ua . ' ' . $page))) {
            throw ValidationException::withMessages(['user_agent' => 'Add a link to a page describing the bot (in the name or in the page field).']);
        }
        Setting::put('node_identity', ['user_agent' => $ua ?: null, 'bot_page' => $page ?: null]);
        Setting::put('node_politeness', [
            'domain_min_interval_s' => max(1, min(3600, (int) ($in['domain_min_interval_s'] ?? 5))),
            'retries' => max(0, min(10, (int) ($in['retries'] ?? 3))),
            'timeout_s' => max(5, min(120, (int) ($in['timeout_s'] ?? 20))),
            'robots_ttl_s' => max(60, min(604800, (int) ($in['robots_ttl_s'] ?? 86400))),
        ]);

        return $this->collectionSettings();
    }

    // ------------------------------------------------------------------ источники узлового канала

    public function saveNodeSource(mixed $root, array $args): array
    {
        $in = $args['input'];
        $source = ! empty($args['id']) ? Source::query()->where('channel', 'node')->findOrFail($args['id']) : new Source(['channel' => 'node', 'mode' => 'test']);

        $f = [];
        if (isset($in['name'])) {
            $name = trim($in['name']);
            if ($name === '' || mb_strlen($name) > 120 || Source::query()->where('name', $name)->when($source->exists, fn ($q) => $q->whereKeyNot($source->id))->exists()) {
                throw ValidationException::withMessages(['name' => 'The name must be unique, 1 to 120 characters.']);
            }
            $f['name'] = $name;
        }
        if (isset($in['adapter'])) {
            if (! in_array($in['adapter'], Node::ADAPTERS, true)) {
                throw ValidationException::withMessages(['adapter' => 'Invalid value.']);
            }
            $f['adapter'] = $in['adapter'];
        }
        if (isset($in['url'])) {
            $url = trim($in['url']);
            if (! preg_match('#^https?://[^\s/]+#i', $url) || mb_strlen($url) > 2000) {
                throw ValidationException::withMessages(['url' => 'Enter a full http(s) address.']);
            }
            $f['url'] = $url;
        }
        foreach (['trust' => Source::TRUSTS] as $k => $allowed) {
            if (isset($in[$k])) {
                if (! in_array($in[$k], $allowed, true)) {
                    throw ValidationException::withMessages([$k => 'Invalid value.']);
                }
                $f[$k] = $in[$k];
            }
        }
        if (isset($in['fetch_interval_min'])) {
            $f['fetch_interval_min'] = max(5, min(10080, (int) $in['fetch_interval_min']));
        }
        if (isset($in['max_items_per_run'])) {
            $f['max_items_per_run'] = max(1, min(100, (int) $in['max_items_per_run']));
        }
        if (array_key_exists('secret_ref', $in)) {
            $ref = $in['secret_ref'] ?: null;
            if (($in['secret_mode'] ?? $source->secret_mode ?? 'factory') === 'factory' && $ref && ! Secret::query()->where('name', $ref)->exists()) {
                throw ValidationException::withMessages(['secret_ref' => 'Secret not found.']);
            }
            $f['secret_ref'] = $ref;
        }
        if (isset($in['secret_mode'])) {
            if (! in_array($in['secret_mode'], ['factory', 'node'], true)) {
                throw ValidationException::withMessages(['secret_mode' => 'Invalid value.']);
            }
            $f['secret_mode'] = $in['secret_mode'];
        }
        if (array_key_exists('node_selector', $in)) {
            $f['node_selector'] = $this->labels($in['node_selector']);
        }
        if (isset($in['active'])) {
            $f['active'] = (bool) $in['active'];
        }
        $adapter = $f['adapter'] ?? $source->adapter;
        if (array_key_exists('adapter_config', $in) || ($adapter === 'telegram' && ! $source->exists)) {
            $f['adapter_config'] = $this->adapterConfig($adapter, $in['adapter_config'] ?? ($source->adapter_config ? json_encode($source->adapter_config) : null));
        }
        if ($adapter === 'telegram') {
            if (! Setting::get('telegram_consent')) {
                throw ValidationException::withMessages(['adapter' => 'Accept the Telegram collection terms first.']);
            }
            $channel = $f['adapter_config']['channel'] ?? ($source->adapter_config['channel'] ?? null);
            if (! $channel) {
                throw ValidationException::withMessages(['adapter_config' => 'Enter the channel name.']);
            }
            $f['url'] = 'https://t.me/' . $channel;
            $ref = array_key_exists('secret_ref', $f) ? $f['secret_ref'] : $source->secret_ref;
            if ($ref && Source::query()->where('adapter', 'telegram')->where('secret_ref', $ref)->when($source->exists, fn ($q) => $q->whereKeyNot($source->id))->count() >= (int) config('content.telegram.max_channels_per_account', 30)) {
                throw ValidationException::withMessages(['secret_ref' => 'Too many channels for one Telegram account.']);
            }
        }
        if (! $source->exists && (empty($f['name']) || empty($f['adapter']) || empty($f['url']))) {
            throw ValidationException::withMessages(['name' => 'Name, adapter and address are required.']);
        }

        $new = ! $source->exists;
        $source->fill($f)->save();
        if ($new) {
            PipelineEvents::record('source.created', 'source', $source->id, ['channel' => 'node', 'adapter' => $source->adapter]);
        }

        return $this->sourceRow($source);
    }

    /** Снять автопаузу (после исправления причины) или поставить задание на сбор вне расписания. */
    public function resumeSource(mixed $root, array $args): array
    {
        $source = Source::query()->where('channel', 'node')->findOrFail($args['id']);
        $source->forceFill(['paused_reason' => null, 'fail_streak' => 0, 'next_run_at' => null])->save();
        PipelineEvents::record('source.resumed', 'source', $source->id);

        return $this->sourceRow($source);
    }

    public function runSourceNow(mixed $root, array $args): array
    {
        $source = Source::query()->where('channel', 'node')->findOrFail($args['id']);
        if (! SourceRun::query()->where('source_id', $source->id)->whereIn('status', SourceRun::ACTIVE)->exists()) {
            $this->nodes->queueRun($source, true);
        }

        return $this->sourceRow($source);
    }

    public function runs(mixed $root, array $args): array
    {
        return SourceRun::query()->with(['source:id,name', 'node:id,name'])
            ->when(! empty($args['source_id']), fn ($q) => $q->where('source_id', $args['source_id']))
            ->when(! empty($args['node_id']), fn ($q) => $q->where('node_id', $args['node_id']))
            ->orderByDesc('id')->limit(max(1, min(100, (int) ($args['limit'] ?? 30))))->get()
            ->map(fn (SourceRun $r) => [
                'id' => $r->id, 'source_id' => $r->source_id, 'source_name' => $r->source?->name ?? '', 'node_name' => $r->node?->name,
                'status' => $r->status, 'scheduled_at' => $r->scheduled_at?->toDateTimeString(), 'finished_at' => $r->finished_at?->toDateTimeString(),
                'fetched' => (int) ($r->stats['fetched'] ?? 0), 'accepted' => (int) ($r->stats['ingest']['accepted'] ?? 0),
                'error_code' => $r->error_code, 'manual' => $r->manual,
            ])->all();
    }

    // ------------------------------------------------------------------ строки

    private function nodeRow(Node $n, int $running): array
    {
        return [
            'id' => $n->id, 'name' => $n->name, 'status' => $n->status, 'enabled' => $n->enabled, 'version' => $n->version,
            'concurrency' => $n->concurrency, 'adapters' => $n->adapters ?? Node::ADAPTERS, 'capabilities' => $n->capabilities ?? [],
            'labels' => $this->labelPairs($n->labels), 'running' => $running, 'key_prefix' => $n->key_prefix,
            'last_heartbeat_at' => $n->last_heartbeat_at?->toDateTimeString(), 'fail_streak' => $n->fail_streak,
            'cpu_pct' => $n->last_metrics['cpu_pct'] ?? null, 'mem_mb' => $n->last_metrics['mem_mb'] ?? null,
            'local_secrets' => $n->local_secret_names ?? [],
        ];
    }

    /** JSON-настройки адаптера. У telegram — только известные поля с границами; у остальных — объект как есть (до 4 КБ). */
    private function adapterConfig(?string $adapter, ?string $json): array
    {
        $data = $json === null || $json === '' ? [] : json_decode($json, true);
        if (! is_array($data) || strlen((string) $json) > 4000) {
            throw ValidationException::withMessages(['adapter_config' => 'Enter a JSON object up to 4 KB.']);
        }
        if ($adapter !== 'telegram') {
            return $data;
        }
        $channel = preg_replace('#^(https?://)?t\.me/#i', '', trim((string) ($data['channel'] ?? '')));
        $channel = ltrim((string) $channel, '@');
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', (string) $channel)) {
            throw ValidationException::withMessages(['adapter_config' => 'Enter a public channel name like @name.']);
        }

        return ['channel' => $channel, 'min_interval_s' => max(1, min(60, (int) ($data['min_interval_s'] ?? 3))), 'backfill_days' => max(0, min(60, (int) ($data['backfill_days'] ?? 7)))];
    }

    private function sourceRow(Source $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'channel' => $s->channel, 'trust' => $s->trust, 'mode' => $s->mode, 'active' => $s->active,
            'default_project_id' => $s->default_project_id, 'expected_interval_min' => $s->expected_interval_min,
            'last_item_at' => $s->last_item_at?->toDateTimeString(), 'key_prefix' => $s->key_prefix,
            'items_total' => $s->items()->count(), 'items_today' => 0, 'silent' => false,
            'adapter' => $s->adapter, 'url' => $s->url, 'fetch_interval_min' => $s->fetch_interval_min, 'max_items_per_run' => $s->max_items_per_run,
            'adapter_config' => $s->adapter_config ? json_encode($s->adapter_config, JSON_UNESCAPED_UNICODE) : null, 'secret_ref' => $s->secret_ref, 'secret_mode' => $s->secret_mode, 'paused_reason' => $s->paused_reason,
            'next_run_at' => $s->next_run_at?->toDateTimeString(), 'node_selector' => $this->labelPairs($s->node_selector),
        ];
    }

    private function nodeFields(array $in): array
    {
        $f = [];
        if (isset($in['enabled'])) {
            $f['enabled'] = (bool) $in['enabled'];
        }
        if (isset($in['concurrency'])) {
            $f['concurrency'] = max(1, min(32, (int) $in['concurrency']));
        }
        if (array_key_exists('adapters', $in)) {
            $f['adapters'] = $in['adapters'] === null ? null : array_values(array_intersect($in['adapters'], Node::ADAPTERS));
        }
        if (array_key_exists('labels', $in)) {
            $f['labels'] = $this->labels($in['labels']);
        }

        return $f;
    }

    private function assertNodeName(string $name, ?Node $current = null): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'The name must be 1 to 120 characters.']);
        }
        if (Node::query()->where('name', $name)->when($current, fn ($q) => $q->whereKeyNot($current->id))->exists()) {
            throw ValidationException::withMessages(['name' => 'A node with this name already exists.']);
        }
    }

    /** Метки приходят списком пар {key, value}, хранятся картой. */
    private function labels(?array $pairs): ?array
    {
        $out = [];
        foreach ($pairs ?? [] as $p) {
            $k = trim((string) ($p['key'] ?? ''));
            if ($k !== '' && mb_strlen($k) <= 40) {
                $out[$k] = mb_substr((string) ($p['value'] ?? ''), 0, 80);
            }
        }

        return $out ?: null;
    }

    private function labelPairs(?array $map): array
    {
        return collect($map ?? [])->map(fn ($v, $k) => ['key' => (string) $k, 'value' => (string) $v])->values()->all();
    }
}
