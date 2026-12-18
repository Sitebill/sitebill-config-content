<?php

namespace App\Configs\Content\Console;

use App\Configs\Content\Models\Item;
use App\Configs\Content\Pipeline\ItemProcessor;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Подбирает материалы, которые остались «принятыми»: очередь была выключена, задача упала или правила только что изменились.
 * Консоль идёт без тенанта, поэтому он биндится явно на каждый проход (главное правило 1).
 */
class ProcessBacklogCommand extends Command
{
    protected $signature = 'content:process-backlog {--limit=200 : материалов на тенанта за проход}';

    protected $description = 'Content pipeline: process received items that were not picked up';

    public function handle(ItemProcessor $processor): int
    {
        $ids = Item::query()->withoutGlobalScopes()->where('state', 'received')->where('is_test', false)
            ->where('received_at', '<', now()->subMinutes(2))->distinct()->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $ids)->where('status', '!=', 'suspended')->get() as $tenant) {
            app()->instance('currentTenant', $tenant);
            try {
                foreach (Item::query()->where('state', 'received')->where('is_test', false)->where('received_at', '<', now()->subMinutes(2))
                    ->orderBy('id')->limit((int) $this->option('limit'))->get() as $item) {
                    $processor->process($item);
                }
            } catch (\Throwable $e) {
                report($e); // сбой одного тенанта не останавливает остальных
            }
        }
        app()->forgetInstance('currentTenant');

        return self::SUCCESS;
    }
}
