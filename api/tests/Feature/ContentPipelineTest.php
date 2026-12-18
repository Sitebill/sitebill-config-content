<?php

use App\Configs\Content\Console\ProcessBacklogCommand;
use App\Configs\Content\Ingest\IngestService;
use App\Configs\Content\Models\Item;
use App\Configs\Content\Models\PipelineEvent;
use App\Configs\Content\Models\PipelineRules;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Models\Story;
use App\Models\Tenant;

require_once __DIR__ . '/../Support.php';

// Контент-фабрика: обработка принятых материалов — normalize, dedup, filter, route, cluster (docs/roadmap/CONTENT_PIPELINE.md §4).

function plProject(string $name = 'Туризм', string $keywords = 'отель, курорт'): Project
{
    $p = new Project(['name' => $name, 'keywords' => $keywords]);
    $p->tenant_id = app('currentTenant')->id;
    $p->save();

    return $p;
}

function plSource(string $name = 'Сайт А', ?Project $project = null, string $mode = 'live'): Source
{
    $s = new Source(['name' => $name, 'mode' => $mode, 'channel' => 'api', 'default_project_id' => $project?->id]);
    $s->save();

    return $s;
}

const PL_TEXT = 'В Тивате откроется новый отель на 120 номеров, строительство займёт два года, инвестор вложит 40 миллионов евро в курортную зону побережья.';

/** Материал, принятый настоящим сервисом приёма. Возвращает модель. */
function plIngest(Source $source, array $over = []): Item
{
    $id = $over['external_id'] ?? 'x:' . uniqid();
    $r = app(IngestService::class)->ingest($source, [$over + [
        'external_id' => $id, 'kind' => 'article', 'title' => 'Новый отель в Тивате', 'text' => PL_TEXT, 'url' => 'https://' . uniqid() . '.test/a',
        'collection_method' => 'feed', 'origin' => ['name' => 'Сайт'], 'published_at' => '2026-12-18T10:00:00+01:00',
    ]]);
    expect($r['results'][0]['status'])->toBeIn(['accepted', 'updated']);

    return Item::query()->where('source_id', $source->id)->where('external_id', $id)->firstOrFail();
}

beforeEach(fn () => config(['content.pipeline.enabled' => true]));

test('an accepted material is routed by the default project of its source and starts a story', function () {
    $project = plProject();
    $item = plIngest(plSource('А', $project))->refresh();

    expect($item->state)->toBe('routed')->and($item->language)->toBe('ru');
    $story = Story::query()->firstOrFail();
    expect($story->project_id)->toBe($project->id)->and($story->status)->toBe('inbox')->and($story->title)->toBe('Новый отель в Тивате')
        ->and($story->summary)->toStartWith('В Тивате')->and($story->has_updates)->toBeFalse();
    expect(PipelineEvent::query()->where('event', 'story.created')->count())->toBe(1);
    expect(json_encode(PipelineEvent::query()->get()->toArray()))->not->toContain('Тивате');
});

test('similar materials from different sources join one story, an unrelated one starts another', function () {
    $project = plProject();
    $a = plSource('А', $project);
    $b = plSource('Б', $project);
    plIngest($a);
    plIngest($b, ['title' => 'В Тивате построят отель на 120 номеров', 'text' => 'Инвестор вложит 40 миллионов евро: новый отель на 120 номеров в Тивате откроется через два года, сообщили в курортной администрации побережья.']);
    plIngest($a, ['title' => 'Налог на недвижимость вырастет', 'text' => 'Правительство Черногории утвердило повышение налога на недвижимость для нерезидентов с первого января, ставка вырастет почти вдвое по сообщению министерства финансов.']);

    expect(Story::query()->count())->toBe(2);
    $big = Story::query()->withCount('items')->orderByDesc('items_count')->first();
    expect($big->items_count)->toBe(2);
    $row = contentAs($this, createAdminUser(), '{ contentStories { total data { id sources_count items_count } } }')->assertGraphQLErrorFree()->json('data.contentStories.data');
    expect(collect($row)->pluck('sources_count')->sort()->values()->all())->toBe([1, 2]);
});

