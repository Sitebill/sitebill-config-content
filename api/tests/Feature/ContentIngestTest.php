<?php

use App\Configs\Content\Models\IngestBatch;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\Source;
use App\Models\Tenant;

require_once __DIR__ . '/../Support.php';

// Контент-фабрика, фаза 1: приём внешних материалов (docs/roadmap/CONTENT_PIPELINE.md, CONTENT_INGEST_SPEC.md).

// Обработка материалов (сюжеты) проверяется отдельно в ContentPipelineTest; здесь она не должна менять состояния.
beforeEach(fn () => config(['content.pipeline.enabled' => false]));

const CONTENT_CREATE_SOURCE = 'mutation ($i: ContentSourceInput!) { contentCreateSource(input: $i) { key source { id name mode key_prefix } } }';

/** Чужой тенант с источником: возвращает [источник, открытый ключ]. */
function contentForeignSource(string $mode = 'live'): array
{
    $other = Tenant::create(['name' => 'Другой', 'slug' => 'other-' . uniqid()]);
    $source = new Source(['name' => 'Чужой поставщик', 'mode' => $mode]);
    $source->tenant_id = $other->id;
    $source->save();

    return [$source, $source->issueKey(), $other];
}

/** Источник текущего тенанта через админку: [id, ключ]. */
function contentNewSource(object $test, string $name = 'Новости побережья', string $mode = 'live'): array
{
    $admin = createAdminUser();
    $r = contentAs($test, $admin, CONTENT_CREATE_SOURCE, ['i' => ['name' => $name]])->assertGraphQLErrorFree();
    $id = (int) $r->json('data.contentCreateSource.source.id');
    if ($mode === 'live') {
        contentAs($test, $admin, 'mutation ($id: ID!) { contentSetSourceMode(id: $id, mode: "live") { mode } }', ['id' => $id])->assertGraphQLErrorFree();
    }

    return [$id, $r->json('data.contentCreateSource.key')];
}

function contentItemPayload(array $over = []): array
{
    return $over + [
        'external_id' => 'sitea:' . uniqid(),
        'kind' => 'article',
        'title' => 'Новый отель в Тивате',
        'text' => "В Тивате откроется отель на 120 номеров.\n\nСтроительство займёт два года.",
        'language' => 'ru',
        'url' => 'https://example.com/news/hotel-tivat',
        'published_at' => '2026-12-16T10:14:00+01:00',
        'collection_method' => 'feed',
        'origin' => ['name' => 'Сайт А', 'type' => 'media'],
    ];
}

function contentIngest(object $test, string $key, array $items)
{
    return $test->withToken($key)->postJson('/api/v1/content/ingest/items', ['items' => $items]);
}

test('a source gets a key shown once, the key identifies it and a rotation kills the old one', function () {
    [$id, $key] = contentNewSource($this, mode: 'test');

    expect($key)->toStartWith('cfk_')->and(strlen($key))->toBeGreaterThan(30);
    expect(Source::query()->whereKey($id)->value('key_hash'))->not->toBe($key)->and(Source::query()->whereKey($id)->value('key_hash'))->toBe(Source::hashKey($key));

    $this->withToken($key)->getJson('/api/v1/content/ingest/ping')
        ->assertOk()->assertJsonPath('mode', 'test')->assertJsonPath('source.id', $id)->assertJsonPath('limits.max_items_per_request', 100);

    // withToken запоминается до конца теста, поэтому «без ключа» задаём пустым заголовком
    $this->withHeader('Authorization', '')->getJson('/api/v1/content/ingest/ping')->assertStatus(401);
    $this->withToken('cfk_wrong')->getJson('/api/v1/content/ingest/ping')->assertStatus(401);
    $this->withToken('not-a-key')->getJson('/api/v1/content/ingest/ping')->assertStatus(401);

    $new = contentAs($this, createAdminUser(), 'mutation ($id: ID!) { contentRotateSourceKey(id: $id) { key } }', ['id' => $id])->json('data.contentRotateSourceKey.key');
    $this->withToken($key)->getJson('/api/v1/content/ingest/ping')->assertStatus(401);
    $this->withToken($new)->getJson('/api/v1/content/ingest/ping')->assertOk();
});

