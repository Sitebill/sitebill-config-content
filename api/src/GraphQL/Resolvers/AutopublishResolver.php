<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Autopublish\AutoPublisher;
use App\Configs\Content\Autopublish\PolicyConfig;
use App\Configs\Content\Autopublish\PolicyService;
use App\Configs\Content\Autopublish\Simulator;
use App\Configs\Content\Autopublish\Readiness;
use App\Configs\Content\Models\Policy;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Publication;
use App\Configs\Content\Models\PublishDecision;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Автопубликация: настройки с версиями, готовность, журнал решений системы. Публикации без человека здесь нет. */
class AutopublishResolver
{
    public function __construct(private readonly PolicyService $policies, private readonly Readiness $readiness, private readonly AutoPublisher $auto, private readonly Simulator $simulator) {}

    public function policy(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $eff = $this->policies->effective($pid);

        return [
            'version' => $eff['version'], 'params' => $this->policies->describe($pid), 'versions' => $this->versions($pid), 'kill' => $this->auto->killed(),
            'platform_enabled' => (bool) config('content.autopublish.platform_enabled', true),
            'profiles' => collect(PolicyConfig::profiles())->map(fn ($c, $k) => ['key' => $k, 'config' => json_encode($c, JSON_UNESCAPED_UNICODE)])->values()->all(),
        ];
    }

    public function save(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $changes = json_decode((string) $args['config'], true);
        if (! is_array($changes) || ! $changes) {
            throw ValidationException::withMessages(['config' => 'A JSON object with parameters is expected.']);
        }
        $this->policies->save($pid, $changes, $args['reason'] ?? null, Auth::user(), (bool) ($args['confirm'] ?? false));

        return $this->policy(null, ['project_id' => $pid]);
    }

    public function restore(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $this->policies->restore($pid, (int) $args['version'], Auth::user());

        return $this->policy(null, ['project_id' => $pid]);
    }

    public function simulate(mixed $root, array $args): array
    {
        $changes = json_decode((string) ($args['config'] ?? '{}'), true);
        if (! is_array($changes)) {
            throw ValidationException::withMessages(['config' => 'A JSON object with parameters is expected.']);
        }

        return $this->simulator->run($this->project($args['project_id'] ?? null), array_filter($changes, fn ($v) => $v !== null), (int) ($args['limit'] ?? 100));
    }

    public function kill(mixed $root, array $args): bool
    {
        $this->auto->kill((bool) $args['on'], Auth::id());

        return $this->auto->killed();
    }

    public function cancelAuto(mixed $root, array $args): array
    {
        $d = PublishDecision::query()->where('auto_state', 'held')->findOrFail($args['decision_id']);
        $this->auto->cancel($d, 'manual', Auth::id());

        return $this->decisionRow($d->refresh(), Publication::query()->whereKey($d->publication_id)->pluck('title', 'id'));
    }

    public function readiness(mixed $root, array $args): array
    {
        return $this->readiness->calculate($this->project($args['project_id'] ?? null));
    }

    public function decisions(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $rows = PublishDecision::query()->when($pid, fn ($q) => $q->where('project_id', $pid))->latest('id')->limit(min(100, max(1, (int) ($args['limit'] ?? 50))))->get();
        $titles = Publication::query()->whereIn('id', $rows->pluck('publication_id'))->pluck('title', 'id');

        return $rows->map(fn (PublishDecision $d) => $this->decisionRow($d, $titles))->all();
    }

    private function decisionRow(PublishDecision $d, $titles): array
    {
        return [
            'id' => $d->id, 'publication_id' => $d->publication_id, 'story_id' => $d->story_id, 'title' => (string) ($titles[$d->publication_id] ?? ''), 'mode' => $d->mode,
            'decision' => $d->decision, 'verdict' => $d->verdict, 'reasons' => $d->reasons ?? [], 'policy_version' => $d->policy_version, 'attempts' => $d->attempts,
            'human_action' => $d->human_action, 'created_at' => $d->created_at?->toIso8601String(),
            'auto_state' => $d->auto_state, 'hold_until' => $d->hold_until?->toIso8601String(), 'auto_reason' => $d->auto_reason,
        ];
    }

    private function versions(?int $pid): array
    {
        return Policy::query()->where('project_id', $pid)->orderByDesc('version')->limit(30)->get()
            ->map(fn (Policy $p) => ['version' => $p->version, 'reason' => $p->reason, 'created_at' => $p->created_at?->toIso8601String()])->all();
    }

    private function project(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! Project::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Project not found.']);
        }

        return (int) $id;
    }
}