test('the same address or the same text is a duplicate, still visible as a source of the story', function () {
    $project = plProject();
    $a = plSource('А', $project);
    $b = plSource('Б', $project);
    $first = plIngest($a, ['url' => 'https://s.test/news/1?utm_source=x']);
    $byUrl = plIngest($b, ['url' => 'https://s.test/news/1', 'text' => PL_TEXT . ' Дополнение.']);
    $byText = plIngest($b, ['url' => 'https://other.test/copy']);

    expect($byUrl->refresh()->state)->toBe('duplicate')->and($byUrl->duplicate_of_id)->toBe($first->id);
    expect($byText->refresh()->state)->toBe('duplicate')->and($byText->duplicate_of_id)->toBe($first->id);
    expect(Story::query()->count())->toBe(1)->and(Story::query()->first()->items()->count())->toBe(3);
});

test('filters reject short, advert, stop-word and stopped-source materials with a reason', function () {
    $project = plProject();
    $a = plSource('А', $project);
    $bad = plSource('Плохой', $project);
    app('currentTenant');
    \App\Configs\Content\Pipeline\Rules::save(null, ['stop_words' => ['казино'], 'stop_sources' => [$bad->id]], 'тест', null);

    $short = plIngest($a, ['text' => 'Коротко о главном: отель.']);
    $ad = plIngest($a, ['text' => PL_TEXT . ' На правах рекламы. Erid: 2VtzqwP']);
    $stop = plIngest($a, ['text' => PL_TEXT . ' Рядом откроется казино.']);
    $stopped = plIngest($bad);
    $ok = plIngest($a, ['text' => PL_TEXT . ' Это обычная новость.']);

    expect([$short, $ad, $stop, $stopped, $ok])->each(fn ($i) => $i->refresh());
    expect($short->refresh()->skip_reason)->toBe('too_short')->and($ad->refresh()->skip_reason)->toBe('advert')->and($stop->refresh()->skip_reason)->toBe('stop_word')
        ->and($stopped->refresh()->skip_reason)->toBe('source_stopped')->and($ok->refresh()->state)->toBe('routed');
    expect(Item::query()->where('state', 'skipped')->count())->toBe(4)->and(Story::query()->count())->toBe(1);
});

test('without a default project the material is routed by keywords, can be excluded and reprocessed after the rules change', function () {
    $tourism = plProject('Туризм', 'курорт');
    $realty = plProject('Недвижимость', 'квартир');
    $source = plSource('Лента');

    $none = plIngest($source, ['title' => 'Погода', 'text' => 'Завтра на побережье будет солнечно, температура воздуха днём достигнет двадцати градусов, ветер слабый, осадков не ожидается в течение всей недели.']);
    expect($none->refresh()->state)->toBe('unrouted');

    $both = plIngest($source, ['title' => 'Курорт и квартиры', 'text' => 'Новый курорт на побережье привлёк инвесторов, цены на квартиры рядом выросли, рассказывают риелторы, спрос на жильё у моря вырос за год.']);
    expect($both->refresh()->state)->toBe('routed');
    expect(Story::query()->pluck('project_id')->sort()->values()->all())->toBe([$tourism->id, $realty->id]); // один материал — два проекта, два сюжета

    \App\Configs\Content\Pipeline\Rules::save($tourism->id, ['exclude_words' => ['инвестор']], 'без инвесторов', null);
    $excluded = plIngest($source, ['title' => 'Курорт', 'text' => 'Курорт на побережье принял первых гостей, инвесторы довольны, а местные жители рады рабочим местам и новым маршрутам общественного транспорта в этом районе.']);
    expect($excluded->refresh()->state)->toBe('unrouted');

    \App\Configs\Content\Pipeline\Rules::save($tourism->id, ['include_words' => ['погод']], 'погода тоже нужна', null);
    $n = contentAs($this, createAdminUser(), 'mutation { contentReprocessItems(state: "unrouted") }')->assertGraphQLErrorFree()->json('data.contentReprocessItems');
    expect($n)->toBe(2)->and($none->refresh()->state)->toBe('routed');
});

test('materials of a source in test mode are not processed', function () {
    $project = plProject();
    $item = plIngest(plSource('Тест', $project, 'test'));
    expect($item->refresh()->state)->toBe('received')->and(Story::query()->count())->toBe(0);
});

