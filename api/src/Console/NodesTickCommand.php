<?php

namespace App\Configs\Content\Console;

use App\Configs\Content\Models\Node;
use App\Configs\Content\Models\Source;
use App\Configs\Content\Nodes\NodeService;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Плановая проверка узлов сбора (раз в минуту): создаёт задания по расписанию источников, возвращает в очередь просроченные
 * аренды, переводит молчащие узлы в offline и сообщает об источниках без узла. Консоль идёт без тенанта, поэтому
 * тенант биндится явно на каждый проход (главное правило 1: без него TenantScope ничего не фильтрует).
 */
class NodesTickCommand extends Command
{
    protected $signature = 'content:nodes-tick';

    protected $description = 'Content pipeline: schedule source runs, expire leases, mark silent nodes offline';

    public function handle(NodeService $nodes): int
    {
        $ids = Node::query()->withoutGlobalScopes()->distinct()->pluck('tenant_id')
            ->merge(Source::query()->withoutGlobalScopes()->where('channel', 'node')->distinct()->pluck('tenant_id'))->unique();

        foreach (Tenant::query()->whereIn('id', $ids)->where('status', '!=', 'suspended')->get() as $tenant) {
            app()->instance('currentTenant', $tenant);
            try {
                $nodes->expireLeases();
                $nodes->markOffline();
                $nodes->scheduleDue();
                $nodes->reportUnassigned();
            } catch (\Throwable $e) {
                report($e); // сбой одного тенанта не должен останавливать остальных
            }
        }
        app()->forgetInstance('currentTenant');

        return self::SUCCESS;
    }
}
