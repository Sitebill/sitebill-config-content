<?php

use App\Configs\Content\Models\Node;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\Secret;
use App\Configs\Content\Models\Setting;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\SourceRun;
use App\Configs\Content\Nodes\NodeService;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

require_once __DIR__ . '/../Support.php';

// Контент-фабрика, фаза 2: управляемые узлы сбора (docs/roadmap/CONTENT_NODE_PROTOCOL.md).

// Обработка материалов (сюжеты) проверяется отдельно в ContentPipelineTest; здесь она не должна менять состояния.
beforeEach(fn () => config(['content.pipeline.enabled' => false]));

const NODE_BASE = '/api/v1/content/node';

/** Личность сборщика заполнена: без неё живые источники не выдаются. */
function nodeIdentity(): void
{
    Setting::put('node_identity', ['user_agent' => 'Example-bot/1.0 (+https://example.org/bot)', 'bot_page' => 'https://example.org/bot']);
}

/** Подключённый узел: [Node, ключ]. */
function nodeConnected(object $test, string $name = 'node-eu-1', array $in = []): array
{
    [$node, $code] = app(NodeService::class)->createNode(['name' => $name] + $in);
    $r = $test->withHeader('Authorization', '')->postJson(NODE_BASE . '/enroll', ['code' => $code, 'version' => '1.0.3', 'capabilities' => ['rss', 'sitemap', 'html', 'api']])->assertOk();

    return [$node->refresh(), $r->json('key')];
}

function nodeSource(string $name = 'RSS побережья', array $over = []): Source
{
    $s = new Source($over + ['name' => $name, 'channel' => 'node', 'mode' => 'live', 'adapter' => 'rss', 'url' => 'https://example.com/feed.xml', 'fetch_interval_min' => 30]);
    $s->save();

    return $s;
}

function nodeCall(object $test, string $key, string $method, string $path, array $data = [], array $headers = [])
{
    return $test->withToken($key)->withHeaders($headers)->json($method, NODE_BASE . $path, $data);
}

function nodeTick(): void
{
    $svc = app(NodeService::class);
    $svc->expireLeases();
    $svc->markOffline();
    $svc->scheduleDue();
}

function nodeItem(string $id = 'n:1'): array
{
    return [
        'external_id' => $id, 'kind' => 'article', 'title' => 'Новость', 'text' => 'Текст новости номер ' . $id, 'url' => 'https://example.com/' . $id,
        'collection_method' => 'feed', 'origin' => ['name' => 'Сайт А'],
    ];
}

test('a node enrolls with a one-time code, gets a key and the code stops working', function () {
    [$node, $code] = app(NodeService::class)->createNode(['name' => 'node-eu-1', 'labels' => ['region' => 'eu']]);
    expect($node->status)->toBe('pending')->and($code)->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/');
    expect($node->refresh()->enroll_code_hash)->not->toBe($code);

    $this->postJson(NODE_BASE . '/enroll', ['code' => 'AAAA-BBBB'])->assertStatus(403);
    $r = $this->postJson(NODE_BASE . '/enroll', ['code' => strtolower($code), 'version' => '1.0.3', 'capabilities' => ['rss', 'bogus']])->assertOk();
    $key = $r->json('key');
    expect($key)->toStartWith('cnk_')->and($r->json('heartbeat_every_s'))->toBe(30);
    expect($node->refresh()->status)->toBe('online')->and($node->capabilities)->toBe(['rss'])->and($node->enroll_code_hash)->toBeNull();
    expect(PipelineEvent::query()->where('event', 'node.enrolled')->count())->toBe(1);

    $this->postJson(NODE_BASE . '/enroll', ['code' => $code])->assertStatus(403);
    nodeCall($this, $key, 'POST', '/heartbeat', ['version' => '1.0.3'])->assertOk()->assertJsonPath('next_in_s', 30)->assertJsonStructure(['config_etag', 'commands']);
    $this->withHeader('Authorization', 'Bearer cnk_wrong')->postJson(NODE_BASE . '/heartbeat')->assertStatus(401);
    $this->withHeader('Authorization', '')->postJson(NODE_BASE . '/heartbeat')->assertStatus(401);
    nodeCall($this, $key, 'POST', '/heartbeat', [], ['X-Content-Protocol' => '2'])->assertStatus(426);
});

