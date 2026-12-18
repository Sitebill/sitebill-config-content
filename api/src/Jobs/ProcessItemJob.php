<?php

namespace App\Configs\Content\Jobs;

use App\Configs\Content\Models\Item;
use App\Configs\Content\Pipeline\ItemProcessor;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Обработка одного принятого материала (шаги 1–5). Очередь живёт без app('currentTenant'): тенант биндится явно
 * и возвращается на место — иначе TenantScope ничего не отфильтрует (главное правило 1).
 */
class ProcessItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(private readonly int $tenantId, private readonly int $itemId) {}

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(ItemProcessor $processor): void
    {
        $tenant = Tenant::withoutGlobalScopes()->find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $previous = app()->bound('currentTenant') ? app('currentTenant') : null;
        app()->instance('currentTenant', $tenant);
        try {
            $item = Item::query()->find($this->itemId);
            if ($item) {
                $processor->process($item);
            }
        } finally {
            $previous ? app()->instance('currentTenant', $previous) : app()->forgetInstance('currentTenant');
        }
    }

    public function failed(\Throwable $e): void
    {
        // Материал остаётся «received»: его подберёт content:process-backlog. Тексты в журнал не пишем.
        report($e);
    }
}
