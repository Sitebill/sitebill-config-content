<?php

use App\Configs\Content\Jobs\UpdateTrackerJob;
use App\Configs\Content\Models\ReportChannel;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryTracker;
use App\Configs\Content\Reports\TrackerText;
use App\Messenger\BotMessage;
use App\Messenger\BotUpdate;
use App\Messenger\BotUpdateRunner;
use App\Messenger\Clients\BotClientFactory;
use App\Messenger\Contracts\ChecksChatAdmin;
use App\Messenger\Contracts\MessengerClient;
use App\Models\Bot;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Support.php';
require_once __DIR__ . '/ContentPipelineTest.php';

// Контент-фабрика: отчёты в Telegram-группу — привязка кодом, трекер сюжета, экранирование, отключение при сбоях (docs/roadmap/CONTENT_PIPELINE.md §8).

class RpFakeClient implements MessengerClient, ChecksChatAdmin
{
    public array $sent = [];
    public array $edited = [];
    public bool $admin = true;
    public bool $fail = false;
    public bool $editOk = true;

    public function platform(): string { return 'telegram'; }
    public function me(): array { return ['name' => 'Bot', 'username' => 'rp_bot']; }
    public function send(string $chatId, BotMessage $message): ?string
    {
        if ($this->fail) {
            return null;
        }
        $this->sent[] = [$chatId, $message->text];

        return (string) (100 + count($this->sent));
    }
    public function edit(string $chatId, string $messageId, BotMessage $message): bool
    {
        if ($this->fail || ! $this->editOk) {
            return false;
        }
        $this->edited[] = [$chatId, $messageId, $message->text];

        return true;
    }
    public function answerCallback(string $callbackId): void {}
    public function parseUpdate(array $raw): ?BotUpdate
    {
        return isset($raw['group']) ? new BotUpdate(BotUpdate::GROUP_COMMAND, (string) $raw['group'], text: 'link', payload: $raw['code'] ?? null, senderId: (string) ($raw['from'] ?? 5), chatTitle: 'Редакция') : null;
    }
    public function fetchUpdates(?string $cursor, int $timeout = 0): array { return ['updates' => [], 'cursor' => $cursor]; }
    public function setWebhook(string $url, string $secret): void {}
    public function deleteWebhook(): void {}
    public function registerCommands(array $commands): void {}
    public function isChatAdmin(string $chatId, string $userId): bool { return $this->admin; }
}

function rpFake(): RpFakeClient
{
    $fake = new RpFakeClient;
    app()->instance(BotClientFactory::class, new class($fake) extends BotClientFactory {
        public function __construct(private readonly RpFakeClient $fake) {}
        public function make(string $platform, string $token): MessengerClient { return $this->fake; }
    });

    return $fake;
}

function rpBot(array $o = []): Bot
{
    return Bot::create($o + [
        'tenant_id' => app('currentTenant')->id, 'platform' => 'telegram', 'scenario' => 'reports', 'name' => 'Отчёты', 'username' => 'rp_bot',
        'token' => 'tok-' . uniqid(), 'token_hash' => hash('sha256', uniqid()), 'secret' => 'sec' . str_repeat('x', 37), 'mode' => 'polling', 'is_active' => true,
    ]);
}

const RP_LINK = 'mutation ($b: ID!, $p: ID) { contentReportLink(bot_id: $b, project_id: $p, locale: "ru") { code command channel { id status } } }';

/** Привязанная группа. */
function rpLinked(object $test, RpFakeClient $fake, ?int $projectId = null): array
{
    $admin = createAdminUser();
    $bot = rpBot();
    $link = contentAs($test, $admin, RP_LINK, ['b' => $bot->id, 'p' => $projectId])->assertGraphQLErrorFree()->json('data.contentReportLink');
    app(BotUpdateRunner::class)->process($bot, ['group' => -1001, 'code' => $link['code']]);
    $fake->sent = [];   // приветствие группы в проверках не нужно

    return [$admin, $bot, ReportChannel::query()->findOrFail($link['channel']['id'])];
}

