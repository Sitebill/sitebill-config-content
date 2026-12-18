<?php

use App\Configs\Content\Models\NodeCommand;
use App\Configs\Content\Models\Secret;
use App\Configs\Content\Models\Setting;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\SourceRun;
use App\Configs\Content\Nodes\NodeService;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentNodesTest.php';

// Контент-фабрика: адаптер Telegram (MTProto), серверная часть — вход командами узлу, секрет сессии, согласие, блокировка по аккаунту (docs/NODE_PROTOCOL.md §10).

beforeEach(fn () => config(['content.pipeline.enabled' => false]));

function tgNode(object $test): array
{
    [$node, $code] = app(NodeService::class)->createNode(['name' => 'tg-node']);
    $key = $test->withHeader('Authorization', '')->postJson(NODE_BASE . '/enroll', ['code' => $code, 'capabilities' => ['rss', 'telegram']])->assertOk()->json('key');
    nodeCall($test, $key, 'POST', '/heartbeat', ['capabilities' => ['rss', 'telegram']])->assertOk();

    return [$node->refresh(), $key];
}

const TG_LOGIN = 'mutation ($id: ID!, $s: String!, $n: String!, $i: String, $h: String, $p: String, $c: String, $w: String) {
    contentNodeTelegramLogin(id: $id, step: $s, secret_name: $n, api_id: $i, api_hash: $h, phone: $p, code: $c, password: $w) { command_id status } }';

test('consent is required, then the login goes to the node as a command and its data is wiped after the answer', function () {
    [$node, $key] = tgNode($this);
    $admin = createAdminUser();
    $start = ['id' => $node->id, 's' => 'start', 'n' => 'tg_main', 'i' => '1234567', 'h' => str_repeat('ab', 16), 'p' => '+7 (999) 123-45-67'];

    expect(contentAs($this, $admin, '{ contentTelegramConsent }')->json('data.contentTelegramConsent'))->toBeFalse();
    contentAs($this, $admin, TG_LOGIN, $start)->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    contentAs($this, $admin, 'mutation { contentAcceptTelegramConsent }')->assertGraphQLErrorFree();
    expect(Setting::get('telegram_consent'))->not->toBeNull();

    $id = contentAs($this, $admin, TG_LOGIN, $start)->assertGraphQLErrorFree()->json('data.contentNodeTelegramLogin.command_id');
    $raw = \Illuminate\Support\Facades\DB::table('content_node_commands')->where('id', $id)->value('payload');
    expect($raw)->not->toContain('1234567')->and($raw)->not->toContain('999');   // зашифровано

    $hb = nodeCall($this, $key, 'POST', '/heartbeat', ['capabilities' => ['rss', 'telegram']])->assertOk()->json('commands');
    expect($hb)->toHaveCount(1)->and($hb[0]['type'])->toBe('tg_login_start')->and($hb[0]['payload']['phone'])->toBe('+79991234567')->and($hb[0]['payload']['api_id'])->toBe(1234567);

    $q = 'query ($c: ID!) { contentTelegramLoginResult(command_id: $c) { status result detail } }';
    expect(contentAs($this, $admin, $q, ['c' => $id])->json('data.contentTelegramLoginResult.status'))->toBe('pending');
    nodeCall($this, $key, 'POST', '/heartbeat', ['results' => [['id' => $hb[0]['id'], 'result' => 'code_sent']]])->assertOk();
    expect(contentAs($this, $admin, $q, ['c' => $id])->json('data.contentTelegramLoginResult'))->toBe(['status' => 'done', 'result' => 'code_sent', 'detail' => null]);
    expect(\Illuminate\Support\Facades\DB::table('content_node_commands')->where('id', $id)->value('payload'))->toBeNull();
    expect(nodeCall($this, $key, 'POST', '/heartbeat', [])->json('commands'))->toBe([]);
});

test('login input is validated and an offline node or a node without the adapter is refused', function () {
    [$node] = tgNode($this);
    $admin = createAdminUser();
    Setting::put('telegram_consent', ['user_id' => 1]);
    $bad = fn (array $over) => contentAs($this, $admin, TG_LOGIN, $over + ['id' => $node->id, 's' => 'start', 'n' => 'tg_main', 'i' => '1234567', 'h' => str_repeat('ab', 16), 'p' => '+79991234567'])
        ->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    $bad(['h' => 'short']);
    $bad(['p' => 'abc']);
    $bad(['n' => 'bad name!']);
    $bad(['s' => 'code', 'c' => '12']);
    $bad(['s' => 'password', 'w' => '']);
    $bad(['s' => 'nope']);

    $node->forceFill(['status' => 'offline'])->save();
    $bad([]);
    $node->forceFill(['status' => 'online', 'capabilities' => ['rss']])->save();
    $bad([]);
});