test('an expired code does not enroll', function () {
    [$node, $code] = app(NodeService::class)->createNode(['name' => 'late']);
    $node->forceFill(['enroll_expires_at' => now()->subMinute()])->save();
    $this->postJson(NODE_BASE . '/enroll', ['code' => $code])->assertStatus(403);
});

test('config lists only sources the node may take and supports ETag', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this, in: ['labels' => ['region' => 'eu']]);
    nodeSource('A');
    nodeSource('B', ['node_selector' => ['region' => 'ru']]);
    nodeSource('C', ['adapter' => 'telegram', 'url' => 'https://t.me/s/x']);
    nodeSource('D', ['active' => false]);

    $r = nodeCall($this, $key, 'GET', '/config')->assertOk();
    expect(collect($r->json('sources'))->pluck('adapter')->all())->toBe(['rss'])->and($r->json('identity.user_agent'))->toContain('Example-bot')
        ->and($r->json('node.concurrency'))->toBe(2);
    $etag = $r->headers->get('ETag');
    expect($etag)->not->toBeNull();
    nodeCall($this, $key, 'GET', '/config', [], ['If-None-Match' => $etag])->assertStatus(304);
});

test('runs are scheduled once per source, leased within concurrency and only with an identity', function () {
    [$node, $key] = nodeConnected($this, in: ['concurrency' => 1]);
    $a = nodeSource('A');
    nodeSource('B', ['url' => 'https://other.example.org/feed']);

    nodeTick();
    nodeTick(); // повторный проход не создаёт вторых заданий
    expect(SourceRun::query()->count())->toBe(2);

    // без личности сборщика задания не выдаются
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 5])->assertStatus(204);

    nodeIdentity();
    $r = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 5])->assertOk();
    expect($r->json('runs'))->toHaveCount(1); // concurrency = 1
    expect($r->json('runs.0.source_id'))->toBe($a->id)->and($r->json('runs.0.adapter'))->toBe('rss');
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 5])->assertStatus(204); // занят
    expect(SourceRun::query()->where('node_id', $node->id)->value('status'))->toBe('leased');
});

test('one domain is not handed out twice within the politeness interval, even to different nodes', function () {
    nodeIdentity();
    [, $k1] = nodeConnected($this, 'n1', ['concurrency' => 4]);
    [, $k2] = nodeConnected($this, 'n2', ['concurrency' => 4]);
    nodeSource('A', ['url' => 'https://same.example.com/a.xml']);
    nodeSource('B', ['url' => 'https://same.example.com/b.xml']);
    nodeTick();

    expect(nodeCall($this, $k1, 'POST', '/leases', ['capacity' => 4])->json('runs'))->toHaveCount(1);
    nodeCall($this, $k2, 'POST', '/leases', ['capacity' => 4])->assertStatus(204);

    Cache::flush(); // прошёл интервал вежливости
    expect(nodeCall($this, $k2, 'POST', '/leases', ['capacity' => 4])->json('runs'))->toHaveCount(1);
});

