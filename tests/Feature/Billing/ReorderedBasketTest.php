<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCreated;
use App\Events\Core\Invoice\InvoiceIssued;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use App\Services\Store\TaxesService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

/** The customer comes back to a basket already ordered: they pay what the basket shows, and get what it holds. */
class ReorderedBasketTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private Customer $customer;

    private Product $product;

    private Product $other;

    private Basket $basket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'invoice', 'checkout.toslink' => 'https://example.com/tos']);
        foreach (['balance', 'none'] as $uuid) {
            Gateway::updateOrCreate(['uuid' => $uuid], ['name' => $uuid, 'status' => 'active', 'minimal_amount' => 0]);
        }
        GatewayService::forgotAvailable();
        $this->product = $this->createProductModel('active', 100, ['monthly' => 10, 'quarterly' => 27]);
        $this->other = $this->createProductModel('active', 100, ['monthly' => 5]);
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100, 'country' => 'FR']);
        $this->customer->markEmailAsVerified();
        $this->basket = $this->createBasketForCustomer($this->customer);
        $this->add($this->product);
    }

    public function test_the_same_basket_keeps_its_invoice(): void
    {
        $first = $this->order();

        $again = $this->order();

        $this->assertTrue($first->is($again));
        $this->assertSame([1, Invoice::STATUS_PENDING, []], [Invoice::count(), $again->status, $again->linkNotices()]);
    }

    /** Its options tell it apart by what the customer chose, not by when they were read. */
    public function test_the_same_options_keep_their_invoice(): void
    {
        $option = $this->createOptionModel(ConfigOption::TYPE_DROPDOWN, 'location');
        $option->products()->attach($this->product);
        $this->basket->rows()->first()->update(['options' => json_encode(['location' => 'test'])]);
        PricingService::forgot();
        $first = $this->order();
        $this->assertEqualsWithDelta(20, (float) $first->total, 0.001);
        $this->travel(1)->hours();
        $option->touch();

        $this->assertTrue($first->is($this->order()));
    }

    #[TestWith(['coupon', 8.0])]
    #[TestWith(['product added', 15.0])]
    #[TestWith(['product replaced at the same price', 10.0])]
    #[TestWith(['quantity', 20.0])]
    #[TestWith(['cycle', 27.0])]
    #[TestWith(['details of the order', 10.0])]
    #[TestWith(['price changed since', 12.0])]
    #[TestWith(['taxes', 12.0])]
    public function test_a_basket_changed_since_is_paid_at_the_amount_it_shows(string $change, float $total): void
    {
        $first = $this->order();
        $row = $this->basket->rows()->first();
        match ($change) {
            'coupon' => $this->actingAs($this->customer)->post(route('front.store.basket.coupon'), ['coupon' => $this->createCoupon(['code' => 'LATER', 'is_global' => true, 'applied_month' => -1], ['monthly' => 20])->code]),
            'product added' => $this->add($this->other),
            'product replaced at the same price' => $row->update(['product_id' => $this->createProductModel('active', 100, ['monthly' => 10])->id]),
            'quantity' => $row->update(['quantity' => 2]),
            'cycle' => $row->update(['billing' => 'quarterly']),
            'details of the order' => $row->update(['data' => ['domain' => 'example.com']]),
            'price changed since' => $this->product->pricing()->first()->update(['monthly' => 12]),
            'taxes' => Setting::updateSettings(['store_vat_enabled' => true, 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED]),
        };
        PricingService::forgot();
        $this->assertEqualsWithDelta($total, Basket::find($this->basket->id)->total(), 0.001);

        $this->checkout();

        $paid = Invoice::where('status', Invoice::STATUS_PAID)->sole();
        $this->assertEqualsWithDelta([$total, 100 - $total], [(float) $paid->total, (float) $this->customer->fresh()->balance], 0.001);
        $this->assertSame([Invoice::STATUS_CANCELLED, __('client.invoices.replaced')], [$first->fresh()->status, $first->fresh()->closingReason()]);
        $this->assertSame([['replaced_by'], ['replaces']], [array_keys($first->fresh()->linkNotices()), array_keys($paid->linkNotices())]);
        $this->assertNotNull($this->basket->fresh()->completed_at);
    }

    /** The total alone does not tell what is ordered. */
    #[TestWith(['quantity of a free product'])]
    #[TestWith(['option'])]
    #[TestWith(['prices that even out'])]
    public function test_a_basket_of_the_same_total_can_be_another_order(string $change): void
    {
        $this->add($this->other);
        $price = fn (Product $product, float $monthly) => $product->pricing()->first()->update(['monthly' => $monthly]);
        $price($this->product, $change === 'quantity of a free product' ? 0 : 10);
        if ($change === 'option') {
            $this->createOptionModel(key: 'location')->products()->attach($this->product);
            $this->basket->rows()->first()->update(['options' => json_encode(['location' => 'Paris'])]);
        }
        $first = $this->order();
        $row = $this->basket->rows()->where('product_id', $this->product->id);

        match ($change) {
            'quantity of a free product' => $row->update(['quantity' => 2]),
            'option' => $row->update(['options' => json_encode(['location' => 'Lyon'])]),
            'prices that even out' => [$price($this->product, 9), $price($this->other, 6)],
        };
        $second = $this->order();

        $this->assertSame([false, (float) $first->total], [$first->is($second), (float) $second->total]);
    }

    public function test_every_product_of_the_basket_is_delivered(): void
    {
        $this->order();
        $this->add($this->other);

        $this->checkout();
        $this->artisan('invoices:delivery')->run();

        $this->assertEqualsCanonicalizing([$this->product->id, $this->other->id], Service::where('customer_id', $this->customer->id)->pluck('product_id')->all());
    }

    /** The discount goes with the service, as when the code is there from the start. */
    public function test_a_code_added_later_follows_the_service(): void
    {
        $this->order();
        $coupon = $this->createCoupon(['code' => 'LATER', 'is_global' => true, 'applied_month' => -1], ['monthly' => 20]);
        $this->basket->update(['coupon_id' => $coupon->id]);

        $this->checkout();
        $this->artisan('invoices:delivery')->run();

        $this->assertEquals($coupon->id, Service::where('customer_id', $this->customer->id)->sole()->getMetadata('coupon_id'));
    }

    /** Ordered before the version that keeps what an invoice was made from, it is replaced once. */
    public function test_an_invoice_that_does_not_tell_its_basket_is_replaced(): void
    {
        $first = $this->order();
        $first->detachMetadatas(['basket_fingerprint', 'basket_rows']);

        $second = $this->order();

        $this->assertSame([false, Invoice::STATUS_CANCELLED], [$first->is($second), $first->fresh()->status]);
        $this->assertTrue($second->is($this->order()));
    }

    #[TestWith(['paid'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['refunded'])]
    public function test_an_invoice_no_longer_due_leaves_place_to_a_new_one(string $status): void
    {
        $first = $this->order();
        Invoice::whereKey($first->id)->update(['status' => $status, 'paymethod' => 'bank_transfert']);

        $second = $this->order();

        $this->assertSame([$status, 'bank_transfert'], [$first->fresh()->status, $first->fresh()->paymethod]);
        $this->assertSame([false, Invoice::STATUS_PENDING], [$first->is($second), $second->status]);
    }

    /** Marked as paid by staff, an order leaves in the basket only what the customer added since. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_an_order_marked_as_paid_by_staff_leaves_the_basket(bool $mass): void
    {
        $first = $this->order();
        $this->add($this->other);

        $mass ? $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => 'complete', 'ids' => (string) $first->id]) : $first->fresh()->complete(false, allowClosed: true);

        $this->assertSame([Invoice::STATUS_PAID, [$this->other->id]], [$first->fresh()->status, $this->basket->rows()->pluck('product_id')->all()]);
        $this->assertNull($this->basket->fresh()->completed_at);
        $second = $this->order();
        $this->assertEqualsWithDelta(5, (float) $second->total, 0.001);
    }

    public function test_an_order_paid_leaves_in_the_basket_what_was_added_since(): void
    {
        $first = $this->order();
        $this->add($this->other);

        $first->fresh()->complete();

        $this->assertSame([$this->other->id], $this->basket->rows()->pluck('product_id')->all());
        $second = $this->order();
        $second->complete();
        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_PAID], [$first->fresh()->status, $second->fresh()->status]);
    }

    /** A payment under way keeps its invoice open, until the order is paid on the new one. */
    public function test_an_invoice_being_paid_closes_once_the_new_order_is_paid(): void
    {
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);

        $second = $this->order();
        $this->assertSame([Invoice::STATUS_PENDING, Invoice::STATUS_PENDING], [$first->fresh()->status, $second->status]);
        $second->complete();

        $this->assertSame([Invoice::STATUS_CANCELLED, ['replaced_by']], [$first->fresh()->status, array_keys($first->fresh()->linkNotices())]);
        $this->assertNotNull($this->basket->fresh()->completed_at);
    }

    /** The first order is paid on a page left open: the new one bills its product too. */
    public function test_a_product_paid_on_the_first_order_is_no_longer_due_on_the_next(): void
    {
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);
        $second = $this->order();

        $first->fresh()->complete();

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(['replaced_by'], array_keys($second->fresh()->linkNotices()));
        $this->assertSame([[$this->other->id], null], [$this->basket->rows()->pluck('product_id')->all(), $this->basket->fresh()->completed_at]);
        $this->assertEqualsWithDelta(5, (float) $this->order()->total, 0.001);
    }

    /** Staff noted on the next order a payment made elsewhere. */
    public function test_an_order_partly_settled_another_way_stays_open(): void
    {
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);
        $second = $this->order();
        Invoice::whereKey($second->id)->update(['balance' => 2]);

        $first->fresh()->complete();

        $this->assertSame([Invoice::STATUS_PENDING, 2.0], [$second->fresh()->status, (float) $second->fresh()->balance]);
    }

    /** The code is changed in another tab as the order is made: only the one that was checked applies. */
    public function test_an_order_applies_the_code_it_checked(): void
    {
        [$checked, $changed] = array_map(fn (string $code) => $this->createCoupon(['code' => $code, 'is_global' => true, 'applied_month' => -1], ['monthly' => 20]), ['CHECKED', 'CHANGED']);
        $this->basket->update(['coupon_id' => $checked->id]);
        $read = Basket::find($this->basket->id);
        $this->basket->update(['coupon_id' => $changed->id]);

        $order = InvoiceService::createInvoiceFromBasket($read, Gateway::where('uuid', 'balance')->first());

        $this->assertSame([10.0, null], [(float) $order->total, $this->basket->fresh()->coupon_id]);
    }

    /** The next order is recorded while the first one is being paid: it is seen once the basket is free. */
    public function test_an_order_recorded_during_the_payment_of_the_first_one_is_closed(): void
    {
        $first = $this->order();
        $second = null;
        DB::listen(function ($query) use ($first, &$second) {
            if ($second === null && str_contains($query->sql, '`baskets`') && str_ends_with($query->sql, 'for update')) {
                $second = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PENDING]);
                $second->attachMetadata('basket', $this->basket->id);
                $second->attachMetadata('basket_rows', $first->getMetadata('basket_rows'));
            }
        });

        $first->fresh()->complete();

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], [$first->fresh()->status, $second?->fresh()->status]);
    }

    /** The bank confirms the debit days later: until then, its products are not ordered a second time. */
    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_a_product_whose_payment_was_taken_is_ordered_once(string $billingMode): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $first = $this->order();
        SavedPaymentService::recordTaken($first, 'stripe', 'pi_1');
        $ordered = $this->basket->rows()->sole();

        $this->actingAs($this->customer->fresh(), 'web')->post(route('front.store.basket.checkout'), $this->checkoutData())->assertSessionHas('error', __('store.basket.payment_under_way'));
        $this->add($this->other);
        $this->assertThrows(fn () => $this->order(), WrongPaymentException::class, __('store.basket.payment_under_way'));
        $this->assertSame([1, 10.0], [Invoice::count(), (float) $first->fresh()->total]);

        $ordered->delete();
        $second = $this->order();
        $this->assertSame([false, 5.0], [$first->is($second), (float) $second->total]);
        $second->complete();
        $this->assertSame([Invoice::STATUS_PENDING, 10.0], [$first->fresh()->status, (float) $first->fresh()->total]);
    }

    /** The customer pays the first order after all: the next one, still to pay, gives way to it. */
    public function test_an_order_whose_payment_is_taken_closes_the_next_one(): void
    {
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);
        $second = $this->order();

        SavedPaymentService::recordTaken($first, 'stripe', 'pi_1');

        $this->assertSame([Invoice::STATUS_PENDING, Invoice::STATUS_CANCELLED], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(2, $this->basket->rows()->count());
        $this->assertThrows(fn () => $this->order(), WrongPaymentException::class, __('store.basket.payment_under_way'));
    }

    /** A debit accepted on a closed order does not pay the next one, which stays due. */
    public function test_a_payment_taken_on_a_closed_order_leaves_the_next_one_due(): void
    {
        $first = $this->order();
        $this->add($this->other);
        $second = $this->order();
        $this->assertSame(Invoice::STATUS_CANCELLED, $first->fresh()->status);

        SavedPaymentService::recordTaken($first->fresh(), 'stripe', 'pi_1');

        $this->assertSame(Invoice::STATUS_PENDING, $second->fresh()->status);
    }

    /** Not issued yet, an invoice can change: not while the customer is on its payment page. */
    public function test_an_order_not_issued_keeps_its_lines_while_it_is_being_paid(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);

        $second = $this->order();

        $this->assertSame([false, 10.0, 15.0], [$first->is($second), (float) $first->fresh()->total, (float) $second->total]);
        $second->complete();
        $this->assertSame(Invoice::STATUS_CANCELLED, $first->fresh()->status);
    }

    /** Only the orders of the customer who paid are looked for, and only those of the same basket. */
    #[TestWith([true, 0])]
    #[TestWith([false, 1])]
    public function test_an_order_paid_leaves_the_other_invoices_due(bool $otherCustomer, int $otherBasket): void
    {
        $other = Invoice::factory()->create(['customer_id' => $otherCustomer ? Customer::factory()->create()->id : $this->customer->id, 'status' => Invoice::STATUS_PENDING]);
        $other->attachMetadata('basket', $this->basket->id + $otherBasket);

        $this->order()->complete();

        $this->assertSame(Invoice::STATUS_PENDING, $other->fresh()->status);
    }

    /** Closed later, a replaced invoice does not empty the basket that a newer one bills. */
    public function test_a_replaced_invoice_leaves_the_basket_as_it_is(): void
    {
        $first = $this->order();
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->add($this->other);
        $this->order();

        $first->fresh()->cancel();

        $this->assertSame(2, $this->basket->rows()->count());
    }

    /** The button pressed twice: the second request waits, then finds the order paid. */
    public function test_an_order_already_paid_is_shown(): void
    {
        $this->checkout();
        $paid = Invoice::sole();

        $second = InvoiceService::createInvoiceFromBasket($this->basket, Gateway::where('uuid', 'balance')->first());

        $this->assertTrue($paid->is($second));
        $this->assertEqualsWithDelta(90, (float) $this->customer->fresh()->balance, 0.001);
    }

    public function test_an_order_paid_during_the_checkout_keeps_its_payment(): void
    {
        $first = $this->order();
        $first->update(['paymethod' => 'none']);
        $paid = false;
        DB::listen(function ($query) use ($first, &$paid) {
            if (! $paid && str_contains($query->sql, '`baskets`') && str_contains($query->sql, 'for update')) {
                $paid = true;
                Invoice::find($first->id)->complete();
            }
        });

        $response = $this->actingAs($this->customer->fresh(), 'web')->post(route('front.store.basket.checkout'), $this->checkoutData());

        $response->assertRedirect(route('front.invoices.show', $first));
        $this->assertSame([true, Invoice::STATUS_PAID, 'none'], [$paid, $first->fresh()->status, $first->fresh()->paymethod]);
        $this->assertFalse($first->logs()->where('status', InvoiceLog::PAY_INVOICE)->exists());
    }

    /** The button pressed twice: the second request comes once the order is recorded, before the first one announces it. */
    #[TestWith(['proforma', false])]
    #[TestWith(['invoice', false])]
    #[TestWith(['invoice', true])]
    public function test_an_order_placed_twice_at_once_is_announced_and_issued_once(string $billingMode, bool $paidAtOnce): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $announced = $issued = [];
        Event::listen(InvoiceCreated::class, function (InvoiceCreated $event) use (&$announced) {
            $announced[] = $event->invoice->id;
        });
        Event::listen(InvoiceIssued::class, function (InvoiceIssued $event) use (&$issued) {
            $issued[] = $event->invoice->id;
        });
        $second = null;
        Event::listen(TransactionCommitted::class, function () use (&$second, $paidAtOnce) {
            if ($second === null && DB::transactionLevel() === 1 && Invoice::exists()) {
                $second = false;
                $second = $this->order();
                $paidAtOnce && $second->complete();
            }
        });

        $first = $this->order();

        $this->assertTrue($first->is($second));
        $this->assertSame([1, 1], [Invoice::count(), $first->items()->count()]);
        $this->assertSame([$first->id], $announced);
        $this->assertSame($billingMode === 'invoice' ? [$first->id] : [], $issued);
        $this->assertSame($paidAtOnce ? Invoice::STATUS_PAID : Invoice::STATUS_PENDING, $first->status);
    }

    /** Not issued yet, the same order keeps the payment it waits for, with a week to pay it. */
    public function test_the_same_order_not_issued_keeps_its_payment_reference(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $first = $this->order();
        $first->update(['external_id' => 'ORDER-1']);
        $line = $first->items()->sole()->id;
        $this->travel(10)->days();

        $again = $this->order();

        $this->assertTrue($first->is($again));
        $this->assertSame(['ORDER-1', $line], [$again->external_id, $again->items()->sole()->id]);
        $this->assertSame(now()->addDays(7)->toDateString(), $again->due_date->toDateString());
    }

    public function test_a_basket_that_changed_hands_is_ordered_by_its_new_customer(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $this->order();
        $customer = Customer::factory()->create(['country' => 'FR']);
        $this->basket->update(['user_id' => $customer->id]);

        $this->assertSame($customer->id, $this->order()->customer_id);
    }

    /** Its payment was refused: the order waits for a new one. */
    public function test_an_order_refused_and_not_issued_waits_for_a_payment_again(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $first = $this->order();
        $first->fail(false);

        $again = $this->order();

        $this->assertTrue($first->is($again));
        $this->assertSame([Invoice::STATUS_PENDING, 0], [$again->status, $again->items()->whereNotNull('cancelled_at')->count()]);
    }

    private function add(Product $product): void
    {
        $this->basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
    }

    private function order(): Invoice
    {
        return InvoiceService::createInvoiceFromBasket(Basket::find($this->basket->id), Gateway::where('uuid', 'balance')->first())->fresh();
    }

    private function checkout(): TestResponse
    {
        $response = $this->actingAs($this->customer->fresh(), 'web')->post(route('front.store.basket.checkout'), $this->checkoutData());
        $this->get($response->headers->get('Location'));

        return $response;
    }

    private function checkoutData(): array
    {
        return ['gateway' => 'balance', 'accept_tos' => 'on'] + $this->customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'phone', 'region', 'country']);
    }
}