test('the backlog command picks up what the queue missed, per tenant', function () {
    config(['content.pipeline.enabled' => false]);
    $project = plProject();
    $item = plIngest(plSource('А', $project));
    $item->forceFill(['received_at' => now()->subMinutes(10)])->save();

    $other = Tenant::create(['name' => 'Другой', 'slug' => 'other-' . uniqid()]);
    $mine = app('currentTenant');
    app()->instance('currentTenant', $other);
    $foreignProject = plProject('Чужой', 'отель');
    $foreign = plIngest(plSource('Б', $foreignProject));
    $foreign->forceFill(['received_at' => now()->subMinutes(10)])->save();
    app()->instance('currentTenant', $mine);

    app()->forgetInstance('currentTenant');
    $this->artisan('content:process-backlog')->assertSuccessful();
    app()->instance('currentTenant', $mine);

    expect($item->refresh()->state)->toBe('routed')->and(Item::withoutGlobalScopes()->find($foreign->id)->state)->toBe('routed');
    expect(Story::withoutGlobalScopes()->where('tenant_id', $mine->id)->count())->toBe(1)->and(Story::withoutGlobalScopes()->where('tenant_id', $other->id)->count())->toBe(1);
    expect(Story::query()->first()->project_id)->toBe($project->id); // свои сюжеты не смешались с чужими
});