test('the node ingests under the source of its run and the cursor moves only when everything was accepted', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this);
    $source = nodeSource();
    nodeTick();
    $run = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->json('runs.0');
    $headers = ['X-Run-Id' => (string) $run['run_id']];

    $r = nodeCall($this, $key, 'POST', '/ingest/items', ['items' => [nodeItem('n:1'), nodeItem('n:2')]], $headers)->assertOk();
    expect(collect($r->json('results'))->pluck('status')->all())->toBe(['accepted', 'accepted']);
    expect(\App\Configs\Content\Models\Item::query()->where('source_id', $source->id)->count())->toBe(2);

    $done = nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'done', 'cursor' => ['last' => 'n:2'], 'stats' => ['fetched' => 2, 'sent' => 2]])->assertOk();
    $done->assertJsonPath('status', 'done')->assertJsonPath('cursor_advanced', true);
    $source->refresh();
    expect($source->cursor)->toBe(['last' => 'n:2'])->and($source->next_run_at->isFuture())->toBeTrue()->and($source->fail_streak)->toBe(0);

    // задание завершено: ещё раз завершить или слать материалы под ним нельзя
    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'done'])->assertStatus(409);
    nodeCall($this, $key, 'POST', '/ingest/items', ['items' => [nodeItem('n:3')]], $headers)->assertStatus(409);
});

test('the cursor stays put when the node claims more than the factory accepted', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this);
    $source = nodeSource();
    $source->forceFill(['cursor' => ['last' => 'old']])->save();
    nodeTick();
    $run = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->json('runs.0');
    expect($run['cursor'])->toBe(['last' => 'old']);

    nodeCall($this, $key, 'POST', '/ingest/items', ['items' => [nodeItem('x:1')]], ['X-Run-Id' => (string) $run['run_id']])->assertOk();
    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'done', 'cursor' => ['last' => 'new'], 'stats' => ['sent' => 5]])
        ->assertJsonPath('cursor_advanced', false);
    expect($source->refresh()->cursor)->toBe(['last' => 'old']);
});

test('a lost lease returns the run to the queue and counts against the node', function () {
    nodeIdentity();
    [$node, $key] = nodeConnected($this);
    nodeSource();
    nodeTick();
    $run = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->json('runs.0');
    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/progress", ['fetched' => 3])->assertOk()->assertJsonStructure(['lease_until']);

    SourceRun::query()->whereKey($run['run_id'])->update(['lease_until' => now()->subMinute()]);
    nodeTick();

    expect(SourceRun::query()->whereKey($run['run_id'])->value('status'))->toBe('lost');
    expect(SourceRun::query()->where('status', 'queued')->count())->toBe(1);
    expect($node->refresh()->fail_streak)->toBe(1);
    expect(PipelineEvent::query()->where('event', 'run.lost')->where('level', 'warn')->count())->toBe(1);
    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'done'])->assertStatus(409);
    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/progress")->assertStatus(409);
});

test('failures back off, a robots denial and an auth failure pause the source, five failures pause it automatically', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this);
    $source = nodeSource();

    $fail = function (array $body) use ($key) {
        Cache::flush();
        SourceRun::query()->whereIn('status', ['queued'])->delete();
        Source::query()->update(['next_run_at' => now()->subMinute()]);
        nodeTick();
        $run = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->json('runs.0');
        nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", $body)->assertOk();
    };

    $fail(['status' => 'failed', 'error' => ['code' => 'http_503', 'message' => 'x']]);
    expect($source->refresh()->fail_streak)->toBe(1)->and($source->paused_reason)->toBeNull()->and($source->next_run_at->isFuture())->toBeTrue();

    foreach (range(1, 4) as $_) {
        $fail(['status' => 'failed', 'error' => ['code' => 'http_503']]);
    }
    expect($source->refresh()->paused_reason)->toBe('failures');
    nodeTick();
    expect(SourceRun::query()->whereIn('status', ['queued', 'leased'])->count())->toBe(0); // на паузе заданий нет

    $s2 = nodeSource('Закрытый', ['url' => 'https://closed.example.com/f']);
    $s3 = nodeSource('Ключ', ['url' => 'https://api.example.com/f']);
    Source::query()->whereKey($source->id)->update(['active' => false]);
    $fail(['status' => 'denied', 'robots' => ['host' => 'closed.example.com', 'decision' => 'denied']]);
    expect($s2->refresh()->paused_reason)->toBe('robots_denied');
    $fail(['status' => 'failed', 'error' => ['code' => 'auth_failed']]);
    expect($s3->refresh()->paused_reason)->toBe('auth_failed');
    expect(PipelineEvent::query()->whereIn('event', ['run.denied', 'source.auth_failed', 'source.paused_auto'])->count())->toBeGreaterThanOrEqual(3);
});

