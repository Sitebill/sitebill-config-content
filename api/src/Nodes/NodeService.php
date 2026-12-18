<?php

namespace App\Configs\Content\Nodes;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Node;
use App\Configs\Content\Models\NodeCommand;
use App\Configs\Content\Models\NodeMetric;
use App\Configs\Content\Models\Secret;
use App\Configs\Content\Models\Setting;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\SourceRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Серверная сторона протокола узлов сбора (docs/roadmap/CONTENT_NODE_PROTOCOL.md). Тенант уже определён вызывающим:
 * по ключу узла в REST или явным биндом в планировщике. Здесь же живут правила состояний узла и аренды заданий.
 */
final class NodeService
{
    public const LEASE_MINUTES = 10;
    public const DEGRADED_AFTER = 3;
    public const AUTO_PAUSE_AFTER = 5;
    public const PROTOCOL = 1;

    // ------------------------------------------------------------------ подключение

    /** @return array{0: Node, 1: string} узел и одноразовый код */
    public function createNode(array $in): array
    {
        $node = new Node([
            'name' => $in['name'], 'labels' => $in['labels'] ?? null, 'concurrency' => max(1, min(32, (int) ($in['concurrency'] ?? 2))),
            'adapters' => $in['adapters'] ?? null, 'enabled' => $in['enabled'] ?? true, 'status' => 'pending',
        ]);
        $node->save();

        return [$node, $node->issueCode()];
    }

    /** Меняет код на ключ. Вызывается без тенанта: тенант берётся из узла. */
    public function enroll(Node $node, array $in): string
    {
        $key = $node->issueKey();
        $node->forceFill([
            'status' => 'online', 'version' => $this->str($in['version'] ?? null, 40), 'capabilities' => $this->adapterList($in['capabilities'] ?? []),
            'last_heartbeat_at' => now(), 'protocol' => (int) ($in['protocol'] ?? self::PROTOCOL),
        ])->save();
        PipelineEvents::record('node.enrolled', 'node', $node->id, ['version' => $node->version]);

        return $key;
    }

    // ------------------------------------------------------------------ heartbeat

    /** @return array<string, mixed> ответ узлу: команды и etag настроек */
    public function heartbeat(Node $node, array $in): array
    {
        $acked = array_filter((array) ($in['acked'] ?? []), 'is_scalar');
        foreach ($acked as $id) {
            // Вход в Telegram без ответа узла — не «ок»: статус неизвестен, секретные данные стираем в любом случае.
            NodeCommand::query()->where('node_id', $node->id)->whereKey($id)->whereNull('acked_at')->whereNotIn('type', NodeCommand::TG_TYPES)->update(['acked_at' => now(), 'result' => 'ok']);
            NodeCommand::query()->where('node_id', $node->id)->whereKey($id)->whereNull('acked_at')->whereIn('type', NodeCommand::TG_TYPES)->update(['acked_at' => now(), 'result' => 'no_result', 'payload' => null]);
        }
        foreach ((array) ($in['results'] ?? []) as $r) {
            if (! is_array($r) || ! isset($r['id'])) {
                continue;
            }
            NodeCommand::query()->where('node_id', $node->id)->whereKey((int) ltrim((string) $r['id'], 'c'))->whereNull('acked_at')->whereIn('type', NodeCommand::TG_TYPES)->update([
                'acked_at' => now(), 'result' => $this->str($r['result'] ?? 'error', 40), 'result_detail' => $this->str($r['detail'] ?? null, 200), 'payload' => null,
            ]);
        }
        // Команда входа, которую узел так и не забрал, не должна хранить телефон и код дольше пятнадцати минут.
        NodeCommand::query()->where('node_id', $node->id)->whereNull('acked_at')->whereIn('type', NodeCommand::TG_TYPES)->where('issued_at', '<', now()->subMinutes(15))
            ->update(['acked_at' => now(), 'result' => 'expired', 'payload' => null]);

        $was = $node->status;
        $node->forceFill([
            'version' => $this->str($in['version'] ?? $node->version, 40),
            'capabilities' => array_key_exists('capabilities', $in) ? $this->adapterList($in['capabilities']) : $node->capabilities,
            'local_secret_names' => array_key_exists('local_secrets', $in) ? array_values(array_filter((array) $in['local_secrets'], 'is_string')) : $node->local_secret_names,
            'last_heartbeat_at' => now(), 'last_metrics' => is_array($in['metrics'] ?? null) ? $in['metrics'] : $node->last_metrics,
        ]);
        if (! in_array($node->status, ['paused', 'draining', 'revoked'], true)) {
            $node->status = $node->fail_streak >= self::DEGRADED_AFTER ? 'degraded' : 'online';
        }
        $node->save();
        $this->saveMetrics($node, $in['metrics'] ?? null);

        if (in_array($was, ['offline', 'pending'], true) && $node->status === 'online') {
            PipelineEvents::record('node.online', 'node', $node->id);
        }

        $commands = NodeCommand::query()->where('node_id', $node->id)->whereNull('acked_at')->orderBy('id')->get(['id', 'type', 'payload'])
            ->map(fn ($c) => ['id' => 'c' . $c->id, 'type' => $c->type] + (in_array($c->type, NodeCommand::TG_TYPES, true) ? ['payload' => $c->payload ?: new \stdClass()] : []))->all();

        return ['next_in_s' => Node::HEARTBEAT_EVERY, 'config_etag' => $this->configEtag($node), 'commands' => $commands];
    }