test('story actions: select, dismiss with a reason, snooze and wake, merge and split', function () {
    $project = plProject();
    $a = plSource('А', $project);
    plIngest($a);
    plIngest($a, ['title' => 'Налог на недвижимость вырастет', 'text' => 'Правительство Черногории утвердило повышение налога на недвижимость для нерезидентов с первого января, ставка вырастет почти вдвое по сообщению министерства финансов.']);
    [$s1, $s2] = Story::query()->orderBy('id')->get()->all();
    $admin = createAdminUser();
    $set = 'mutation ($id: ID!, $s: String!, $r: String, $u: String) { contentSetStoryStatus(id: $id, status: $s, reason: $r, snoozed_until: $u) { status dismiss_reason } }';

    expect(contentAs($this, $admin, $set, ['id' => $s1->id, 's' => 'selected'])->assertGraphQLErrorFree()->json('data.contentSetStoryStatus.status'))->toBe('selected');
    $r = contentAs($this, $admin, $set, ['id' => $s2->id, 's' => 'dismissed', 'r' => 'advert'])->assertGraphQLErrorFree();
    expect($r->json('data.contentSetStoryStatus.dismiss_reason'))->toBe('advert');
    contentAs($this, $admin, $set, ['id' => $s2->id, 's' => 'dismissed', 'r' => 'nonsense'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    contentAs($this, $admin, $set, ['id' => $s2->id, 's' => 'published'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);

    contentAs($this, $admin, $set, ['id' => $s2->id, 's' => 'snoozed', 'u' => now()->subMinute()->toDateTimeString()])->assertGraphQLErrorFree();
    $counters = contentAs($this, $admin, '{ contentStoryCounters { inbox selected snoozed dismissed } }')->assertGraphQLErrorFree()->json('data.contentStoryCounters');
    expect($counters)->toBe(['inbox' => 1, 'selected' => 1, 'snoozed' => 0, 'dismissed' => 0]); // срок отложения вышел — сюжет вернулся во входящие

    $merged = contentAs($this, $admin, 'mutation ($a: ID!, $b: ID!) { contentMergeStories(into_id: $a, from_id: $b) { items_count items { id } } }', ['a' => $s1->id, 'b' => $s2->id])->assertGraphQLErrorFree();
    expect($merged->json('data.contentMergeStories.items_count'))->toBe(2)->and(Story::query()->count())->toBe(1);
    $itemId = $merged->json('data.contentMergeStories.items.0.id');
    $split = contentAs($this, $admin, 'mutation ($s: ID!, $i: ID!) { contentSplitStory(story_id: $s, item_id: $i) { id items_count } }', ['s' => $s1->id, 'i' => $itemId])->assertGraphQLErrorFree();
    expect(Story::query()->count())->toBe(2)->and($split->json('data.contentSplitStory.items_count'))->toBe(1);
    contentAs($this, $admin, 'mutation ($s: ID!, $i: ID!) { contentSplitStory(story_id: $s, item_id: $i) { id } }', ['s' => $split->json('data.contentSplitStory.id'), 'i' => $itemId])
        ->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]); // единственный материал не вынести
});

test('a new material in a story already taken into work raises the updates flag, the draft is not touched', function () {
    $project = plProject();
    $a = plSource('А', $project);
    $b = plSource('Б', $project);
    plIngest($a);
    $story = Story::query()->firstOrFail();
    app(\App\Configs\Content\Pipeline\StoryService::class)->setStatus($story, 'selected');

    plIngest($b, ['title' => 'В Тивате построят отель на 120 номеров', 'text' => 'Инвестор вложит 40 миллионов евро: новый отель на 120 номеров в Тивате откроется через два года, сообщили в курортной администрации побережья.']);
    expect($story->refresh()->has_updates)->toBeTrue()->and($story->status)->toBe('selected');
});

test('a retracted material closes an untouched story and flags one in work', function () {
    $project = plProject();
    $a = plSource('А', $project);
    $fresh = plIngest($a, ['external_id' => 'fresh']);
    $other = plIngest($a, ['external_id' => 'other', 'title' => 'Налог на недвижимость вырастет', 'text' => 'Правительство Черногории утвердило повышение налога на недвижимость для нерезидентов с первого января, ставка вырастет почти вдвое по сообщению министерства финансов.']);
    $inWork = Story::query()->whereHas('items', fn ($q) => $q->where('content_items.id', $other->id))->first();
    app(\App\Configs\Content\Pipeline\StoryService::class)->setStatus($inWork, 'selected');

    app(IngestService::class)->retract($a, 'fresh');
    app(IngestService::class)->retract($a, 'other');
    $closed = Story::query()->whereHas('items', fn ($q) => $q->where('content_items.id', $fresh->id))->first();
    expect($closed->status)->toBe('dismissed')->and($closed->dismiss_reason)->toBe('retracted')->and($inWork->refresh()->has_updates)->toBeTrue();
});

test('rules are saved as versions, the filters belong to the account and the routing to a project', function () {
    $project = plProject();
    $admin = createAdminUser();
    $save = 'mutation ($p: Int, $i: ContentPipelineRulesInput!, $r: String) { contentSavePipelineRules(project_id: $p, input: $i, reason: $r) { version min_chars stop_words include_words history { version reason is_current } } }';

    $v1 = contentAs($this, $admin, $save, ['i' => ['min_chars' => 300, 'stop_words' => ['казино', 'казино'], 'include_words' => ['мимо']], 'r' => 'жёстче'])->assertGraphQLErrorFree()->json('data.contentSavePipelineRules');
    expect($v1['version'])->toBe(1)->and($v1['min_chars'])->toBe(300)->and($v1['stop_words'])->toBe(['казино'])->and($v1['include_words'])->toBe([]); // include — ключ проекта, на уровне тенанта не принимается
    $v2 = contentAs($this, $admin, $save, ['i' => ['min_chars' => 150]])->assertGraphQLErrorFree()->json('data.contentSavePipelineRules');
    expect($v2['version'])->toBe(2)->and($v2['stop_words'])->toBe(['казино'])->and(collect($v2['history'])->pluck('is_current')->all())->toBe([true, false]);

    $p = contentAs($this, $admin, $save, ['p' => $project->id, 'i' => ['include_words' => ['яхта'], 'min_chars' => 5]])->assertGraphQLErrorFree()->json('data.contentSavePipelineRules');
    expect($p['include_words'])->toBe(['яхта'])->and($p['min_chars'])->toBe(150)->and(PipelineRules::query()->where('project_id', $project->id)->count())->toBe(1); // min_chars проекту не принадлежит
    contentAs($this, $admin, $save, ['p' => 999999, 'i' => ['include_words' => ['x']]])->assertJsonStructure(['errors']);
});

test('stories and rules are for the owner and the editor only', function () {
    plProject();
    contentAs($this, null, '{ contentStories { total } }')->assertJsonStructure(['errors']);
    foreach (['author', 'approver', 'viewer'] as $role) {
        contentAs($this, contentMember($role), '{ contentStories { total } contentStoryCounters { inbox } }')->assertGraphQLErrorMessage('This action is unauthorized.');
    }
    contentAs($this, contentMember('editor'), '{ contentStories { total } contentPipelineRules { version } }')->assertGraphQLErrorFree();
});
