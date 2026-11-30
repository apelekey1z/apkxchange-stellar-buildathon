<?php

namespace App\Services\Stellar;

use Illuminate\Support\Facades\Http;

/**
 * Sends USDC on Stellar to a customer's address (Buildathon, Nov 2026).
 *
 * Testnet prototype: the payout account's secret is read from the server's
 * .env (STELLAR_PAYOUT_SECRET) and never leaves this class. The production
 * signing boundary, approvals and key rotation are SCF #46 work.
 *
 * A payout is only reported as sent after Horizon shows the exact payment
 * (destination, USDC issuer, amount, memo) in a successful transaction.
 */
class StellarUsdcPayout
{
    public function enabled(): bool
    {
        // Stellar testnet never runs on production (audit F-45, 28 Nov 2026).
        if (app()->environment('production') && strtolower((string) config('stellar.network')) !== 'public') {
            return false;
        }
        return (bool) config('stellar.payout.enabled') && filled(config('stellar.payout.secret'));
    }

    public function sourceAccount(): ?string
    {
        $secret = (string) config('stellar.payout.secret');

        return $secret !== '' ? StellarTransaction::publicKeyFromSeed($secret) : null;
    }

    /**
     * Can this address receive USDC right now?
     *
     * @return array{ok: bool, reason: string, message: string}
     */
    public function checkRecipient(string $address): array
    {
        if (! StellarTransaction::isAccountId($address)) {
            return $this->recipient(false, 'invalid', 'This is not a valid Stellar address. It starts with G and is 56 characters long.');
        }
        if ($address === $this->sourceAccount()) {
            return $this->recipient(false, 'own_account', 'This address belongs to ApkXchange.');
        }

        $response = $this->horizon()->get("/accounts/{$address}");
        if ($response->status() === 404) {
            return $this->recipient(false, 'no_account', 'This Stellar account is not active yet. It needs a little XLM before it can receive USDC.');
        }
        if (! $response->successful()) {
            return $this->recipient(false, 'unavailable', 'We could not reach the Stellar network. Please try again.');
        }

        foreach ((array) $response->json('balances', []) as $balance) {
            if (($balance['asset_code'] ?? null) === config('stellar.usdc.code', 'USDC')
                && ($balance['asset_issuer'] ?? null) === config('stellar.usdc.issuer')) {
                if (array_key_exists('is_authorized', $balance) && ! $balance['is_authorized']) {
                    return $this->recipient(false, 'not_authorized', 'This account is not allowed to receive USDC.');
                }

                return $this->recipient(true, 'ok', 'This address can receive USDC on Stellar.');
            }
        }

        return $this->recipient(false, 'no_trustline', 'This wallet has not added USDC yet. Add USDC in your Stellar wallet, then try again.');
    }

    /**
     * Send and confirm. Never throws for network outcomes.
     *
     * @return array{status: string, hash?: string, message: string}
     *   status: sent | failed | uncertain
     */
    public function send(string $destination, string $amount, ?string $memo): array
    {
        if (! $this->enabled()) {
            return ['status' => 'failed', 'message' => 'Stellar payouts are switched off.'];
        }

        $source = $this->sourceAccount();
        $account = $this->horizon()->get("/accounts/{$source}");
        if (! $account->successful()) {
            return ['status' => 'failed', 'message' => 'Could not load the payout account.'];
        }

        $built = StellarTransaction::payment(
            (string) config('stellar.payout.secret'),
            (int) $account->json('sequence') + 1,
            $destination,
            ['code' => config('stellar.usdc.code', 'USDC'), 'issuer' => config('stellar.usdc.issuer')],
            $amount,
            $memo,
            (int) config('stellar.payout.max_fee', 1000),
            $this->passphrase(),
            time() + 120,
        );

        try {
            $response = $this->horizon(60)->asForm()->post('/transactions', ['tx' => $built['xdr']]);
        } catch (\Throwable $exception) {
            report($exception);

            // A timeout does not mean it failed: look the transaction up.
            return $this->confirm($built['hash'], $destination, $amount, $memo) + ['hash' => $built['hash']];
        }

        if ($response->successful()) {
            return $this->confirm($built['hash'], $destination, $amount, $memo) + ['hash' => $built['hash']];
        }

        $codes = $response->json('extras.result_codes');

        return [
            'status' => in_array($response->status(), [504], true) ? 'uncertain' : 'failed',
            'hash' => $built['hash'],
            'message' => 'Stellar refused the payment'.($codes ? ': '.json_encode($codes) : '.'),
        ];
    }

    /**
     * Independent check that the transaction paid exactly this.
     *
     * @return array{status: string, message: string}
     */
    public function confirm(string $hash, string $destination, string $amount, ?string $memo): array
    {
        $tx = $this->horizon()->get("/transactions/{$hash}");
        if ($tx->status() === 404) {
            return ['status' => 'uncertain', 'message' => 'Not on the Stellar network yet.'];
        }
        if (! $tx->successful() || ! $tx->json('successful')) {
            return ['status' => 'failed', 'message' => 'The Stellar transaction did not succeed.'];
        }
        if ($memo !== null && ($tx->json('memo_type') !== 'text' || $tx->json('memo') !== $memo)) {
            return ['status' => 'failed', 'message' => 'The Stellar transaction memo does not match.'];
        }

        $ops = $this->horizon()->get("/transactions/{$hash}/operations");
        foreach ((array) $ops->json('_embedded.records', []) as $op) {
            if (($op['type'] ?? null) === 'payment'
                && ($op['from'] ?? null) === $this->sourceAccount()
                && ($op['to'] ?? null) === $destination
                && ($op['asset_code'] ?? null) === config('stellar.usdc.code', 'USDC')
                && ($op['asset_issuer'] ?? null) === config('stellar.usdc.issuer')
                && StellarTransaction::stroops((string) $op['amount']) === StellarTransaction::stroops($amount)) {
                return ['status' => 'sent', 'message' => 'USDC sent on Stellar.'];
            }
        }

        return ['status' => 'failed', 'message' => 'The Stellar transaction does not contain this payment.'];
    }

    public function explorerUrl(?string $hash): ?string
    {
        return $hash ? rtrim((string) config('stellar.explorer_tx_url'), '/').'/'.$hash : null;
    }

    private function passphrase(): string
    {
        return config('stellar.network') === 'public'
            ? 'Public Global Stellar Network ; September 2015'
            : 'Test SDF Network ; September 2015';
    }

    private function horizon(int $timeout = 15)
    {
        return Http::baseUrl(rtrim((string) config('stellar.horizon_url'), '/'))->timeout($timeout)->acceptJson();
    }

    private function recipient(bool $ok, string $reason, string $message): array
    {
        return compact('ok', 'reason', 'message');
    }
}
