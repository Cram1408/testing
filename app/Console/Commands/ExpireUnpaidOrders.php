<?php

namespace App\Console\Commands;

use App\Services\OrderLifecycleService;
use Illuminate\Console\Command;

/**
 * BUG-033: cancel unpaid/still-pending orders past their reservation
 * window and release their stock. Scheduled every five minutes in
 * routes/console.php; also safe to run manually at any time.
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel expired unpaid orders and release their reserved stock';

    public function handle(OrderLifecycleService $lifecycle): int
    {
        $expired = $lifecycle->expireDueOrders();
        $this->info("Expired {$expired} unpaid order(s); stock released.");

        return self::SUCCESS;
    }
}
