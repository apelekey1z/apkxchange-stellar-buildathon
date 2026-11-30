<?php

namespace Tests\Feature;

use App\Services\Stellar\StellarTransaction;
use App\Services\Stellar\StellarUsdcPayout;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\IsolatedFinancialTestCase;

/** Stellar USDC payouts and the transaction signer (Buildathon, Nov 2026). */
class StellarUsdcPayoutTest extends IsolatedFinancialTestCase
{
    // A throwaway key: 32 bytes of 0x07. Never funded on any network.
    private const SEED = 'SADQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQOBYHA4DQP54X';

    private const SOURCE = 'GDVEU3DD4KOFECV66VIHWEZOYX4ZKR3WV27L464SIIPOU2IUI3JCZA57';

    private const DEST = 'GD6ROJBYLKQMOW3E7N4M2YBPUHMZD7PL65VRHRMO24BOVSBV5H3BQRSL';

    private const ISSUER = 'GBBD47IF6LWK7P7MDEVSCWR7DPUWV3NY3DTQEVFL4NAT4AQH3ZLLFLA5';

    private const TESTNET = 'Test SDF Network ; September 2015';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'stellar.payout.enabled' => true,
            'stellar.payout.secret' => self::SEED,
            'stellar.usdc.issuer' => self::ISSUER,
            'stellar.network' => 'testnet',
            'stellar.horizon_url' => 'https://horizon-testnet.stellar.org',
        ]);
    }

    public function test_signed_transactions_match_the_official_stellar_sdk(): void
    {
        $this->assertSame(self::SOURCE, StellarTransaction::publicKeyFromSeed(self::SEED));

        // Reference output from @stellar/stellar-sdk 13.3.0 for the same inputs.
        $usdc = StellarTransaction::payment(self::SEED, 123456789012345, self::DEST, ['code' => 'USDC', 'issuer' => self::ISSUER], '12.5', 'APK-50139-7Q2', 100, self::TESTNET, 1800000000);
        $this->assertSame('AAAAAgAAAADqSmxj4pxSCr71UHsTLsX5lUd2rr6+e5JCHuppFEbSLAAAAGQAAHBIhg3feQAAAAEAAAAAAAAAAAAAAABrSdIAAAAAAQAAAA1BUEstNTAxMzktN1EyAAAAAAAAAQAAAAAAAAABAAAAAP0XJDhaoMdbZPt4zWAvodmR/ev3axPFjtcC6sg16fYYAAAAAVVTREMAAAAAQj59BfLsr7/sGSshWj8b6WrtuNjnAlSr40E+AgfeVrIAAAAAB3NZQAAAAAAAAAABFEbSLAAAAEBgOCZFRLLm6lnBkM6rlfaoMtpYcUjGUKZKN3K9E4SyBCDWavDFXE8Vxs9TY4n8L4aqRRx4WP+k926AbAloZs0M', $usdc['xdr']);
        $this->assertSame('c2f5b95d595911823ace53765ddd260995f7ed048f74f2f53e9da1a4ca95c467', $usdc['hash']);

        $xlm = StellarTransaction::payment(self::SEED, 123456789012345, self::DEST, null, '1000000.1234567', 'x', 100, self::TESTNET, 1800000000);
        $this->assertSame('AAAAAgAAAADqSmxj4pxSCr71UHsTLsX5lUd2rr6+e5JCHuppFEbSLAAAAGQAAHBIhg3feQAAAAEAAAAAAAAAAAAAAABrSdIAAAAAAQAAAAF4AAAAAAAAAQAAAAAAAAABAAAAAP0XJDhaoMdbZPt4zWAvodmR/ev3axPFjtcC6sg16fYYAAAAAAAACRhOhXaHAAAAAAAAAAEURtIsAAAAQLPYYhK562hftzjpSZa3OsEUBivzqybsux5jkNegREbT0X2KCMUaFleAfkqrzXa0a+GSc6lZdRiTeLahlSGFpgU=', $xlm['xdr']);
    }

    public function test_bad_keys_amounts_and_memos_are_refused(): void
    {
        $this->assertFalse(StellarTransaction::isAccountId('GABC123'));
        // One character changed breaks the checksum.
        $this->assertFalse(StellarTransaction::isAccountId(substr(self::DEST, 0, -1).'A'));
        $this->assertTrue(StellarTransaction::isAccountId(self::DEST));
        $this->assertSame(125000000, StellarTransaction::stroops('12.5'));

        foreach (['0', '-1', '1.12345678', 'abc'] as $amount) {
            try {
                StellarTransaction::stroops($amount);
                $this->fail("{$amount} should be refused");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        StellarTransaction::payment(self::SEED, 1, self::DEST, null, '1', str_repeat('m', 29), 100, self::TESTNET, 1800000000);
    }

    public function test_recipient_checks(): void
    {
        Http::fake([
            '*/accounts/'.self::DEST => Http::response(['balances' => [
                ['asset_type' => 'native', 'balance' => '5'],
                ['asset_code' => 'USDC', 'asset_issuer' => self::ISSUER, 'balance' => '0', 'is_authorized' => true],
            ]]),
            '*/accounts/GD2RZAVAD4QXW3BOENPMIQY7MHYODLWTZZTDYSKX27QPHWEHU72JXX3M' => Http::response(['balances' => [
                ['asset_code' => 'USDC', 'asset_issuer' => 'GSOMEONEELSE', 'balance' => '9'],
            ]]),
            '*' => Http::response(['status' => 404], 404),
        ]);
        $payout = app(StellarUsdcPayout::class);

        $this->assertSame('ok', $payout->checkRecipient(self::DEST)['reason']);
        $this->assertSame('no_trustline', $payout->checkRecipient('GD2RZAVAD4QXW3BOENPMIQY7MHYODLWTZZTDYSKX27QPHWEHU72JXX3M')['reason']);
        $this->assertSame('no_account', $payout->checkRecipient('GCMAYXJQVDWQP6L3IHMT4TJLZDG7LFPZX7FVH2NHRKKSWD76WHYMKQIJ')['reason']);
        $this->assertSame('invalid', $payout->checkRecipient('not-an-address')['reason']);
        $this->assertSame('own_account', $payout->checkRecipient(self::SOURCE)['reason']);
    }

    public function test_send_reports_sent_only_after_horizon_shows_the_exact_payment(): void
    {
        $submitted = null;
        Http::fake(function (Request $request) use (&$submitted) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/accounts/'.self::SOURCE) {
                return Http::response(['sequence' => '100']);
            }
            if ($path === '/transactions' && $request->method() === 'POST') {
                $submitted = $request['tx'];

                return Http::response(['successful' => true]);
            }
            if (str_ends_with($path, '/operations')) {
                return Http::response(['_embedded' => ['records' => [[
                    'type' => 'payment', 'from' => self::SOURCE, 'to' => self::DEST,
                    'asset_code' => 'USDC', 'asset_issuer' => self::ISSUER, 'amount' => '25.5000000',
                ]]]]);
            }

            return Http::response(['successful' => true, 'memo_type' => 'text', 'memo' => 'APK-W-1']);
        });

        $result = app(StellarUsdcPayout::class)->send(self::DEST, '25.5', 'APK-W-1');

        $this->assertSame('sent', $result['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['hash']);
        $this->assertNotEmpty($submitted);
        // Sequence 100 + 1, signed by the payout account.
        $envelope = base64_decode($submitted);
        $this->assertSame(101, unpack('J', substr($envelope, 4 + 36 + 4, 8))[1]);
    }

    public function test_a_payment_that_does_not_match_is_not_reported_as_sent(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/accounts/'.self::SOURCE) {
                return Http::response(['sequence' => '7']);
            }
            if (str_ends_with($path, '/operations')) {
                return Http::response(['_embedded' => ['records' => [[
                    'type' => 'payment', 'from' => self::SOURCE, 'to' => self::DEST,
                    'asset_code' => 'USDC', 'asset_issuer' => self::ISSUER, 'amount' => '2.5000000',
                ]]]]);
            }

            return Http::response(['successful' => true, 'memo_type' => 'text', 'memo' => 'APK-W-2']);
        });

        $this->assertSame('failed', app(StellarUsdcPayout::class)->send(self::DEST, '25.5', 'APK-W-2')['status']);
    }

    public function test_switched_off_sends_nothing(): void
    {
        config(['stellar.payout.enabled' => false]);
        Http::fake();

        $this->assertSame('failed', app(StellarUsdcPayout::class)->send(self::DEST, '1', null)['status']);
        Http::assertNothingSent();
    }
}