test('secrets travel only with the lease, and a source whose secret is missing is not leased', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this);
    nodeSource('С секретом', ['secret_ref' => 'api_deals']);
    nodeTick();

    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertStatus(204); // секрета в фабрике нет

    $secret = new Secret(['name' => 'api_deals', 'type' => 'api_key']);
    $secret->setValue('sk-live-123456789');
    $secret->save();
    expect(\DB::table('content_secrets')->where('name', 'api_deals')->value('value'))->not->toContain('sk-live')->and($secret->refresh()->last4)->toBe('6789');

    // config секретов не содержит, только имя
    expect(json_encode(nodeCall($this, $key, 'GET', '/config')->json()))->not->toContain('sk-live')->toContain('api_deals');

    $r = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertOk();
    expect($r->json('runs.0.secrets.api_deals.value'))->toBe('sk-live-123456789')->and($r->json('runs.0.secrets.api_deals.version'))->toBe(1);
});

test('a node-side secret is leased only to a node that reported it', function () {
    nodeIdentity();
    [, $key] = nodeConnected($this);
    nodeSource('Локальный', ['secret_ref' => 'tg_session', 'secret_mode' => 'node']);
    nodeTick();

    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertStatus(204);
    nodeCall($this, $key, 'POST', '/heartbeat', ['local_secrets' => ['tg_session']])->assertOk();
    $r = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertOk();
    expect($r->json('runs.0'))->not->toHaveKey('secrets');
});

test('silent nodes go offline with a critical event and come back on heartbeat', function () {
    [$node, $key] = nodeConnected($this);
    $node->forceFill(['last_heartbeat_at' => now()->subMinutes(5)])->save();

    app(NodeService::class)->markOffline();
    expect($node->refresh()->status)->toBe('offline');
    expect(PipelineEvent::query()->where('event', 'node.offline')->value('level'))->toBe('critical');

    nodeCall($this, $key, 'POST', '/heartbeat')->assertOk();
    expect($node->refresh()->status)->toBe('online');
    expect(PipelineEvent::query()->where('event', 'node.online')->count())->toBe(1);
});

test('commands change the state at once and reach the node in the heartbeat answer', function () {
    nodeIdentity();
    [$node, $key] = nodeConnected($this);
    nodeSource();
    nodeTick();

    $cmd = app(NodeService::class)->command($node, 'pause');
    expect($node->refresh()->status)->toBe('paused');
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertStatus(204); // на паузе задания не берёт

    $hb = nodeCall($this, $key, 'POST', '/heartbeat')->assertOk();
    expect($hb->json('commands.0'))->toBe(['id' => 'c' . $cmd->id, 'type' => 'pause']);
    expect($node->refresh()->status)->toBe('paused'); // heartbeat не снимает паузу

    nodeCall($this, $key, 'POST', '/heartbeat', ['acked' => ['c' . $cmd->id]])->assertOk()->assertJsonPath('commands', []);

    app(NodeService::class)->command($node, 'resume');
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertOk();
});

test('revoking a node kills its key and returns its runs to the queue', function () {
    nodeIdentity();
    [$node, $key] = nodeConnected($this);
    nodeSource();
    nodeTick();
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1])->assertOk();

    app(NodeService::class)->revoke($node);
    nodeCall($this, $key, 'POST', '/heartbeat')->assertStatus(401);
    expect(SourceRun::query()->where('status', 'queued')->count())->toBe(1)->and($node->refresh()->status)->toBe('revoked');
});

