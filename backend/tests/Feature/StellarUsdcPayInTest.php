<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Services\Stellar\StellarUsdcPayIn;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\IsolatedFinancialTestCase;

/** Pay for a gift card with USDC on Stellar (Buildathon, Nov 2026). */
class StellarUsdcPayInTest extends IsolatedFinancialTestCase
{
    use DatabaseTransactions;

    private const ACCOUNT = 'GDTYI5MNUUUK7SPSFXGZ3OZRDY5VMKUYAIOS2EHTSCSOK37DYTWIRYWC';

    private const ISSUER = 'GBBD47IF6LWK7P7MDEVSCWR7DPUWV3NY3DTQEVFL4NAT4AQH3ZLLFLA5';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'stellar.payin.enabled' => true,
            'stellar.payin.account' => self::ACCOUNT,
            'stellar.usdc.issuer' => self::ISSUER,
            'stellar.horizon_url' => 'https://horizon-testnet.stellar.org',
        ]);
        Http::fake(['horizon-testnet.stellar.org/*' => fn () => Http::response(['_embedded' => ['records' => $this->records]])]);
    }

    public function test_start_quotes_usdc_with_a_memo_and_wallet_link(): void
    {
        [$order, $customer] = $this->order();
        Sanctum::actingAs($customer);

        $start = $this->postJson(route('api.stellar.payment.start', $order))->assertOk()
            ->assertJsonPath('token', 'USDC')
            ->assertJsonPath('payment_address', self::ACCOUNT)
            ->assertJsonPath('amount', '10.50');
        $memo = $start->json('memo');
        $this->assertMatchesRegularExpression('/^APK-'.$order->id.'-[A-Z0-9]{4}$/', $memo);
        $this->assertStringStartsWith('web+stellar:pay?destination='.self::ACCOUNT, $start->json('wallet_link'));
        $this->assertStringContainsString('memo='.$memo, $start->json('wallet_link'));
        $this->assertSame(StellarUsdcPayIn::PAYMENT_TYPE, $order->fresh()->payment_type);
        // orders.payment_account is varchar(30) in MySQL: the 56-character address never goes there.
        $this->assertLessThanOrEqual(30, strlen((string) $order->fresh()->payment_account));

        // Starting again keeps the same memo.
        $this->postJson(route('api.stellar.payment.start', $order))->assertJsonPath('memo', $memo);
    }

    public function test_the_right_memo_pays_and_delivers_a_wrong_memo_does_not(): void
    {
        [$order, $customer] = $this->order(stock: 1);
        Sanctum::actingAs($customer);
        $memo = $this->postJson(route('api.stellar.payment.start', $order))->json('memo');

        $this->horizon([$this->payment('APK-99999-XXXX', '10.5000000', 'aaa1')]);
        $this->getJson(route('api.stellar.payment.status', $order))->assertOk()
            ->assertJsonPath('stellar_status', 'not_found')
            ->assertJsonPath('is_paid', false);

        $this->horizon([
            $this->payment('APK-99999-XXXX', '10.5000000', 'aaa1'),
            $this->payment($memo, '10.5000000', 'bbb2'),
        ]);
        $this->getJson(route('api.stellar.payment.status', $order))->assertOk()
            ->assertJsonPath('stellar_status', 'paid')
            ->assertJsonPath('is_paid', true)
            ->assertJsonPath('explorer_url', 'https://stellar.expert/explorer/testnet/tx/bbb2');

        $order->refresh();
        $this->assertSame('bbb2', $order->payment_transaction_id);
        $this->assertSame(2, (int) $order->status, 'codes delivered');
        $this->assertSame(0, Stock::where('product_id', $order->product_id)->where('status', 'available')->count());
    }

    public function test_underpaid_wrong_asset_and_reused_payments_do_not_count(): void
    {
        [$order, $customer] = $this->order();
        [$other] = $this->order();
        Sanctum::actingAs($customer);
        $memo = $this->postJson(route('api.stellar.payment.start', $order))->json('memo');
        $other->forceFill(['payment_transaction_id' => 'used1'])->save();

        $fakeIssuer = $this->payment($memo, '10.5000000', 'fake1');
        $fakeIssuer['asset_issuer'] = 'GFAKEISSUER';
        $this->horizon([
            $fakeIssuer,
            $this->payment($memo, '10.5000000', 'used1'),
            $this->payment($memo, '3.0000000', 'small1'),
        ]);

        $this->getJson(route('api.stellar.payment.status', $order))->assertOk()
            ->assertJsonPath('stellar_status', 'underpaid')
            ->assertJsonPath('is_paid', false);
        $this->assertSame('amount_mismatch', $order->fresh()->payment_status);
    }

    public function test_scheduled_check_pays_waiting_orders(): void
    {
        [$order, $customer] = $this->order();
        Sanctum::actingAs($customer);
        $memo = $this->postJson(route('api.stellar.payment.start', $order))->json('memo');
        $this->horizon([$this->payment($memo, '10.5000000', 'ccc3')]);

        Artisan::call('stellar:match-payments');

        $this->assertTrue((bool) $order->fresh()->is_paid);
        $this->assertSame('ccc3', $order->fresh()->payment_transaction_id);
    }

    public function test_switched_off_and_other_customers_are_refused(): void
    {
        [$order, $customer] = $this->order();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson(route('api.stellar.payment.start', $order))->assertForbidden();

        config(['stellar.payin.enabled' => false]);
        Sanctum::actingAs($customer);
        $this->postJson(route('api.stellar.payment.start', $order))->assertStatus(503);
        $this->assertNull($order->fresh()->payment_type);
    }

    private array $records = [];

    private function horizon(array $records): void
    {
        $this->records = $records;
    }

    private function payment(string $memo, string $amount, string $hash): array
    {
        return [
            'type' => 'payment', 'to' => self::ACCOUNT, 'from' => 'GCUSTOMER', 'amount' => $amount,
            'asset_type' => 'credit_alphanum4', 'asset_code' => 'USDC', 'asset_issuer' => self::ISSUER,
            'transaction_successful' => true, 'transaction_hash' => $hash, 'created_at' => now()->toIso8601String(),
            'transaction' => ['memo_type' => 'text', 'memo' => $memo],
        ];
    }

    private function order(int $stock = 0): array
    {
        $product = Product::unguarded(fn () => Product::create([
            'name' => 'Stellar card '.uniqid(), 'description' => 'test', 'quantity' => $stock, 'price' => 10,
            'type' => 'buy', 'delivery_type' => 'stock_code', 'can_custom' => false, 'currency_name' => 'USD',
            'category_name' => 'Card', 'mobile_catalog_enabled' => true, 'web_catalog_enabled' => true,
        ]));
        for ($i = 0; $i < $stock; $i++) {
            Stock::unguarded(fn () => Stock::create(['product_id' => $product->id, 'code' => 'CODE-'.uniqid(), 'status' => 'available']));
        }
        $customer = User::factory()->create(['country_name' => 'Ghana']);
        $order = Order::unguarded(fn () => Order::create([
            'name' => '1x card', 'price' => 10, 'rate' => 12.1, 'fees' => 5, 'quantity' => 1, 'status' => 0,
            'type' => 'buy', 'user_id' => $customer->id, 'product_id' => $product->id, 'currency_name' => 'USD', 'is_paid' => false,
        ]));

        return [$order, $customer];
    }
}
