<?php

use App\Configs\Content\Delivery\DeliveryService;
use App\Configs\Content\Delivery\Template;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\Destination;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\ReviewEvent;
use App\Configs\Content\Models\Story;
use App\Models\BlogPost;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentPipelineTest.php';
require_once __DIR__ . '/ContentAccessTest.php';

// Контент-фабрика: доставка публикаций — новости сайта и универсальный webhook, режимы draft/published, идемпотентность, снятие.

// Не beforeEach: файл подключает тесты конвейера (хелперы), и общая настройка сломала бы их.
function dvBoot(): void
{
    config(['content.pipeline.enabled' => false, 'outbound.allow_private_hosts' => ['hooks.test']]);
}

const DV_SAVE = 'mutation ($id: ID, $i: ContentDestinationInput!) { contentSaveDestination(id: $id, input: $i) { id name type mode url header_names } }';
const DV_DELIVER = 'mutation ($p: ID!, $d: ID!, $m: String) { contentDeliver(publication_id: $p, destination_id: $d, mode: $m) { id status mode external_ref error attempts } }';
const DV_RETRACT = 'mutation ($id: ID!) { contentRetractDelivery(id: $id) { id status error retract_reason } }';

function dvPub(string $status = 'ready', array $over = []): Publication
{
    $project = $over['project'] ?? plProject('Проект ' . uniqid());
    $pub = new Publication(['project_id' => $project->id, 'title' => 'Новый отель в Тивате', 'kind' => 'post', 'status' => $status, 'hashtags' => '#отель, #тиват',
        'body' => "Первый абзац с \"кавычкой\".\n\nВторой абзац <b>с тегом</b>."] + array_diff_key($over, ['project' => 1]));
    $pub->tenant_id = app('currentTenant')->id;
    $pub->save();

    return $pub;
}

function dvWebhook(object $test, $admin, array $over = []): int
{
    return (int) contentAs($test, $admin, DV_SAVE, ['i' => $over + [
        'type' => 'webhook', 'name' => 'CMS ' . uniqid(), 'url' => 'https://hooks.test/api/posts', 'headers' => [['name' => 'X-Api-Key', 'value' => 'secret-key-123']],
        'body' => '{"title":"{{title}}","text":"{{body}}","tags":"{{tags}}","draft":"{{mode}}"}', 'ref_path' => 'data.id',
        'retract_url' => 'https://hooks.test/api/posts/{{external_ref}}', 'retract_method' => 'DELETE',
    ]])->assertGraphQLErrorFree()->json('data.contentSaveDestination.id');
}

test('the template escapes values as JSON string content and drops unknown placeholders', function () {
    dvBoot();
    $json = Template::render('{"t":"{{title}}","x":"{{nope}}"}', ['title' => "Он сказал \"да\"\nи ушёл"]);
    expect(json_decode($json, true))->toBe(['t' => "Он сказал \"да\"\nи ушёл", 'x' => '']);
    expect(Template::render('{{title}}', ['title' => 'a"b'], 'text'))->toBe('a"b');
});

test('destinations are managed by editors, secrets are never returned and an internal address is refused', function () {
    dvBoot();
    $admin = createAdminUser();
    $r = contentAs($this, $admin, DV_SAVE, ['i' => ['type' => 'webhook', 'name' => 'CMS', 'url' => 'https://hooks.test/p', 'headers' => [['name' => 'Authorization', 'value' => 'Bearer topsecret']]]])->assertGraphQLErrorFree();
    expect($r->json('data.contentSaveDestination.header_names'))->toBe(['Authorization'])->and($r->getContent())->not->toContain('topsecret');
    expect(\Illuminate\Support\Facades\DB::table('content_destinations')->value('config'))->not->toContain('topsecret');   // зашифровано

    // правка без заголовков оставляет прежние
    $id = $r->json('data.contentSaveDestination.id');
    contentAs($this, $admin, DV_SAVE, ['id' => $id, 'i' => ['mode' => 'published']])->assertGraphQLErrorFree();
    expect(Destination::query()->find($id)->config['headers'])->toBe(['Authorization' => 'Bearer topsecret']);

    foreach ([['url' => 'http://127.0.0.1/x'], ['url' => 'ftp://example.com/x'], ['name' => 'CMS'], ['method' => 'GET'], ['type' => 'rss', 'name' => 'Другой']] as $bad) {
        contentAs($this, $admin, DV_SAVE, ['i' => $bad + ['type' => 'webhook', 'name' => 'Новое', 'url' => 'https://hooks.test/p']])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    }
    contentAs($this, contentMember('author'), '{ contentDestinations { id } }')->assertGraphQLErrorMessage('This action is unauthorized.');
    contentAs($this, contentMember('editor'), '{ contentDestinations { id } }')->assertGraphQLErrorFree();
});

