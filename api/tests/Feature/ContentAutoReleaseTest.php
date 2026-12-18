<?php

use App\Configs\Content\Autopublish\AutoPublisher;
use App\Configs\Content\Autopublish\Breaker;
use App\Configs\Content\Autopublish\DecisionService;
use App\Configs\Content\Autopublish\PolicyService;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\Destination;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\ReviewEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentAutopublishTest.php';

// Контент-фабрика: автопубликация — режимы limited/auto, окно отмены, повторная проверка, предохранитель, выключатель, симуляция (§7).

function arBoot(array $policy = []): void
{
    config(['content.pipeline.enabled' => false, 'outbound.allow_private_hosts' => ['hooks.test']]);
    app(PolicyService::class)->store(null, $policy + ['mode' => 'limited', 'hold_minutes' => 5, 'verdict_min' => 70, 'min_gap_minutes' => 0, 'daily_limit' => 20], 'test', null);
    fakeHttp(['hooks.test/*' => Http::response(['data' => ['id' => 'a1']])]);
}

function arDestination(bool $auto = true): Destination
{
    $d = new Destination(['name' => 'CMS ' . uniqid(), 'type' => 'webhook', 'mode' => 'published', 'allow_auto_publish' => $auto, 'active' => true,
        'config' => ['url' => 'https://hooks.test/api/posts', 'ref_path' => 'data.id', 'retract_url' => 'https://hooks.test/api/posts/{{external_ref}}']]);
    $d->tenant_id = app('currentTenant')->id;
    $d->save();

    return $d;
}

test('a clean draft in limited mode is held for the cancel window and nothing goes out before it ends', function () {
    arBoot();
    arDestination();
    [, $pub, $d] = apDraft();
    expect($d->refresh()->auto_state)->toBe('held')->and($d->hold_until->diffInMinutes(now(), true))->toBeBetween(4, 5.1);
    expect(PipelineEvent::query()->where('event', 'auto.held')->where('level', 'critical')->exists())->toBeTrue();

    expect(app(AutoPublisher::class)->releaseDue())->toBe(0);
    expect(Delivery::query()->count())->toBe(0)->and($pub->refresh()->status)->toBe('draft');
});

test('after the window the draft is rechecked and delivered as published to auto destinations only', function () {
    arBoot();
    $auto = arDestination();
    arDestination(false);
    [, $pub, $d] = apDraft();

    $this->travel(6)->minutes();
    expect(app(AutoPublisher::class)->releaseDue())->toBe(1);
    expect($d->refresh()->auto_state)->toBe('published')->and($d->auto_published_at)->not->toBeNull()->and($pub->refresh()->status)->toBe('published');
    expect(Delivery::query()->count())->toBe(1)->and(Delivery::query()->first())->destination_id->toBe($auto->id)->status->toBe('sent')->mode->toBe('published');
    expect(PipelineEvent::query()->where('event', 'auto.published')->where('level', 'critical')->exists())->toBeTrue();
});

test('anything that changes during the window sends the publication back to a human', function () {
    arBoot();
    arDestination();

    [, $pubEdited, $dEdited] = apDraft();
    $pubEdited->forceFill(['body' => $pubEdited->body . ' Редактор дописал абзац.'])->save();
    [, $pubDecided, $dDecided] = apDraft();
    app(DecisionService::class)->onHumanDecision($pubDecided, 'approve', null, 1);
    [, $pubMoved, $dMoved] = apDraft();
    $pubMoved->forceFill(['status' => 'in_work'])->save();
    [$storyUpd, , $dUpd] = apDraft();
    $storyUpd->forceFill(['has_updates' => true])->save();

    $this->travel(6)->minutes();
    expect(app(AutoPublisher::class)->releaseDue())->toBe(0);
    expect($dEdited->refresh())->auto_state->toBe('cancelled')->auto_reason->toBe('edited');
    expect($dDecided->refresh()->auto_reason)->toBe('human_decided');
    expect($dMoved->refresh()->auto_reason)->toBe('status_changed');
    expect($dUpd->refresh()->auto_reason)->toBe('has_updates');   // политика применена заново
    expect(Delivery::query()->count())->toBe(0);
});

