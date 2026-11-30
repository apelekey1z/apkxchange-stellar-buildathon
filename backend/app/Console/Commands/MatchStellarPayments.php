<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\StellarPaymentController;
use App\Models\Order;
use App\Services\Stellar\StellarUsdcPayIn;
use Illuminate\Console\Command;

/** Finds Stellar USDC payments for waiting gift card orders (Buildathon, Nov 2026). */
class MatchStellarPayments extends Command
{
    protected $signature = 'stellar:match-payments';

    protected $description = 'Mark gift card orders paid when their USDC payment on Stellar arrives';

    public function handle(StellarUsdcPayIn $payIn): int
    {
        if (! $payIn->enabled()) {
            return self::SUCCESS;
        }

        $orders = Order::query()
            ->where('payment_type', StellarUsdcPayIn::PAYMENT_TYPE)
            ->where('is_paid', false)
            ->where('status', 0)
            ->where('updated_at', '>=', now()->subDays(2))
            ->limit(100)
            ->get();

        $paid = 0;
        foreach ($orders as $order) {
            $result = StellarPaymentController::settle($order, $payIn);
            $paid += $result['status'] === 'paid' ? 1 : 0;
        }

        $this->info("Checked {$orders->count()} orders, {$paid} paid.");

        return self::SUCCESS;
    }
}
