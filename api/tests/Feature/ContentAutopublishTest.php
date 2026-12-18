<?php

use App\Configs\Content\Autopublish\DecisionService;
use App\Configs\Content\Autopublish\PolicyConfig;
use App\Configs\Content\Autopublish\PolicyService;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\ReviewEvent;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentPipelineTest.php';
require_once __DIR__ . '/ContentAccessTest.php';

// Контент-фабрика: автопубликация, основа — настройки с версиями и границами, решение «публиковала бы сама», готовность (docs/roadmap/CONTENT_PIPELINE.md §7).

const AP_POLICY = 'query ($p: ID) { contentPolicy(project_id: $p) { version params { key value source } versions { version reason } } }';
const AP_SAVE = 'mutation ($p: ID, $c: String!, $r: String) { contentPolicySave(project_id: $p, config: $c, reason: $r) { version params { key value source } versions { version reason } } }';

function apParam(array $policy, string $key): array
{
    return collect($policy['params'])->firstWhere('key', $key);
}

/** Сюжет с черновиком: факты, публикация и решение системы. */
function apDraft(?array $checks = null, array $storyOver = [], int $sources = 2, string $trust = 'media', ?\App\Configs\Content\Models\Project $project = null): array
{
    config(['content.pipeline.enabled' => false]);
    $project ??= plProject();
    $story = new Story($storyOver + ['project_id' => $project->id, 'title' => 'Отель в Тивате', 'status' => 'review', 'category' => 'Туризм']);
    $story->tenant_id = app('currentTenant')->id;
    $story->save();
    for ($i = 0; $i < $sources; $i++) {
        $src = plSource('Источник ' . uniqid() . $i, $project);
        $src->forceFill(['trust' => $trust])->save();
        $item = plIngest($src);
        \Illuminate\Support\Facades\DB::table('content_story_items')->insert(['tenant_id' => $story->tenant_id, 'story_id' => $story->id, 'item_id' => $item->id, 'added_by' => 'auto']);
    }
    $fact = new StoryFact(['story_id' => $story->id, 'text' => 'Отель на 120 номеров', 'included' => true, 'verified' => true, 'position' => 1]);
    $fact->tenant_id = $story->tenant_id;
    $fact->save();
    $pub = new Publication(['project_id' => $project->id, 'title' => 'Отель', 'kind' => 'post', 'status' => 'draft', 'body' => 'Черновик системы: отель на 120 номеров откроется в Тивате. ' . str_repeat('Это спокойный текст без лишних чисел и ссылок. ', 6)]);
    $pub->tenant_id = $story->tenant_id;
    $pub->save();
    $checks ??= [['code' => 'numbers', 'ok' => true], ['code' => 'links', 'ok' => true], ['code' => 'length', 'ok' => true], ['code' => 'markup', 'ok' => true]];

    return [$story, $pub, app(DecisionService::class)->recordDraft($story, $pub, $checks, (string) $pub->body)];
}

test('defaults apply until the owner saves; every save is a version; unknown or out-of-range values are refused', function () {
    $admin = createAdminUser();
    $p = contentAs($this, $admin, AP_POLICY)->assertGraphQLErrorFree()->json('data.contentPolicy');
    expect($p['version'])->toBe(0)->and(apParam($p, 'verdict_min'))->toMatchArray(['value' => '85', 'source' => 'default']);

    $r = contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['verdict_min' => 90, 'mode' => 'shadow']), 'r' => 'осторожнее'])->assertGraphQLErrorFree()->json('data.contentPolicySave');
    expect($r['version'])->toBe(1)->and(apParam($r, 'verdict_min'))->toMatchArray(['value' => '90', 'source' => 'tenant'])->and($r['versions'][0]['reason'])->toBe('осторожнее');

    foreach ([['verdict_min' => 50], ['verdict_min' => 'abc'], ['nope' => 1], ['mode' => 'auto'], ['single_source_trusts' => ['robot']], ['w_checks' => 0, 'w_sources' => 0, 'w_facts' => 0, 'w_history' => 0]] as $bad) {
        contentAs($this, $admin, AP_SAVE, ['c' => json_encode($bad)])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    }
    expect(app(PolicyService::class)->latest(null)->version)->toBe(1);
});

