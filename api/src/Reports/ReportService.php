<?php

namespace App\Configs\Content\Reports;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Jobs\UpdateTrackerJob;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\ReportChannel;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryTracker;
use App\Messenger\BotMessage;
use App\Messenger\BotUpdate;
use App\Messenger\Clients\BotClientFactory;
use App\Messenger\Contracts\ChecksChatAdmin;
use App\Messenger\Contracts\MessengerClient;
use App\Models\Bot;
use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Отчёты контент-фабрики в Telegram-группу (docs/roadmap/CONTENT_PIPELINE.md §8): привязка группы кодом, трекер сюжета.
 * Отправка идёт в очереди и не влияет на обработку материалов; повторное состояние не плодит сообщений (state_hash).
 */
final class ReportService
{
    public function __construct(private readonly BotClientFactory $clients) {}

    // ------------------------------------------------------------------ привязка группы

    /** Новая ссылка: возвращает строку и код, который виден только сейчас (в БД лежит его хэш). @return array{0: ReportChannel, 1: string} */
    public function createLink(Bot $bot, ?int $projectId, bool $minimal, string $locale, ?int $userId): array
    {
        $code = $this->newCode();
        $channel = ReportChannel::query()->create([
            'bot_id' => $bot->id, 'project_id' => $projectId, 'status' => 'pending', 'minimal' => $minimal,
            'locale' => in_array($locale, ReportChannel::LOCALES, true) ? $locale : 'ru',
            'code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes(30), 'created_by' => $userId,
        ]);
        // Старые неиспользованные ссылки бота не копим.
        ReportChannel::query()->where('status', 'pending')->where('expires_at', '<', now())->delete();

        return [$channel, $code];
    }

    private function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($out, 0, 5) . '-' . substr($out, 5);
    }

    /** Обработчик команды `/link КОД`, написанной боту в группе (ядро: GroupCommandRegistry). */
    public function handleLink(Bot $bot, BotUpdate $u, MessengerClient $client, Tenant $tenant): void
    {
        $code = strtoupper(trim((string) $u->payload));
        $channel = $code === '' ? null : ReportChannel::query()->where('status', 'pending')->where('bot_id', $bot->id)
            ->where('code_hash', hash('sha256', $code))->where('expires_at', '>', now())->first();
        $locale = $channel->locale ?? 'ru';
        if (! $channel) {
            // Отвечаем только тому, кто прислал код: на пустую «/link» молчим, чтобы бот не шумел в чужих группах.
            if ($code !== '') {
                $client->send($u->chatId, new BotMessage(TrackerText::word('ru', 'bad_code')));
            }

            return;
        }
        // Привязывать группу может только её администратор: код видел менеджер, но писать в чужие группы это не даёт.
        if (! $client instanceof ChecksChatAdmin || ! $client->isChatAdmin($u->chatId, (string) $u->senderId)) {
            $client->send($u->chatId, new BotMessage(TrackerText::word($locale, 'not_admin')));

            return;
        }
        $channel->forceFill(['chat_id' => $u->chatId, 'title' => mb_substr((string) $u->chatTitle, 0, 200) ?: null, 'status' => 'active', 'code_hash' => null,
            'expires_at' => null, 'linked_at' => now(), 'fail_count' => 0, 'last_error' => null])->save();
        PipelineEvents::record('report.linked', 'report_channel', $channel->id, ['project_id' => $channel->project_id]);
        $client->send($u->chatId, new BotMessage(TrackerText::word($locale, 'linked')));
    }

    public function test(ReportChannel $channel): bool
    {
        return $this->deliver($channel, fn (MessengerClient $c) => $c->send((string) $channel->chat_id, new BotMessage(TrackerText::word($channel->locale, 'test'))) !== null);
    }

    // ------------------------------------------------------------------ трекер

    /** Сюжет изменился: если он уже «отобран» (или трекер уже есть), ставим обновление сообщения в очередь. */
    public static function touch(Story $story): void
    {
        if (! config('content.reports.enabled', true)) {
            return;
        }
        $watched = in_array($story->status, ['selected', 'drafting', 'review', 'published'], true) || StoryTracker::query()->where('story_id', $story->id)->exists();
        if (! $watched || ! ReportChannel::query()->where('status', 'active')->exists()) {
            return;
        }
        UpdateTrackerJob::dispatch((int) $story->tenant_id, $story->id)->onQueue(config('content.reports.queue', 'default'))->afterCommit();
    }

    /** Приводит сообщения-трекеры сюжета во всех подходящих группах к актуальному состоянию. */
    public function syncStory(Story $story): void
    {
        $project = Project::query()->find($story->project_id);
        $base = Tenant::frontendUrlFor((int) $story->tenant_id);
        $channels = ReportChannel::query()->where('status', 'active')->whereNotNull('chat_id')->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $story->project_id))->get();
        foreach ($channels as $channel) {
            $text = TrackerText::render($story, (string) $project?->name, $channel->locale, $channel->minimal, rtrim($base, '/') . '/admin/content/stories');
            $hash = sha1($text);
            $tracker = StoryTracker::query()->where('story_id', $story->id)->where('channel_id', $channel->id)->first();
            if ($tracker && $tracker->state_hash === $hash) {
                continue;
            }
            // Новое сообщение заводим только для отобранных сюжетов: «входящие» в группу не идут (это шум).
            if (! $tracker && ! in_array($story->status, ['selected', 'drafting', 'review', 'published'], true)) {
                continue;
            }
            $message = new BotMessage($text, [[['text' => TrackerText::word($channel->locale, 'open'), 'url' => rtrim($base, '/') . '/admin/content/stories']]]);
            $this->deliver($channel, function (MessengerClient $c) use ($channel, $tracker, $message, $story, $hash) {
                if ($tracker && $c->edit((string) $channel->chat_id, $tracker->message_id, $message)) {
                    $tracker->forceFill(['state_hash' => $hash])->save();

                    return true;
                }
                // Сообщение удалили или правка невозможна — шлём новое и запоминаем его.
                $id = $c->send((string) $channel->chat_id, $message);
                if ($id === null) {
                    return false;
                }
                $row = $tracker ?? new StoryTracker(['story_id' => $story->id, 'channel_id' => $channel->id]);
                $row->tenant_id = $story->tenant_id;
                $row->forceFill(['message_id' => $id, 'state_hash' => $hash])->save();

                return true;
            });
        }
    }

    /** Выполняет отправку и ведёт счётчик ошибок: подряд MAX_FAILS неудач отключают группу. */
    private function deliver(ReportChannel $channel, callable $send): bool
    {
        $bot = Bot::query()->where('tenant_id', $channel->tenant_id)->whereKey($channel->bot_id)->where('is_active', true)->first();
        try {
            if (! $bot) {
                throw new \RuntimeException('bot_unavailable');
            }
            $ok = (bool) $send($this->clients->forBot($bot));
            $error = $ok ? null : 'telegram_rejected';
        } catch (\Throwable $e) {
            $ok = false;
            $error = Str::limit($e->getMessage(), 200, '');
        }
        if ($ok) {
            if ($channel->fail_count) {
                $channel->forceFill(['fail_count' => 0, 'last_error' => null])->save();
            }

            return true;
        }
        $channel->fail_count++;
        $channel->last_error = $error;
        if ($channel->fail_count >= ReportChannel::MAX_FAILS) {
            $channel->status = 'disabled';
            PipelineEvents::record('report.channel_disabled', 'report_channel', $channel->id, ['error' => $error], 'warn');
        }
        $channel->save();

        return false;
    }
}