test('a webhook receives the rendered body with headers and the reference is stored; a repeat does not duplicate', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['hooks.test/*' => Http::response(['data' => ['id' => 'ext-77']], 201)]);
    $pub = dvPub('draft');

    $r = contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree()->json('data.contentDeliver');
    expect($r)->toMatchArray(['status' => 'sent', 'mode' => 'draft', 'external_ref' => 'ext-77', 'attempts' => 1]);
    Http::assertSent(function ($req) {
        $b = json_decode($req->body(), true);

        return $req->url() === 'https://hooks.test/api/posts' && $req->hasHeader('X-Api-Key', 'secret-key-123') && $b['title'] === 'Новый отель в Тивате' && str_contains($b['text'], '"кавычкой"')
            && $b['tags'] === 'отель, тиват' && $b['draft'] === 'draft';
    });

    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree();
    expect(Delivery::query()->count())->toBe(1);
    Http::assertSentCount(1);   // тот же текст в том же режиме — повторной отправки нет

    $pub->forceFill(['body' => 'Исправленный текст публикации.'])->save();
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree();
    Http::assertSentCount(2);   // изменённый — уходит снова
    expect(Delivery::query()->count())->toBe(1);
});

test('published mode needs an approved publication and marks it published', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['hooks.test/*' => Http::response(['data' => ['id' => 'p1']])]);

    $draft = dvPub('draft');
    contentAs($this, $admin, DV_DELIVER, ['p' => $draft->id, 'd' => $dest, 'm' => 'published'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    expect(Http::recorded())->toHaveCount(0);

    $ready = dvPub('ready');
    $story = new Story(['project_id' => $ready->project_id, 'title' => 'S', 'status' => 'review', 'publication_id' => $ready->id]);
    $story->tenant_id = $ready->tenant_id;
    $story->save();
    contentAs($this, $admin, DV_DELIVER, ['p' => $ready->id, 'd' => $dest, 'm' => 'published'])->assertGraphQLErrorFree();
    expect($ready->refresh()->status)->toBe('published')->and($story->refresh()->status)->toBe('published')->and(Delivery::query()->first()->published_at)->not->toBeNull();
});

test('a failed delivery keeps the error without the address and headers, and a later request sends it', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['hooks.test/*' => Http::response('boom', 500)]);
    $pub = dvPub('draft');

    $r = contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->json('data.contentDeliver');
    $d = Delivery::query()->firstOrFail();
    expect($d->status)->toBe('failed')->and($d->error)->toContain('HTTP 500')->and($d->error)->not->toContain('secret-key-123')->and($d->attempts)->toBeGreaterThanOrEqual(1);
    expect(PipelineEvent::query()->where('event', 'delivery.failed')->exists())->toBeTrue();

    fakeHttp(['hooks.test/*' => Http::response(['data' => ['id' => 'ok1']])]);
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree();
    expect($d->refresh()->status)->toBe('sent')->and($d->external_ref)->toBe('ok1')->and($d->error)->toBeNull();
});

test('the site news destination writes a hidden or published blog post and updates it in place', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = (int) contentAs($this, $admin, DV_SAVE, ['i' => ['type' => 'site_news', 'name' => 'Новости', 'locale' => 'ru', 'category' => 'Рынок', 'ai_label_text' => 'Подготовлено с помощью ИИ']])->json('data.contentSaveDestination.id');
    $pub = dvPub('ready');

    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree();
    $post = BlogPost::query()->firstOrFail();
    expect($post->is_published)->toBeFalse()->and($post->category)->toBe('Рынок')->and($post->slug)->toBe('novyy-otel-v-tivate');
    $tr = $post->translations()->where('locale', 'ru')->firstOrFail();
    expect($tr->title)->toBe('Новый отель в Тивате')->and($tr->content)->toContain('<p>Первый абзац')->and($tr->content)->toContain('&lt;b&gt;')->and($tr->content)->toContain('Подготовлено с помощью ИИ');

    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'published'])->assertGraphQLErrorFree();
    expect(BlogPost::query()->count())->toBe(1)->and($post->refresh()->is_published)->toBeTrue()->and($post->published_at)->not->toBeNull();

    $id = Delivery::query()->value('id');
    contentAs($this, $admin, DV_RETRACT, ['id' => $id])->assertGraphQLErrorFree();
    expect($post->refresh()->is_published)->toBeFalse()->and(Delivery::query()->first()->status)->toBe('retracted');
    // снял человек опубликованное — для готовности автопубликации это событие «снято с публикации»
    expect(ReviewEvent::query()->where('action', 'unpublished')->count())->toBe(1);
});