test('a project overrides only what it sets and the owner can restore an older version', function () {
    $admin = createAdminUser();
    $project = plProject();
    contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['daily_limit' => 10])])->assertGraphQLErrorFree();
    $r = contentAs($this, $admin, AP_SAVE, ['p' => $project->id, 'c' => json_encode(['verdict_min' => 95])])->assertGraphQLErrorFree()->json('data.contentPolicySave');
    expect(apParam($r, 'verdict_min'))->toMatchArray(['value' => '95', 'source' => 'project'])->and(apParam($r, 'daily_limit'))->toMatchArray(['value' => '10', 'source' => 'tenant']);

    // null снимает переопределение проекта
    $r = contentAs($this, $admin, AP_SAVE, ['p' => $project->id, 'c' => json_encode(['verdict_min' => null])])->assertGraphQLErrorFree()->json('data.contentPolicySave');
    expect(apParam($r, 'verdict_min')['source'])->toBe('default');

    $back = contentAs($this, $admin, 'mutation { contentPolicyRestore(version: 1) { params { key value } } }')->assertGraphQLErrorFree()->json('data.contentPolicyRestore.params');
    expect(collect($back)->firstWhere('key', 'daily_limit')['value'])->toBe('10');
});

test('an editor can only tighten; the owner is needed to loosen', function () {
    $admin = createAdminUser();
    contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['verdict_min' => 90, 'blocked_categories' => ['ипотека']])])->assertGraphQLErrorFree();
    $editor = contentMember('editor');

    contentAs($this, $editor, AP_SAVE, ['c' => json_encode(['verdict_min' => 95, 'daily_limit' => 3, 'blocked_categories' => ['ипотека', 'визы']])])->assertGraphQLErrorFree();
    foreach ([['verdict_min' => 80], ['daily_limit' => 9], ['blocked_categories' => []], ['readiness_min_as_is' => 0.6]] as $loosen) {
        contentAs($this, $editor, AP_SAVE, ['c' => json_encode($loosen)])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    }
    contentAs($this, $editor, 'mutation { contentPolicyRestore(version: 1) { version } }')->assertGraphQLErrorMessage('This action is unauthorized.');
    contentAs($this, contentMember('viewer'), AP_POLICY)->assertGraphQLErrorMessage('This action is unauthorized.');
});

test('a clean draft from two media sources would be published, with the verdict and its inputs recorded', function () {
    [$story, $pub, $d] = apDraft();
    expect($d->decision)->toBe('publish')->and($d->reasons)->toBe([])->and($d->verdict)->toBeGreaterThanOrEqual(85)->and($d->inputs['independent_sources'])->toBe(2)
        ->and($d->mode)->toBe('off')->and($d->first_try_ok)->toBeTrue();
});

test('each hard stop factor sends the draft to a human', function () {
    $bad = [['code' => 'numbers', 'ok' => false], ['code' => 'length', 'ok' => true]];
    expect(apDraft($bad)[2]->reasons)->toContain('checks_failed');
    expect(apDraft(null, ['has_updates' => true])[2]->reasons)->toContain('has_updates');
    expect(apDraft(null, ['category' => 'Ипотека и финансы'])[2]->reasons)->toContain('blocked_category');
    expect(apDraft(null, [], 1, 'social')[2]->reasons)->toContain('single_source_untrusted');
    expect(apDraft(null, [], 1, 'official')[2]->reasons)->not->toContain('single_source_untrusted');

    [$story, , ] = apDraft();
    \Illuminate\Support\Facades\DB::table('content_items')->update(['retracted_at' => now()]);
    expect(app(DecisionService::class)->evaluate($story->refresh(), [['code' => 'x', 'ok' => true]], PolicyConfig::defaults())[2])->toContain('source_retracted');
    StoryFact::query()->update(['verified' => false]);
    expect(app(DecisionService::class)->evaluate($story, [['code' => 'x', 'ok' => true]], PolicyConfig::defaults())[2])->toContain('unverified_facts');
});

test('the daily limit stops further decisions and the threshold comes from the policy, not from code', function () {
    $admin = createAdminUser();
    contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['daily_limit' => 1, 'verdict_min' => 100])])->assertGraphQLErrorFree();
    $project = plProject('Один');
    $d = apDraft(project: $project)[2];
    expect($d->reasons)->toContain('low_verdict')->and($d->decision)->toBe('human');   // оценка ниже 100: порог из настроек

    contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['verdict_min' => 70])])->assertGraphQLErrorFree();
    expect(apDraft(project: $project)[2]->decision)->toBe('publish');
    expect(apDraft(project: $project)[2]->reasons)->toContain('daily_limit');
});