test('an editor cancels a held publication; without an auto destination it is blocked', function () {
    arBoot();
    $admin = createAdminUser();
    [, , $d] = apDraft();
    $r = contentAs($this, $admin, 'mutation ($id: ID!) { contentCancelAutoPublish(decision_id: $id) { auto_state auto_reason } }', ['id' => $d->id])->assertGraphQLErrorFree()->json('data.contentCancelAutoPublish');
    expect($r)->toBe(['auto_state' => 'cancelled', 'auto_reason' => 'manual']);
    contentAs($this, $admin, 'mutation ($id: ID!) { contentCancelAutoPublish(decision_id: $id) { auto_state } }', ['id' => $d->id])->assertJsonStructure(['errors']);   // отменять уже нечего
    contentAs($this, contentMember('author'), 'mutation ($id: ID!) { contentCancelAutoPublish(decision_id: $id) { auto_state } }', ['id' => $d->id])->assertGraphQLErrorMessage('This action is unauthorized.');

    [, $pub, $d2] = apDraft();   // назначений для автопубликации нет
    $this->travel(6)->minutes();
    app(AutoPublisher::class)->releaseDue();
    expect($d2->refresh())->auto_state->toBe('blocked')->auto_reason->toBe('no_destination')->and($pub->refresh()->status)->toBe('draft');
});

test('the kill switch cancels everything waiting and stops new holds until it is lifted', function () {
    arBoot();
    arDestination();
    $admin = createAdminUser();
    [, , $d] = apDraft();
    expect(contentAs($this, contentMember('editor'), 'mutation { contentAutopublishKill(on: true) }')->assertGraphQLErrorFree()->json('data.contentAutopublishKill'))->toBeTrue();
    expect($d->refresh())->auto_state->toBe('cancelled')->auto_reason->toBe('kill_switch');
    [, , $d2] = apDraft();
    expect($d2->refresh()->auto_state)->toBeNull();
    expect(PipelineEvent::query()->where('event', 'auto.kill_on')->exists())->toBeTrue();

    contentAs($this, $admin, 'mutation { contentAutopublishKill(on: false) }')->assertGraphQLErrorFree();
    expect(apDraft()[2]->refresh()->auto_state)->toBe('held');
});

test('the platform flag switches autopublish off for everyone, and the limited mode honours the allowed categories', function () {
    arBoot(['allowed_categories' => ['Туризм']]);
    arDestination();
    expect(apDraft()[2]->refresh()->auto_state)->toBe('held');
    expect(apDraft(null, ['category' => 'Спорт'])[2]->refresh())->auto_state->toBe('blocked')->auto_reason->toBe('category_not_allowed');

    config(['content.autopublish.platform_enabled' => false]);
    expect(apDraft()[2]->refresh()->auto_state)->toBeNull();
});

test('the circuit breaker returns the project to the fallback mode, cancels waiting items and reports it as critical', function () {
    arBoot();
    arDestination();
    [, $pub, $held] = apDraft();
    foreach ([1, 2] as $i) {
        ReviewEvent::query()->create(['project_id' => $pub->project_id, 'publication_id' => $pub->id, 'action' => 'unpublished', 'user_id' => 1]);
    }

    $reasons = app(Breaker::class)->check((int) $pub->project_id);
    expect($reasons)->toBe(['editor_unpublished']);
    expect(app(PolicyService::class)->effective((int) $pub->project_id)['config']['mode'])->toBe('shadow')
        ->and(app(PolicyService::class)->effective(null)['config']['mode'])->toBe('limited');   // другие проекты не затронуты
    expect($held->refresh())->auto_state->toBe('cancelled')->auto_reason->toBe('breaker');
    expect(PipelineEvent::query()->where('event', 'auto.breaker')->where('level', 'critical')->exists())->toBeTrue();
    expect(app(Breaker::class)->check((int) $pub->project_id))->toBe([]);   // уже не в limited — повторно не срабатывает
});