test('the site news destination works with no locale set and falls back to ru', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = (int) contentAs($this, $admin, DV_SAVE, ['i' => ['type' => 'site_news', 'name' => 'Новости без языка']])->json('data.contentSaveDestination.id');
    $pub = dvPub('ready');

    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'published'])->assertGraphQLErrorFree();
    expect(BlogPost::query()->firstOrFail()->translations()->where('locale', 'ru')->exists())->toBeTrue();
});

test('retracting a webhook calls the retract address; without one the retract is reported as failed', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['hooks.test/api/posts' => Http::response(['data' => ['id' => 'x9']]), 'hooks.test/api/posts/x9' => Http::response('', 204)]);
    $pub = dvPub('ready');
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'published'])->assertGraphQLErrorFree();
    $id = Delivery::query()->value('id');

    contentAs($this, $admin, DV_RETRACT, ['id' => $id])->assertGraphQLErrorFree();
    Http::assertSent(fn ($req) => $req->method() === 'DELETE' && $req->url() === 'https://hooks.test/api/posts/x9');
    expect(Delivery::query()->first()->status)->toBe('retracted');
    contentAs($this, $admin, DV_RETRACT, ['id' => $id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);   // повторно снимать нечего

    $noRetract = dvWebhook($this, $admin, ['retract_url' => '']);
    Destination::query()->find($noRetract)->forceFill(['config' => array_merge(Destination::query()->find($noRetract)->config, ['retract_url' => ''])])->save();
    $pub2 = dvPub('ready');
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub2->id, 'd' => $noRetract, 'm' => 'published'])->assertGraphQLErrorFree();
    $id2 = Delivery::query()->where('publication_id', $pub2->id)->value('id');
    $r = contentAs($this, $admin, DV_RETRACT, ['id' => $id2])->json('data.contentRetractDelivery');
    expect($r['status'])->toBe('retract_failed')->and($r['error'])->toContain('retract_not_configured')->and(PipelineEvent::query()->where('event', 'retract.failed')->where('level', 'critical')->exists())->toBeTrue();
});

test('a source retraction pulls the delivered publication down and raises a critical event', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['hooks.test/api/posts' => Http::response(['data' => ['id' => 'z1']]), 'hooks.test/api/posts/z1' => Http::response('', 204)]);
    $pub = dvPub('ready');
    $story = new Story(['project_id' => $pub->project_id, 'title' => 'S', 'status' => 'review', 'publication_id' => $pub->id]);
    $story->tenant_id = $pub->tenant_id;
    $story->save();
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'published'])->assertGraphQLErrorFree();

    app(DeliveryService::class)->retractForStory($story->refresh());
    expect(Delivery::query()->first())->status->toBe('retracted')->retract_reason->toBe('source_retracted');
    expect(PipelineEvent::query()->where('event', 'retracted')->where('level', 'critical')->exists())->toBeTrue();
    expect(ReviewEvent::query()->where('action', 'unpublished')->exists())->toBeFalse();   // это не решение редактора
});

test('a destination of another project is refused, and one with deliveries is switched off instead of deleted', function () {
    dvBoot();
    $admin = createAdminUser();
    $own = plProject('Свой');
    $dest = dvWebhook($this, $admin, ['project_id' => $own->id]);
    fakeHttp(['hooks.test/*' => Http::response(['data' => ['id' => 'q']])]);
    contentAs($this, $admin, DV_DELIVER, ['p' => dvPub('draft')->id, 'd' => $dest, 'm' => 'draft'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);

    $pub = dvPub('draft', ['project' => $own]);
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertGraphQLErrorFree();
    expect(contentAs($this, $admin, 'mutation ($id: ID!) { contentDeleteDestination(id: $id) }', ['id' => $dest])->json('data.contentDeleteDestination'))->toBeFalse()
        ->and(Destination::query()->find($dest)->active)->toBeFalse();
    contentAs($this, $admin, DV_DELIVER, ['p' => $pub->id, 'd' => $dest, 'm' => 'draft'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('the preview shows what would be sent and sends nothing', function () {
    dvBoot();
    $admin = createAdminUser();
    $dest = dvWebhook($this, $admin);
    fakeHttp(['*' => Http::response([])]);
    $pub = dvPub('draft');
    $r = contentAs($this, $admin, 'query ($p: ID!, $d: ID!) { contentDeliveryPreview(publication_id: $p, destination_id: $d, mode: "draft") { url method body } }', ['p' => $pub->id, 'd' => $dest])->assertGraphQLErrorFree()->json('data.contentDeliveryPreview');
    expect($r['method'])->toBe('POST')->and(json_decode($r['body'], true)['title'])->toBe('Новый отель в Тивате');
    expect(Http::recorded())->toHaveCount(0);
});
