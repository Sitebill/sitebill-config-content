<?php

namespace App\Configs\Content\GraphQL\Resolvers;

use App\Configs\Content\Autopublish\PolicyService;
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
    public function __construct(private readonly PolicyService $policies, private readonly Readiness $readiness) {}

    public function policy(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $eff = $this->policies->effective($pid);

        return ['version' => $eff['version'], 'params' => $this->policies->describe($pid), 'versions' => $this->versions($pid)];
    }

    public function save(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $changes = json_decode((string) $args['config'], true);
        if (! is_array($changes) || ! $changes) {
            throw ValidationException::withMessages(['config' => 'A JSON object with parameters is expected.']);
        }
        $this->policies->save($pid, $changes, $args['reason'] ?? null, Auth::user());

        return $this->policy(null, ['project_id' => $pid]);
    }

    public function restore(mixed $root, array $args): array
    {
        $pid = $this->project($args['project_id'] ?? null);
        $this->policies->restore($pid, (int) $args['version'], Auth::user());

        return $this->policy(null, ['project_id' => $pid]);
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

        return $rows->map(fn (PublishDecision $d) => [
            'id' => $d->id, 'publication_id' => $d->publication_id, 'story_id' => $d->story_id, 'title' => (string) ($titles[$d->publication_id] ?? ''), 'mode' => $d->mode,
            'decision' => $d->decision, 'verdict' => $d->verdict, 'reasons' => $d->reasons ?? [], 'policy_version' => $d->policy_version, 'attempts' => $d->attempts,
            'human_action' => $d->human_action, 'created_at' => $d->created_at?->toIso8601String(),
        ])->all();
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