    /** Команды подтверждаются как «c12»: префикс отсекаем. */
    public function normalizeAcks(array $in): array
    {
        $in['acked'] = array_map(fn ($a) => (int) ltrim((string) $a, 'c'), (array) ($in['acked'] ?? []));

        return $in;
    }

    public function command(Node $node, string $type, ?int $userId = null): NodeCommand
    {
        $cmd = NodeCommand::query()->create(['node_id' => $node->id, 'type' => $type, 'issued_by' => $userId, 'issued_at' => now()]);
        // Состояние меняем сразу, не дожидаясь heartbeat: «paused» узел перестаёт получать задания немедленно.
        $status = ['pause' => 'paused', 'resume' => 'online', 'drain' => 'draining'][$type] ?? null;
        if ($status && $node->status !== 'revoked') {
            $node->forceFill(['status' => $status])->save();
        }

        return $cmd;
    }

    /**
     * Шаг входа в Telegram-аккаунт (docs/NODE_PROTOCOL.md §10). Данные шага уходят узлу в ответе на heartbeat и стираются при ответе.
     *
     * @param  array<string, mixed>  $in
     */
    public function telegramLogin(Node $node, string $step, array $in, ?int $userId): NodeCommand
    {
        $type = ['start' => 'tg_login_start', 'code' => 'tg_login_code', 'password' => 'tg_login_password'][$step] ?? null;
        if (! $type) {
            throw ValidationException::withMessages(['step' => 'Allowed values: start, code, password.']);
        }
        if (! in_array($node->status, ['online', 'degraded'], true) || ! in_array('telegram', (array) $node->capabilities, true)) {
            throw ValidationException::withMessages(['id' => 'The node is offline or has no Telegram adapter.']);
        }
        $name = (string) ($in['secret_name'] ?? '');
        if (! preg_match('/^[a-z0-9_.-]{1,120}$/i', $name)) {
            throw ValidationException::withMessages(['secret_name' => 'Use letters, digits, dot, dash and underscore.']);
        }
        $payload = ['secret_name' => $name];
        if ($step === 'start') {
            if (! Setting::get('telegram_consent')) {
                throw ValidationException::withMessages(['consent' => 'Accept the Telegram collection terms first.']);
            }
            $apiId = (string) ($in['api_id'] ?? '');
            $apiHash = (string) ($in['api_hash'] ?? '');
            $phone = preg_replace('/[\s()-]+/', '', (string) ($in['phone'] ?? ''));
            if (! preg_match('/^\d{3,12}$/', $apiId) || ! preg_match('/^[a-f0-9]{32}$/i', $apiHash) || ! preg_match('/^\+?\d{7,15}$/', (string) $phone)) {
                throw ValidationException::withMessages(['api_id' => 'Check api_id, api_hash and the phone number.']);
            }
            $payload += ['api_id' => (int) $apiId, 'api_hash' => $apiHash, 'phone' => $phone];
        } elseif ($step === 'code') {
            $payload['code'] = preg_replace('/\D+/', '', (string) ($in['code'] ?? ''));
            if (strlen($payload['code']) < 4 || strlen($payload['code']) > 8) {
                throw ValidationException::withMessages(['code' => 'Enter the code from Telegram.']);
            }
        } else {
            $payload['password'] = (string) ($in['password'] ?? '');
            if ($payload['password'] === '' || mb_strlen($payload['password']) > 256) {
                throw ValidationException::withMessages(['password' => 'Enter the password.']);
            }
        }
        // Новый вход вместо незавершённого: старые команды этого узла закрываем, чтобы узел не брал устаревший шаг.
        NodeCommand::query()->where('node_id', $node->id)->whereNull('acked_at')->whereIn('type', NodeCommand::TG_TYPES)->update(['acked_at' => now(), 'result' => 'superseded', 'payload' => null]);

        return NodeCommand::query()->create(['node_id' => $node->id, 'type' => $type, 'issued_by' => $userId, 'issued_at' => now(), 'ref' => $name, 'payload' => $payload]);
    }

