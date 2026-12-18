<?php

use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentPipelineTest.php';

// Контент-фабрика: ИИ-шаги над сюжетом — оценка, факты с цитатами, черновик по фактам, проверки (docs/roadmap/CONTENT_PIPELINE.md §4).

/** Подключает «модель», отвечающую заранее заданными текстами по очереди; возвращает админа. */
function saAdmin(object $test, array $replies): \App\Models\User
{
    $GLOBALS['sa_replies'] = ['ok']; // сохранение подключения делает пробный запрос — он съедает первый ответ
    fakeHttp(['api.openai.com/*' => function () {
        $text = array_shift($GLOBALS['sa_replies']) ?? 'ok';

        return Http::response(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 30], 'model' => 'gpt-4o-mini']);
    }]);
    $admin = createAdminUser();
    contentAs($test, $admin, CONTENT_AI_SAVE, ['input' => ['provider' => 'openai', 'api_key' => 'sk-test-1234567890abcd', 'model' => 'gpt-4o-mini', 'consent' => true]])->assertGraphQLErrorFree();
    $GLOBALS['sa_replies'] = $replies;

    return $admin;
}

function saStory(): Story
{
    config(['content.pipeline.enabled' => true]);
    plIngest(plSource('Сайт А', plProject()));

    return Story::query()->firstOrFail();
}

const SA_STORY = 'id status score score_reason category city publication_id checks { code ok detail } facts { id text quote verified included edited } items { id }';

beforeEach(fn () => config(['content.pipeline.enabled' => true]));

