<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletCurrency;
use App\Models\WithdrawalRequest;
use App\Services\WalletService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\IsolatedFinancialTestCase;

/** USDC withdrawals and cedi cash-outs on Stellar (Buildathon, Nov 2026). */
class StellarWithdrawalFlowTest extends IsolatedFinancialTestCase
{
    private const SEED = 'SADQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQP54X';

    private const SOURCE = 'GDVEU3DD4KOFECV66VIHWEZOYX4ZKR3WV27L464SIIPOU2IUI3JCZA57';

    private const DEST = 'GD6ROJBYLKQMOW3E7N4M2YBPUHMZD7PL65VRHRMO24BOVSBV5H3BQRSL';

    private const NO_USDC = 'GD2RZAVAD4QXW3BOENPMIQY7MHYODLWTZZTDYSKX27QPHWEHU72JXX3M';

    private const ISSUER = 'GBBD47IF6LWK7P7MDEVSCWR7DPUWV3NY3DTQEVFL4NAT4AQH3ZLLFLA5';

    private User $user;

    private int $submits = 0;

    private bool $submitTimesOut = false;

    private bool $onLedger = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        config([
            'crypto_networks.assets.USDC.enabled' => true,
            'crypto_networks.assets.USDC.networks.STELLAR.withdrawals_enabled' => true,
            'stellar.payout.enabled' => true,
            'stellar.payout.secret' => self::SEED,
            'stellar.usdc.issuer' => self::ISSUER,
            'stellar.network' => 'testnet',
            'stellar.horizon_url' => 'https://horizon-testnet.stellar.org',
            'services.wallet.usdt_ghs_rate' => '10.00000000',
        ]);
        foreach ([
            ['code' => 'USDC', 'name' => 'USD Coin', 'type' => 'crypto', 'precision' => 6],
            ['code' => 'GHS', 'name' => 'Ghana Cedi', 'type' => 'fiat', 'precision' => 2],
        ] as $currency) {
            WalletCurrency::updateOrCreate(['code' => $currency['code']], [...$currency, 'is_active' => true]);
        }
        // The swap follows Admin → Currencies → USD (22 Nov 2026).
        \App\Models\Currency::query()->updateOrCreate(['name' => 'USD'], ['symbol' => '$', 'rate' => 10, 'description' => 'USD test rate']);
        $this->user = User::factory()->create(['country_name' => 'Ghana', 'kyc_verified' => true]);
        $wallets = app(WalletService::class);
        $wallets->setWithdrawalPin($this->user, '2468');
        $wallets->creditAvailable($this->user, 'USDC', '50', ['idempotency_key' => 'stellar-usdc-funding']);
        $wallets->creditAvailable($this->user, 'GHS', '200', ['idempotency_key' => 'stellar-ghs-funding']);
        Sanctum::actingAs($this->user);
        $this->fakeHorizon();
    }

    public function test_a_usdc_withdrawal_on_stellar_is_paid_with_its_transaction_hash(): void
    {
        $uid = $this->postJson(route('api.wallet.withdrawals.store'), [
            'currency_code' => 'USDC', 'method' => 'usdc', 'amount' => '20', 'wallet_pin' => '2468',
            'destination' => ['network' => 'xlm', 'wallet_address' => self::DEST, 'memo' => 'BINANCE-12345'],
            'idempotency_key' => 'stellar-wd-1',
        ])->assertCreated()->json('data.withdrawal_uid');

        $withdrawal = WithdrawalRequest::where('withdrawal_uid', $uid)->firstOrFail();
        $this->assertSame('stellar_usdc', $withdrawal->processor);
        $this->assertSame('STELLAR', $withdrawal->destination_details['network']);
        $this->assertSame('BINANCE-12345', $withdrawal->destination_details['memo']);

        $paid = app(WalletService::class)->processWithdrawal($withdrawal, $this->admin());

        $this->assertSame('paid', $paid->status);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $paid->processor_reference);
        $this->assertSame(1, $this->submits);
        $this->assertSame('30.00000000', (string) $this->balance('USDC'));
    }

    public function test_a_wallet_that_cannot_receive_usdc_is_refunded_without_sending(): void
    {
        $withdrawal = app(WalletService::class)->requestWithdrawal($this->user, 'USDC', 'usdc', '20', [
            'network' => 'STELLAR', 'wallet_address' => self::NO_USDC,
        ], ['idempotency_key' => 'stellar-wd-2', 'wallet_pin' => '2468']);

        $result = app(WalletService::class)->processWithdrawal($withdrawal, $this->admin());

        $this->assertSame('rejected', $result->status);
        $this->assertSame(0, $this->submits);
        $this->assertSame('50.00000000', (string) $this->balance('USDC'), 'refunded');
    }

    public function test_an_unclear_send_is_looked_up_and_never_sent_twice(): void
    {
        $withdrawal = app(WalletService::class)->requestWithdrawal($this->user, 'USDC', 'usdc', '20', [
            'network' => 'STELLAR', 'wallet_address' => self::DEST,
        ], ['idempotency_key' => 'stellar-wd-3', 'wallet_pin' => '2468']);

        // The submit times out and the network has no record yet.
        $this->submitTimesOut = true;
        $this->onLedger = false;
        $processing = app(WalletService::class)->processWithdrawal($withdrawal, $this->admin());
        $this->assertSame('processing', $processing->status);
        $hash = $processing->processor_reference;
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);

        // It did land: the check finds it and pays the withdrawal without a second send.
        $this->onLedger = true;
        $this->artisan('wallet:process-withdrawals', ['--poll-processing' => true, '--force' => true])->assertSuccessful();

        $this->assertSame('paid', $processing->fresh()->status);
        $this->assertSame($hash, $processing->fresh()->processor_reference);
        $this->assertSame(1, $this->submits);
    }

    public function test_cedis_cash_out_to_usdc_on_stellar(): void
    {
        $response = $this->postJson(route('api.wallet.stellar.cash-out'), [
            'amount' => '100', 'wallet_address' => self::DEST, 'wallet_pin' => '2468', 'idempotency_key' => 'cash-out-1',
        ])->assertCreated()
            ->assertJsonPath('data.usdc_amount', '10.00000000');

        $this->assertSame('100.00000000', (string) $this->balance('GHS'));
        $withdrawal = WithdrawalRequest::where('withdrawal_uid', $response->json('data.withdrawal.withdrawal_uid'))->firstOrFail();
        $this->assertSame('stellar_usdc', $withdrawal->processor);
        $this->assertSame('10.00000000', (string) $withdrawal->amount);
    }

    public function test_cash_out_checks_the_address_before_converting(): void
    {
        $this->postJson(route('api.wallet.stellar.cash-out'), [
            'amount' => '100', 'wallet_address' => self::NO_USDC, 'wallet_pin' => '2468', 'idempotency_key' => 'cash-out-2',
        ])->assertJsonValidationErrors('wallet_address');

        $this->getJson(route('api.wallet.stellar.check-address', ['address' => 'nope']))->assertOk()
            ->assertJsonPath('data.reason', 'invalid');
        $this->assertSame('200.00000000', (string) $this->balance('GHS'), 'nothing converted');
    }

    public function test_settings_tell_the_app_what_is_on(): void
    {
        config(['stellar.payin.enabled' => true, 'stellar.payin.account' => self::DEST]);
        $this->getJson(route('api.stellar.settings'))->assertOk()
            ->assertJsonPath('data.pay_in', true)
            ->assertJsonPath('data.withdrawals', true)
            ->assertJsonPath('data.cash_out', true)
            ->assertJsonPath('data.network_label', 'Stellar testnet');

        config(['stellar.payin.enabled' => false, 'crypto_networks.assets.USDC.networks.STELLAR.withdrawals_enabled' => false]);
        $this->getJson(route('api.stellar.settings'))->assertOk()
            ->assertJsonPath('data.pay_in', false)
            ->assertJsonPath('data.withdrawals', false)
            ->assertJsonPath('data.cash_out', false);
    }

    private function balance(string $currency): string
    {
        return (string) $this->user->wallet->accounts()->where('currency_code', $currency)->value('available_balance');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => 1, 'admin_active' => true]);
    }

    private function fakeHorizon(): void
    {
        $sent = ['memo' => null, 'amount' => null];
        Http::fake(function (Request $request) use (&$sent) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/accounts/'.self::SOURCE) {
                return Http::response(['sequence' => '100']);
            }
            if ($path === '/accounts/'.self::DEST) {
                return Http::response(['balances' => [['asset_code' => 'USDC', 'asset_issuer' => self::ISSUER, 'balance' => '0']]]);
            }
            if ($path === '/accounts/'.self::NO_USDC) {
                return Http::response(['balances' => [['asset_type' => 'native', 'balance' => '5']]]);
            }
            if ($path === '/transactions' && $request->method() === 'POST') {
                $this->submits++;
                if ($this->submitTimesOut) {
                    throw new ConnectionException('timed out');
                }

                return Http::response(['successful' => true]);
            }
            if (! $this->onLedger) {
                return Http::response([], 404);
            }
            if (str_ends_with($path, '/operations')) {
                return Http::response(['_embedded' => ['records' => [[
                    'type' => 'payment', 'from' => self::SOURCE, 'to' => self::DEST,
                    'asset_code' => 'USDC', 'asset_issuer' => self::ISSUER, 'amount' => '20.0000000',
                ]]]]);
            }

            return Http::response(['successful' => true, 'memo_type' => 'text', 'memo' => 'BINANCE-12345']);
        });
    }
}