test('an editor decision is recorded with the edit ratio and compared with the system decision', function () {
    [, $pub, $d] = apDraft();
    $svc = app(DecisionService::class);

    $e = $svc->onHumanDecision($pub, 'approve', null, 1);
    expect($e->action)->toBe('approved_as_is')->and((float) $e->edit_ratio)->toBe(0.0)->and($d->refresh()->human_action)->toBe('approved_as_is');

    [, $pub2, $d2] = apDraft();
    $pub2->forceFill(['body' => 'Совсем другой текст про другое событие, написанный редактором с нуля.'])->save();
    $e2 = $svc->onHumanDecision($pub2->refresh(), 'approve', null, 1);
    expect($e2->action)->toBe('approved_edited')->and((float) $e2->edit_ratio)->toBeGreaterThan(0.3);

    [, $pub3] = apDraft();
    expect($svc->onHumanDecision($pub3, 'return', 'fact_error', 1)->action)->toBe('rejected')->and(ReviewEvent::query()->where('reason', 'fact_error')->count())->toBe(1);
});

test('contentDecide records the review event through the API', function () {
    $admin = createAdminUser();
    [, $pub] = apDraft();
    $pub->forceFill(['status' => 'review'])->save();
    contentAs($this, $admin, 'mutation ($id: ID!) { contentDecide(publication_id: $id, decision: return, comment: "ошибка в цифре", reason: "fact_error") { id } }', ['id' => $pub->id])->assertGraphQLErrorFree();
    expect(ReviewEvent::query()->firstOrFail())->toMatchArray(['action' => 'rejected', 'reason' => 'fact_error']);
});

test('readiness needs the whole window and every condition; it never switches anything by itself', function () {
    $admin = createAdminUser();
    $q = '{ contentAutopublishReadiness { ready count window checks { key value ok } } }';
    $r = contentAs($this, $admin, $q)->assertGraphQLErrorFree()->json('data.contentAutopublishReadiness');
    expect($r['ready'])->toBeFalse()->and($r['count'])->toBe(0)->and($r['window'])->toBe(50)->and(collect($r['checks'])->whereIn('key', ['as_is', 'edit_ratio', 'agreement', 'first_try'])->every(fn ($c) => $c['ok'] === false && $c['value'] === null))->toBeTrue();   // без данных условия не выполнены

    contentAs($this, $admin, AP_SAVE, ['c' => json_encode(['readiness_window_articles' => 20, 'verdict_min' => 70])])->assertGraphQLErrorFree();
    for ($i = 0; $i < 20; $i++) {
        [, $pub] = apDraft();
        app(DecisionService::class)->onHumanDecision($pub, 'approve', null, 1);
    }
    $r = contentAs($this, $admin, $q)->assertGraphQLErrorFree()->json('data.contentAutopublishReadiness');
    expect($r['count'])->toBe(20)->and($r['ready'])->toBeTrue();   // 20 чистых статей: всё одобрено без правок, система была согласна
    expect(collect($r['checks'])->firstWhere('key', 'as_is')['ok'])->toBeTrue();

    $ids = ReviewEvent::query()->limit(3)->pluck('id');
    ReviewEvent::query()->whereIn('id', $ids)->update(['action' => 'approved_edited', 'edit_ratio' => 0.4]);
    $r = contentAs($this, $admin, $q)->json('data.contentAutopublishReadiness');
    expect(collect($r['checks'])->firstWhere('key', 'as_is')['ok'])->toBeFalse()->and($r['ready'])->toBeFalse();
});

test('the decisions journal lists what the system would have done and is manager-only', function () {
    $admin = createAdminUser();
    [, $pub] = apDraft();
    $q = '{ contentPublishDecisions { title decision verdict reasons human_action mode } }';
    $rows = contentAs($this, $admin, $q)->assertGraphQLErrorFree()->json('data.contentPublishDecisions');
    expect($rows)->toHaveCount(1)->and($rows[0]['title'])->toBe('Отель')->and($rows[0]['mode'])->toBe('off');
    contentAs($this, contentMember('author'), $q)->assertGraphQLErrorMessage('This action is unauthorized.');
});