test('scoring stores the score with a reason, category and city', function () {
    $story = saStory();
    $admin = saAdmin($this, ['```json' . "\n" . '{"score": 82, "reason": "Новость с цифрами", "category": "Отели", "city": "Тиват"}' . "\n```"]);

    $r = contentAs($this, $admin, 'mutation ($id: ID!) { contentScoreStory(id: $id) { ' . SA_STORY . ' } }', ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentScoreStory');
    expect($r['score'])->toBe(82)->and($r['score_reason'])->toBe('Новость с цифрами')->and($r['category'])->toBe('Отели')->and($r['city'])->toBe('Тиват');
    Http::assertSent(function ($req) {
        $body = json_encode($req->data(), JSON_UNESCAPED_UNICODE);
        return str_contains($body, 'Тивате') && str_contains($body, 'Туризм');
    });
});

test('a garbage answer or a score outside 0-100 does not break the story', function () {
    $story = saStory();
    $admin = saAdmin($this, ['не знаю', '{"score": 250, "reason": "x"}']);
    $q = 'mutation ($id: ID!) { contentScoreStory(id: $id) { score } }';

    contentAs($this, $admin, $q, ['id' => $story->id])->assertJsonStructure(['errors']);
    expect($story->refresh()->score)->toBeNull();
    expect(contentAs($this, $admin, $q, ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentScoreStory.score'))->toBe(100);
});

test('facts are verified against their quote, unverified ones are off by default, hand-made facts survive a re-run', function () {
    $story = saStory();
    $facts = json_encode([
        ['text' => 'В Тивате откроется отель на 120 номеров', 'quote' => 'В Тивате откроется новый отель на 120 номеров', 'material' => 1],
        ['text' => 'Строительство займёт два года', 'quote' => 'строительство займёт два года', 'material' => 1],
        ['text' => 'Владелец — шейх из Дубая', 'quote' => 'владелец отеля шейх из Дубая вложил миллиард', 'material' => 1],
    ], JSON_UNESCAPED_UNICODE);
    $admin = saAdmin($this, [$facts, $facts]);
    $ext = 'mutation ($id: ID!) { contentExtractStoryFacts(id: $id) { ' . SA_STORY . ' } }';

    $r = contentAs($this, $admin, $ext, ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentExtractStoryFacts.facts');
    expect(collect($r)->pluck('verified')->all())->toBe([true, true, false])->and(collect($r)->pluck('included')->all())->toBe([true, true, false]);

    // редактор правит один факт и добавляет свой; повторное извлечение не должно их потерять
    $save = 'mutation ($id: ID!, $f: [ContentStoryFactInput!]!) { contentSaveStoryFacts(story_id: $id, facts: $f) { facts { id text included edited verified } } }';
    $mine = contentAs($this, $admin, $save, ['id' => $story->id, 'f' => [
        ['id' => $r[0]['id'], 'text' => 'В Тивате откроется отель на 120 номеров и спа', 'included' => true],
        ['text' => 'Открытие намечено на 2028 год', 'included' => true],
        ['id' => $r[1]['id'], 'text' => $r[1]['text'], 'included' => false],
    ]])->assertGraphQLErrorFree()->json('data.contentSaveStoryFacts.facts');
    expect($mine)->toHaveCount(3)->and($mine[0]['edited'])->toBeTrue()->and($mine[1]['edited'])->toBeTrue()->and($mine[2]['included'])->toBeFalse();

    $again = contentAs($this, $admin, $ext, ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentExtractStoryFacts.facts');
    expect(collect($again)->pluck('text')->all())->toContain('В Тивате откроется отель на 120 номеров и спа', 'Открытие намечено на 2028 год')
        ->and(StoryFact::query()->where('story_id', $story->id)->where('edited', false)->count())->toBe(3);
    contentAs($this, $admin, $save, ['id' => $story->id, 'f' => [['id' => 999999, 'text' => 'x']]])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('the draft is written from included facts only, creates a publication and runs the checks', function () {
    $story = saStory();
    foreach ([['В Тивате откроется отель на 120 номеров', true], ['Инвестор вложит 40 млн евро', true], ['Мы не берём это', false]] as $i => [$t, $inc]) {
        $f = new StoryFact(['story_id' => $story->id, 'text' => $t, 'included' => $inc, 'position' => $i + 1]);
        $f->tenant_id = $story->tenant_id;
        $f->save();
    }
    $text = str_repeat('Новый отель на 120 номеров откроется в Тивате, инвестор вложит 40 млн евро в курортную зону побережья. ', 3);
    $admin = saAdmin($this, ["ЗАГОЛОВОК: Отель в Тивате\n" . $text, "ЗАГОЛОВОК: Отель с выдумкой\nОтель на 500 номеров, звоните +7 999 123-45-67, сайт https://fake.test/x. " . $text]);
    $q = 'mutation ($id: ID!) { contentDraftStory(id: $id, locale: "ru") { ' . SA_STORY . ' } }';

    $r = contentAs($this, $admin, $q, ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentDraftStory');
    $pub = Publication::query()->findOrFail($r['publication_id']);
    expect($r['status'])->toBe('review')->and($pub->title)->toBe('Отель в Тивате')->and($pub->status)->toBe('draft')->and($pub->project_id)->toBe($story->project_id)
        ->and(collect($r['checks'])->every(fn ($c) => $c['ok']))->toBeTrue();
    Http::assertSent(fn ($req) => str_contains(json_encode($req->data(), JSON_UNESCAPED_UNICODE), '120 номеров') && ! str_contains(json_encode($req->data(), JSON_UNESCAPED_UNICODE), 'Мы не берём это'));

    // повторный черновик обновляет ту же публикацию, а выдуманные число, ссылка и телефон ловятся проверками
    $r2 = contentAs($this, $admin, $q, ['id' => $story->id])->assertGraphQLErrorFree()->json('data.contentDraftStory');
    expect($r2['publication_id'])->toBe($r['publication_id'])->and(Publication::query()->count())->toBe(1);
    $failed = collect($r2['checks'])->where('ok', false)->pluck('code')->all();
    expect($failed)->toContain('numbers', 'links');

    // публикацию уже взяли в работу — черновик поверх не пишем
    $pub->forceFill(['status' => 'ready'])->save();
    contentAs($this, $admin, $q, ['id' => $story->id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('no facts, no draft; a dismissed story is not drafted; a model failure leaves no half result', function () {
    $story = saStory();
    $admin = saAdmin($this, ['x']);
    $q = 'mutation ($id: ID!) { contentDraftStory(id: $id) { status } }';
    contentAs($this, $admin, $q, ['id' => $story->id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    expect(Http::recorded())->toHaveCount(0)->and(Publication::query()->count())->toBe(0);

    app(\App\Configs\Content\Pipeline\StoryService::class)->setStatus($story, 'dismissed', 'other');
    $f = new StoryFact(['story_id' => $story->id, 'text' => 'Факт', 'position' => 1]);
    $f->tenant_id = $story->tenant_id;
    $f->save();
    contentAs($this, $admin, $q, ['id' => $story->id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('AI steps are for the owner and the editor, and need a connected model', function () {
    $story = saStory();
    $q = 'mutation ($id: ID!) { contentScoreStory(id: $id) { score } }';
    contentAs($this, contentMember('author'), $q, ['id' => $story->id])->assertGraphQLErrorMessage('This action is unauthorized.');
    contentAs($this, createAdminUser(), $q, ['id' => $story->id])->assertGraphQLErrorMessage('ИИ не подключён. Укажите API-ключ провайдера в настройках (раздел «ИИ») или обратитесь к администратору платформы.');
});

test('a step runs in the background: the story is marked while it works, the result and errors are kept in it', function () {
    $story = saStory();
    $admin = saAdmin($this, ['{"score": 64, "reason": "ok"}', 'не json']);
    $run = 'mutation ($id: ID!, $s: String!) { contentRunStoryAi(id: $id, step: $s) { ai_task ai_error score } }';
    $get = fn () => contentAs($this, $admin, '{ contentStory(id: ' . $story->id . ') { ai_task ai_error score } }')->assertGraphQLErrorFree()->json('data.contentStory');

    contentAs($this, $admin, $run, ['id' => $story->id, 's' => 'score'])->assertGraphQLErrorFree(); // очередь sync: задача выполнилась сразу
    expect($get())->toBe(['ai_task' => null, 'ai_error' => null, 'score' => 64]);

    contentAs($this, $admin, $run, ['id' => $story->id, 's' => 'score'])->assertGraphQLErrorFree();
    expect($get()['ai_error'])->toBe('Модель вернула ответ в неожиданном формате. Попробуйте ещё раз.')->and($get()['score'])->toBe(64);

    contentAs($this, $admin, $run, ['id' => $story->id, 's' => 'nonsense'])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('a running step blocks a second one, a stale mark does not', function () {
    $story = saStory();
    $admin = saAdmin($this, ['{"score": 10}']);
    $run = 'mutation ($id: ID!) { contentRunStoryAi(id: $id, step: "score") { ai_task } }';

    $story->forceFill(['ai_task' => 'facts', 'ai_started_at' => now()->subMinute()])->save();
    contentAs($this, $admin, $run, ['id' => $story->id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
    expect(Http::recorded())->toHaveCount(0);

    $story->forceFill(['ai_started_at' => now()->subMinutes(30)])->save();
    contentAs($this, $admin, $run, ['id' => $story->id])->assertGraphQLErrorFree();
    expect($story->refresh()->score)->toBe(10)->and($story->ai_task)->toBeNull();
});

test('auto scoring scores new stories of a project that opted in, and stays silent without a model', function () {
    config(['content.pipeline.enabled' => true]);
    $project = plProject();
    $off = plProject('Без автооценки', 'яхта');
    saAdmin($this, ['{"score": 70, "reason": "авто", "category": "Отели", "city": ""}']);
    \App\Configs\Content\Pipeline\Rules::save($project->id, ['auto_score' => true], 'тест', null);

    plIngest(plSource('А', $project));
    $story = Story::query()->where('project_id', $project->id)->firstOrFail();
    expect($story->score)->toBe(70)->and($story->score_reason)->toBe('авто');

    plIngest(plSource('Б', $off), ['title' => 'Налог', 'text' => 'Правительство утвердило повышение налога на недвижимость для нерезидентов с первого января, ставка вырастет почти вдвое по сообщению министерства финансов.']);
    expect(Story::query()->where('project_id', $off->id)->firstOrFail()->score)->toBeNull();

    \App\Models\TenantAiConnection::query()->delete(); // модели нет: автооценка тихо пропускается
    plIngest(plSource('В', $project), ['title' => 'Другое', 'text' => 'Совершенно другая новость о выставке яхт и катеров в порту города, которая пройдёт на следующей неделе и соберёт участников из десяти стран региона.']);
    $second = Story::query()->where('project_id', $project->id)->where('id', '!=', $story->id)->first();
    expect($second?->score)->toBeNull()->and($second?->ai_error)->toBeNull()->and($second?->ai_task)->toBeNull();
});
