<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\WalletException;
use App\Http\Controllers\Controller;
use App\Http\Resources\WithdrawalRequestResource;
use App\Services\Stellar\StellarUsdcPayout;
use App\Services\TwoFactorService;
use App\Services\WalletService;
use App\Support\CryptoNetworks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Cedis → USDC on Stellar (Buildathon, Nov 2026): the GHS wallet is the
 * second layer. Uses the existing conversion and USDC withdrawal; nothing
 * here moves money on its own.
 */
class StellarWalletController extends Controller
{
    /** Which Stellar features the app shows (Buildathon, Nov 2026). */
    public function settings(\App\Services\Stellar\StellarUsdcPayIn $payIn): JsonResponse
    {
        $payouts = CryptoNetworks::withdrawalsEnabled('STELLAR', 'USDC');

        return response()->json(['data' => [
            'pay_in' => $payIn->enabled(),
            'withdrawals' => $payouts,
            'cash_out' => $payouts && CryptoNetworks::assetEnabled('USDC'),
            'network_label' => config('stellar.network') === 'public' ? 'Stellar' : 'Stellar testnet',
            'usdc_issuer' => config('stellar.usdc.issuer'),
        ]]);
    }

    /** Live check while the customer types or pastes a Stellar address. */
    public function checkAddress(Request $request, StellarUsdcPayout $payout): JsonResponse
    {
        $data = $request->validate(['address' => ['required', 'string', 'max:64']]);

        return response()->json(['data' => $payout->checkRecipient(trim($data['address']))]);
    }

    /** Convert cedis to USDC, then send that USDC to a Stellar address. */
    public function cashOut(Request $request, WalletService $wallets, StellarUsdcPayout $payout): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'wallet_address' => ['required', 'string', 'max:64'],
            'memo' => ['nullable', 'string', 'max:28'],
            'wallet_pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'two_factor_code' => ['nullable', 'string', 'max:12'],
            'quote_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'idempotency_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ]);

        if (! CryptoNetworks::withdrawalsEnabled('STELLAR', 'USDC')) {
            throw ValidationException::withMessages(['wallet_address' => ['USDC on Stellar is not available right now.']]);
        }

        $user = $request->user();
        app(TwoFactorService::class)->requireForMoney($user, $data['two_factor_code'] ?? null, 'withdrawal');

        // Check the destination before any money moves.
        $address = trim($data['wallet_address']);
        $recipient = $payout->checkRecipient($address);
        if (! $recipient['ok']) {
            throw ValidationException::withMessages(['wallet_address' => [$recipient['message']]]);
        }

        try {
            $conversion = $wallets->convertGhsToUsdt($user, $data['amount'], [
                'coin' => 'USDC',
                'idempotency_key' => $data['idempotency_key'].':convert',
                'wallet_pin' => $data['wallet_pin'],
                'quote_id' => $data['quote_id'] ?? null,
                'metadata' => ['source' => 'stellar_cash_out'],
            ]);

            $withdrawal = $wallets->requestWithdrawal($user, 'USDC', 'usdc', (string) $conversion['to_amount'], [
                'network' => 'STELLAR',
                'wallet_address' => $address,
                'memo' => trim((string) ($data['memo'] ?? '')) ?: null,
            ], [
                'idempotency_key' => $data['idempotency_key'].':withdraw',
                'wallet_pin' => $data['wallet_pin'],
                'description' => 'Cash out to USDC on Stellar',
                'metadata' => ['source' => 'stellar_cash_out', 'conversion_uid' => $conversion['conversion_uid']],
            ]);
        } catch (WalletException $exception) {
            throw ValidationException::withMessages(['amount' => [$exception->getMessage()]]);
        }

        return response()->json([
            'data' => [
                'conversion_uid' => $conversion['conversion_uid'],
                'rate' => $conversion['rate'] ?? null,
                'ghs_amount' => (string) $data['amount'],
                'usdc_amount' => (string) $conversion['to_amount'],
                'withdrawal' => (new WithdrawalRequestResource($withdrawal->loadMissing('cryptoControl')))->resolve($request),
            ],
        ], 201);
    }
}