test('tenants are isolated: a foreign node gets nothing and cannot touch our runs', function () {
    nodeIdentity();
    [, $myKey] = nodeConnected($this, 'mine');
    $source = nodeSource();
    nodeTick();

    // чужой тенант с узлом и своей личностью сборщика
    $other = Tenant::create(['name' => 'Другой', 'slug' => 'other-' . uniqid()]);
    $mine = app('currentTenant');
    app()->instance('currentTenant', $other);
    nodeIdentity();
    [, $foreignKey] = nodeConnected($this, 'foreign');
    app()->instance('currentTenant', $mine);

    nodeCall($this, $foreignKey, 'POST', '/leases', ['capacity' => 5])->assertStatus(204);
    expect(SourceRun::withoutGlobalScopes()->where('source_id', $source->id)->value('status'))->toBe('queued');

    $run = nodeCall($this, $myKey, 'POST', '/leases', ['capacity' => 1])->json('runs.0');
    nodeCall($this, $foreignKey, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'done'])->assertStatus(409);
    nodeCall($this, $foreignKey, 'POST', '/ingest/items', ['items' => [nodeItem()]], ['X-Run-Id' => (string) $run['run_id']])->assertStatus(409);
    expect(\App\Configs\Content\Models\Item::withoutGlobalScopes()->count())->toBe(0);
});

test('the scheduler command binds each tenant itself and keeps working after a bad one', function () {
    $mine = app('currentTenant');
    $source = nodeSource();
    $other = Tenant::create(['name' => 'Другой', 'slug' => 'other-' . uniqid()]);
    $foreign = new Source(['name' => 'Чужой', 'channel' => 'node', 'adapter' => 'rss', 'url' => 'https://f.example.org/x', 'mode' => 'live']);
    $foreign->tenant_id = $other->id;
    $foreign->save();

    app()->forgetInstance('currentTenant');
    $this->artisan('content:nodes-tick')->assertSuccessful();
    app()->instance('currentTenant', $mine);

    expect(SourceRun::withoutGlobalScopes()->where('source_id', $source->id)->value('tenant_id'))->toBe($mine->id);
    expect(SourceRun::withoutGlobalScopes()->where('source_id', $foreign->id)->value('tenant_id'))->toBe($other->id);
});

test('a source without a free node is reported as unassigned once', function () {
    nodeSource();
    nodeTick();
    SourceRun::query()->update(['scheduled_at' => now()->subMinutes(11)]);

    expect(app(NodeService::class)->reportUnassigned())->toBe(1);
    expect(app(NodeService::class)->reportUnassigned())->toBe(0);
    expect(PipelineEvent::query()->where('event', 'source.unassigned')->value('level'))->toBe('critical');
});

// ---------------------------------------------------------------- админка: GraphQL