    /**
     * Узел сохраняет строку сессии после входа. Принимаем только под именем, которое менеджер сам назвал в недавней команде входа
     * этого узла: узел с ключом не может записать произвольный секрет фабрики.
     */
    public function storeSession(Node $node, string $name, string $value): Secret
    {
        $ok = NodeCommand::query()->where('node_id', $node->id)->whereIn('type', NodeCommand::TG_TYPES)->where('ref', $name)->where('issued_at', '>=', now()->subHour())->exists();
        $data = json_decode($value, true);
        if (! $ok || ! is_array($data) || empty($data['session']) || empty($data['api_id']) || empty($data['api_hash']) || strlen($value) > 20000) {
            throw ValidationException::withMessages(['name' => 'The session is not expected.']);
        }
        $secret = Secret::query()->where('name', $name)->first() ?? new Secret(['name' => $name]);
        $secret->fill(['type' => 'session', 'note' => $secret->note ?: 'Telegram']);
        $secret->setValue($value, null);
        $secret->save();
        PipelineEvents::record('secret.rotated', 'secret', $secret->id, ['name' => $name, 'version' => $secret->version, 'by_node' => $node->id], 'warn');
        // Повторный вход чинит источники, остановленные из-за слетевшей сессии.
        Source::query()->where('secret_ref', $name)->where('paused_reason', 'auth_failed')->update(['paused_reason' => null, 'fail_streak' => 0, 'next_run_at' => null]);

        return $secret;
    }

