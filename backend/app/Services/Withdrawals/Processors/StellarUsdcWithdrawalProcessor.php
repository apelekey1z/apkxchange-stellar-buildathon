<?php

namespace App\Services\Withdrawals\Processors;

use App\Models\WithdrawalRequest;
use App\Services\Stellar\StellarUsdcPayout;
use App\Services\Withdrawals\Contracts\PollableWithdrawalProcessor;
use App\Services\Withdrawals\DTO\WithdrawalProcessorResult;

/**
 * Pays a USDC withdrawal on Stellar (Buildathon, Nov 2026; testnet).
 *
 * Never pays twice: if an earlier attempt left a transaction hash whose
 * outcome is unknown, that transaction is looked up instead of sending a new
 * one. Each transaction is only valid for 2 minutes, so once that window has
 * passed and Stellar has no record of it, it can never land and a new send is
 * safe.
 */
class StellarUsdcWithdrawalProcessor implements PollableWithdrawalProcessor
{
    public const KEY = 'stellar_usdc';

    public function __construct(private StellarUsdcPayout $payout)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function process(WithdrawalRequest $withdrawal): WithdrawalProcessorResult
    {
        if (! $this->payout->enabled()) {
            return new WithdrawalProcessorResult('failed', null, 'Stellar payouts are switched off.');
        }

        [$address, $amount, $memo] = $this->details($withdrawal);

        // An earlier attempt may still land: check it before sending again.
        $previous = $this->previousHash($withdrawal);
        if ($previous) {
            $earlier = $this->payout->confirm($previous, $address, $amount, $memo);
            if ($earlier['status'] === 'sent') {
                return $this->paid($previous);
            }
            $expires = (int) data_get($withdrawal->metadata, 'processor_result.expires_at', 0);
            if ($earlier['status'] === 'uncertain' && time() <= $expires + 30) {
                return new WithdrawalProcessorResult('processing', $previous, null, ['transaction_hash' => $previous, 'expires_at' => $expires]);
            }
        }

        $recipient = $this->payout->checkRecipient($address);
        if (! $recipient['ok']) {
            // Not this attempt's fault and not fixable by retrying: refund the customer.
            return $recipient['reason'] === 'unavailable'
                ? new WithdrawalProcessorResult('failed', null, $recipient['message'])
                : new WithdrawalProcessorResult('rejected', null, $recipient['message']);
        }

        $sent = $this->payout->send($address, $amount, $memo);
        $meta = ['transaction_hash' => $sent['hash'] ?? null, 'expires_at' => time() + 120, 'network' => 'STELLAR'];

        return match ($sent['status']) {
            'sent' => $this->paid($sent['hash']),
            'uncertain' => new WithdrawalProcessorResult('processing', $sent['hash'] ?? null, null, $meta),
            default => new WithdrawalProcessorResult(
                str_contains($sent['message'], 'op_no_trust') || str_contains($sent['message'], 'op_no_destination') ? 'rejected' : 'failed',
                null,
                $sent['message'],
                $meta,
            ),
        };
    }

    public function poll(WithdrawalRequest $withdrawal): WithdrawalProcessorResult
    {
        $hash = $this->previousHash($withdrawal);
        if (! $hash) {
            return new WithdrawalProcessorResult('failed', null, 'No Stellar transaction to check.');
        }
        [$address, $amount, $memo] = $this->details($withdrawal);
        $result = $this->payout->confirm($hash, $address, $amount, $memo);

        return match ($result['status']) {
            'sent' => $this->paid($hash),
            'uncertain' => time() > (int) data_get($withdrawal->metadata, 'processor_result.expires_at', 0) + 30
                // Expired without landing: it never will. Safe to send again.
                ? new WithdrawalProcessorResult('failed', null, 'The Stellar transaction expired without being included.')
                : new WithdrawalProcessorResult('processing', $hash, null, ['transaction_hash' => $hash]),
            default => new WithdrawalProcessorResult('failed', null, $result['message']),
        };
    }

    private function paid(string $hash): WithdrawalProcessorResult
    {
        return new WithdrawalProcessorResult('paid', $hash, null, [
            'transaction_hash' => $hash,
            'network' => 'STELLAR',
            'explorer_url' => $this->payout->explorerUrl($hash),
        ]);
    }

    /** @return array{0: string, 1: string, 2: ?string} */
    private function details(WithdrawalRequest $withdrawal): array
    {
        $destination = (array) $withdrawal->destination_details;
        $memo = trim((string) ($destination['memo'] ?? ''));

        return [
            (string) ($destination['wallet_address'] ?? ''),
            // The customer receives the amount after the network fee.
            self::stellarAmount((string) $withdrawal->net_amount),
            $memo !== '' ? $memo : null,
        ];
    }

    /** "4.00000000" → "4"; at most 7 decimals, as Stellar allows. */
    public static function stellarAmount(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = rtrim(substr($fraction, 0, 7), '0');

        return $fraction === '' ? $whole : "{$whole}.{$fraction}";
    }

    private function previousHash(WithdrawalRequest $withdrawal): ?string
    {
        $hash = (string) ($withdrawal->processor_reference ?: data_get($withdrawal->metadata, 'processor_result.transaction_hash', ''));

        return preg_match('/^[0-9a-f]{64}$/', $hash) ? $hash : null;
    }
}