test('consecutive delivery errors trip the breaker too', function () {
    arBoot(['breaker_delivery_errors' => 2]);
    arDestination();
    fakeHttp(['hooks.test/*' => Http::response('x', 500)]);
    [, $pub] = apDraft();
    [, $pub2] = apDraft(project: \App\Configs\Content\Models\Project::query()->find($pub->project_id));
    $dest = Destination::query()->first();
    foreach ([$pub, $pub2] as $p) {
        $p->forceFill(['status' => 'ready'])->save();
        try { app(\App\Configs\Content\Delivery\DeliveryService::class)->enqueue($p, $dest, 'published'); } catch (\Throwable) {}
    }
    expect(Delivery::query()->where('status', 'failed')->count())->toBe(2);
    expect(app(Breaker::class)->check((int) $pub->project_id))->toBe(['delivery_errors']);
});

test('raising the mode needs the owner, a confirmation and a ready system; the editor cannot do it', function () {
    config(['content.pipeline.enabled' => false]);
    $admin = createAdminUser();
    $save = 'mutation ($c: String!, $ok: Boolean) { contentPolicySave(config: $c, confirm: $ok) { version } }';
    $to = json_encode(['mode' => 'limited']);

    contentAs($this, $admin, $save, ['c' => $to])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);               // нет подтверждения
    contentAs($this, $admin, $save, ['c' => $to, 'ok' => true])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);  // не готова
    contentAs($this, contentMember('editor'), $save, ['c' => $to, 'ok' => true])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);

    contentAs($this, $admin, 'mutation ($c: String!) { contentPolicySave(config: $c) { version } }', ['c' => json_encode(['readiness_window_articles' => 20, 'verdict_min' => 70])])->assertGraphQLErrorFree();
    for ($i = 0; $i < 20; $i++) {
        [, $p] = apDraft();
        app(DecisionService::class)->onHumanDecision($p, 'approve', null, 1);
    }
    contentAs($this, contentMember('editor'), $save, ['c' => $to, 'ok' => true])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);   // готова, но ослаблять может только владелец
    contentAs($this, $admin, $save, ['c' => $to, 'ok' => true])->assertGraphQLErrorFree();
    expect(app(PolicyService::class)->effective(null)['config']['mode'])->toBe('limited');

    // вниз по лестнице — без условий, и редактор тоже может
    contentAs($this, contentMember('editor'), $save, ['c' => json_encode(['mode' => 'off'])])->assertGraphQLErrorFree();
    expect(app(PolicyService::class)->effective(null)['config']['mode'])->toBe('off');
});

test('the simulation recounts recent decisions with draft settings and changes nothing', function () {
    config(['content.pipeline.enabled' => false]);
    $admin = createAdminUser();
    $project = plProject('Сим');
    for ($i = 0; $i < 3; $i++) {
        [, $pub] = apDraft(project: $project);
        app(DecisionService::class)->onHumanDecision($pub, 'approve', null, 1);
    }
    $q = 'query ($c: String!) { contentPolicySimulate(config: $c) { total would_publish would_human changed human_total agree_old agree_new reasons { code count } changes { title from to } } }';

    $base = contentAs($this, $admin, $q, ['c' => '{}'])->assertGraphQLErrorFree()->json('data.contentPolicySimulate');
    expect($base)->toMatchArray(['total' => 3, 'would_publish' => 3, 'changed' => 0, 'human_total' => 3, 'agree_new' => 3]);

    $strict = contentAs($this, $admin, $q, ['c' => json_encode(['verdict_min' => 100, 'daily_limit' => 1])])->assertGraphQLErrorFree()->json('data.contentPolicySimulate');
    expect($strict['would_publish'])->toBe(0)->and($strict['changed'])->toBe(3)->and($strict['agree_new'])->toBe(0)->and(collect($strict['reasons'])->pluck('code')->all())->toContain('low_verdict');

    contentAs($this, $admin, $q, ['c' => json_encode(['verdict_min' => 10])])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);   // границы платформы действуют и в симуляции
    expect(app(PolicyService::class)->latest(null))->toBeNull();
    expect(PublishDecision::query()->where('decision', 'publish')->count())->toBe(3);
});

test('the scheduled tick releases due publications under the right tenant', function () {
    arBoot();
    arDestination();
    [, $pub, $d] = apDraft();
    $this->travel(6)->minutes();
    $tenant = app('currentTenant');
    app()->forgetInstance('currentTenant');

    Artisan::call('content:autopublish-tick');
    app()->instance('currentTenant', $tenant);
    expect($d->refresh()->auto_state)->toBe('published');
});