test('ingest is idempotent: accepted, duplicate, updated, stale', function () {
    [, $key] = contentNewSource($this);
    $item = contentItemPayload(['external_id' => 'a:1', 'updated_at' => '2026-12-16T11:00:00+01:00']);

    contentIngest($this, $key, [$item])->assertOk()->assertJsonPath('results.0.status', 'accepted')->assertJsonPath('mode', 'live');
    contentIngest($this, $key, [$item])->assertJsonPath('results.0.status', 'duplicate');

    $changed = ['text' => 'Текст исправлен: номеров будет 150.', 'updated_at' => '2026-12-16T12:00:00+01:00'] + $item;
    contentIngest($this, $key, [$changed])->assertJsonPath('results.0.status', 'updated');
    expect(Item::query()->count())->toBe(1)->and(Item::query()->first()->body)->toContain('150');

    $old = ['text' => 'Устаревшая версия', 'updated_at' => '2026-12-16T09:00:00+01:00'] + $item;
    contentIngest($this, $key, [$old])->assertJsonPath('results.0.status', 'stale');
    expect(Item::query()->first()->body)->toContain('150');
});

test('items from a test source are visible but flagged, live ones are not', function () {
    [$id, $key] = contentNewSource($this, mode: 'test');
    contentIngest($this, $key, [contentItemPayload()])->assertJsonPath('mode', 'test');
    expect(Item::query()->first()->is_test)->toBeTrue();

    contentAs($this, createAdminUser(), 'mutation ($id: ID!) { contentSetSourceMode(id: $id, mode: "live") { mode } }', ['id' => $id])->assertJsonPath('data.contentSetSourceMode.mode', 'live');
    contentIngest($this, $key, [contentItemPayload()]);
    expect(Item::query()->where('is_test', false)->count())->toBe(1);

    contentAs($this, createAdminUser(), '{ contentInboxCounters { received test } }')
        ->assertJsonPath('data.contentInboxCounters.received', 1)->assertJsonPath('data.contentInboxCounters.test', 1);
});

test('a broken item is rejected with codes and does not spoil the others', function () {
    [, $key] = contentNewSource($this);

    $r = contentIngest($this, $key, [
        contentItemPayload(['external_id' => 'ok:1']),
        contentItemPayload(['external_id' => 'html:1', 'text' => '<div><p>Привет</p></div>']),
        contentItemPayload(['external_id' => 'url:1', 'url' => null]),
        contentItemPayload(['external_id' => 'date:1', 'published_at' => '2026-12-16 10:14:00']),
        contentItemPayload(['external_id' => 'media:1', 'media' => [['type' => 'image', 'url' => 'http://example.com/a.jpg']]]),
        contentItemPayload(['external_id' => 'origin:1', 'origin' => []]),
        contentItemPayload(['external_id' => 'kind:1', 'kind' => 'video']),
        contentItemPayload(['external_id' => 'text:1', 'text' => "  \n "]),
        'не объект',
    ])->assertOk();

    $codes = collect($r->json('results'))->mapWithKeys(fn ($x) => [$x['external_id'] ?? '?' => $x['errors'][0]['code'] ?? $x['status']]);
    expect($codes['ok:1'])->toBe('accepted')
        ->and($codes['html:1'])->toBe('html_not_allowed')
        ->and($codes['url:1'])->toBe('required')
        ->and($codes['date:1'])->toBe('bad_date')
        ->and($codes['media:1'])->toBe('bad_url')
        ->and($codes['origin:1'])->toBe('required')
        ->and($codes['kind:1'])->toBe('bad_value')
        ->and($codes['text:1'])->toBeIn(['required', 'empty_text']); // TrimStrings превращает пустую строку в null
    expect(Item::query()->count())->toBe(1);

    $batch = IngestBatch::query()->latest('id')->first();
    expect($batch->accepted)->toBe(1)->and($batch->rejected)->toBe(8);
});

