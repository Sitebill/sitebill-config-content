<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Delivery\DeliveryService;
use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Delivery;
use App\Configs\Content\Models\Destination;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\PublishDecision;
use App\Configs\Content\Models\Setting;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Models\StoryFact;
use App\Configs\Content\Pipeline\StoryAi;

/**
 * Автопубликация (docs/roadmap/CONTENT_PIPELINE.md §7.2, §7.4): решение «публиковать» ставится в ожидание на окно отмены,
 * по его истечении проверки и политика применяются ЗАНОВО (текст, источники и настройки могли измениться), и только после
 * этого материал уходит в назначения, разрешённые для автопубликации. Человек может отменить в любой момент окна.
 */
final class AutoPublisher
{
    public function __construct(private readonly PolicyService $policies, private readonly DeliveryService $delivery) {}

    // ------------------------------------------------------------------ аварийный выключатель

    public function killed(): bool
    {
        return (bool) (Setting::get('autopublish_kill')['on'] ?? false);
    }

    /** Один клик: автопубликация выключена для всего тенанта мгновенно, все ожидающие решения отменяются. */
    public function kill(bool $on, ?int $userId): void
    {
        Setting::put('autopublish_kill', ['on' => $on, 'at' => now()->toDateTimeString(), 'user_id' => $userId]);
        PipelineEvents::record($on ? 'auto.kill_on' : 'auto.kill_off', 'tenant', 0, ['user_id' => $userId], 'critical');
        if ($on) {
            $this->cancelHeld(null, 'kill_switch');
        }
    }

    /** Платформенный флаг оператора (отключить всем при инциденте) и выключатель тенанта. */
    public function active(array $cfg): bool
    {
        return in_array($cfg['mode'], ['limited', 'auto'], true) && (bool) config('content.autopublish.platform_enabled', true) && ! $this->killed();
    }

    // ------------------------------------------------------------------ окно отмены

    public function hold(PublishDecision $d, array $cfg, ?string $category): void
    {
        if (! $this->active($cfg)) {
            return;
        }
        if ($cfg['mode'] === 'limited' && $cfg['allowed_categories'] && ! collect($cfg['allowed_categories'])->contains(fn ($c) => mb_strtolower($c) === mb_strtolower((string) $category))) {
            $d->forceFill(['auto_state' => 'blocked', 'auto_reason' => 'category_not_allowed'])->save();

            return;
        }
        $last = PublishDecision::query()->where('project_id', $d->project_id)->whereNotNull('auto_published_at')->max('auto_published_at');
        $until = now()->addMinutes((int) $cfg['hold_minutes']);
        if ($last && ($gap = \Illuminate\Support\Carbon::parse($last)->addMinutes((int) $cfg['min_gap_minutes']))->gt($until)) {
            $until = $gap;
        }
        $d->forceFill(['auto_state' => 'held', 'hold_until' => $until, 'auto_reason' => null])->save();
        PipelineEvents::record('auto.held', 'publication', $d->publication_id, ['decision_id' => $d->id, 'until' => $until->toDateTimeString()], 'critical', $d->project_id);
    }

    public function cancel(PublishDecision $d, string $reason, ?int $userId = null): void
    {
        if ($d->auto_state !== 'held') {
            return;
        }
        $d->forceFill(['auto_state' => 'cancelled', 'auto_reason' => mb_substr($reason, 0, 40)])->save();
        PipelineEvents::record('auto.cancelled', 'publication', $d->publication_id, ['decision_id' => $d->id, 'reason' => $reason, 'user_id' => $userId], 'warn', $d->project_id);
    }

    public function cancelHeld(?int $projectId, string $reason): int
    {
        $n = 0;
        foreach (PublishDecision::query()->where('auto_state', 'held')->when($projectId, fn ($q) => $q->where('project_id', $projectId))->get() as $d) {
            $this->cancel($d, $reason);
            $n++;
        }

        return $n;
    }

    /** Проход по ожидающим: те, у кого окно истекло, проходят повторную проверку и выдаются. Возвращает число выданных. */
    public function releaseDue(): int
    {
        $n = 0;
        foreach (PublishDecision::query()->where('auto_state', 'held')->where('hold_until', '<=', now())->orderBy('hold_until')->get() as $d) {
            $n += $this->release($d) ? 1 : 0;
        }

        return $n;
    }

    public function release(PublishDecision $d): bool
    {
        $pub = Publication::query()->find($d->publication_id);
        $story = $d->story_id ? Story::query()->find($d->story_id) : null;
        $cfg = $this->policies->effective((int) $d->project_id)['config'];

        // Всё, что изменилось за время окна, возвращает материал человеку: система публикует только то, что решила сама и проверила заново.
        $stop = match (true) {
            ! $pub || ! $story => 'gone',
            ! $this->active($cfg) => 'policy_off',
            $d->human_action !== null => 'human_decided',
            ! in_array($pub->status, ['draft', 'review'], true) => 'status_changed',
            trim((string) $pub->body) !== trim((string) $d->draft_body) => 'edited',
            default => null,
        };
        if (! $stop) {
            $facts = StoryFact::query()->where('story_id', $story->id)->where('included', true)->orderBy('position')->pluck('text')->all();
            $checks = app(StoryAi::class)->checks((string) $pub->body, $facts);
            // Решение этого же материала не должно упираться в собственный суточный счёт: считаем без него.
            [$decision, , $reasons] = DecisionService::judge($this->evaluateInputs($story, $checks, $cfg), $cfg, $this->publishedToday((int) $d->project_id, $d->id));
            $stop = $decision === 'publish' ? null : ($reasons[0] ?? 'rechecked');
        }
        if ($stop) {
            $d->forceFill(['auto_state' => 'cancelled', 'auto_reason' => $stop])->save();
            PipelineEvents::record('auto.cancelled', 'publication', $d->publication_id, ['decision_id' => $d->id, 'reason' => $stop], 'warn', $d->project_id);

            return false;
        }

        $dests = Destination::query()->where('active', true)->where('allow_auto_publish', true)->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $d->project_id))->get();
        if ($dests->isEmpty()) {
            $d->forceFill(['auto_state' => 'blocked', 'auto_reason' => 'no_destination'])->save();
            PipelineEvents::record('auto.blocked', 'publication', $d->publication_id, ['decision_id' => $d->id, 'reason' => 'no_destination'], 'warn', $d->project_id);

            return false;
        }
        // Система сама «согласовала» публикацию: статус ready нужен доставке в режиме published.
        $pub->forceFill(['status' => 'ready'])->save();
        foreach ($dests as $dest) {
            $this->delivery->enqueue($pub, $dest, 'published');
        }
        $d->forceFill(['auto_state' => 'published', 'auto_published_at' => now(), 'auto_reason' => null])->save();
        PipelineEvents::record('auto.published', 'publication', $d->publication_id, ['decision_id' => $d->id, 'destinations' => $dests->pluck('id')->all(), 'verdict' => $d->verdict], 'critical', $d->project_id);

        return true;
    }

    private function evaluateInputs(Story $story, array $checks, array $cfg): array
    {
        [, , , $inputs] = app(DecisionService::class)->evaluate($story, $checks, $cfg);

        return $inputs;
    }

    private function publishedToday(int $projectId, int $exceptId): int
    {
        return PublishDecision::query()->where('project_id', $projectId)->where('id', '!=', $exceptId)->where('auto_state', 'published')->where('auto_published_at', '>=', now()->subDay())->count();
    }
}
