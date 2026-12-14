<?php

namespace Tests\Feature;

use App\Livewire\CashRegister;
use App\Livewire\Deposits\Deposits;
use App\Livewire\MoneyMovements;
use App\Livewire\Pos;
use App\Livewire\Sales\SaleEdit;
use App\Livewire\Sales\Sales;
use App\Livewire\Stocks\AddToStock;
use App\Livewire\Stocks\StockEdit;
use App\Livewire\Stocks\StockShow;
use App\Models\CashRegisterSession;
use App\Models\Deposit;
use App\Models\MoneyMovement;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FinancialReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private CashRegisterSession $register;
    private Product $product;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashier = User::create(['name' => 'Cashier', 'username' => 'cashier', 'password' => bcrypt('test'), 'user_type' => 'admin']);
        foreach ([
            'pos:read', 'sales:read', 'sales:create', 'sales:update', 'sales:delete',
            'stock:read', 'stock:create', 'stock:update', 'deposits:read', 'deposits:create',
            'deposits:update', 'cash-register:read', 'cash-register:update', 'money-movements:read', 'money-movements:delete',
        ] as $permission) {
            $this->cashier->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->actingAs($this->cashier);
        $this->shop = Shop::create([
            'name' => 'Test Shop', 'address' => '1 Shop Street', 'city' => 'Paris', 'country' => 'France',
            'gst_percent' => 0, 'currency' => ['code' => 'EUR', 'symbol' => '€'],
            'settings' => ['language' => 'en', 'deduct_vat_from_profit' => true],
        ]);
        $this->register = CashRegisterSession::create([
            'user_id' => $this->cashier->id, 'opening_balance' => 100, 'status' => 'open', 'opened_at' => now(),
        ]);
        $this->product = Product::create([
            'name' => 'Test product', 'sku' => 'TEST-100', 'price' => 100, 'purchase_price' => 60, 'quantity' => 20, 'is_vatable' => false,
        ]);
    }

    private function cart()
    {
        return Livewire::test(Pos::class)->set('identifier', $this->product->sku)->call('add');
    }

    private function advance(string $amount, string $total = '100.00')
    {
        return Livewire::test(Deposits::class)
            ->set('customer_name', 'Advance Customer')
            ->set('item_description', 'Repair')
            ->set('total_amount', $total)
            ->set('deposit_amount', $amount);
    }

    public function test_checkout_rejects_negative_fractional_and_unbalanced_splits(): void
    {
        $cart = $this->cart()->call('toggleSplitPayment');
        foreach ([['125.00', '-25.00'], ['40.00', '59.99'], ['50.001', '49.999']] as [$cash, $card]) {
            $cart->set('split_payments.cash.amount', $cash)->set('split_payments.card.amount', $card)
                ->call('sale')->assertHasErrors('split_payments');
        }

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertEquals(20, $this->product->fresh()->quantity);
    }

    public function test_retrying_the_same_checkout_request_keeps_one_sale(): void
    {
        $cart = $this->cart();
        $retry = clone $cart;
        $cart->call('sale')->assertHasNoErrors();
        $retry->call('sale')->assertHasNoErrors();

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertEquals(19, $this->product->fresh()->quantity);
    }

    public function test_checkout_rejects_discounts_above_the_line_total(): void
    {
        $cart = $this->cart();
        $key = array_key_first($cart->get('sale_items'));
        $cart->set("sale_items.$key.discount", '120.00')->call('sale')->assertHasErrors("sale_items.$key.discount");

        $this->assertDatabaseCount('sales', 0);
        $this->assertEquals(100, $this->register->calculateExpectedCash());
    }

    public function test_checkout_rolls_back_when_an_item_cannot_be_saved(): void
    {
        DB::unprepared("CREATE TEMP TRIGGER reject_test_sale_item BEFORE INSERT ON sale_items BEGIN SELECT RAISE(ABORT, 'test item write failed'); END");
        try {
            $this->cart()->call('sale');
            $this->fail('Expected the simulated item write failure.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test item write failed', $exception->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS reject_test_sale_item');
        }

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertEquals(20, $this->product->fresh()->quantity);
    }

    public function test_checkout_groups_quantities_before_decrementing_inventory(): void
    {
        $cart = $this->cart();
        $line = array_values($cart->get('sale_items'))[0];
        $line['quantity'] = 15;
        $cart->set('sale_items', ['first' => $line, 'second' => $line])->call('sale');

        $this->assertDatabaseCount('sales', 0);
        $this->assertEquals(20, $this->product->fresh()->quantity);
    }

    public function test_mixed_register_counts_legacy_and_current_sales_per_record(): void
    {
        Sale::create([
            'total_price' => 45, 'gst' => 0, 'discount' => 0, 'created_by' => $this->cashier->id,
            'payment_method' => 'cash', 'cash_register_session_id' => $this->register->id,
        ]);
        $this->cart()->set('payment_method', 'card')->call('sale')->assertHasNoErrors();
        $this->register->moneyMovements()->create([
            'type' => 'in', 'payment_method' => 'card', 'amount' => 20, 'reason' => 'Card inflow', 'user_id' => $this->cashier->id,
        ]);

        $this->assertEquals(145, $this->register->calculateExpectedCash());
        $this->assertEquals(145, $this->register->calculatePaymentBreakdown()['total_sales']);
        $overview = Livewire::test(CashRegister::class)->html();
        $details = $this->get(route('cashRegister.details', $this->register->id))->assertOk()->getContent();
        foreach ([$overview, $details] as $html) {
            $this->assertMatchesRegularExpression('/Card Terminal Total[\s\S]{0,700}€120\.00/', $html);
        }
    }

    public function test_split_sale_edits_keep_payment_rows_and_sales_filter_shows_actual_amount(): void
    {
        $this->cart()->call('toggleSplitPayment')->set('split_payments.cash.amount', '40.25')
            ->set('split_payments.card.amount', '59.75')->set('split_payments.card.reference', 'TERMINAL')
            ->call('sale')->assertHasNoErrors();
        $sale = Sale::sole();
        $originalPaymentIds = $sale->payments()->pluck('id')->all();

        Livewire::test(SaleEdit::class, ['sale_id' => $sale->id])->set('customer_name', 'Updated')
            ->set('is_split_payment', false)->call('updateSale')->assertHasNoErrors();

        $this->assertSame($originalPaymentIds, $sale->payments()->pluck('id')->all());
        $this->assertEquals(40.25, $sale->payments()->where('payment_method', 'cash')->sum('amount'));
        Livewire::test(Sales::class)->set('payment_method_filter', 'card')
            ->assertSee('Received via Card')->assertSee('€59.75')->assertSee('cash: €40.25');
    }

    public function test_two_sale_edit_forms_do_not_apply_the_same_stock_delta_twice(): void
    {
        $this->cart()->call('sale')->assertHasNoErrors();
        $sale = Sale::sole();
        $first = Livewire::test(SaleEdit::class, ['sale_id' => $sale->id]);
        $second = Livewire::test(SaleEdit::class, ['sale_id' => $sale->id]);
        $key = array_key_first($first->get('sale_items'));

        $first->set("sale_items.$key.quantity", 2)->call('updateSale')->assertHasNoErrors();
        $second->set("sale_items.$key.quantity", 2)->call('updateSale')->assertHasErrors('sale_items');

        $this->assertEquals(18, $this->product->fresh()->quantity);
        $this->assertEquals(2, $sale->saleItems()->sole()->quantity);
    }

    public function test_historical_tax_and_catalog_cost_survive_an_edit(): void
    {
        $this->shop->update(['gst_percent' => 20]);
        $this->product->update(['is_vatable' => true]);
        $this->cart()->call('sale')->assertHasNoErrors();
        $sale = Sale::sole();
        $originalItem = $sale->saleItems()->sole();
        $this->shop->update(['gst_percent' => 10]);
        $this->product->update(['purchase_price' => 85]);

        $this->assertEquals(20, $sale->getCalculatedProfit());
        Livewire::test(SaleEdit::class, ['sale_id' => $sale->id])->set('customer_name', 'Updated')
            ->call('updateSale')->assertHasNoErrors();

        $this->assertSame('20.00', $sale->fresh()->gst);
        $this->assertSame('20.00', $sale->fresh()->profit);
        $this->assertSame('60.00', $originalItem->fresh()->purchase_price);
    }

    public function test_closed_shift_balances_survive_attempted_sale_changes(): void
    {
        $this->cart()->call('sale')->assertHasNoErrors();
        $sale = Sale::sole();
        Livewire::test(CashRegister::class)->set('closing_balance', 200)->call('endSession')->assertHasNoErrors();

        Livewire::test(Sales::class)->call('deleteSale', $sale->id)->assertSee('This sale is locked');
        Livewire::test(SaleEdit::class, ['sale_id' => $sale->id])->call('updateSale')->assertHasErrors('sale_items');
        $this->assertDatabaseHas('sales', ['id' => $sale->id]);
        $this->assertEquals(200, $this->register->fresh()->calculateExpectedCash());
    }

    public function test_advance_is_applied_once_without_double_counting_the_cash_receipt(): void
    {
        $this->advance('30.00')->set('payment_method', 'cash')->call('saveDeposit')->assertHasNoErrors();
        $deposit = Deposit::sole();
        $this->assertEquals(130, $this->register->calculateExpectedCash());

        $cart = $this->cart()->call('setCustomer', $deposit->customer_id)->set('advanceReference', $deposit->reference_no)
            ->call('applyAdvance')->assertSet('advanceAmount', 3000)->set('payment_method', 'card');
        $otherCart = $this->cart()->call('setCustomer', $deposit->customer_id)->set('advanceReference', $deposit->reference_no)
            ->call('applyAdvance')->assertSet('advanceAmount', 3000);

        $cart->call('sale')->assertHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame($sale->id, $deposit->fresh()->applied_sale_id);
        $this->assertSame('0.00', $deposit->fresh()->remaining_balance);
        $this->assertDatabaseHas('sale_payments', ['sale_id' => $sale->id, 'payment_method' => 'advance', 'amount' => 30]);
        $this->assertDatabaseHas('sale_payments', ['sale_id' => $sale->id, 'payment_method' => 'card', 'amount' => 70]);
        $this->assertEquals(130, $this->register->calculateExpectedCash());
        $this->assertDatabaseCount('money_movements', 1);
        $otherCart->call('sale');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_advance_receipts_cannot_be_removed_from_money_movements(): void
    {
        $this->advance('40.00')->call('saveDeposit')->assertHasNoErrors();
        $movement = MoneyMovement::sole();

        Livewire::test(MoneyMovements::class)->call('deleteMovement', $movement->id)->assertSee('This payment is linked');
        $this->assertDatabaseHas('money_movements', ['id' => $movement->id]);
        $this->assertEquals(140, $this->register->calculateExpectedCash());
    }

    public function test_advance_cannot_clear_a_larger_agreed_balance(): void
    {
        $this->advance('40.00', '200.00')->call('saveDeposit')->assertHasNoErrors();
        $deposit = Deposit::sole();

        $this->cart()->call('setCustomer', $deposit->customer_id)->set('advanceReference', $deposit->reference_no)
            ->call('applyAdvance')->assertHasErrors('advanceReference');

        $this->assertSame('160.00', $deposit->fresh()->remaining_balance);
    }

    public function test_advance_overpayment_cannot_be_recorded(): void
    {
        $this->advance('125.00')->call('saveDeposit')->assertHasErrors('deposit_amount');
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('money_movements', 0);
    }

    public function test_bulk_purchase_keeps_per_variation_costs_and_supplier_payments(): void
    {
        $this->product->update(['has_variations' => true, 'quantity' => 0]);
        foreach (['A', 'B'] as $name) {
            $this->product->variations()->create(['variation_name' => $name, 'price' => 100, 'purchase_price' => 0, 'quantity' => 0]);
        }
        $cash = PaymentMethod::where('code', 'cash')->sole();
        $card = PaymentMethod::where('code', 'card')->sole();
        $restock = Livewire::test(AddToStock::class)->set('identifier', $this->product->sku)->call('findProduct')
            ->set('variations.0.add_quantity', 2)->set('variations.0.add_purchase_price', 10)
            ->set('variations.1.add_quantity', 3)->set('variations.1.add_purchase_price', 20);

        $restock->set('paid_amount', '81.00')->set('payment_method_id', $cash->id)
            ->call('create')->assertHasErrors('paid_amount');
        $this->assertEquals(0, $this->product->fresh()->quantity);
        $this->assertDatabaseCount('product_purchases', 0);

        $restock->set('paid_amount', '30.00')->call('create')->assertHasNoErrors();
        $purchase = $this->product->productPurchases()->sole();

        $this->assertEquals(5, $this->product->fresh()->quantity);
        $this->assertSame(8000, $purchase->totalCents());
        $this->assertSame(5000, $purchase->balanceCents());
        $this->assertSame('partial', $purchase->payment_status);
        $this->assertDatabaseHas('product_purchase_items', ['product_purchase_id' => $purchase->id, 'quantity' => 3, 'purchase_price' => 20]);
        $this->assertEquals(70, $this->register->calculateExpectedCash());

        Livewire::test(StockShow::class, ['product_id' => $this->product->id])
            ->call('openSupplierPayment', $purchase->id)->set('payment_method_id', $card->id)->call('paySupplier')->assertHasNoErrors();

        $this->assertSame(0, $purchase->fresh()->balanceCents());
        $this->assertSame('paid', $purchase->fresh()->payment_status);
        $this->assertDatabaseHas('money_movements', [
            'product_purchase_id' => $purchase->id, 'type' => 'out', 'payment_method' => 'card', 'amount' => 50,
        ]);
        $this->assertEquals(70, $this->register->calculateExpectedCash());
    }

    public function test_stale_stock_edit_does_not_overwrite_a_checkout(): void
    {
        $stockEdit = Livewire::test(StockEdit::class, ['product_id' => $this->product->id]);
        $this->cart()->call('sale')->assertHasNoErrors();

        $stockEdit->set('name', 'Renamed')->call('update')->assertHasErrors('quantity');
        $this->assertEquals(19, $this->product->fresh()->quantity);
    }
}
