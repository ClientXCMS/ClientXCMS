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
    use App\Core\Environment\RuntimeEnvironment;
    use App\Core\Gateway\PayPalExpressCheckoutType;
    use App\Models\Billing\Gateway;
    use App\Models\Billing\Invoice;
    use App\Models\Billing\InvoiceLog;
    use App\Models\Billing\PaymentProviderRemoval;
    use App\Services\Account\AccountDeletionService;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Log\Events\MessageLogged;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Event;
    use Tests\TestCase;

    final class PayPalApiStub
    {
        /** @var array<string, array{0: int, 1: array}> */
        public static array $routes = [];

        /** @var array<int, string> */
        public static array $calls = [];

        /** @var array<string, array> */
        public static array $bodies = [];

        public static function reset(): void
        {
            self::$routes = [];
            self::$calls = [];
            self::$bodies = [];
        }

        public static function handle(\stdClass $handle): string|false
        {
            $method = strtoupper((string) ($handle->options[CURLOPT_CUSTOMREQUEST] ?? 'GET'));
            $path = (string) parse_url((string) ($handle->options[CURLOPT_URL] ?? ''), PHP_URL_PATH);
            $key = $method.' '.$path;
            self::$calls[] = $key;
            self::$bodies[$key] = json_decode((string) ($handle->options[CURLOPT_POSTFIELDS] ?? ''), true) ?? [];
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

        private const ORDER = 'ORDER-1';

        protected function setUp(): void
        {
            parent::setUp();
            PayPalApiStub::reset();
            RuntimeEnvironment::put(['PAYPAL_CLIENT_ID' => 'client-id', 'PAYPAL_CLIENT_SECRET' => 'client-secret', 'PAYPAL_SANDBOX' => 'true']);
            Gateway::firstOrCreate(['uuid' => PayPalExpressCheckoutType::UUID], ['name' => 'PayPal Express', 'status' => 'active']);
        }

        protected function tearDown(): void
        {
            PayPalApiStub::reset();
            parent::tearDown();
        }

        public function test_order_for_the_invoice_amount_is_captured_and_settles_the_invoice(): void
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

        public function test_a_capture_that_cannot_be_applied_is_in_the_history_of_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('12.00');
            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error', __('client.invoices.payment_not_applied'));

            $this->assertStillPending($invoice);
            $log = InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole();
            $this->assertSame('CAPTURE-1', $log->context['external_id']);
        }

        public function test_a_capture_under_review_is_in_the_history_of_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00', captureStatus: 'PENDING');
            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('warning', __('client.invoices.payment_pending'))->assertSessionMissing('error');

            $this->assertStillPending($invoice);
            $this->assertTrue($invoice->fresh()->hasPaymentInProgress());
            $this->assertSame(1, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::PAYMENT_UNCONFIRMED)->count());
        }

        public function test_order_for_a_smaller_amount_is_neither_captured_nor_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '12.00');
            $this->stubCapture('12.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error', __('store.checkout.total_changed'));

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_order_in_another_currency_is_neither_captured_nor_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00', 'USD');
            $this->stubCapture('100.00', 'USD');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_order_created_for_another_invoice_is_neither_captured_nor_settles_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00', 'EUR', (string) ($invoice->id + 1000));
            $this->stubCapture('100.00');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('error');

            $this->assertNotCaptured();
            $this->assertStillPending($invoice);
        }

        public function test_pending_capture_does_not_settle_the_invoice(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $this->stubOrder($invoice, '100.00');
            $this->stubCapture('100.00', 'EUR', 'PENDING');

            $this->returnFromPayPal($customer, $invoice)->assertSessionHas('warning', __('client.invoices.payment_pending'));

            $this->assertStillPending($invoice);
        }

        public function test_order_not_approved_by_the_payer_does_not_settle_the_invoice(): void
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

        public function test_the_order_asks_for_what_is_left_and_its_breakdown_adds_up(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $invoice->forceFill(['tax' => 20, 'total' => 120, 'balance' => 40, 'issued_at' => now()])->saveQuietly();
            PayPalApiStub::$routes['POST /v2/checkout/orders'] = [201, ['id' => 'ORDER-2', 'links' => [['rel' => 'approve', 'href' => 'https://example.com/approve']]]];

            $this->actingAs($customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => PayPalExpressCheckoutType::UUID]))
                ->assertRedirect('https://example.com/approve');

            $eur = fn (string $value) => ['currency_code' => 'EUR', 'value' => $value];
            $this->assertSame(
                $eur('80.00') + ['breakdown' => ['item_total' => $eur('100.00'), 'tax_total' => $eur('20.00'), 'discount' => $eur('40.00')]],
                PayPalApiStub::$bodies['POST /v2/checkout/orders']['purchase_units'][0]['amount']
            );
        }

        private function deleteAccountWithSavedPayPal(int $removalStatus): \ArrayObject
        {
            $customer = $this->createCustomerModel();
            $customer->attachMetadata('paypal_customer_id', 'PAYER-1');
            PayPalApiStub::$routes['GET /v3/vault/payment-tokens'] = [200, ['payment_tokens' => [
                ['id' => 'TOKEN-1', 'payment_source' => ['paypal' => ['email_address' => 'payer@example.com']]],
            ]]];
            PayPalApiStub::$routes['DELETE /v3/vault/payment-tokens/TOKEN-1'] = $removalStatus === 204
                ? [204, []]
                : [$removalStatus, ['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'Token of payer@example.com could not be removed']];
            $errors = new \ArrayObject;
            Event::listen(MessageLogged::class, function (MessageLogged $log) use ($errors) {
                if (in_array($log->level, ['error', 'warning'], true)) {
                    $errors[] = $log;
                }
            });

            (new AccountDeletionService)->delete($customer, true);

            $this->assertSame(['GET /v3/vault/payment-tokens', 'DELETE /v3/vault/payment-tokens/TOKEN-1'], PayPalApiStub::$calls);

            return $errors;
        }

        public function test_a_saved_paypal_account_is_removed_on_account_deletion_without_an_error(): void
        {
            $this->assertCount(0, $this->deleteAccountWithSavedPayPal(204));
        }

        public function test_a_failed_paypal_account_removal_is_logged_without_the_provider_message(): void
        {
            $errors = $this->deleteAccountWithSavedPayPal(500);

            $this->assertCount(1, $errors);
            $this->assertStringNotContainsString('payer@example.com', $errors[0]->message.json_encode($errors[0]->context));
            $this->assertIsInt($errors[0]->context['customer_id'] ?? null);
        }

        public function test_only_the_saved_paypal_accounts_of_the_customer_are_listed(): void
        {
            PayPalApiStub::$routes['GET /v3/vault/payment-tokens'] = [200, ['payment_tokens' => [
                ['id' => 'TOKEN-1', 'payment_source' => ['paypal' => ['email_address' => 'payer@example.com']]],
            ]]];
            $owner = $this->createCustomerModel();
            $other = $this->createCustomerModel();
            $gateway = app(PayPalExpressCheckoutType::class);

            // The id sent to PayPal, then one that PayPal chose.
            foreach (['CLIENTXCMS-'.$owner->id => 1, 'PAYER-1' => 0] as $paypalCustomerId => $listedForOwner) {
                $owner->attachMetadata('paypal_customer_id', $paypalCustomerId);
                $this->assertCount(1, $gateway->getSources($owner));
                $other->attachMetadata('paypal_customer_id', $paypalCustomerId);
                $this->assertSame([], $gateway->getSources($other));
                $this->assertCount($listedForOwner, $gateway->getSources($owner));
            }
            foreach ([' CLIENTXCMS-'.$owner->id, 'clientxcms-'.$owner->id] as $lookalike) {
                $other->attachMetadata('paypal_customer_id', $lookalike);
                $this->assertSame([], $gateway->getSources($other));
            }
        }

        private function startSavingPayPalAccount($customer, string $token): void
        {
            PayPalApiStub::$routes['POST /v3/vault/setup-tokens'] = [201, ['id' => $token, 'links' => [['rel' => 'approve', 'href' => 'https://www.paypal.com/agreements/approve?approval_session_id='.$token]]]];
            $this->actingAs($customer)->post(route('front.payment-methods.add', Gateway::where('uuid', PayPalExpressCheckoutType::UUID)->first()))->assertRedirectContains('www.paypal.com');
        }

        private function returnFromSaving($customer, string $token)
        {
            PayPalApiStub::$routes['POST /v3/vault/payment-tokens/'] = [200, ['customer' => ['id' => 'CLIENTXCMS-'.$customer->id], 'payment_tokens' => [['id' => 'TOKEN-1']]]];

            return $this->actingAs($customer)->get(route('gateways.source.return', ['gateway' => PayPalExpressCheckoutType::UUID, 'approval_token_id' => $token]));
        }

        public function test_a_paypal_account_is_saved_by_the_customer_who_asked_for_it(): void
        {
            $customer = $this->createCustomerModel();
            $this->startSavingPayPalAccount($customer, 'SETUP-1');

            $this->returnFromSaving($customer, 'SETUP-1')->assertSessionHas('success');

            $this->assertSame('CLIENTXCMS-'.$customer->id, $customer->fresh()->getMetadata('paypal_customer_id'));
        }

        public function test_the_return_link_of_another_customer_saves_nothing(): void
        {
            $attacker = $this->createCustomerModel();
            $victim = $this->createCustomerModel();
            $this->startSavingPayPalAccount($attacker, 'SETUP-1');
            PayPalApiStub::$calls = [];

            $this->returnFromSaving($victim, 'SETUP-1')->assertSessionHas('error');
            $this->returnFromSaving($victim, 'SETUP-UNKNOWN')->assertSessionHas('error');

            $this->assertSame([], PayPalApiStub::$calls);
            $this->assertNull($victim->fresh()->getMetadata('paypal_customer_id'));
            $this->assertNull($victim->fresh()->getDefaultPaymentMethod());
        }

        public function test_a_saved_paypal_account_left_at_paypal_is_removed_by_a_retry(): void
        {
            $this->deleteAccountWithSavedPayPal(500);
            $this->assertSame('PAYER-1', PaymentProviderRemoval::sole()->reference);
            PayPalApiStub::$routes['DELETE /v3/vault/payment-tokens/TOKEN-1'] = [404, ['name' => 'RESOURCE_NOT_FOUND']];

            $this->travel(1)->hours();
            $this->artisan('payments:retry-removals')->assertSuccessful();

            $this->assertSame(0, PaymentProviderRemoval::count());
        }

        public function test_a_paypal_failure_is_logged_with_its_class_and_code_only(): void
        {
            [$customer, $invoice] = $this->pendingInvoice();
            $customer->attachMetadata('paypal_vault_id', 'VAULT-1');
            $refusal = [422, ['name' => 'UNPROCESSABLE_ENTITY', 'message' => 'payer@example.com cannot pay']];
            PayPalApiStub::$routes = [
                'POST /v2/checkout/orders' => $refusal,
                'GET /v2/checkout/orders/'.self::ORDER => $refusal,
                'POST /v3/vault/payment-tokens/' => $refusal,
                'POST /v3/vault/setup-tokens' => $refusal,
            ];
            $logs = new \ArrayObject;
            Event::listen(MessageLogged::class, function (MessageLogged $log) use ($logs) {
                $logs[] = $log->message.' '.json_encode($log->context).' '.($log->context['exception'] ?? '');
            });
            $source = new PaymentMethodSourceDTO('TOKEN-1', 'PayPal', '****', '-', '-', $customer->id, PayPalExpressCheckoutType::UUID);

            $this->returnFromPayPal($customer, $invoice);
            $this->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => PayPalExpressCheckoutType::UUID]));
            // The setup token belongs to the customer who started it: only they may finish the setup.
            Cache::put('paypal_setup_token_'.sha1('SETUP-1'), $customer->id, now()->addDay());
            $this->get(route('gateways.source.return', ['gateway' => PayPalExpressCheckoutType::UUID, 'approval_token_id' => 'SETUP-1']));
            $this->post(route('front.payment-methods.add', ['gateway' => Gateway::firstWhere('uuid', PayPalExpressCheckoutType::UUID)]));
            rescue(fn () => $customer->payInvoiceWithPaymentMethod($invoice->fresh(), $source));

            $all = implode("\n", $logs->getArrayCopy());
            $this->assertStringNotContainsString('payer@example.com', $all);
            foreach (['processPayment', 'createPayment', 'sourceReturn', 'addSource', 'payInvoice'] as $operation) {
                $this->assertMatchesRegularExpression('/paypal_express_checkout.*'.$operation.'.*422/', $all);
            }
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