    public function revoke(Node $node): void
    {
        $node->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'key_hash' => null, 'enroll_code_hash' => null])->save();
        foreach (SourceRun::query()->where('node_id', $node->id)->whereIn('status', ['leased', 'running'])->get() as $run) {
            $this->loseRun($run, 'node_revoked');
        }
        PipelineEvents::record('node.revoked', 'node', $node->id, [], 'warn');
    }

    // ------------------------------------------------------------------ настройки

    /** @return array<string, mixed> */
    public function config(Node $node): array
    {
        $identity = $this->identity();
        $sources = Source::query()->where('channel', 'node')->where('active', true)->whereNull('paused_reason')->orderBy('id')->get()
            ->filter(fn (Source $s) => $this->nodeMatches($node, $s))
            ->map(fn (Source $s) => [
                'source_id' => $s->id, 'adapter' => $s->adapter, 'url' => $s->url, 'interval_min' => $s->fetch_interval_min,
                'max_items_per_run' => $s->max_items_per_run, 'adapter_config' => $s->adapter_config ?: new \stdClass(),
                'secret_ref' => $s->secret_ref,
            ])->values()->all();

        return [
            'protocol' => self::PROTOCOL, 'poll_after_s' => 60,
            'node' => ['enabled' => $node->enabled, 'concurrency' => $node->concurrency, 'adapters' => $node->adapters ?? Node::ADAPTERS],
            'identity' => $identity,
            'politeness' => $this->politeness(),
            'sources' => $sources,
        ];
    }

    public function configEtag(Node $node): string
    {
        return substr(sha1(json_encode($this->config($node))), 0, 12);
    }

    /** @return array{user_agent: ?string, bot_page: ?string} */
    public function identity(): array
    {
        $v = Setting::get('node_identity', []);

        return ['user_agent' => $v['user_agent'] ?? null, 'bot_page' => $v['bot_page'] ?? null];
    }

    /** @return array<string, int> */
    public function politeness(): array
    {
        $v = Setting::get('node_politeness', []);

        return [
            'domain_min_interval_s' => max(1, (int) ($v['domain_min_interval_s'] ?? 5)), 'retries' => (int) ($v['retries'] ?? 3),
            'timeout_s' => (int) ($v['timeout_s'] ?? 20), 'robots_ttl_s' => (int) ($v['robots_ttl_s'] ?? 86400),
        ];
    }

    // ------------------------------------------------------------------ задания

    /** Создаёт задания для источников, которым пора. Идемпотентно: у источника не бывает двух активных заданий. */
    public function scheduleDue(): int
    {
        $created = 0;
        $sources = Source::query()->where('channel', 'node')->where('active', true)->whereNull('paused_reason')->whereNotNull('adapter')->whereNotNull('url')
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()))->get();
        foreach ($sources as $source) {
            if (SourceRun::query()->where('source_id', $source->id)->whereIn('status', SourceRun::ACTIVE)->exists()) {
                continue;
            }
            $this->queueRun($source, false);
            $created++;
        }

        return $created;
    }

    public function queueRun(Source $source, bool $manual): SourceRun
    {
        return SourceRun::query()->create([
            'source_id' => $source->id, 'status' => 'queued', 'scheduled_at' => now(), 'cursor_in' => $manual ? null : $source->cursor, 'manual' => $manual,
        ]);
    }

    /**
     * Отдаёт узлу задания в аренду. Живые источники не выдаются, пока не заполнена личность сборщика (честный User-Agent).
     * @return list<array<string, mixed>>
     */
    public function lease(Node $node, int $capacity, ?array $adapters = null): array
    {
        if (! $node->enabled || in_array($node->status, ['paused', 'draining', 'revoked', 'pending'], true)) {
            return [];
        }
        $identity = $this->identity();
        if (empty($identity['user_agent'])) {
            return [];
        }
        $busy = SourceRun::query()->where('node_id', $node->id)->whereIn('status', ['leased', 'running'])->count();
        $room = max(0, min($capacity, $node->concurrency - $busy));
        if ($room === 0) {
            return [];
        }

        $interval = $this->politeness()['domain_min_interval_s'];
        $out = [];
        $runs = SourceRun::query()->with('source')->where('status', 'queued')->orderBy('scheduled_at')->orderBy('id')->limit(50)->get();
        foreach ($runs as $run) {
            if (count($out) >= $room) {
                break;
            }
            $source = $run->source;
            if (! $source || ! $source->active || $source->paused_reason || ! $this->nodeMatches($node, $source)) {
                continue;
            }
            if ($adapters !== null && ! in_array($source->adapter, $adapters, true)) {
                continue;
            }
            $secrets = $this->secretsFor($node, $source);
            if ($secrets === false) {
                continue; // секрета нет в фабрике, а режим требует его: не отдаём задание, оно ждёт исправления
            }
            // Один аккаунт Telegram — одно активное задание: две сессии одним ключом Telegram считает подозрительными.
            if ($source->adapter === 'telegram' && $source->secret_ref && SourceRun::query()->whereIn('status', ['leased', 'running'])
                ->whereIn('source_id', Source::query()->where('secret_ref', $source->secret_ref)->pluck('id'))->exists()) {
                continue;
            }
            $host = strtolower((string) parse_url((string) $source->url, PHP_URL_HOST));
            // Вежливость к домену: одно задание на домен за интервал, даже при нескольких узлах.
            if ($host !== '' && ! Cache::add("content-domain:{$node->tenant_id}:{$host}", 1, $interval)) {
                continue;
            }
            $leased = DB::transaction(function () use ($run, $node) {
                $fresh = SourceRun::query()->whereKey($run->id)->where('status', 'queued')->lockForUpdate()->first();
                if (! $fresh) {
                    return false;
                }
                $fresh->forceFill(['status' => 'leased', 'node_id' => $node->id, 'leased_at' => now(), 'lease_until' => now()->addMinutes(self::LEASE_MINUTES)])->save();

                return true;
            });
            if (! $leased) {
                continue;
            }
            $item = [
                'run_id' => $run->id, 'source_id' => $source->id, 'adapter' => $source->adapter, 'url' => $source->url,
                'cursor' => $run->cursor_in ?: new \stdClass(), 'limits' => ['max_items' => $source->max_items_per_run],
                'lease_until' => now()->addMinutes(self::LEASE_MINUTES)->toIso8601String(), 'not_before' => now()->toIso8601String(),
                'adapter_config' => $source->adapter_config ?: new \stdClass(),
            ];
            if ($secrets) {
                $item['secrets'] = $secrets;
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return array<string, array{value: string, version: int}>|false false — секрет нужен, но не найден */
    private function secretsFor(Node $node, Source $source): array|false
    {
        if (! $source->secret_ref) {
            return [];
        }
        if ($source->secret_mode === 'node') {
            return in_array($source->secret_ref, $node->local_secret_names ?? [], true) ? [] : false;
        }
        $secret = Secret::query()->where('name', $source->secret_ref)->first();

        return $secret ? [$secret->name => ['value' => $secret->value, 'version' => $secret->version]] : false;
    }

    public function progress(SourceRun $run, array $in): SourceRun
    {
        $stats = array_merge($run->stats ?? [], array_intersect_key($in, array_flip(['fetched', 'sent'])));
        $run->forceFill(['status' => 'running', 'lease_until' => now()->addMinutes(self::LEASE_MINUTES), 'stats' => $stats])->save();

        return $run;
    }

    /**
     * Завершение задания. Курсор двигает фабрика: только при done/partial и только если фабрика приняла всё,
     * что узел отправил (иначе следующий запуск повторит этот — повтор безопасен).
     */
    public function complete(SourceRun $run, Node $node, array $in): SourceRun
    {
        $status = in_array($in['status'] ?? null, ['done', 'partial', 'failed', 'denied'], true) ? $in['status'] : 'failed';
        $source = $run->source()->firstOrFail();
        $stats = array_merge($run->stats ?? [], (array) ($in['stats'] ?? []));
        $ingest = $run->stats['ingest'] ?? [];
        $error = is_array($in['error'] ?? null) ? $in['error'] : null;

        $reportedSent = (int) ($stats['sent'] ?? 0);
        $serverSent = (int) ($ingest['sent'] ?? 0);
        $complete = $serverSent >= $reportedSent && empty($ingest['quota']);
        $advance = in_array($status, ['done', 'partial'], true) && $complete;

        $run->forceFill([
            'status' => $status, 'finished_at' => now(), 'stats' => $stats, 'robots' => is_array($in['robots'] ?? null) ? $in['robots'] : null,
            'cursor_out' => $advance ? ($in['cursor'] ?? null) : null,
            'error_code' => $error ? $this->str($error['code'] ?? 'error', 40) : null,
            'error_message' => $error ? $this->str($error['message'] ?? null, 500) : null,
        ])->save();

        $payload = ['source_id' => $source->id, 'run_id' => $run->id, 'node_id' => $node->id];
        if (! empty($stats['flood_wait_s'])) {
            PipelineEvents::record('source.flood_wait', 'source', $source->id, $payload + ['seconds' => (int) $stats['flood_wait_s']], 'warn');
        }
        if ($status === 'done' || $status === 'partial') {
            $source->forceFill([
                'cursor' => $advance ? ($in['cursor'] ?? $source->cursor) : $source->cursor, 'fail_streak' => 0,
                'next_run_at' => now()->addMinutes(max(1, $source->fetch_interval_min)),
            ])->save();
            $node->forceFill(['fail_streak' => 0])->save();
        } else {
            $this->failSource($source, $run, $status, $payload);
            $node->forceFill(['fail_streak' => $node->fail_streak + ($status === 'failed' ? 1 : 0)])->save();
        }

        return $run;
    }

    private function failSource(Source $source, SourceRun $run, string $status, array $payload): void
    {
        $code = (string) $run->error_code;
        $fail = $source->fail_streak + 1;
        $source->fail_streak = $fail;
        // Повторы с нарастающей паузой: 1, 2, 4… интервала, но не дольше суток.
        $source->next_run_at = now()->addMinutes(min(1440, max(1, $source->fetch_interval_min) * (2 ** min($fail - 1, 5))));

        if ($status === 'denied') {
            $source->paused_reason = 'robots_denied';
            PipelineEvents::record('run.denied', 'source', $source->id, $payload, 'warn');
            PipelineEvents::record('source.paused_auto', 'source', $source->id, $payload + ['reason' => 'robots_denied'], 'warn');
        } elseif ($code === 'protected_channel') {
            $source->paused_reason = 'protected_channel';
            PipelineEvents::record('source.paused_auto', 'source', $source->id, $payload + ['reason' => 'protected_channel'], 'warn');
        } elseif ($code === 'auth_failed') {
            $source->paused_reason = 'auth_failed';
            PipelineEvents::record('source.auth_failed', 'source', $source->id, $payload, 'warn');
        } else {
            PipelineEvents::record('run.failed', 'source', $source->id, $payload + ['code' => $code ?: 'error'], 'warn');
            if ($fail >= self::AUTO_PAUSE_AFTER) {
                $source->paused_reason = 'failures';
                PipelineEvents::record('source.paused_auto', 'source', $source->id, $payload + ['reason' => 'failures'], 'warn');
            }
        }
        $source->save();
    }

    // ------------------------------------------------------------------ плановые проверки

    /** Просроченные аренды → «потеряно», задание создаётся заново. @return int сколько потеряно */
    public function expireLeases(): int
    {
        $lost = 0;
        foreach (SourceRun::query()->whereIn('status', ['leased', 'running'])->where('lease_until', '<', now())->get() as $run) {
            $this->loseRun($run, 'lease_expired');
            $lost++;
        }

        return $lost;
    }

    private function loseRun(SourceRun $run, string $reason): void
    {
        $run->forceFill(['status' => 'lost', 'finished_at' => now(), 'error_code' => $reason])->save();
        $node = $run->node_id ? Node::query()->find($run->node_id) : null;
        if ($node && $reason === 'lease_expired') {
            $node->forceFill(['fail_streak' => $node->fail_streak + 1])->save();
        }
        PipelineEvents::record('run.lost', 'source', $run->source_id, ['run_id' => $run->id, 'node_id' => $run->node_id, 'reason' => $reason], 'warn');
        $source = Source::query()->find($run->source_id);
        if ($source && $source->active && ! $source->paused_reason && ! SourceRun::query()->where('source_id', $source->id)->whereIn('status', SourceRun::ACTIVE)->exists()) {
            $this->queueRun($source, (bool) $run->manual);
        }
    }

    /** Узлы без heartbeat дольше 3 интервалов уходят в offline; их аренды истекут сами. */
    public function markOffline(): int
    {
        $n = 0;
        $limit = now()->subSeconds(Node::HEARTBEAT_EVERY * 3);
        foreach (Node::query()->whereIn('status', ['online', 'degraded', 'draining'])->where('last_heartbeat_at', '<', $limit)->get() as $node) {
            $node->forceFill(['status' => 'offline'])->save();
            PipelineEvents::record('node.offline', 'node', $node->id, ['since' => $node->last_heartbeat_at?->toIso8601String()], 'critical');
            $n++;
        }

        return $n;
    }

    /** Задания, которые ждут дольше 10 минут и которых некому взять, — событие source.unassigned (один раз на задание). */
    public function reportUnassigned(): int
    {
        $n = 0;
        $online = Node::query()->whereIn('status', ['online', 'degraded'])->where('enabled', true)->get();
        foreach (SourceRun::query()->with('source')->where('status', 'queued')->where('scheduled_at', '<', now()->subMinutes(10))->get() as $run) {
            if (! empty($run->stats['unassigned_reported']) || ! $run->source) {
                continue;
            }
            if ($online->contains(fn (Node $nd) => $this->nodeMatches($nd, $run->source))) {
                continue;
            }
            $run->forceFill(['stats' => array_merge($run->stats ?? [], ['unassigned_reported' => true])])->save();
            PipelineEvents::record('source.unassigned', 'source', $run->source_id, ['run_id' => $run->id], 'critical');
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------------ вспомогательное

    /** Подходит ли узел источнику: адаптер разрешён и умеется, метки селектора совпадают. */
    public function nodeMatches(Node $node, Source $source): bool
    {
        if (! $source->adapter) {
            return false;
        }
        $allowed = $node->adapters ?? Node::ADAPTERS;
        if (! in_array($source->adapter, $allowed, true)) {
            return false;
        }
        if ($node->capabilities !== null && $node->capabilities !== [] && ! in_array($source->adapter, $node->capabilities, true)) {
            return false;
        }
        foreach ((array) ($source->node_selector ?? []) as $k => $v) {
            if (($node->labels[$k] ?? null) !== $v) {
                return false;
            }
        }

        return true;
    }

    private function saveMetrics(Node $node, mixed $m): void
    {
        if (! is_array($m)) {
            return;
        }
        $bucket = now()->startOfMinute();
        $runs = (array) ($m['runs'] ?? []);
        NodeMetric::query()->updateOrCreate(['node_id' => $node->id, 'bucket_at' => $bucket], [
            'runs_done' => (int) ($runs['done'] ?? 0), 'runs_failed' => (int) ($runs['failed'] ?? 0),
            'http' => $m['http'] ?? null, 'robots' => $m['robots'] ?? null, 'items' => $m['items'] ?? null,
            'latency_p50' => isset($m['latency_ms']['p50']) ? (int) $m['latency_ms']['p50'] : null,
            'latency_p95' => isset($m['latency_ms']['p95']) ? (int) $m['latency_ms']['p95'] : null,
            'cpu_pct' => isset($m['cpu_pct']) ? (int) $m['cpu_pct'] : null, 'mem_mb' => isset($m['mem_mb']) ? (int) $m['mem_mb'] : null,
        ]);
    }

    /** @return list<string> */
    private function adapterList(mixed $v): array
    {
        return array_values(array_intersect((array) $v, Node::ADAPTERS));
    }

    private function str(mixed $v, int $max): ?string
    {
        return is_string($v) && $v !== '' ? mb_substr($v, 0, $max) : null;
    }
}