test('request level errors use the documented http codes', function () {
    [, $key] = contentNewSource($this);

    $this->withToken($key)->postJson('/api/v1/content/ingest/items', [])->assertStatus(422);
    $this->withToken($key)->postJson('/api/v1/content/ingest/items', ['items' => []])->assertStatus(422);
    $this->withToken($key)->postJson('/api/v1/content/ingest/items', ['items' => array_fill(0, 101, contentItemPayload())])->assertStatus(422);
    $this->withToken($key)->postJson('/api/v1/content/ingest/items', ['items' => [contentItemPayload(['text' => str_repeat('a', 2_200_000)])]])->assertStatus(413);
});

test('a disabled source and a retracted item', function () {
    [$id, $key] = contentNewSource($this);
    contentIngest($this, $key, [contentItemPayload(['external_id' => 'x/y:1'])])->assertJsonPath('results.0.status', 'accepted');

    $this->withToken($key)->getJson('/api/v1/content/ingest/items/x/y:1')->assertOk()->assertJsonPath('state', 'received');
    $this->withToken($key)->deleteJson('/api/v1/content/ingest/items/x/y:1')->assertOk()->assertJsonPath('state', 'retracted');
    $this->withToken($key)->getJson('/api/v1/content/ingest/items/x/y:1')->assertJsonPath('state', 'retracted');
    $this->withToken($key)->deleteJson('/api/v1/content/ingest/items/unknown')->assertStatus(404);

    // повторная передача отозванного материала отклоняется
    contentIngest($this, $key, [contentItemPayload(['external_id' => 'x/y:1'])])->assertJsonPath('results.0.errors.0.code', 'retracted');
    expect(PipelineEvent::query()->where('event', 'item.retracted')->where('level', 'warn')->count())->toBe(1);

    contentAs($this, createAdminUser(), 'mutation ($id: ID!, $i: ContentSourceInput!) { contentSaveSource(id: $id, input: $i) { active } }', ['id' => $id, 'i' => ['active' => false]])->assertGraphQLErrorFree();
    $this->withToken($key)->getJson('/api/v1/content/ingest/ping')->assertStatus(403);
});

test('the tenant is taken from the key, never from the host, and tenants do not see each other', function () {
    [$mine, $myKey] = contentNewSource($this);
    [$foreign, $foreignKey, $other] = contentForeignSource();

    // тест выполняется «под нашим» тенантом, но запись по чужому ключу уходит в чужой тенант
    contentIngest($this, $foreignKey, [contentItemPayload(['external_id' => 'same:1'])])->assertJsonPath('results.0.status', 'accepted');
    expect(Item::withoutGlobalScopes()->where('source_id', $foreign->id)->value('tenant_id'))->toBe($other->id);

    // тот же external_id у другого тенанта — отдельный материал
    app()->instance('currentTenant', Tenant::query()->findOrFail(Source::withoutGlobalScopes()->whereKey($mine)->value('tenant_id')));
    contentIngest($this, $myKey, [contentItemPayload(['external_id' => 'same:1'])])->assertJsonPath('results.0.status', 'accepted');
    expect(Item::withoutGlobalScopes()->where('external_id', 'same:1')->count())->toBe(2);

    // чужой материал недоступен по нашему ключу
    contentIngest($this, $foreignKey, [contentItemPayload(['external_id' => 'only-foreign'])]);
    $this->withToken($myKey)->getJson('/api/v1/content/ingest/items/only-foreign')->assertStatus(404);
    $this->withToken($myKey)->deleteJson('/api/v1/content/ingest/items/only-foreign')->assertStatus(404);
    expect(Item::withoutGlobalScopes()->where('external_id', 'only-foreign')->value('state'))->toBe('received');

    // админка видит только свои источники и материалы
    $admin = createAdminUser();
    $names = contentAs($this, $admin, '{ contentSources { name } }')->json('data.contentSources.*.name');
    expect($names)->toContain('Новости побережья')->not->toContain('Чужой поставщик');
    contentAs($this, $admin, '{ contentItems { total } }')->assertJsonPath('data.contentItems.total', 1);
});

