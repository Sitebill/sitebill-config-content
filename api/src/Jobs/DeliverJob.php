<?php

namespace App\Configs\Content\Jobs;

use App\Configs\Content\Delivery\DeliveryService;
use App\Configs\Content\Models\Delivery;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Отправка доставки в очереди: тенант биндится явно, три попытки с нарастающей паузой; итог ошибки остаётся в самой доставке. */
class DeliverJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(private readonly int $tenantId, private readonly int $deliveryId, private readonly string $action = 'send') {}

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(DeliveryService $service): void
    {
        $tenant = Tenant::withoutGlobalScopes()->find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $previous = app()->bound('currentTenant') ? app('currentTenant') : null;
        app()->instance('currentTenant', $tenant);
        try {
            if ($delivery = Delivery::query()->find($this->deliveryId)) {
                $this->action === 'send' ? $service->send($delivery) : $service->retract($delivery, 'manual');
            }
        } catch (\Throwable $e) {
            // Сообщение об ошибке уже в доставке; на последней попытке не шумим исключением в очередь.
            if ($this->attempts() >= $this->tries) {
                return;
            }
            throw $e;
        } finally {
            $previous ? app()->instance('currentTenant', $previous) : app()->forgetInstance('currentTenant');
        }
    }
}