test('the owner manages nodes: create, connect with the code, command, revoke, delete', function () {
    $admin = createAdminUser();
    $r = contentAs($this, $admin, 'mutation ($i: ContentNodeInput!) { contentCreateNode(input: $i) { code node { id name status concurrency labels { key value } } } }',
        ['i' => ['name' => 'vps-1', 'concurrency' => 3, 'labels' => [['key' => 'region', 'value' => 'eu']]]])->assertGraphQLErrorFree();
    $id = (int) $r->json('data.contentCreateNode.node.id');
    $code = $r->json('data.contentCreateNode.code');
    expect($r->json('data.contentCreateNode.node.status'))->toBe('pending')->and($r->json('data.contentCreateNode.node.labels.0.value'))->toBe('eu');

    contentAs($this, $admin, 'mutation ($i: ContentNodeInput!) { contentCreateNode(input: $i) { code } }', ['i' => ['name' => 'vps-1']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    $this->withHeader('Authorization', '')->postJson(NODE_BASE . '/enroll', ['code' => $code, 'capabilities' => ['rss']])->assertOk();

    contentAs($this, $admin, 'mutation ($id: ID!) { contentRegenerateNodeCode(id: $id) { code } }', ['id' => $id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    $c = contentAs($this, $admin, 'mutation ($id: ID!) { contentNodeCommand(id: $id, type: "pause") { status } }', ['id' => $id])->assertGraphQLErrorFree();
    expect($c->json('data.contentNodeCommand.status'))->toBe('paused');
    contentAs($this, $admin, 'mutation ($id: ID!) { contentNodeCommand(id: $id, type: "explode") { status } }', ['id' => $id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);

    contentAs($this, $admin, 'mutation ($id: ID!) { contentDeleteNode(id: $id) }', ['id' => $id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    contentAs($this, $admin, 'mutation ($id: ID!) { contentRevokeNode(id: $id) { status } }', ['id' => $id])->assertGraphQLErrorFree();
    contentAs($this, $admin, 'mutation ($id: ID!) { contentDeleteNode(id: $id) }', ['id' => $id])->assertGraphQLErrorFree();
    $list = contentAs($this, $admin, '{ contentNodes { id } }')->assertGraphQLErrorFree();
    expect($list->json('data.contentNodes'))->toBe([]);
});

test('nodes and secrets are for the owner only, sources of a node for the editor', function () {
    $editor = contentMember('editor');
    $q = '{ contentNodes { id } contentSecrets { id } }';
    contentAs($this, $editor, $q)->assertGraphQLErrorMessage('This action is unauthorized.');
    contentAs($this, $editor, 'mutation { contentSaveSecret(input: {name: "x", value: "y"}) { id } }')->assertGraphQLErrorMessage('This action is unauthorized.');
    contentAs($this, $editor, 'mutation { contentSaveNodeSource(input: {name: "RSS", adapter: "rss", url: "https://example.com/f"}) { id adapter paused_reason } }')->assertGraphQLErrorFree();
    contentAs($this, null, '{ contentNodes { id } }')->assertGraphQLErrorMessage('This action is unauthorized.');
});

test('a secret value is stored encrypted and never comes back, a source can only use an existing secret', function () {
    $admin = createAdminUser();
    $save = 'mutation ($i: ContentSecretInput!) { contentSaveSecret(input: $i) { id name last4 version used_by } }';
    contentAs($this, $admin, $save, ['i' => ['name' => 'bad name!', 'value' => 'x']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    contentAs($this, $admin, $save, ['i' => ['name' => 'api_deals']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);

    $r = contentAs($this, $admin, $save, ['i' => ['name' => 'api_deals', 'type' => 'api_key', 'value' => 'sk-live-ABCD1234']])->assertGraphQLErrorFree();
    expect($r->json('data.contentSaveSecret.last4'))->toBe('1234')->and($r->json('data.contentSaveSecret.version'))->toBe(1);
    expect($r->getContent())->not->toContain('sk-live');

    // замена значения — версия растёт; без значения — прежнее остаётся
    $r = contentAs($this, $admin, $save, ['i' => ['name' => 'api_deals', 'value' => 'sk-live-ZZZZ9999']])->assertGraphQLErrorFree();
    expect($r->json('data.contentSaveSecret.version'))->toBe(2);
    contentAs($this, $admin, $save, ['i' => ['name' => 'api_deals', 'note' => 'для сделок']])->assertGraphQLErrorFree();
    expect(Secret::query()->where('name', 'api_deals')->first()->value)->toBe('sk-live-ZZZZ9999');
    expect(json_encode(PipelineEvent::query()->where('event', 'like', 'secret.%')->get()->toArray()))->not->toContain('sk-live');

    $mut = 'mutation ($i: ContentNodeSourceInput!) { contentSaveNodeSource(input: $i) { id used: secret_ref } }';
    contentAs($this, $admin, $mut, ['i' => ['name' => 'API', 'adapter' => 'api', 'url' => 'https://api.example.com/x', 'secret_ref' => 'nope']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    contentAs($this, $admin, $mut, ['i' => ['name' => 'API', 'adapter' => 'api', 'url' => 'https://api.example.com/x', 'secret_ref' => 'api_deals']])->assertGraphQLErrorFree();
    $list = contentAs($this, $admin, '{ contentSecrets { name used_by } }')->assertGraphQLErrorFree();
    expect($list->json('data.contentSecrets.0.used_by'))->toBe(['API']);
    $id = (int) Secret::query()->value('id');
    contentAs($this, $admin, 'mutation ($id: ID!) { contentDeleteSecret(id: $id) }', ['id' => $id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('a node source is validated, can be run now and resumed after an automatic pause', function () {
    $admin = createAdminUser();
    $mut = 'mutation ($id: ID, $i: ContentNodeSourceInput!) { contentSaveNodeSource(id: $id, input: $i) { id mode paused_reason next_run_at } }';
    foreach ([['name' => 'A', 'adapter' => 'ftp', 'url' => 'https://example.com/f'], ['name' => 'A', 'adapter' => 'rss', 'url' => 'ftp://example.com/f'], ['name' => 'A']] as $bad) {
        contentAs($this, $admin, $mut, ['i' => $bad])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    }
    $r = contentAs($this, $admin, $mut, ['i' => ['name' => 'Лента', 'adapter' => 'rss', 'url' => 'https://example.com/feed', 'fetch_interval_min' => 1]])->assertGraphQLErrorFree();
    $id = (int) $r->json('data.contentSaveNodeSource.id');
    expect($r->json('data.contentSaveNodeSource.mode'))->toBe('test')->and(Source::query()->find($id)->fetch_interval_min)->toBe(5);

    contentAs($this, $admin, 'mutation ($id: ID!) { contentRunSourceNow(id: $id) { id } }', ['id' => $id])->assertGraphQLErrorFree();
    contentAs($this, $admin, 'mutation ($id: ID!) { contentRunSourceNow(id: $id) { id } }', ['id' => $id])->assertGraphQLErrorFree(); // второй раз второго задания не создаёт
    expect(SourceRun::query()->where('source_id', $id)->where('manual', true)->count())->toBe(1);

    Source::query()->whereKey($id)->update(['paused_reason' => 'failures', 'fail_streak' => 5]);
    $r = contentAs($this, $admin, 'mutation ($id: ID!) { contentResumeSource(id: $id) { paused_reason } }', ['id' => $id])->assertGraphQLErrorFree();
    expect($r->json('data.contentResumeSource.paused_reason'))->toBeNull()->and(Source::query()->find($id)->fail_streak)->toBe(0);

    $runs = contentAs($this, $admin, '{ contentSourceRuns(source_id: ' . $id . ') { status manual source_name } }')->assertGraphQLErrorFree();
    expect($runs->json('data.contentSourceRuns.0.status'))->toBe('queued');
});

test('collection settings require a link to the bot page and gate the leases', function () {
    $admin = createAdminUser();
    $save = 'mutation ($i: ContentCollectionSettingsInput!) { contentSaveCollectionSettings(input: $i) { identity { user_agent } politeness { domain_min_interval_s retries } } }';
    contentAs($this, $admin, $save, ['i' => ['user_agent' => 'Anonymous-bot']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    $r = contentAs($this, $admin, $save, ['i' => ['user_agent' => 'Example-bot/1.0 (+https://example.org/bot)', 'domain_min_interval_s' => 0, 'retries' => 99]])->assertGraphQLErrorFree();
    expect($r->json('data.contentSaveCollectionSettings.politeness.domain_min_interval_s'))->toBe(1)->and($r->json('data.contentSaveCollectionSettings.politeness.retries'))->toBe(10);
    expect(app(NodeService::class)->identity()['user_agent'])->toContain('Example-bot');
});