test('the daily intake cap rejects only new items', function () {
    config(['content.ingest.max_items_per_source_per_day' => 2]);
    [, $key] = contentNewSource($this);

    $r = contentIngest($this, $key, [
        contentItemPayload(['external_id' => 'q:1']), contentItemPayload(['external_id' => 'q:2']), contentItemPayload(['external_id' => 'q:3']),
    ]);
    expect(collect($r->json('results'))->pluck('status')->all())->toBe(['accepted', 'accepted', 'rejected'])
        ->and($r->json('results.2.errors.0.code'))->toBe('quota_exceeded');
    // уже принятый материал можно обновлять и после исчерпания лимита
    contentIngest($this, $key, [contentItemPayload(['external_id' => 'q:1', 'text' => 'Новая редакция текста.'])])->assertJsonPath('results.0.status', 'updated');
});

test('the event log keeps counters and codes but never material text', function () {
    [, $key] = contentNewSource($this);
    contentIngest($this, $key, [
        contentItemPayload(['external_id' => 'e:1', 'text' => 'СЕКРЕТНЫЙ-ТЕКСТ-МАТЕРИАЛА']),
        contentItemPayload(['external_id' => 'e:2', 'text' => '<p>html</p>']),
    ]);

    $events = PipelineEvent::query()->get();
    expect($events->pluck('event')->all())->toContain('item.received', 'ingest.batch', 'source.created');
    expect(json_encode($events->pluck('payload')->all(), JSON_UNESCAPED_UNICODE))->not->toContain('СЕКРЕТНЫЙ')->not->toContain('html');
    $batch = $events->firstWhere('event', 'ingest.batch');
    expect($batch->level)->toBe('warn')->and($batch->payload['accepted'])->toBe(1)->and($batch->payload['rejected'])->toBe(1);
});

test('the inbox is for editors only: authors, viewers and guests are rejected', function () {
    $list = '{ contentSources { id } }';

    contentAs($this, null, $list)->assertGraphQLErrorMessage('Unauthenticated.');
    contentNewSource($this);
    foreach (['viewer', 'author', 'approver'] as $role) {
        contentAs($this, contentMember($role), $list)->assertGraphQLErrorMessage('This action is unauthorized.');
        contentAs($this, contentMember($role), '{ contentItems { total } }')->assertGraphQLErrorMessage('This action is unauthorized.');
        contentAs($this, contentMember($role), CONTENT_CREATE_SOURCE, ['i' => ['name' => 'Хак']])->assertGraphQLErrorMessage('This action is unauthorized.');
    }
    contentAs($this, contentMember('editor'), $list)->assertGraphQLErrorFree();
});

test('manual entry goes through the same checks and creates the built-in source', function () {
    $editor = contentMember('editor');
    $add = 'mutation ($i: ContentManualItemInput!) { contentAddManualItem(input: $i) { id state is_test source_name collection_method origin_name } }';

    $r = contentAs($this, $editor, $add, ['i' => ['title' => 'Заметка', 'text' => 'Мэрия объявила о запуске новой линии.', 'origin_name' => 'Звонок в мэрию']])->assertGraphQLErrorFree();
    $r->assertJsonPath('data.contentAddManualItem.collection_method', 'manual')->assertJsonPath('data.contentAddManualItem.is_test', false)->assertJsonPath('data.contentAddManualItem.origin_name', 'Звонок в мэрию');
    expect(Source::query()->where('channel', 'manual')->count())->toBe(1);

    contentAs($this, $editor, $add, ['i' => ['text' => 'Ещё одна']])->assertGraphQLErrorFree();
    expect(Source::query()->where('channel', 'manual')->count())->toBe(1)->and(Item::query()->count())->toBe(2);

    contentAs($this, $editor, $add, ['i' => ['text' => '<script>alert(1)</script>']])->assertGraphQLValidationError('text', 'HTML is not accepted: paste plain text only.');
    contentAs($this, $editor, $add, ['i' => ['text' => 'Текст', 'url' => 'javascript:alert(1)']])->assertGraphQLValidationError('url', 'An absolute http(s) URL is required.');

    // ручной источник нельзя удалить, ключа у него нет
    $manualId = Source::query()->where('channel', 'manual')->value('id');
    contentAs($this, $editor, 'mutation ($id: ID!) { contentDeleteSource(id: $id) }', ['id' => $manualId])->assertGraphQLValidationError('id', 'The built-in manual source cannot be deleted.');
    contentAs($this, $editor, 'mutation ($id: ID!) { contentRotateSourceKey(id: $id) { key } }', ['id' => $manualId])->assertGraphQLValidationError('id', 'Only a supplier source has a key.');
});