test('the node stores the session only under the name the manager asked for, and re-login unpauses sources', function () {
    [$node, $key] = tgNode($this);
    $admin = createAdminUser();
    Setting::put('telegram_consent', ['user_id' => 1]);
    contentAs($this, $admin, TG_LOGIN, ['id' => $node->id, 's' => 'start', 'n' => 'tg_main', 'i' => '1234567', 'h' => str_repeat('ab', 16), 'p' => '+79991234567'])->assertGraphQLErrorFree();
    $value = json_encode(['api_id' => 1234567, 'api_hash' => str_repeat('ab', 16), 'session' => '1BVtsOK...abcd']);

    nodeCall($this, $key, 'PUT', '/secrets/other_name', ['value' => $value])->assertStatus(422);
    nodeCall($this, $key, 'PUT', '/secrets/tg_main', ['value' => 'not json'])->assertStatus(422);
    expect(Secret::query()->count())->toBe(0);

    $paused = nodeSource('Канал', ['adapter' => 'telegram', 'url' => 'https://t.me/example', 'secret_ref' => 'tg_main', 'paused_reason' => 'auth_failed', 'fail_streak' => 3]);
    nodeCall($this, $key, 'PUT', '/secrets/tg_main', ['value' => $value])->assertOk()->assertJsonPath('version', 1);
    $s = Secret::query()->where('name', 'tg_main')->firstOrFail();
    expect($s->type)->toBe('session')->and($s->value)->toBe($value)->and($paused->refresh()->paused_reason)->toBeNull()->and($paused->fail_streak)->toBe(0);
    expect(json_encode(contentAs($this, $admin, '{ contentSecrets { name type last4 } }')->json()))->not->toContain('1BVtsOK');
});

test('a telegram source needs consent, a clean channel name, and is leased one at a time per account', function () {
    [$node, $key] = tgNode($this);
    nodeIdentity();
    $admin = createAdminUser();
    $save = 'mutation ($i: ContentNodeSourceInput!) { contentSaveNodeSource(input: $i) { id url adapter_config secret_ref } }';
    $in = ['name' => 'Канал 1', 'adapter' => 'telegram', 'adapter_config' => '{"channel":"https://t.me/@example_news","backfill_days":999}', 'secret_ref' => 'tg_main', 'secret_mode' => 'node'];

    contentAs($this, $admin, $save, ['i' => $in])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]); // нет согласия
    Setting::put('telegram_consent', ['user_id' => 1]);
    contentAs($this, $admin, $save, ['i' => ['adapter_config' => '{"channel":"x"}'] + $in])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    $r = contentAs($this, $admin, $save, ['i' => $in])->assertGraphQLErrorFree()->json('data.contentSaveNodeSource');
    expect($r['url'])->toBe('https://t.me/example_news')->and(json_decode($r['adapter_config'], true))->toBe(['channel' => 'example_news', 'min_interval_s' => 3, 'backfill_days' => 60]);

    // два канала одного аккаунта: пока идёт один, второй не выдаётся
    $a = Source::query()->findOrFail($r['id']);
    $a->forceFill(['mode' => 'live'])->save();
    $b = nodeSource('Канал 2', ['adapter' => 'telegram', 'url' => 'https://t.me/second', 'secret_ref' => 'tg_main', 'secret_mode' => 'node']);
    $node->forceFill(['local_secret_names' => ['tg_main'], 'concurrency' => 4])->save();
    nodeTick();
    $got = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 4, 'adapters' => ['telegram']])->assertOk()->json('runs');
    expect($got)->toHaveCount(1);
    Cache::flush();
    nodeCall($this, $key, 'POST', '/leases', ['capacity' => 4, 'adapters' => ['telegram']])->assertNoContent();

    nodeCall($this, $key, 'POST', "/runs/{$got[0]['run_id']}/complete", ['status' => 'done', 'stats' => ['sent' => 0]])->assertOk();
    Cache::flush();
    expect(SourceRun::query()->where('status', 'queued')->count())->toBe(1)->and(nodeCall($this, $key, 'POST', '/leases', ['capacity' => 4, 'adapters' => ['telegram']])->json('runs'))->toHaveCount(1);
});

test('a protected channel pauses the source with its own reason, flood wait is reported', function () {
    [$node, $key] = tgNode($this);
    nodeIdentity();
    $src = nodeSource('Канал', ['adapter' => 'telegram', 'url' => 'https://t.me/example', 'secret_ref' => 'tg_main', 'secret_mode' => 'node']);
    $node->forceFill(['local_secret_names' => ['tg_main']])->save();
    nodeTick();
    $resp = nodeCall($this, $key, 'POST', '/leases', ['capacity' => 1, 'adapters' => ['telegram']]);
    $run = $resp->json('runs.0');

    nodeCall($this, $key, 'POST', "/runs/{$run['run_id']}/complete", ['status' => 'failed', 'stats' => ['sent' => 0, 'flood_wait_s' => 42], 'error' => ['code' => 'protected_channel', 'message' => 'noforwards']])->assertOk();
    expect($src->refresh()->paused_reason)->toBe('protected_channel');
    expect(\App\Configs\Content\Models\PipelineEvent::query()->where('event', 'source.flood_wait')->count())->toBe(1);
});
