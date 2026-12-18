<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\ReportChannel;
use App\Configs\Content\Reports\ReportService;
use App\Models\Bot;
use App\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Отчёты в Telegram-группы: подключение группы кодом, настройки, проверка связи. */
class ReportResolver
{
    public function __construct(private readonly ReportService $reports) {}

    /** Боты тенанта, которыми можно слать отчёты: свои, активные, Telegram, не бот ИИ-ассистента. */
    public function bots(): array
    {
        return Bot::query()->where('tenant_id', app('currentTenant')->id)->where('platform', 'telegram')->where('is_active', true)
            ->where('scenario', '!=', Bot::SCENARIO_RAG)->orderBy('id')->get()
            ->map(fn (Bot $b) => ['id' => $b->id, 'name' => (string) ($b->name ?: $b->username), 'username' => $b->username])->all();
    }

    public function channels(): array
    {
        return ReportChannel::query()->orderByDesc('id')->get()->map(fn ($c) => $this->row($c))->all();
    }

    /** Ссылка для подключения: код показывается один раз, в базе остаётся только его хэш. */
    public function link(mixed $root, array $args): array
    {
        $bot = Bot::query()->where('tenant_id', app('currentTenant')->id)->where('platform', 'telegram')->where('is_active', true)->find($args['bot_id']);
        if (! $bot || $bot->scenario === Bot::SCENARIO_RAG) {
            throw ValidationException::withMessages(['bot_id' => 'Bot not found.']);
        }
        $projectId = $this->projectId($args['project_id'] ?? null);
        [$channel, $code] = $this->reports->createLink($bot, $projectId, (bool) ($args['minimal'] ?? false), (string) ($args['locale'] ?? 'ru'), Auth::id());

        return [
            'channel' => $this->row($channel), 'code' => $code,
            'command' => '/link' . ($bot->username ? '@' . $bot->username : '') . ' ' . $code,
        ];
    }

    public function save(mixed $root, array $args): array
    {
        $channel = ReportChannel::query()->findOrFail($args['id']);
        $in = $args['input'];
        if (array_key_exists('project_id', $in)) {
            $channel->project_id = $this->projectId($in['project_id']);
        }
        foreach (['minimal', 'locale'] as $f) {
            if (array_key_exists($f, $in) && $in[$f] !== null) {
                $channel->{$f} = $in[$f];
            }
        }
        if (! empty($in['status']) && $channel->status !== 'pending') {
            // Включить обратно можно только привязанную группу; счётчик ошибок начинается заново.
            $channel->status = $in['status'];
            if ($in['status'] === 'active') {
                $channel->fail_count = 0;
                $channel->last_error = null;
            }
        }
        $channel->save();

        return $this->row($channel);
    }

    public function delete(mixed $root, array $args): bool
    {
        $channel = ReportChannel::query()->findOrFail($args['id']);
        \App\Configs\Content\Models\StoryTracker::query()->where('channel_id', $channel->id)->delete();

        return (bool) $channel->delete();
    }

    public function test(mixed $root, array $args): array
    {
        $channel = ReportChannel::query()->where('status', '!=', 'pending')->findOrFail($args['id']);
        if ($channel->status === 'disabled') {
            $channel->status = 'active';
        }
        $this->reports->test($channel);
        $channel->refresh();

        return $this->row($channel);
    }

    private function projectId(mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }
        if (! Project::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Project not found.']);
        }

        return (int) $id;
    }

    private function row(ReportChannel $c): array
    {
        $bot = Bot::query()->where('tenant_id', $c->tenant_id)->find($c->bot_id);

        return [
            'id' => $c->id, 'bot_id' => $c->bot_id, 'bot_username' => $bot?->username, 'title' => $c->title, 'project_id' => $c->project_id,
            'status' => $c->status === 'pending' && $c->expires_at && $c->expires_at->isPast() ? 'expired' : $c->status,
            'minimal' => $c->minimal, 'locale' => $c->locale, 'last_error' => $c->last_error, 'linked_at' => $c->linked_at?->toIso8601String(),
            'expires_at' => $c->expires_at?->toIso8601String(),
        ];
    }
}
