<?php

// The PayPal SDK calls curl unqualified from its namespace: these stand-ins answer from PayPalApiStub, nothing leaves the process.

namespace PayPalHttp {
    if (! function_exists('PayPalHttp\curl_init')) {
        function curl_init()
        {
            return new \stdClass;
        }

        function curl_setopt($handle, $option, $value)
        {
            $handle->options[$option] = $value;

            return true;
        }

        function curl_exec($handle)
        {
            return \Tests\Feature\Security\PayPalApiStub::handle($handle);
        }

        function curl_getinfo($handle, $option = null)
        {
            return $handle->status ?? 0;
        }

        function curl_errno($handle)
        {
            return $handle->errno ?? 0;
        }

        function curl_error($handle)
        {
            return $handle->error ?? '';
        }

        function curl_close($handle)
        {
            return null;
        }
    }
}

namespace Tests\Feature\Security {

    use App\Abstracts\PaymentMethodSourceDTO;
    use App\Core\Gateway\PayPalExpressCheckoutType;
    use App\Exceptions\WrongPaymentException;
    use App\Mail\Invoice\SubscriptionFailedEmail;
    use App\Models\Account\Customer;
    use App\Models\Account\CustomerAccountAccess;
    use App\Models\Admin\Permission;
    use App\Models\Billing\Gateway;
    use App\Models\Billing\Invoice;
    use App\Models\Billing\InvoiceItem;
    use App\Models\Billing\InvoiceLog;
    use App\Models\Billing\Subscription;
    use App\Models\Billing\SubscriptionLog;
    use App\Models\Provisioning\Service;
    use App\Services\Billing\SavedPaymentService;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Support\Facades\Log;
    use Illuminate\Support\Facades\Notification;
    use PHPUnit\Framework\Attributes\TestWith;
    use Tests\Fixtures\ReopensInvoice;
    use Tests\Fixtures\SetsEnvironment;
    use Tests\TestCase;

    final class PayPalApiStub
    {
        /** @var array<string, array{0: int, 1: array}> */
        public static array $routes = [];

        /** @var array<int, string> */
        public static array $calls = [];

        /** @var array<string, array> */
        public static array $bodies = [];

        /** @var array<string, array<int, string>> The PayPal-Request-Id of each call. */
        public static array $keys = [];

        /** @var array<string, callable> What PayPal does before it answers, or before its answer is lost. */
        public static array $effects = [];

        public static function reset(): void
        {
            self::$routes = [];
            self::$calls = [];
            self::$bodies = [];
            self::$keys = [];
            self::$effects = [];
        }

        public static function handle(\stdClass $handle): string|false
        {
            $method = strtoupper((string) ($handle->options[CURLOPT_CUSTOMREQUEST] ?? 'GET'));
            $path = (string) parse_url((string) ($handle->options[CURLOPT_URL] ?? ''), PHP_URL_PATH);
            $key = $method.' '.$path;
            self::$calls[] = $key;
            self::$bodies[$key] = json_decode((string) ($handle->options[CURLOPT_POSTFIELDS] ?? ''), true) ?? [];
            foreach (preg_grep('/^paypal-request-id: /i', $handle->options[CURLOPT_HTTPHEADER] ?? []) as $header) {
                self::$keys[$key][] = substr($header, 19);
            }
            isset(self::$effects[$key]) && (self::$effects[$key])();
            if (! isset(self::$routes[$key])) {
                $handle->errno = 7;
                $handle->error = 'No stubbed PayPal response for '.$key;

                return false;
            }
            [$status, $body] = self::$routes[$key];
            $handle->status = $status;
            if (isset($handle->options[CURLOPT_HEADERFUNCTION])) {
                ($handle->options[CURLOPT_HEADERFUNCTION])($handle, "Content-Type: application/json\r\n");
            }

            return json_encode($body);
        }
    }

    class PayPalExpressOrderCheckTest extends TestCase
    {
        use RefreshDatabase;
        use ReopensInvoice;
        use SetsEnvironment;

        private const ORDER = 'ORDER-1';

        protected function setUp(): void
        {
            parent::setUp();
            PayPalApiStub::reset();
            $this->putEnvironment(['PAYPAL_CLIENT_ID' => 'client-id', 'PAYPAL_CLIENT_SECRET' => 'client-secret', 'PAYPAL_SANDBOX' => 'true']);
            Gateway::firstOrCreate(['uuid' => PayPalExpressCheckoutType::UUID], ['name' => 'PayPal Express', 'status' => 'active']);
        }

        protected function tearDown(): void
        {
            PayPalApiStub::reset();
            parent::tearDown();
        }

        public function test_an_order_for_the_invoice_is_captured_and_settles_it(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $this->assertSame(['GET /v2/checkout/orders/'.self::ORDER, 'POST /v2/checkout/orders/'.self::ORDER.'/capture'], PayPalApiStub::$calls);
            $fresh = $invoice->fresh();
            $this->assertSame(Invoice::STATUS_PAID, $fresh->status);
            $this->assertSame('CAPTURE-1', $fresh->external_id);
        }

