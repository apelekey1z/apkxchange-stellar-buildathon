<?php

namespace App\Services\Stellar;

use App\Models\Order;
use App\Services\BuyOrderPricingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Paying for a gift card with USDC on Stellar (Buildathon, Nov 2026).
 *
 * Each order gets its own text memo. The customer pays the quoted USDC to
 * ApkXchange's receiving account with that memo (by copying the details or
 * opening the SEP-7 link in a Stellar wallet), and the payment is found on
 * Horizon by memo + USDC issuer + amount. The transaction hash is kept on
 * the order so one payment can never pay two orders.
 */
class StellarUsdcPayIn
{
    public const PAYMENT_TYPE = 'USDC-STELLAR';

    /**
     * orders.payment_account is varchar(30) and a Stellar address is 56
     * characters, so the order keeps this marker and the address always comes
     * from config (found on the test server, 24 Nov 2026).
     */
    public const ACCOUNT_MARKER = 'stellar:receiving';

    public function account(): string
    {
        return (string) config('stellar.payin.account');
    }

    public function enabled(): bool
    {
        // Stellar testnet never runs on production (audit F-45, 28 Nov 2026).
        if (app()->environment('production') && strtolower((string) config('stellar.network')) !== 'public') {
            return false;
        }
        return (bool) config('stellar.payin.enabled') && filled(config('stellar.payin.account'));
    }

    /** Amount, memo and destination for an order, kept on the order. */
    public function start(Order $order): Order
    {
        if ($order->payment_type === self::PAYMENT_TYPE && filled($order->payment_reference)) {
            return $order;
        }

        // Cards priced in other currencies are converted to USD first (audit F-04).
        $amount = app(BuyOrderPricingService::class)->cryptoPayableAmountForOrder($order);
        if ($amount === null || $amount <= 0) {
            throw new \RuntimeException('USDC payment isn\'t available for this card.');
        }
        $memo = strtoupper(config('stellar.payin.memo_prefix', 'APK').'-'.$order->id.'-'.Str::random(4));

        $order->update([
            'payment_type' => self::PAYMENT_TYPE,
            'payment_account' => self::ACCOUNT_MARKER,
            'payment_reference' => substr($memo, 0, 28),
            'payment_amount' => $amount,
            'payment_status' => 'waiting_for_payment',
        ]);

        return $order->fresh();
    }

    /** What the app shows: where to pay, how much, the memo and a wallet link. */
    public function instructions(Order $order): array
    {
        $amount = number_format((float) $order->payment_amount, 2, '.', '');
        $issuer = config('stellar.usdc.issuer');
        $query = http_build_query([
            'destination' => $this->account(),
            'amount' => $amount,
            'asset_code' => config('stellar.usdc.code', 'USDC'),
            'asset_issuer' => $issuer,
            'memo' => $order->payment_reference,
            'memo_type' => 'MEMO_TEXT',
            'msg' => 'ApkXchange order #'.$order->id,
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'provider' => 'stellar_usdc',
            'network' => 'Stellar',
            'network_name' => config('stellar.network') === 'public' ? 'Stellar' : 'Stellar testnet',
            'token' => 'USDC',
            'payment_address' => $this->account(),
            'memo' => $order->payment_reference,
            'memo_type' => 'text',
            'amount' => $amount,
            'amount_label' => "{$amount} USDC",
            'asset_issuer' => $issuer,
            'wallet_link' => 'web+stellar:pay?'.$query,
            'quote_valid_until' => $order->updated_at?->copy()->addMinutes((int) config('stellar.payin.quote_minutes', 30))->toISOString(),
            'message' => 'Send exactly '.$amount.' USDC on Stellar to this address with the memo. Without the memo we cannot match your payment.',
        ];
    }

    /**
     * Look for the order's payment on Horizon.
     *
     * @return array{status: string, hash?: string, amount?: string, paid_at?: string}
     *   status: paid | underpaid | not_found | unavailable
     */
    public function find(Order $order): array
    {
        $account = $this->account();
        $memo = (string) $order->payment_reference;
        if ($account === '' || $memo === '') {
            return ['status' => 'not_found'];
        }

        try {
            $response = Http::timeout(15)->acceptJson()->get(
                rtrim((string) config('stellar.horizon_url'), '/')."/accounts/{$account}/payments",
                ['order' => 'desc', 'limit' => (int) config('stellar.payin.lookback', 200), 'join' => 'transactions']
            );
        } catch (\Throwable $exception) {
            report($exception);

            return ['status' => 'unavailable'];
        }
        if (! $response->successful()) {
            return ['status' => 'unavailable'];
        }

        $issuer = (string) config('stellar.usdc.issuer');
        $due = (float) $order->payment_amount;
        $underpaid = null;

        foreach ((array) $response->json('_embedded.records', []) as $record) {
            $type = $record['type'] ?? '';
            if (! in_array($type, ['payment', 'path_payment_strict_receive', 'path_payment_strict_send'], true)) {
                continue;
            }
            $transaction = $record['transaction'] ?? [];
            if (($record['to'] ?? null) !== $account
                || ($record['asset_type'] ?? '') === 'native'
                || ($record['asset_code'] ?? null) !== config('stellar.usdc.code', 'USDC')
                || ($record['asset_issuer'] ?? null) !== $issuer
                || ! ($record['transaction_successful'] ?? false)
                || ($transaction['memo_type'] ?? null) !== 'text'
                || ($transaction['memo'] ?? null) !== $memo) {
                continue;
            }

            $hash = (string) ($record['transaction_hash'] ?? '');
            if ($hash === '' || Order::query()->where('payment_transaction_id', $hash)->whereKeyNot($order->id)->exists()) {
                continue;
            }

            $result = ['hash' => $hash, 'amount' => (string) ($record['amount'] ?? '0'), 'paid_at' => (string) ($record['created_at'] ?? '')];
            // Stellar amounts have 7 decimals; the quote has 2.
            if ((float) $result['amount'] + 0.0000001 >= $due) {
                return ['status' => 'paid'] + $result;
            }
            $underpaid ??= ['status' => 'underpaid'] + $result;
        }

        return $underpaid ?? ['status' => 'not_found'];
    }

    public function explorerUrl(?string $hash): ?string
    {
        return $hash ? rtrim((string) config('stellar.explorer_tx_url'), '/').'/'.$hash : null;
    }
}