test('a group is linked by a one-time code sent by a group administrator', function () {
    $fake = rpFake();
    $admin = createAdminUser();
    $bot = rpBot();
    $link = contentAs($this, $admin, RP_LINK, ['b' => $bot->id])->assertGraphQLErrorFree()->json('data.contentReportLink');
    expect($link['command'])->toStartWith('/link@rp_bot ')->and($link['channel']['status'])->toBe('pending');
    expect(ReportChannel::query()->first()->code_hash)->not->toContain($link['code']);   // в базе только хэш

    // Чужой код — молча не подходит, подсказка об ошибке только при непустом коде.
    app(BotUpdateRunner::class)->process($bot, ['group' => -1001, 'code' => 'WRONG-CODE']);
    expect(ReportChannel::query()->first()->status)->toBe('pending');

    // Не администратор группы привязать не может.
    $fake->admin = false;
    app(BotUpdateRunner::class)->process($bot, ['group' => -1001, 'code' => $link['code']]);
    expect(ReportChannel::query()->first()->status)->toBe('pending');

    $fake->admin = true;
    app(BotUpdateRunner::class)->process($bot, ['group' => -1001, 'code' => $link['code']]);
    $c = ReportChannel::query()->first();
    expect($c->status)->toBe('active')->and($c->chat_id)->toBe('-1001')->and($c->title)->toBe('Редакция')->and($c->code_hash)->toBeNull();

    // Код одноразовый.
    app(BotUpdateRunner::class)->process($bot, ['group' => -2002, 'code' => $link['code']]);
    expect(ReportChannel::query()->count())->toBe(1)->and(ReportChannel::query()->first()->chat_id)->toBe('-1001');
});

test('only a manager sees bots, links groups and reads channels; a foreign bot is refused', function () {
    rpFake();
    $bot = rpBot();
    $other = \App\Models\User::factory()->create();
    contentAs($this, $other, RP_LINK, ['b' => $bot->id])->assertJsonStructure(['errors']);
    contentAs($this, $other, '{ contentReportChannels { id } }')->assertJsonStructure(['errors']);

    $admin = createAdminUser();
    expect(contentAs($this, $admin, '{ contentReportBots { id username } }')->json('data.contentReportBots'))->toHaveCount(1);
    $foreign = rpBot(['tenant_id' => \App\Models\Tenant::create(['name' => 'Чужой', 'slug' => 'rp-other', 'status' => 'active'])->id]);
    contentAs($this, $admin, RP_LINK, ['b' => $foreign->id])->assertJsonStructure(['errors' => [['extensions' => ['validation']]]]);
});

test('the tracker is one message edited in place and is not resent when nothing changed', function () {
    $fake = rpFake();
    [$admin, , $channel] = rpLinked($this, $fake);
    config(['content.pipeline.enabled' => true]);
    plIngest(plSource('Сайт А', plProject()));
    $story = Story::query()->firstOrFail();

    // Входящий сюжет в группу не идёт.
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toBe([]);

    $story->forceFill(['status' => 'selected'])->save();
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toHaveCount(1)->and($fake->sent[0][1])->toContain('✅ принят')->toContain('▫ факты');
    $tracker = StoryTracker::query()->firstOrFail();

    // То же состояние — ни отправки, ни правки.
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toHaveCount(1)->and($fake->edited)->toBe([]);

    $story->forceFill(['facts_at' => now()])->save();
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toHaveCount(1)->and($fake->edited)->toHaveCount(1)->and($fake->edited[0][1])->toBe($tracker->message_id)->and($fake->edited[0][2])->toContain('✅ факты');

    // Сообщение удалили в группе: правка не прошла — шлём новое и запоминаем его.
    $fake->editOk = false;
    $story->forceFill(['score' => 70])->save();
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toHaveCount(2)->and(StoryTracker::query()->count())->toBe(1)->and(StoryTracker::query()->first()->message_id)->not->toBe($tracker->message_id);
});

test('saving a selected story queues one tracker update, an inbox story queues nothing', function () {
    $fake = rpFake();
    rpLinked($this, $fake);
    config(['content.pipeline.enabled' => true]);
    plIngest(plSource('Сайт А', plProject()));
    $story = Story::query()->firstOrFail();
    Queue::fake();   // после приёма: иначе не отработает и обработка материала
    Queue::assertNotPushed(UpdateTrackerJob::class);

    $story->forceFill(['status' => 'selected'])->save();
    Queue::assertPushed(UpdateTrackerJob::class, 1);
});

