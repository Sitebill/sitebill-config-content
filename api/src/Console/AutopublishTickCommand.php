<?php

namespace App\Configs\Content\Console;

use App\Configs\Content\Autopublish\AutoPublisher;
use App\Configs\Content\Autopublish\Breaker;
use App\Configs\Content\Models\Policy;
use App\Configs\Content\Models\PublishDecision;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Раз в минуту: выдаёт материалы, у которых истекло окно отмены, и проверяет предохранитель. Консоль идёт без тенанта,
 * поэтому он биндится явно на каждый проход.
 */
class AutopublishTickCommand extends Command
{
    protected $signature = 'content:autopublish-tick';

    protected $description = 'Content autopublish: release due held publications and check the circuit breaker';

    public function handle(AutoPublisher $auto, Breaker $breaker): int
    {
        // Только тенанты, у которых есть ожидающие решения или хотя бы одна политика (режим limited/auto можно включить лишь через неё).
        $ids = PublishDecision::query()->withoutGlobalScopes()->where('auto_state', 'held')->distinct()->pluck('tenant_id')
            ->merge(Policy::query()->withoutGlobalScopes()->distinct()->pluck('tenant_id'))->unique();

        foreach (Tenant::query()->whereIn('id', $ids)->where('status', '!=', 'suspended')->get() as $tenant) {
            app()->instance('currentTenant', $tenant);
            try {
                $auto->releaseDue();
                $breaker->checkAll();
            } catch (\Throwable $e) {
                report($e);
            }
        }
        app()->forgetInstance('currentTenant');

        return self::SUCCESS;
    }
}