        public function test_an_order_approved_after_the_payer_came_back_without_paying_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');

            $this->actingAs($customer)->get(route('gateways.cancel', ['invoice' => $invoice->uuid, 'gateway' => PayPalExpressCheckoutType::UUID, 'token' => self::ORDER]))->assertRedirect(route('front.invoices.show', $invoice));
            $this->assertStillPending($invoice);
            $this->assertSame([], PayPalApiStub::$calls);

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        }

        public function test_an_order_settles_once_an_invoice_whose_last_payment_failed(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $invoice->forceFill(['status' => Invoice::STATUS_FAILED])->saveQuietly();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');
            $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);

            $calls = PayPalApiStub::$calls;
            $this->returnFromPayPal($customer, $invoice);
            $this->assertSame($calls, PayPalApiStub::$calls);
        }

        public function test_a_saved_account_charged_for_the_invoice_settles_it(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success', __('admin.invoices.paidsuccess'));

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 0.0], [$invoice->fresh()->status, $invoice->fresh()->external_id, (float) $invoice->fresh()->fees]);
        }

        #[TestWith(['12.00', 'EUR'])]
        #[TestWith(['100.00', 'USD'])]
        #[TestWith([null, null])]
        public function test_a_saved_account_charged_another_amount_is_not_charged_again(?string $amount, ?string $currency): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', $amount, $currency);

            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_to_check'));
            }

            $this->assertStillPending($invoice);
            $this->assertSame(1, $this->charges());
            $this->assertEquals(['gateway' => PayPalExpressCheckoutType::UUID, 'external_id' => 'CAPTURE-1', 'amount' => $amount, 'currency' => (string) $currency],
                $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->context);
        }

        public function test_a_saved_account_is_charged_again_once_staff_dealt_with_the_first_payment(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', '12.00');
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');
            $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->markAsChecked($this->createAdminModel());

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-2', 2], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        public function test_a_saved_account_is_charged_once_while_paypal_confirms_the_payment(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('PENDING', '100.00');

            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionMissing(['success', 'error'])->assertSessionHas('warning', __('store.checkout.payment_awaiting_confirmation'));
            }
            $this->assertStillPending($invoice);
            $this->assertSame('CAPTURE-1', $invoice->logs()->where('status', InvoiceLog::PENDING_INVOICE)->sole()->context['external_id']);

            $this->stubCharge('COMPLETED', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');
            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 1], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        public function test_a_payment_that_paypal_confirms_on_its_page_is_not_asked_again_to_the_saved_account(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00', 'EUR', 'PENDING');
            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('warning');
            $this->stubCharge('PENDING', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('warning');

            $this->assertSame(0, $this->charges());
        }

        #[TestWith(['DECLINED'])]
        #[TestWith(['FAILED'])]
        #[TestWith(['REFUNDED'])]
        public function test_a_saved_account_is_charged_again_once_paypal_gave_up_the_first_payment(string $status): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('PENDING', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice);
            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');
            $this->stubCaptureState($status, '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-2', 2], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        public function test_a_saved_account_is_charged_again_for_an_invoice_reopened_after_its_payment(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('PENDING', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice);
            $this->stubCaptureState('COMPLETED', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice);
            $this->assertSame([Invoice::STATUS_PAID, 1], [$invoice->fresh()->status, $this->charges()]);
            $this->reopen($invoice);
            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-2', 2], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        /** An answer that does not tell where the first payment stands charges nothing. */
        #[TestWith(['PARTIALLY_REFUNDED'])]
        #[TestWith([null])]
        public function test_a_saved_account_is_not_charged_while_the_first_payment_is_unknown(?string $status): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('PENDING', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice);
            unset(PayPalApiStub::$routes['GET /v2/payments/captures/CAPTURE-1']);
            $status === null || $this->stubCaptureState($status, '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionMissing('success')->assertSessionHas('error');

            $this->assertSame([Invoice::STATUS_PENDING, 1], [$invoice->fresh()->status, $this->charges()]);
        }

        public function test_the_payment_of_another_gateway_is_not_asked_to_paypal(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $invoice->recordMismatchedPayment('pi_1', 12, 'EUR', 'stripe');
            $this->stubCharge('COMPLETED', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_to_check'));
            $this->assertSame([0, []], [$this->charges(), preg_grep('/pi_1/', PayPalApiStub::$calls)]);

            $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->markAsChecked($this->createAdminModel());
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');
            $this->assertSame([Invoice::STATUS_PAID, 1], [$invoice->fresh()->status, $this->charges()]);
        }

        public function test_a_charge_confirmed_after_the_invoice_was_closed_is_written_in_its_history(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', '100.00');
            $charged = $invoice->fresh();
            $invoice->fresh()->cancel();

            $result = (new PayPalExpressCheckoutType)->payInvoice($charged, new PaymentMethodSourceDTO('VAULT-1', 'paypal', '', '', '', $customer->id, PayPalExpressCheckoutType::UUID));

            $this->assertSame([false, ['error', __('store.checkout.wrong_payment')]], [$result->success, $result->notice()]);
            $this->assertSame('CAPTURE-1', $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->sole()->context['external_id']);
        }

        public function test_a_sub_user_pays_the_invoice_of_the_owner_with_their_own_account(): void
        {
            [$subUser, $invoice] = $this->invoiceOfASavedAccount();
            $owner = Customer::factory()->create();
            Invoice::whereKey($invoice->id)->update(['customer_id' => $owner->id]);
            CustomerAccountAccess::create(['owner_customer_id' => $owner->id, 'sub_customer_id' => $subUser->id, 'permissions' => ['invoice.show', 'invoice.pay'], 'all_services' => true]);
            $this->stubCharge('COMPLETED', '100.00');

            $this->payWithTheSavedAccount($subUser, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'VAULT-1', 1], [$invoice->fresh()->status, $invoice->fresh()->payment_method_id, $this->charges()]);
        }

        public function test_the_saved_account_of_a_closed_account_is_not_charged(): void
        {
            [, $invoice] = $this->pendingInvoice();
            $closed = Customer::factory()->create();
            $closed->delete();
            $closed->attachMetadata('paypal_vault_id', 'VAULT-1');
            $this->stubCharge('COMPLETED', '100.00');

            $message = rescue(fn () => SavedPaymentService::charge($invoice, new PayPalExpressCheckoutType, new PaymentMethodSourceDTO('VAULT-1', 'paypal', '', '', '', $closed->id, PayPalExpressCheckoutType::UUID))->message, fn (\Throwable $e) => $e->getMessage(), false);

            $this->assertSame([__('store.checkout.wrong_payment'), 0, Invoice::STATUS_PENDING], [$message, $this->charges(), $invoice->fresh()->status]);
        }

        private function reopenedInvoiceOfASavedAccount(): array
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', '100.00');
            PayPalApiStub::$effects['POST /v2/checkout/orders'] = fn () => $invoice->fresh()->cancel();
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            PayPalApiStub::$effects = [];
            $this->reopen($invoice);

            return [$customer, $invoice];
        }

        public function test_a_payment_that_waits_for_staff_settles_the_reopened_invoice(): void
        {
            [$customer, $invoice] = $this->reopenedInvoiceOfASavedAccount();

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 1], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        public function test_the_renewal_of_a_service_is_settled_by_the_payment_that_waits_for_staff(): void
        {
            [$customer, $invoice] = $this->reopenedInvoiceOfASavedAccount();
            $service = $this->createServiceModel($customer->id);
            $service->update(['invoice_id' => $invoice->id]);
            Notification::fake();

            $this->assertTrue(Subscription::createOrUpdateForService($service, 'VAULT-1')->fresh()->tryRenew()->success);

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 1], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
            Notification::assertNotSentTo($customer, SubscriptionFailedEmail::class);
        }

        /** The payment to check is refunded, refunded in part, or was received by another gateway. */
        #[TestWith(['REFUNDED'])]
        #[TestWith(['PARTIALLY_REFUNDED'])]
        #[TestWith([null])]
        #[TestWith(['REFUNDED', Invoice::STATUS_FAILED])]
        #[TestWith(['PARTIALLY_REFUNDED', Invoice::STATUS_FAILED])]
        #[TestWith([null, Invoice::STATUS_FAILED])]
        public function test_a_renewal_waits_for_staff_to_check_a_payment_of_its_invoice(?string $refund, string $status = Invoice::STATUS_PENDING): void
        {
            [$customer, $invoice] = $refund ? $this->reopenedInvoiceOfASavedAccount() : $this->invoiceOfASavedAccount();
            $refund ? $this->stubCaptureState($refund, '100.00') : $invoice->recordUnappliedPayment('pi_1', 100, 'EUR', 'stripe');
            $service = $this->createServiceModel($customer->id);
            $service->update(['invoice_id' => $invoice->id]);
            $service->attachMetadata('renewal_tries', 2);
            Subscription::createOrUpdateForService($service, 'VAULT-1')->update(['billing_day' => now()->day]);
            $status === Invoice::STATUS_FAILED && $invoice->fresh()->fail();
            [$charges, $invoices] = [$this->charges(), Invoice::count()];
            Notification::fake();

            $this->artisan('services:notify-expiration')->run();

            $this->assertSame([$status, $charges], [$invoice->fresh()->status, $this->charges()]);
            $this->assertSame([$invoices, $invoice->id], [Invoice::count(), $service->fresh()->invoice_id]);
            $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::SHOW_INVOICES])->assertOk()
                ->assertSee(__('admin.dashboard.payments_to_check', ['count' => 1]))->assertSee(route('admin.invoices.show', $invoice));
            $this->assertSame([false, 2, 'active'], [$service->fresh()->hasMetadata('renewal_error'), (int) $service->fresh()->getMetadata('renewal_tries'), $service->fresh()->subscription->state]);
            Notification::assertNotSentTo($customer, SubscriptionFailedEmail::class);

            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');
            $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
            $this->artisan('services:notify-expiration')->run();

            $this->assertSame($charges + 1, $this->charges());
            if ($status === Invoice::STATUS_PENDING) {
                $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-2'], array_values($invoice->fresh()->only('status', 'external_id')));
                $this->assertFalse($service->fresh()->hasMetadata('renewal_tries'));
            }
        }

        public function test_a_payment_checked_while_paypal_tells_its_state_starts_no_charge_for_the_renewal(): void
        {
            [$customer, $invoice] = $this->reopenedInvoiceOfASavedAccount();
            $this->stubCaptureState('REFUNDED', '100.00');
            PayPalApiStub::$effects['GET /v2/payments/captures/CAPTURE-1'] = fn () => $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
            $service = $this->createServiceModel($customer->id);
            $service->update(['invoice_id' => $invoice->id]);
            Subscription::createOrUpdateForService($service, 'VAULT-1')->update(['billing_day' => now()->day]);
            $charges = $this->charges();
            Notification::fake();

            $this->artisan('services:notify-expiration')->run();

            $this->assertFalse(SavedPaymentService::waitsForStaff($invoice), 'staff checked it meanwhile');
            $this->assertSame([$charges, false], [$this->charges(), $service->fresh()->hasMetadata('renewal_error')]);
            Notification::assertNotSentTo($customer, SubscriptionFailedEmail::class);

            PayPalApiStub::$effects = [];
            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');
            $this->artisan('services:notify-expiration')->run();
            $this->assertSame([$charges + 1, 'CAPTURE-2'], [$this->charges(), $invoice->fresh()->external_id]);
        }

        #[TestWith(['COMPLETED', '80.00'])]
        #[TestWith(['REFUNDED', '100.00'])]
        public function test_a_saved_account_is_not_charged_until_staff_check_the_payment_that_does_not_settle_the_invoice(string $status, string $amount): void
        {
            [$customer, $invoice] = $this->reopenedInvoiceOfASavedAccount();
            $this->stubCaptureState($status, $amount);

            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_to_check'));
            }
            $this->assertSame([Invoice::STATUS_PENDING, 1], [$invoice->fresh()->status, $this->charges()]);

            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');
            $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');
            $this->assertSame(['CAPTURE-2', 2], [$invoice->fresh()->external_id, $this->charges()]);
        }

        public function test_a_saved_account_that_paypal_declined_leaves_the_invoice_to_pay(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('DECLINED', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error', __('store.checkout.wrong_payment'));

            $this->assertStillPending($invoice);
            $this->assertSame(0, $invoice->logs()->whereIn('status', [InvoiceLog::PENDING_INVOICE, InvoiceLog::PAYMENT_MISMATCH])->count());
        }

        public function test_a_subscription_charges_the_saved_account_once_for_a_period(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $service = $this->createServiceModel($customer->id);
            $service->update(['invoice_id' => $invoice->id]);
            $subscription = Subscription::createOrUpdateForService($service, 'VAULT-1');
            Notification::fake();
            $this->stubCharge('PENDING', '100.00');

            $subscription->fresh()->tryRenew();
            $subscription->fresh()->tryRenew();
            $this->assertSame([1, 0, 0], [$this->charges(), SubscriptionLog::where('subscription_id', $subscription->id)->count(), (int) $subscription->fresh()->cycles]);

            $this->stubCharge('COMPLETED', '100.00');
            $subscription->fresh()->tryRenew();
            $this->assertSame([1, 1, 1], [$this->charges(), SubscriptionLog::where('subscription_id', $subscription->id)->count(), (int) $subscription->fresh()->cycles]);
            Notification::assertNotSentTo($customer, SubscriptionFailedEmail::class);
        }

        /** PayPal gives the same order back for a repeated key, and refuses a second payment under the same reference once it forgot the key. */
        #[TestWith([null, 0])]
        #[TestWith([503, 48])]
        #[TestWith([409, 0])]
        public function test_a_charge_whose_answer_was_lost_is_asked_again_under_its_reference(?int $status, int $hours): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $status === null || PayPalApiStub::$routes['POST /v2/checkout/orders'] = [$status, []];
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            $reference = PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['invoice_id'];
            $this->travel($hours)->hours();
            $this->stubCharge('COMPLETED', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame(array_fill(0, 2, 'order-'.$reference), PayPalApiStub::$keys['POST /v2/checkout/orders']);
            $this->assertLessThanOrEqual(38, strlen('capture-'.$reference));
            $this->assertSame($reference, PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['invoice_id']);
            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);
        }

        /** The customer reads why nothing was charged, not a general error. */
        public function test_a_charge_without_an_answer_is_told_as_in_progress_once_its_service_ended(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $service = $this->createServiceModel($customer->id);
            $invoice->items()->create(['type' => 'renewal', 'related_id' => $service->id, 'name' => 'Renewal', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0]);
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            $this->travel(1)->minutes();
            $service->forceFill(['status' => Service::STATUS_CANCELLED, 'cancelled_at' => now()])->saveQuietly();
            $this->stubCharge('COMPLETED', '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_in_progress'));
            try {
                $customer->payInvoiceWithPaymentMethod($invoice->fresh(), $customer->fresh()->getSourceById('VAULT-1'));
                $this->fail('Nothing refused the charge.');
            } catch (WrongPaymentException $e) {
                $this->assertSame(__('store.checkout.payment_in_progress'), $e->customerMessage());
            }

            $this->assertSame([1, Invoice::STATUS_PENDING], [$this->charges(), $invoice->fresh()->status]);
        }

        #[TestWith([true])]
        #[TestWith([false])]
        public function test_a_charge_that_paypal_answered_leaves_its_reference(bool $declined): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('DECLINED', '100.00');
            $declined || PayPalApiStub::$routes['POST /v2/checkout/orders'] = [422, ['details' => [['issue' => 'INSTRUMENT_DECLINED']]]];
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            $this->travel(1)->seconds();
            $this->stubCharge('COMPLETED', '100.00', 'EUR', 'CAPTURE-2');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertCount(2, array_unique(PayPalApiStub::$keys['POST /v2/checkout/orders']));
        }

        public function test_an_approved_order_is_captured_under_the_reference_of_its_charge(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubApprovedCharge();
            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
            }
            $this->stubCapture('100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $reference = PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['invoice_id'];
            $this->assertSame(array_fill(0, 3, 'capture-'.$reference), PayPalApiStub::$keys['POST /v2/checkout/orders/'.self::ORDER.'/capture']);
            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);
        }

        public function test_an_order_captured_without_an_answer_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubApprovedCharge();
            PayPalApiStub::$effects['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = fn () => $this->stubCapturedOrder($invoice, '100.00');

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 1], [$invoice->fresh()->status, $invoice->fresh()->external_id, $this->charges()]);
        }

        #[TestWith(['ORDER_NOT_APPROVED', 2])]
        #[TestWith(['ORDER_ALREADY_CAPTURED', 1])]
        public function test_a_refused_capture_leaves_its_reference_unless_the_money_was_taken(string $issue, int $references): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubApprovedCharge();
            PayPalApiStub::$routes['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = [422, ['details' => [['issue' => $issue]]]];
            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
                $this->travel(1)->seconds();
            }

            $this->assertCount($references, array_unique(PayPalApiStub::$keys['POST /v2/checkout/orders']));
        }

        #[TestWith(['DUPLICATE_INVOICE_ID'])]
        #[TestWith(['DUPLICATE_REQUEST_ID'])]
        public function test_a_reference_that_paypal_already_took_waits_for_staff(string $issue): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [422, ['details' => [['issue' => $issue]]]];
            foreach (range(1, 2) as $ignored) {
                $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('error');
                $this->travel(1)->seconds();
            }
            $reference = PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['invoice_id'];
            $log = $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole();
            $this->assertSame([1, $reference, PayPalExpressCheckoutType::UUID], [$this->charges(), $log->context['external_id'], $log->context['gateway']]);

            $log->markAsChecked($this->createAdminModel());
            $this->stubCharge('COMPLETED', '100.00');
            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas('success');

            $this->assertNotSame($reference, PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['invoice_id']);
        }

        private function stubApprovedCharge(): void
        {
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [201, ['id' => self::ORDER, 'status' => 'APPROVED', 'purchase_units' => [['reference_id' => '1']]]];
        }

        private function invoiceOfASavedAccount(): array
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $customer->attachMetadata('paypal_vault_id', 'VAULT-1');
            $customer->attachMetadata('paypal_customer_id', 'CUSTOMER-1');
            PayPalApiStub::$routes['GET /v3/vault/payment-tokens'] = [200, ['payment_tokens' => [['id' => 'VAULT-1', 'payment_source' => ['paypal' => ['email_address' => 'payer@example.com']]]]]];

            return [$customer, $invoice];
        }

        private function stubCharge(string $status, ?string $amount, ?string $currency = 'EUR', string $capture = 'CAPTURE-1'): void
        {
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [201, ['id' => self::ORDER, 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [
                ['id' => $capture, 'status' => $status] + ($amount === null ? [] : ['amount' => ['currency_code' => $currency, 'value' => $amount]]),
            ]]]]]];
            $this->stubCaptureState($status, $amount, $currency, $capture);
        }

        private function stubCaptureState(string $status, ?string $amount, ?string $currency = 'EUR', string $capture = 'CAPTURE-1'): void
        {
            PayPalApiStub::$routes['GET /v2/payments/captures/'.$capture] = [200, ['id' => $capture, 'status' => $status] + ($amount === null ? [] : ['amount' => ['currency_code' => $currency, 'value' => $amount]])];
        }

        private function payWithTheSavedAccount($customer, Invoice $invoice)
        {
            $this->flushSession();

            return $this->actingAs($customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'VAULT-1']);
        }

        private function charges(): int
        {
            return count(array_keys(PayPalApiStub::$calls, 'POST /v2/checkout/orders', true));
        }

        public function test_a_capture_without_its_fee_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');
            data_forget(PayPalApiStub::$routes['POST /v2/checkout/orders/'.self::ORDER.'/capture'], '1.purchase_units.0.payments.captures.0.seller_receivable_breakdown');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 0.0], [$invoice->fresh()->status, $invoice->fresh()->external_id, (float) $invoice->fresh()->fees]);
        }

        #[TestWith([Invoice::STATUS_PAID])]
        #[TestWith([Invoice::STATUS_CANCELLED])]
        #[TestWith([Invoice::STATUS_REFUNDED])]
        public function test_an_order_is_captured_for_an_invoice_to_pay_only(string $status): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $invoice->forceFill(['status' => $status])->saveQuietly();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');

            $this->returnFromPayPal($customer, $invoice)->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame([], PayPalApiStub::$calls);
            $this->assertSame($status, $invoice->fresh()->status);
        }

        public function test_an_order_is_captured_for_the_amount_of_the_invoice_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '12.00');
            $this->stubCapture('12.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_an_order_is_captured_in_the_currency_of_the_invoice_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00', 'USD');
            $this->stubCapture('100.00', 'USD');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_an_order_is_captured_for_its_own_invoice_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00', 'EUR', (string) ($invoice->id + 1000));
            $this->stubCapture('100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_an_invoice_waits_for_a_completed_capture(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00', 'EUR', 'PENDING');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error')->assertSessionHas('warning', __('store.checkout.payment_awaiting_confirmation'));

            $this->assertStillPending($invoice);
            $this->assertStringContainsString('Ne payez pas une seconde fois', __('store.checkout.payment_awaiting_confirmation', [], 'fr'));
            $this->assertEquals(['gateway' => PayPalExpressCheckoutType::UUID, 'external_id' => 'CAPTURE-1'], $invoice->logs()->where('status', InvoiceLog::PENDING_INVOICE)->sole()->context);
        }

        public function test_a_declined_capture_is_not_announced_as_received(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00', 'EUR', 'DECLINED');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('warning')->assertSessionHas('error', __('store.checkout.wrong_payment'));

            $this->assertStillPending($invoice);
        }

        public function test_a_capture_settles_the_invoice_for_its_amount_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('12.00');
            $payment = ['gateway' => PayPalExpressCheckoutType::UUID, 'external_id' => 'CAPTURE-1', 'amount' => '12.00', 'currency' => 'EUR'];
            Log::spy();

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_to_check'));

            $this->assertStillPending($invoice);
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $context === ['invoice_id' => $invoice->id] + $payment)->once();
            $this->assertEquals($payment, $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->context);
        }

        public function test_an_order_captured_before_its_answer_arrives_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            PayPalApiStub::$effects['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = fn () => $this->stubCapturedOrder($invoice, '100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1', 0.5], [$invoice->fresh()->status, $invoice->fresh()->external_id, (float) $invoice->fresh()->fees]);
        }

        #[TestWith([PayPalExpressCheckoutType::UUID, 'CAPTURE-1', []])]
        #[TestWith(['stripe', 'pi_1', ['CAPTURE-1']])]
        public function test_the_payer_reads_what_became_of_the_captured_order(string $gateway, string $payment, array $toCheck): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00');
            PayPalApiStub::$effects['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = fn () => $invoice->fresh()->fill(['paymethod' => $gateway, 'external_id' => $payment])->complete();

            $response = $this->returnFromPayPal($customer, $invoice);

            $toCheck === [] ? $response->assertSessionMissing('error') : $response->assertSessionHas('error', __('store.checkout.payment_to_check'));
            $this->assertSame($toCheck, $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->get()->map(fn (InvoiceLog $log) => $log->context['external_id'])->all());
            $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($invoice->fresh()->only('status', 'external_id')));
        }

        #[TestWith([PayPalExpressCheckoutType::UUID, 'CAPTURE-1', 'success'])]
        #[TestWith(['stripe', 'pi_1', 'error'])]
        public function test_the_customer_reads_what_became_of_the_charge_of_a_saved_account(string $gateway, string $payment, string $notice): void
        {
            [$customer, $invoice] = $this->invoiceOfASavedAccount();
            $this->stubCharge('COMPLETED', '100.00');
            PayPalApiStub::$effects['POST /v2/checkout/orders'] = fn () => $invoice->fresh()->fill(['paymethod' => $gateway, 'external_id' => $payment])->complete();

            $this->payWithTheSavedAccount($customer, $invoice)->assertSessionHas($notice)->assertSessionMissing($notice === 'error' ? 'success' : 'error');

            $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($invoice->fresh()->only('status', 'external_id')));
        }

        public function test_an_order_already_captured_settles_the_invoice_once_without_another_capture(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubCapturedOrder($invoice, '100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');
            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $this->assertNotCaptured();
            $this->assertSame([Invoice::STATUS_PAID, 'CAPTURE-1'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);
            $this->assertSame([1, 0], [$invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->count(), $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->count()]);
        }

        #[TestWith(['12.00', 'EUR'])]
        #[TestWith(['100.00', 'USD'])]
        public function test_an_order_already_captured_for_another_amount_is_written_in_the_history(string $amount, string $currency): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubCapturedOrder($invoice, $amount, $currency);

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error', __('store.checkout.payment_to_check'));

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
            $this->assertEquals(['gateway' => PayPalExpressCheckoutType::UUID, 'external_id' => 'CAPTURE-1', 'amount' => $amount, 'currency' => $currency],
                $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->context);
        }

        public function test_an_order_whose_capture_waits_for_paypal_keeps_the_invoice_waiting(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubCapturedOrder($invoice, '100.00', 'EUR', null, 'PENDING');

            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error')->assertSessionHas('warning', __('store.checkout.payment_awaiting_confirmation'));

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_an_order_already_captured_settles_its_own_invoice_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubCapturedOrder($invoice, '100.00', 'EUR', (string) ($invoice->id + 1000));

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertStillPending($invoice);
            $this->assertSame(0, $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->count());
        }

        /** The order that the shop created for the invoice is the only one that PayPal is asked about. */
        #[TestWith(['ORDER-OF-ANOTHER-SHOP', 'ORDER-1'])]
        #[TestWith(['ORDER-1', null])]
        #[TestWith(['', null])]
        #[TestWith([null, null])]
        #[TestWith([['ORDER-1'], 'ORDER-1'])]
        public function test_the_order_of_the_invoice_is_the_only_one_read(mixed $token, ?string $reference): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $invoice->forceFill(['external_id' => $reference])->saveQuietly();
            $this->stubCapturedOrder($invoice, '100.00');

            $this->actingAs($customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => PayPalExpressCheckoutType::UUID, 'token' => $token]))->assertSessionHas('error');

            $this->assertSame([[], Invoice::STATUS_PENDING], [PayPalApiStub::$calls, $invoice->fresh()->status]);
        }

        public function test_an_invoice_waits_for_the_approval_of_the_payer(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00', 'EUR', null, 'CREATED');
            PayPalApiStub::$routes['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = [422, [
                'name' => 'UNPROCESSABLE_ENTITY',
                'details' => [['issue' => 'ORDER_NOT_APPROVED']],
            ]];

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertStillPending($invoice);
        }

        public function test_an_order_above_a_thousand_is_sent_as_a_plain_number(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $invoice->forceFill(['subtotal' => 1250.5, 'tax' => 250.1, 'total' => 1500.6])->saveQuietly();
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [201, ['id' => 'ORDER-2', 'links' => [['rel' => 'approve', 'href' => 'https://example.com/approve']]]];

            $this->actingAs($customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => PayPalExpressCheckoutType::UUID]))
                ->assertRedirect('https://example.com/approve');

            $eur = fn (string $value) => ['currency_code' => 'EUR', 'value' => $value];
            $unit = PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0];
            $this->assertEquals($eur('1500.60') + ['breakdown' => ['item_total' => $eur('1250.50'), 'tax_total' => $eur('250.10')]], $unit['amount']);
            $this->assertEquals($eur('1250.50'), $unit['items'][0]['unit_amount']);
        }

        public function test_an_order_for_the_rest_of_an_invoice_adds_up_and_settles_it(): void
        {
            [$customer, $invoice] = $this->invoiceWithTax();
            $this->assertTrue($invoice->addBalance(10));
            $this->assertNull($invoice->fresh()->issued_at);

            $this->assertSame($this->eur('26.00') + ['breakdown' => [
                'item_total' => $this->eur('30.00'),
                'tax_total' => $this->eur('6.00'),
                'discount' => $this->eur('10.00'),
            ]], $this->amountSentToPayPal($customer, $invoice));

            $this->stubOrder($invoice, '26.00');
            $this->stubCapture('26.00');
            $this->returnFromPayPal($customer, $invoice)->assertSessionMissing('error');

            $fresh = $invoice->fresh();
            $this->assertSame(Invoice::STATUS_PAID, $fresh->status);
            $this->assertSame('CAPTURE-1', $fresh->external_id);
            $this->assertEqualsWithDelta(40, (float) $customer->fresh()->balance, 0.001);
        }

        public function test_an_order_for_the_rest_of_an_invoice_adds_up_to_the_cent(): void
        {
            [$customer, $invoice] = $this->invoiceWithTax(10.07);
            $this->assertTrue($invoice->addBalance(3.33));
            $this->assertTrue($invoice->fresh()->addBalance(0.01));

            $amount = $this->amountSentToPayPal($customer, $invoice);

            $this->assertSame($this->eur('3.34'), $amount['breakdown']['discount']);
            $cents = fn (array $money) => (int) round((float) $money['value'] * 100);
            $this->assertSame($cents($amount), $cents($amount['breakdown']['item_total']) + $cents($amount['breakdown']['tax_total']) - $cents($amount['breakdown']['discount']));
        }

        public function test_an_order_for_a_whole_invoice_has_no_discount(): void
        {
            [$customer, $invoice] = $this->invoiceWithTax();
            $whole = ['breakdown' => ['item_total' => $this->eur('30.00'), 'tax_total' => $this->eur('6.00')]];

            $this->assertSame($this->eur('36.00') + $whole, $this->amountSentToPayPal($customer, $invoice));

            $invoice->fresh()->forceFill(['total' => 35])->saveQuietly();
            $this->assertSame($this->eur('35.00') + $whole, $this->amountSentToPayPal($customer, $invoice));

            $invoice->fresh()->forceFill(['total' => 36, 'balance' => 5])->saveQuietly();
            $this->assertSame($this->eur('36.00') + $whole, $this->amountSentToPayPal($customer, $invoice));
        }

        private function eur(string $value): array
        {
            return ['currency_code' => 'EUR', 'value' => $value];
        }

        private function invoiceWithTax(float $price = 30): array
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $customer->forceFill(['balance' => 50])->saveQuietly();
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => $price, 'unit_price_ttc' => round($price * 1.2, 2), 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 20]);
            $invoice = Invoice::find($invoice->id);
            $invoice->recalculate();

            return [$customer, $invoice];
        }

        private function amountSentToPayPal($customer, Invoice $invoice): array
        {
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [201, ['id' => self::ORDER, 'links' => [['rel' => 'approve', 'href' => 'https://example.com/approve']]]];
            $this->actingAs($customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => PayPalExpressCheckoutType::UUID]))
                ->assertRedirect('https://example.com/approve');

            return PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['amount'];
        }

        private function pendingInvoice(): array
        {
            $customer = $this->createCustomerModel();
            $invoice = Invoice::factory()->create([
                'customer_id' => $customer->id,
                'status' => Invoice::STATUS_PENDING,
                'paymethod' => PayPalExpressCheckoutType::UUID,
                'currency' => 'EUR',
                'subtotal' => 100,
                'tax' => 0,
                'total' => 100,
                'external_id' => self::ORDER,
            ]);

            return [$customer, $invoice];
        }

        private function stubOrder(Invoice $invoice, string $amount, string $currency = 'EUR', ?string $invoiceId = null, string $status = 'APPROVED'): void
        {
            $invoiceId ??= (string) $invoice->id;
            PayPalApiStub::$routes['GET /v2/checkout/orders/'.self::ORDER] = [200, [
                'id' => self::ORDER,
                'status' => $status,
                'purchase_units' => [[
                    'reference_id' => $invoiceId,
                    'custom_id' => $invoiceId,
                    'amount' => ['currency_code' => $currency, 'value' => $amount],
                ]],
            ]];
        }

        private function stubCapturedOrder(Invoice $invoice, string $amount, string $currency = 'EUR', ?string $invoiceId = null, string $captureStatus = 'COMPLETED'): void
        {
            $this->stubOrder($invoice, $amount, $currency, $invoiceId, 'COMPLETED');
            PayPalApiStub::$routes['GET /v2/checkout/orders/'.self::ORDER][1]['purchase_units'][0]['payments'] = ['captures' => [[
                'id' => 'CAPTURE-1',
                'status' => $captureStatus,
                'amount' => ['currency_code' => $currency, 'value' => $amount],
                'seller_receivable_breakdown' => ['paypal_fee' => ['currency_code' => $currency, 'value' => '0.50']],
            ]]];
        }

        private function stubCapture(string $amount, string $currency = 'EUR', string $captureStatus = 'COMPLETED'): void
        {
            PayPalApiStub::$routes['POST /v2/checkout/orders/'.self::ORDER.'/capture'] = [201, [
                'id' => self::ORDER,
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'payments' => ['captures' => [[
                        'id' => 'CAPTURE-1',
                        'status' => $captureStatus,
                        'amount' => ['currency_code' => $currency, 'value' => $amount],
                        'seller_receivable_breakdown' => ['paypal_fee' => ['currency_code' => $currency, 'value' => '0.50']],
                    ]]],
                ]],
            ]];
        }

        private function returnFromPayPal($customer, Invoice $invoice)
        {
            return $this->actingAs($customer)->get(route('gateways.return', [
                'invoice' => $invoice->uuid,
                'gateway' => PayPalExpressCheckoutType::UUID,
                'token' => self::ORDER,
            ]));
        }

        private function assertNotCaptured(): void
        {
            $this->assertNotContains('POST /v2/checkout/orders/'.self::ORDER.'/capture', PayPalApiStub::$calls);
        }

        private function assertStillPending(Invoice $invoice): void
        {
            $fresh = $invoice->fresh();
            $this->assertSame(Invoice::STATUS_PENDING, $fresh->status);
            $this->assertSame(self::ORDER, $fresh->external_id);
        }
    }
}