test('the inbox list filters, searches and retracts', function () {
    [, $key] = contentNewSource($this);
    contentIngest($this, $key, [
        contentItemPayload(['external_id' => 'l:1', 'title' => 'Отель в Тивате']),
        contentItemPayload(['external_id' => 'l:2', 'title' => 'Новая дорога', 'origin' => ['name' => 'Минстрой']]),
    ]);
    $admin = createAdminUser();

    contentAs($this, $admin, '{ contentItems(search: "Тивате") { total data { external_id title } } }')->assertJsonPath('data.contentItems.total', 1)->assertJsonPath('data.contentItems.data.0.external_id', 'l:1');
    contentAs($this, $admin, '{ contentItems(search: "Минстрой") { total } }')->assertJsonPath('data.contentItems.total', 1);
    contentAs($this, $admin, '{ contentItems(state: "retracted") { total } }')->assertJsonPath('data.contentItems.total', 0);

    $id = Item::query()->where('external_id', 'l:2')->value('id');
    contentAs($this, $admin, 'mutation ($id: ID!) { contentRetractItem(id: $id) { state } }', ['id' => $id])->assertJsonPath('data.contentRetractItem.state', 'retracted');
    contentAs($this, $admin, '{ contentItems(state: "retracted") { total } }')->assertJsonPath('data.contentItems.total', 1);
    contentAs($this, $admin, 'query ($id: ID!) { contentItem(id: $id) { body } }', ['id' => $id])->assertJsonPath('data.contentItem.body', fn ($b) => str_contains($b, 'Тиват'));
});

test('a live source that went quiet is reported as silent', function () {
    [$id, $key] = contentNewSource($this);
    $admin = createAdminUser();
    contentAs($this, $admin, 'mutation ($id: ID!) { contentSaveSource(id: $id, input: {expected_interval_min: 30}) { silent } }', ['id' => $id])->assertJsonPath('data.contentSaveSource.silent', false);

    Source::query()->whereKey($id)->update(['last_item_at' => now()->subMinutes(61)]);
    contentAs($this, $admin, '{ contentSources { silent } contentInboxCounters { sources_silent } }')
        ->assertJsonPath('data.contentSources.0.silent', true)->assertJsonPath('data.contentInboxCounters.sources_silent', 1);

    contentIngest($this, $key, [contentItemPayload()]);
    contentAs($this, $admin, '{ contentSources { silent } }')->assertJsonPath('data.contentSources.0.silent', false);
});

test('a source with materials cannot be deleted, an empty one can', function () {
    [$id, $key] = contentNewSource($this);
    $admin = createAdminUser();
    $del = 'mutation ($id: ID!) { contentDeleteSource(id: $id) }';

    contentIngest($this, $key, [contentItemPayload()]);
    contentAs($this, $admin, $del, ['id' => $id])->assertGraphQLValidationError('id', 'The source has received items: disable it instead of deleting it.');

    $empty = (int) contentAs($this, $admin, CONTENT_CREATE_SOURCE, ['i' => ['name' => 'Пустой']])->json('data.contentCreateSource.source.id');
    contentAs($this, $admin, $del, ['id' => $empty])->assertJsonPath('data.contentDeleteSource', true);
    expect(Source::query()->whereKey($empty)->exists())->toBeFalse();
});