test('titles from outside are escaped and minimal mode hides them; links point to our admin only', function () {
    $fake = rpFake();
    [, , $channel] = rpLinked($this, $fake);
    config(['content.pipeline.enabled' => true]);
    plIngest(plSource('Сайт А', plProject()));
    $story = Story::query()->firstOrFail();
    $story->forceFill(['status' => 'selected', 'title' => '<a href="http://evil">Клик</a> & <b>x'])->save();

    $text = TrackerText::render($story->refresh(), 'Проект <i>', 'ru', false, 'https://shop.test/admin/content/stories');
    expect($text)->not->toContain('<a href="http://evil">')->toContain('&lt;a href=&quot;http://evil&quot;&gt;')->toContain('Проект &lt;i&gt;');
    $min = TrackerText::render($story, 'Проект', 'ru', true, 'https://shop.test/admin/content/stories');
    expect($min)->not->toContain('evil')->toContain('Сюжет #' . $story->id);
});

test('a group is switched off after repeated send failures and can be switched back on', function () {
    $fake = rpFake();
    [$admin, , $channel] = rpLinked($this, $fake);
    $fake->fail = true;
    for ($i = 0; $i < ReportChannel::MAX_FAILS; $i++) {
        contentAs($this, $admin, 'mutation ($id: ID!) { contentReportTest(id: $id) { status last_error } }', ['id' => $channel->id])->assertGraphQLErrorFree();
        $channel->refresh();
    }
    expect($channel->status)->toBe('disabled')->and($channel->last_error)->not->toBeNull();

    $fake->fail = false;
    $r = contentAs($this, $admin, 'mutation ($id: ID!) { contentReportChannelSave(id: $id, input: {status: "active"}) { status last_error } }', ['id' => $channel->id])->assertGraphQLErrorFree()->json('data.contentReportChannelSave');
    expect($r)->toBe(['status' => 'active', 'last_error' => null]);
    contentAs($this, $admin, 'mutation ($id: ID!) { contentReportTest(id: $id) { status } }', ['id' => $channel->id])->assertGraphQLErrorFree();
    expect($fake->sent)->toHaveCount(1);
});

test('a project group gets only its stories', function () {
    $fake = rpFake();
    [, , $channel] = rpLinked($this, $fake);
    $channel->forceFill(['project_id' => 424242])->save();   // группа привязана к другому проекту
    config(['content.pipeline.enabled' => true]);
    plIngest(plSource('Сайт А', plProject()));
    $story = Story::query()->firstOrFail();
    $story->forceFill(['status' => 'selected'])->save();
    app(\App\Configs\Content\Reports\ReportService::class)->syncStory($story->refresh());
    expect($fake->sent)->toBe([]);
});

test('the Telegram client reads only explicit bot commands from groups and checks group admins', function () {
    $client = new \App\Messenger\Clients\TelegramClient('123:abc');
    $group = fn (string $text) => ['message' => ['text' => $text, 'from' => ['id' => 7], 'chat' => ['id' => -100, 'type' => 'supergroup', 'title' => 'Ред']]];

    $u = $client->parseUpdate($group('/link@some_bot ABCDE-23456'));
    expect($u->kind)->toBe(BotUpdate::GROUP_COMMAND)->and($u->text)->toBe('link')->and($u->payload)->toBe('ABCDE-23456')->and($u->senderId)->toBe('7')->and($u->chatId)->toBe('-100')->and($u->chatTitle)->toBe('Ред');
    expect($client->parseUpdate($group('просто болтовня')))->toBeNull();   // обычные сообщения группы бот не читает

    fakeHttp(['api.telegram.org/*' => \Illuminate\Support\Facades\Http::sequence()
        ->push(['ok' => true, 'result' => ['status' => 'administrator']])->push(['ok' => true, 'result' => ['status' => 'member']])->push(['ok' => false], 400)]);
    expect($client->isChatAdmin('-100', '7'))->toBeTrue()->and($client->isChatAdmin('-100', '8'))->toBeFalse()->and($client->isChatAdmin('-100', '9'))->toBeFalse();
});
