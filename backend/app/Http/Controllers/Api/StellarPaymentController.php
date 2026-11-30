<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\PaymentController;
use App\Models\Order;
use App\Services\Stellar\StellarUsdcPayIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Pay for a gift card with USDC on Stellar (Buildathon, Nov 2026).
 * Uses the same order checks and delivery as the other payment methods.
 */
class StellarPaymentController extends PaymentController
{
    /** Start (or show again) the Stellar payment for an order. */
    public function start(Order $order, Request $request, StellarUsdcPayIn $payIn): JsonResponse
    {
        $this->authorizeUserOrder($order, $request);
        $this->ensurePayableBuyOrder($order);
        $this->ensureNotReservation($order);

        if (! $payIn->enabled()) {
            return response()->json(['message' => 'Paying with USDC on Stellar is not available right now. Please choose another option.'], 503);
        }
        if ($order->is_paid) {
            return response()->json($this->cryptoStatusResponse($order, ['message' => 'Order already paid']), 403);
        }
        if ($this->hasStartedDifferentPayment($order, StellarUsdcPayIn::PAYMENT_TYPE)) {
            throw ValidationException::withMessages(['order' => ['A different payment method is already active for this order.']]);
        }

        try {
            $order = $payIn->start($order);
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => 'USDC payment isn\'t available for this card. Please choose another payment method.'], 422);
        }

        return response()->json($this->cryptoStatusResponse($order, $payIn->instructions($order)));
    }

    /** Check Stellar for the payment; marks the order paid and delivers once found. */
    public function status(Order $order, Request $request, StellarUsdcPayIn $payIn): JsonResponse
    {
        $this->authorizeUserOrder($order, $request);
        if ($order->payment_type !== StellarUsdcPayIn::PAYMENT_TYPE) {
            throw ValidationException::withMessages(['order' => ['This order is not being paid with USDC on Stellar.']]);
        }

        $result = $order->is_paid ? ['status' => 'paid', 'hash' => $order->payment_transaction_id] : $this->settle($order, $payIn);
        $order = $order->fresh();

        return response()->json($this->cryptoStatusResponse($order, $payIn->instructions($order) + [
            'stellar_status' => $result['status'],
            'explorer_url' => $payIn->explorerUrl($order->payment_transaction_id ?: ($result['hash'] ?? null)),
            'message' => match ($result['status']) {
                'paid' => 'Payment received on Stellar.',
                'underpaid' => 'We found your payment, but it is less than the amount due. Please contact Support.',
                'unavailable' => 'We could not reach the Stellar network. We will keep checking.',
                default => 'Waiting for your USDC payment on Stellar.',
            },
        ]));
    }

    /** Shared with the scheduled check: mark paid once, then deliver. */
    public static function settle(Order $order, StellarUsdcPayIn $payIn): array
    {
        $result = $payIn->find($order);

        if ($result['status'] === 'paid') {
            $paidNow = DB::transaction(function () use ($order, $result) {
                $locked = Order::query()->lockForUpdate()->find($order->id);
                if (! $locked || $locked->is_paid) {
                    return false;
                }
                $locked->update([
                    'is_paid' => true,
                    'payment_date' => now(),
                    'payment_status' => 'finished',
                    'payment_transaction_id' => $result['hash'],
                ]);

                return true;
            });

            if ($paidNow) {
                Log::info('Gift card order paid with USDC on Stellar', ['order_id' => $order->id, 'hash' => $result['hash']]);
                self::autoDeliverPaidBuyOrder($order->fresh());
            }
        } elseif ($result['status'] === 'underpaid' && $order->payment_status !== 'amount_mismatch') {
            $order->update(['payment_status' => 'amount_mismatch', 'payment_transaction_id' => $result['hash']]);
        }

        return $result;
    }
}
