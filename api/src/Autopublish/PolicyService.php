<?php

namespace App\Configs\Content\Autopublish;

use App\Configs\Content\Ingest\PipelineEvents;
use App\Configs\Content\Models\Policy;
use App\Configs\Content\Support\ContentAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Версионируемые настройки: умолчания → тенант → проект (нижний уровень переопределяет только заданные ключи). */
final class PolicyService
{
    public function latest(?int $projectId): ?Policy
    {
        return Policy::query()->where('project_id', $projectId)->orderByDesc('version')->first();
    }

    /** Итоговые значения для проекта и номер действующей версии (максимум из версий тенанта и проекта). */
    public function effective(?int $projectId): array
    {
        $tenant = $this->latest(null);
        $project = $projectId ? $this->latest($projectId) : null;
        $config = PolicyConfig::defaults();
        $config = array_replace($config, (array) $tenant?->config, (array) $project?->config);

        return ['config' => $config, 'version' => max((int) $tenant?->version, (int) $project?->version)];
    }

    /** Список параметров для формы: значение и откуда оно пришло (default | tenant | project). */
    public function describe(?int $projectId): array
    {
        $tenant = (array) $this->latest(null)?->config;
        $project = $projectId ? (array) $this->latest($projectId)?->config : [];
        $eff = $this->effective($projectId)['config'];
        $rows = [];
        foreach (PolicyConfig::schema() as $key => $d) {
            $rows[] = [
                'key' => $key, 'group' => $d['group'], 'type' => $d['type'], 'value' => json_encode($eff[$key], JSON_UNESCAPED_UNICODE),
                'default' => json_encode($d['default'], JSON_UNESCAPED_UNICODE), 'min' => $d['min'] ?? null, 'max' => $d['max'] ?? null,
                'options' => $d['options'] ?? [], 'source' => array_key_exists($key, $project) ? 'project' : (array_key_exists($key, $tenant) ? 'tenant' : 'default'),
            ];
        }

        return $rows;
    }

    /**
     * Сохраняет новую версию. Сохраняется только то, что пришло: для тенанта — поверх его прежней версии, для проекта — набор
     * переопределений (null в значении снимает переопределение). Владелец меняет всё, редактор — только ужесточает.
     */
    public function save(?int $projectId, array $changes, ?string $reason, User $user, bool $confirm = false): Policy
    {
        $isOwner = ContentAccess::can($user, 'content.team');
        $previous = (array) $this->latest($projectId)?->config;
        $base = $this->effective($projectId)['config'];
        $reset = array_keys(array_filter($changes, fn ($v) => $v === null));
        $new = PolicyConfig::normalize(array_filter($changes, fn ($v) => $v !== null));

        if (! $isOwner) {
            foreach ($new as $key => $value) {
                if (! PolicyConfig::isStricter($key, $base[$key], $value)) {
                    throw ValidationException::withMessages(["config.$key" => 'Only the owner can loosen this parameter.']);
                }
            }
            if ($reset) {
                throw ValidationException::withMessages(['config' => 'Only the owner can reset parameters.']);
            }
        }
        // Переход вверх по лестнице (§7.1, §7.3): только владелец, только когда условия готовности выполнены и с явным подтверждением.
        $modes = PolicyConfig::schema()['mode']['options'];
        if (isset($new['mode']) && array_search($new['mode'], $modes, true) > array_search($base['mode'], $modes, true) && in_array($new['mode'], ['limited', 'auto'], true)) {
            if (! $confirm) {
                throw ValidationException::withMessages(['config.mode' => 'confirmation_required']);
            }
            if (! config('content.autopublish.platform_enabled', true)) {
                throw ValidationException::withMessages(['config.mode' => 'platform_disabled']);
            }
            if (! app(Readiness::class)->calculate($projectId)['ready']) {
                throw ValidationException::withMessages(['config.mode' => 'not_ready']);
            }
        }
        $config = array_diff_key(array_replace($previous, $new), array_flip($reset));
        $weights = array_sum(array_map(fn ($k) => (float) ($config[$k] ?? PolicyConfig::defaults()[$k]), ['w_checks', 'w_sources', 'w_facts', 'w_history']));
        if ($weights <= 0) {
            throw ValidationException::withMessages(['config' => 'The sum of the weights must be greater than zero.']);
        }

        return $this->store($projectId, $config, $reason, $user);
    }

    public function restore(?int $projectId, int $version, User $user): Policy
    {
        $old = Policy::query()->where('project_id', $projectId)->where('version', $version)->firstOrFail();

        return $this->store($projectId, (array) $old->config, 'restore v' . $version, $user);
    }

    public function store(?int $projectId, array $config, ?string $reason, ?User $user): Policy
    {
        return DB::transaction(function () use ($projectId, $config, $reason, $user) {
            // Номер версии общий для тенанта и проекта: по нему видно, какой политикой принято решение.
            $next = ((int) Policy::query()->max('version')) + 1;
            $policy = Policy::query()->create([
                'project_id' => $projectId, 'version' => $next, 'config' => $config, 'reason' => $reason ? mb_substr($reason, 0, 200) : null, 'created_by' => $user?->id,
            ]);
            PipelineEvents::record('policy.saved', 'project', $projectId, ['version' => $next, 'keys' => array_keys($config), 'mode' => $config['mode'] ?? null], ($config['mode'] ?? '') === 'off' || in_array($config['mode'] ?? '', ['limited', 'auto'], true) ? 'warn' : 'info', $projectId);

            return $policy;
        });
    }
}
