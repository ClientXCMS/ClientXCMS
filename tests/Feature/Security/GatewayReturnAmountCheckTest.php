<?php

// The Stancer library calls curl unqualified from its namespace: this stand-in answers in its place, nothing leaves the process.

namespace Stancer\Http {
    if (! function_exists('Stancer\Http\curl_exec')) {
        function curl_exec($handle)
        {
            return json_encode(\Tests\Feature\Security\GatewayReturnAmountCheckTest::stancerAnswer(basename((string) parse_url(curl_getinfo($handle, CURLINFO_EFFECTIVE_URL), PHP_URL_PATH))));
        }
    }
}

namespace Tests\Feature\Security {

    use App\Events\Core\Invoice\InvoiceCompleted;
    use App\Models\Account\Customer;
    use App\Models\Billing\Gateway;
    use App\Models\Billing\Invoice;
    use App\Models\Billing\InvoiceItem;
    use App\Models\Billing\InvoiceLog;
    use App\Services\Core\LocaleService;
    use Database\Seeders\EmailTemplateSeeder;
    use Database\Seeders\GatewaySeeder;
    use Illuminate\Database\Events\QueryExecuted;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Event;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Facades\Log;
    use Illuminate\Support\Facades\URL;
    use Illuminate\Testing\TestResponse;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\TestWith;
    use Tests\Fixtures\ReopensInvoice;
    use Tests\Fixtures\SetsEnvironment;
    use Tests\TestCase;

    class GatewayReturnAmountCheckTest extends TestCase
    {
        use RefreshDatabase;
        use ReopensInvoice;
        use SetsEnvironment;

        public static array $stancerPayment = [];

        /** @var array<string, array> */
        public static array $stancerPayments = [];

        public static ?\Closure $onStancerAnswer = null;

        private string $openedPage = '';

        private bool $otherPagePaid = false;

        protected function setUp(): void
        {
            parent::setUp();
            [self::$stancerPayment, self::$stancerPayments, self::$onStancerAnswer] = [[], [], null];
            $this->putEnvironment([
                'SUMUP_API_KEY' => 'sup_test_key', 'SUMUP_MERCHANT_CODE' => 'MC_TEST',
                'SQUARE_ACCESS_TOKEN' => 'sq_test_token', 'SQUARE_LOCATION_ID' => 'LOC_TEST',
                'STANCER_SECRET_KEY' => 'stest_'.str_repeat('a', 24), 'STANCER_PUBLIC_KEY' => 'ptest_'.str_repeat('a', 24),
            ]);
            $this->seed(GatewaySeeder::class);
            $this->seed(EmailTemplateSeeder::class);
            foreach (['sumup', 'square', 'stancer'] as $uuid) {
                Gateway::updateOrCreate(['uuid' => $uuid], ['name' => $uuid, 'status' => 'active']);
            }
            Cache::forget('gateways');
            Http::preventStrayRequests();
            Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        }

        public static function stancerAnswer(string $payment): array
        {
            self::$onStancerAnswer && (self::$onStancerAnswer)();

            return self::$stancerPayments[$payment] ?? self::$stancerPayment;
        }

        public static function payments(): array
        {
            $cases = [];
            foreach (['sumup', 'square', 'stancer'] as $gateway) {
                $cases[$gateway.', amount of the invoice'] = [$gateway, 10000, 'EUR', true];
                $cases[$gateway.', another amount'] = [$gateway, 1200, 'EUR', false];
                $cases[$gateway.', another currency'] = [$gateway, 10000, 'USD', false];
            }

            return $cases;
        }

        #[DataProvider('payments')]
        public function test_a_payment_settles_the_invoice_of_its_amount_and_currency(string $gateway, int $amountMinor, string $currency, bool $settles): void
        {
            $invoice = $this->invoice($gateway);
            $this->fakePayment($gateway, $amountMinor, $currency);
            Log::spy();

            $response = $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]));

            $response->assertRedirect(route('front.invoices.show', $invoice));
            $this->assertSame($settles ? Invoice::STATUS_PAID : Invoice::STATUS_PENDING, $invoice->fresh()->status);
            if ($settles) {
                $response->assertSessionMissing('error');
                $this->assertSame(0, $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->count());

                return;
            }
            $response->assertSessionHas('error', __('store.checkout.payment_to_check'));
            Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ($context['invoice_id'] ?? null) === $invoice->id
                && filled($context['external_id'] ?? null) && strcasecmp((string) ($context['currency'] ?? ''), $currency) === 0
                && (int) round($context['amount'] * 100) === $amountMinor)->once();
        }

        #[TestWith(['sumup'])]
        #[TestWith(['square'])]
        #[TestWith(['stancer'])]
        public function test_a_payment_settles_once_an_invoice_whose_last_payment_failed(string $gateway): void
        {
            Event::fake([InvoiceCompleted::class]);
            $invoice = $this->invoice($gateway, Invoice::STATUS_FAILED);
            $this->fakePayment($gateway, 10000, 'EUR');

            $this->comeBack($invoice);
            $this->comeBack($invoice);

            $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
            Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
        }

        #[TestWith(['sumup', Invoice::STATUS_REFUNDED])]
        #[TestWith(['sumup', Invoice::STATUS_CANCELLED])]
        #[TestWith(['square', Invoice::STATUS_REFUNDED])]
        #[TestWith(['square', Invoice::STATUS_CANCELLED])]
        #[TestWith(['stancer', Invoice::STATUS_REFUNDED])]
        #[TestWith(['stancer', Invoice::STATUS_CANCELLED])]
        public function test_a_closed_invoice_stays_closed_when_the_payer_returns(string $gateway, string $status): void
        {
            $invoice = $this->invoice($gateway, $status);
            $this->fakePayment($gateway, 10000, 'EUR');

            foreach (range(1, 2) as $ignored) {
                $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing(['success', 'error', 'warning']);
            }

            $this->assertSame([$status, null, 'pay_1'], [$invoice->fresh()->status, $invoice->fresh()->paid_at, $invoice->fresh()->external_id]);
            $this->assertEquals($status === Invoice::STATUS_REFUNDED ? [] : [['gateway' => $gateway, 'external_id' => $gateway === 'sumup' ? 'txn_1' : 'pay_1', 'amount' => '100.00', 'currency' => 'EUR']],
                $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->get()->pluck('context')->all());
        }

        #[TestWith([['paid_at' => '2026-01-01 00:00:00']])]
        #[TestWith([['paymethod' => 'stripe']])]
        public function test_only_the_payment_a_cancelled_invoice_waited_for_is_read_again(array $attributes): void
        {
            $invoice = $this->invoice('square', Invoice::STATUS_CANCELLED);
            $invoice->forceFill($attributes)->saveQuietly();
            $this->fakePayment('square', 10000, 'EUR');

            $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']))->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame(0, $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->count());
        }

        public function test_the_payer_reads_a_cancelled_invoice_when_the_gateway_does_not_answer(): void
        {
            $invoice = $this->invoice('stancer', Invoice::STATUS_CANCELLED);
            $this->putEnvironment(['STANCER_SECRET_KEY' => null]);

            $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing(['success', 'error', 'warning']);
        }

        public function test_a_cancelled_invoice_stays_cancelled_when_stancer_refused_the_payment(): void
        {
            $invoice = $this->invoice('stancer', Invoice::STATUS_CANCELLED);
            self::$stancerPayment = ['id' => 'pay_1', 'status' => 'refused', 'amount' => 10000, 'currency' => 'eur'];

            $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        }

        public function test_the_history_of_a_cancelled_invoice_tells_no_page_left(): void
        {
            $invoice = $this->invoice('stancer', Invoice::STATUS_CANCELLED);
            self::$stancerPayment = ['id' => 'pay_1', 'status' => 'expired', 'amount' => 10000, 'currency' => 'eur'];

            $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame(0, $invoice->logs()->count());
        }

        public function test_the_payer_of_an_invoice_with_an_earlier_payment_to_check_reads_that_it_is_paid(): void
        {
            $invoice = $this->invoice('square');
            $invoice->recordMismatchedPayment('pi_1', 12, 'EUR', 'stripe');
            $this->fakePayment('square', 10000, 'EUR');

            $this->comeBack($invoice)->assertSessionHas('success')->assertSessionMissing('error');

            $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        }

        /** Staff can cancel a paid invoice, then set it to failed or to pending. */
        #[TestWith([Invoice::STATUS_FAILED])]
        #[TestWith([Invoice::STATUS_PENDING])]
        public function test_the_payment_of_an_invoice_that_staff_reopened_counts_once(string $status): void
        {
            $invoice = $this->invoice('square', Invoice::STATUS_PAID);
            $this->reopen($invoice, ['status' => $status]);
            $this->fakePayment('square', 10000, 'EUR');

            $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing('success');
            $this->assertSame($status, $invoice->fresh()->status);

            Http::fake([
                '*/online-checkout/payment-links' => Http::response(['payment_link' => ['id' => 'pay_2', 'url' => 'https://example.com/pay']]),
                '*/online-checkout/payment-links/pay_2' => Http::response(['payment_link' => ['id' => 'pay_2', 'order_id' => 'ord_1']]),
            ]);
            $this->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'square']))->assertRedirect('https://example.com/pay');
            $this->comeBack($invoice);
            $this->assertSame([Invoice::STATUS_PAID, 'pay_2'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);
        }

        #[TestWith(['sumup', 'txn_1'])]
        #[TestWith(['square', 'pay_1'])]
        #[TestWith(['stancer', 'pay_1'])]
        #[TestWith(['stripe', 'pi_1'])]
        public function test_the_return_of_a_payment_already_counted_leaves_a_reopened_invoice_to_pay(string $gateway, string $payment): void
        {
            Event::fake([InvoiceCompleted::class]);
            $invoice = $this->invoice('balance');
            if ($gateway === 'stripe') {
                Gateway::updateOrCreate(['uuid' => 'stripe'], ['name' => 'stripe', 'status' => 'active']);
                $invoice->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete();
            } else {
                $this->openPage($invoice, $gateway, 'pay_1');
                $this->fakePayment($gateway, 10000, 'EUR');
                $this->returnFrom($invoice, $gateway);
            }
            $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($invoice->fresh()->only('status', 'external_id')));
            $this->reopen($invoice);

            foreach (range(1, 2) as $ignored) {
                $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing('success');
            }

            $this->assertSame([Invoice::STATUS_PENDING, $payment], array_values($invoice->fresh()->only('status', 'external_id')));
            $this->assertSame(0, $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->count());
            Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
        }

        #[TestWith([null])]
        #[TestWith(['canceled'])]
        #[TestWith(['expired'])]
        public function test_an_invoice_waits_for_the_payer_who_left_stancer_without_paying(?string $status): void
        {
            $invoice = $this->invoice('stancer');
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);
            self::$stancerPayment = array_filter(['id' => 'pay_1', 'status' => $status, 'amount' => 10000, 'currency' => 'eur']);

            foreach (range(1, 2) as $ignored) {
                $this->comeBack($invoice)->assertSessionHas('warning', __('store.checkout.payment_not_completed'));
            }

            $this->assertSame([['gateway' => 'stancer']], $invoice->logs()->where('status', InvoiceLog::PAYMENT_LEFT)->get()->pluck('context')->all());
            $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
            $this->assertNull($invoice->items()->sole()->cancelled_at);
        }

        #[TestWith(['refused'])]
        #[TestWith(['failed'])]
        public function test_a_payment_that_stancer_refused_fails_the_invoice(string $status): void
        {
            $invoice = $this->invoice('stancer');
            self::$stancerPayment = ['id' => 'pay_1', 'status' => $status, 'amount' => 10000, 'currency' => 'eur'];

            $this->comeBack($invoice)->assertSessionMissing('warning');

            $this->assertSame(Invoice::STATUS_FAILED, $invoice->fresh()->status);
        }

        public static function references(): array
        {
            return ['sumup' => ['sumup', 'txn_1'], 'square' => ['square', 'pay_1'], 'stancer' => ['stancer', 'pay_1']];
        }

        #[DataProvider('references')]
        public function test_a_payment_that_does_not_match_is_written_once_however_often_the_payer_returns(string $gateway, string $reference): void
        {
            $invoice = $this->invoice($gateway);
            $this->fakePayment($gateway, 1200, 'USD');
            $locked = false;
            $writes = [];
            DB::listen(function (QueryExecuted $query) use (&$locked, &$writes) {
                $locked = $locked || (str_contains($query->sql, '`invoices`') && str_ends_with($query->sql, 'for update'));
                if (str_starts_with($query->sql, 'insert into `invoice_logs`')) {
                    $writes[] = $locked;
                }
            });

            foreach (range(1, 2) as $ignored) {
                $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]));
            }

            $this->assertEquals([['payment_mismatch', ['gateway' => $gateway, 'external_id' => $reference, 'amount' => '12.00', 'currency' => 'USD']]],
                $invoice->logs()->get()->map(fn (InvoiceLog $log) => [$log->status, $log->context])->all());
            $this->assertSame([true], $writes, 'two returns at once wait for each other');
        }

        public function test_each_payment_that_does_not_match_has_its_own_line(): void
        {
            $invoice = $this->invoice('sumup');

            foreach (['txn_1', 'txn_2', 'txn_1'] as $reference) {
                $invoice->recordMismatchedPayment($reference, 12.0, 'EUR');
            }

            $this->assertSame(['txn_1', 'txn_2'], $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->orderBy('id')->get()->pluck('context.external_id')->all());
        }

        public function test_the_invoice_history_shows_the_payment_to_check(): void
        {
            $invoice = $this->invoice('sumup');
            $this->fakePayment('sumup', 1200, 'USD');
            $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'sumup']));

            $page = $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], ['admin.show_invoices'])->assertOk();
            foreach (['txn_1', '12.00', 'USD'] as $value) {
                $page->assertSeeInOrder(['Paiement reçu non appliqué', $value]);
            }
        }

        public static function squareLinks(): array
        {
            return [
                'the amount an earlier link asked for' => [19.99, 1998, 'EUR', true],
                'every cent of the invoice' => [19.99, 1999, 'EUR', true],
                'less than any link asked for' => [19.99, 1997, 'EUR', false],
                'another currency' => [19.99, 1998, 'USD', false],
                'one cent less than every link asked for' => [100.00, 9999, 'EUR', false],
            ];
        }

        #[DataProvider('squareLinks')]
        public function test_square_settles_an_invoice_for_the_amount_its_link_asked_for(float $total, int $amountMinor, string $currency, bool $settles): void
        {
            $invoice = $this->invoice('square');
            $invoice->forceFill(['subtotal' => $total, 'total' => $total])->saveQuietly();
            $this->fakePayment('square', $amountMinor, $currency);

            $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']));

            $this->assertSame($settles ? Invoice::STATUS_PAID : Invoice::STATUS_PENDING, $invoice->fresh()->status);
            $this->assertSame($settles ? 0 : 1, $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->count());
        }

        public function test_square_is_asked_for_every_cent_of_the_invoice(): void
        {
            $invoice = $this->invoice('square');
            $invoice->forceFill(['subtotal' => 19.99, 'total' => 19.99])->saveQuietly();
            Http::fake(['*/online-checkout/payment-links' => Http::response(['payment_link' => ['id' => 'pl_2', 'url' => 'https://example.com/pay']])]);

            $this->actingAs($invoice->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'square']))
                ->assertRedirect('https://example.com/pay');

            Http::assertSent(fn ($request) => data_get($request->data(), 'quick_pay.price_money') === ['amount' => 1999, 'currency' => 'EUR']);
        }

        /** Each page the customer opens keeps the reference of its payment. */
        private function openPage(Invoice $invoice, string $gateway, string $reference): void
        {
            $this->openedPage = $reference;
            Http::fake([
                '*/online-checkout/payment-links' => fn () => Http::response(['payment_link' => ['id' => $this->openedPage, 'url' => 'https://example.com/pay']]),
                '*/v0.1/checkouts' => fn () => Http::response(['id' => $this->openedPage]),
            ]);
            self::$stancerPayment = ['id' => $reference];
            $invoice->customer->attachMetadata('test_stancer_id', 'cust_1');
            // Stancer only accepts a return address in HTTPS.
            URL::forceScheme('https');
            $this->actingAs($invoice->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => $gateway]))->assertRedirect();
            $this->assertSame([$gateway, $reference], array_values($invoice->fresh()->only('paymethod', 'external_id')));
        }

        private function returnFrom(Invoice $invoice, string $gateway): TestResponse
        {
            return $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]));
        }

        private function unapplied(Invoice $invoice): array
        {
            return $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->get()->map(fn (InvoiceLog $log) => [$log->context['gateway'], $log->context['external_id'], $log->context['amount'], $log->context['currency']])->all();
        }

        #[DataProvider('references')]
        public function test_a_payment_made_after_another_gateway_was_chosen_settles_the_invoice(string $gateway, string $payment): void
        {
            Event::fake([InvoiceCompleted::class]);
            $other = $gateway === 'square' ? 'stancer' : 'square';
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $this->openPage($invoice, $other, 'other_1');
            $this->fakePayment($gateway, 10000, 'EUR');

            $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionHas('success', __('store.checkout.success'))->assertSessionMissing(['error', 'warning']);
            $this->returnFrom($invoice, $gateway)->assertSessionMissing(['error', 'warning']);

            $this->assertSame([Invoice::STATUS_PAID, $gateway, $payment], array_values($invoice->fresh()->only('status', 'paymethod', 'external_id')));
            $this->assertSame([], $this->unapplied($invoice));

            $this->otherPage(paid: true);
            foreach (range(1, 2) as $ignored) {
                $this->returnFrom($invoice, $other)->assertRedirect(route('front.invoices.show', $invoice));
            }

            $this->assertSame([[$other, 'other_1', '100.00', 'EUR']], $this->unapplied($invoice));
            $this->assertSame([Invoice::STATUS_PAID, $gateway, $payment], array_values($invoice->fresh()->only('status', 'paymethod', 'external_id')));
            Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
        }

        #[DataProvider('references')]
        public function test_a_payment_of_another_amount_on_an_earlier_page_leaves_the_invoice_to_pay(string $gateway, string $payment): void
        {
            $other = $gateway === 'square' ? 'stancer' : 'square';
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $this->openPage($invoice, $other, 'other_1');
            $this->fakePayment($gateway, 1200, 'EUR');

            $this->returnFrom($invoice, $gateway)->assertSessionMissing(['success', 'error', 'warning']);

            $this->assertSame([Invoice::STATUS_PENDING, $other, 'other_1'], array_values($invoice->fresh()->only('status', 'paymethod', 'external_id')));
            $this->assertSame([$payment], $invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->get()->pluck('context.external_id')->all());
        }

        /** Both pages of a gateway are read when the customer comes back. */
        #[TestWith([true])]
        #[TestWith([false])]
        public function test_the_first_of_two_pages_settles_the_invoice_whatever_became_of_the_last_one(bool $both): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, 'stancer', 'pay_1');
            $this->openPage($invoice, 'stancer', 'other_1');
            self::$stancerPayments = ['pay_1' => ['id' => 'pay_1', 'status' => 'captured', 'amount' => 10000, 'currency' => 'eur']];
            $both && $this->otherPage(paid: true);
            $both || self::$stancerPayments['other_1'] = ['id' => 'other_1', 'status' => 'expired', 'amount' => 10000, 'currency' => 'eur'];

            $this->returnFrom($invoice, 'stancer')->assertSessionHas('success', __('store.checkout.success'))->assertSessionMissing('warning');

            $this->assertSame([Invoice::STATUS_PAID, 'stancer', 'pay_1'], array_values($invoice->fresh()->only('status', 'paymethod', 'external_id')));
            $this->assertSame($both ? [['stancer', 'other_1', '100.00', 'EUR']] : [], $this->unapplied($invoice));
            $this->assertSame(0, $invoice->logs()->where('status', InvoiceLog::PAYMENT_LEFT)->count());
        }

        #[TestWith(['refused'])]
        #[TestWith(['failed'])]
        #[TestWith(['expired'])]
        public function test_an_unpaid_earlier_page_leaves_the_invoice_to_the_last_one(string $status): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, 'stancer', 'pay_1');
            $this->openPage($invoice, 'stancer', 'other_1');
            self::$stancerPayments = ['pay_1' => ['id' => 'pay_1', 'status' => $status, 'amount' => 10000, 'currency' => 'eur']];
            $this->otherPage(paid: true);

            $this->returnFrom($invoice, 'stancer')->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame([Invoice::STATUS_PAID, 'other_1'], array_values($invoice->fresh()->only('status', 'external_id')));
            $this->assertSame(0, $invoice->logs()->whereIn('status', [InvoiceLog::PAYMENT_LEFT, ...InvoiceLog::PAYMENTS_TO_CHECK])->count());
        }

        public function test_a_refused_payment_leaves_an_invoice_paid_meanwhile(): void
        {
            $invoice = $this->invoice('stancer');
            self::$stancerPayment = ['id' => 'pay_1', 'status' => 'refused', 'amount' => 10000, 'currency' => 'eur'];
            self::$onStancerAnswer = fn () => $invoice->fresh()->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete();

            $this->comeBack($invoice)->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame([Invoice::STATUS_PAID, 'pi_1'], array_values($invoice->fresh()->only('status', 'external_id')));
        }

        #[DataProvider('references')]
        public function test_a_payment_made_after_the_invoice_was_paid_is_told_to_staff(string $gateway, string $payment): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $invoice->fresh()->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete();
            $this->fakePayment($gateway, 10000, 'EUR');

            $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing(['success', 'error', 'warning']);

            $this->assertSame([[$gateway, $payment, '100.00', 'EUR']], $this->unapplied($invoice));
            $this->assertSame([Invoice::STATUS_PAID, 'stripe', 'pi_1'], array_values($invoice->fresh()->only('status', 'paymethod', 'external_id')));
        }

        public static function paymentsDuringTheReturn(): array
        {
            $cases = [];
            foreach (['sumup' => 'txn_1', 'square' => 'pay_1'] as $gateway => $payment) {
                $cases[$gateway.', the same payment'] = [$gateway, $gateway, $payment, 'success'];
                $cases[$gateway.', another payment'] = [$gateway, 'stripe', 'pi_1', 'error'];
            }

            return $cases;
        }

        /** The payer can open the return address twice at once, or pay another way at the same time. */
        #[DataProvider('paymentsDuringTheReturn')]
        public function test_the_payer_reads_what_became_of_the_payment_of_the_page(string $gateway, string $settledBy, string $payment, string $notice): void
        {
            $invoice = $this->invoice($gateway);
            $settle = function () use ($invoice, $settledBy, $payment) {
                $invoice->fresh()->fill(['paymethod' => $settledBy, 'external_id' => $payment])->complete();
            };
            Http::fake([
                '*/v0.1/checkouts/pay_1' => function () use ($settle) {
                    $settle();

                    return Http::response(['id' => 'pay_1', 'status' => 'PAID', 'amount' => 100, 'currency' => 'EUR', 'transaction_id' => 'txn_1']);
                },
                '*/online-checkout/payment-links/pay_1' => function () use ($settle) {
                    $settle();

                    return Http::response(['payment_link' => ['id' => 'pay_1', 'order_id' => 'ord_1']]);
                },
                '*/orders/ord_1' => Http::response(['order' => ['id' => 'ord_1', 'state' => 'COMPLETED', 'total_money' => ['amount' => 10000, 'currency' => 'EUR']]]),
            ]);

            $this->comeBack($invoice)->assertSessionHas($notice)->assertSessionMissing($notice === 'error' ? 'success' : 'error');

            $this->assertCount($notice === 'error' ? 1 : 0, $this->unapplied($invoice));
            $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($invoice->fresh()->only('status', 'external_id')));
        }

        #[DataProvider('references')]
        public function test_the_payment_that_settled_the_invoice_is_not_told_again(string $gateway): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $this->fakePayment($gateway, 10000, 'EUR');

            foreach (range(1, 2) as $ignored) {
                $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice));
            }

            $this->assertSame([Invoice::STATUS_PAID, []], [$invoice->fresh()->status, $this->unapplied($invoice)]);
        }

        public static function checkedPayments(): array
        {
            $cases = [];
            foreach (self::references() as [$gateway, $payment]) {
                $cases[$gateway.', the same page'] = [$gateway, $payment, false];
                $cases[$gateway.', a new page'] = [$gateway, $payment, true];
            }

            return $cases;
        }

        #[DataProvider('checkedPayments')]
        public function test_a_payment_that_staff_checked_leaves_a_reopened_invoice_to_pay(string $gateway, string $payment, bool $newPage): void
        {
            Event::fake([InvoiceCompleted::class]);
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $invoice->fresh()->cancel();
            $this->fakePayment($gateway, 10000, 'EUR');
            $this->returnFrom($invoice, $gateway);
            $this->assertSame([[$gateway, $payment, '100.00', 'EUR']], $this->unapplied($invoice));
            $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->sole()->markAsChecked($this->createAdminModel());
            $this->reopen($invoice);
            if ($newPage) {
                self::$stancerPayments['pay_1'] = self::$stancerPayment;
                $this->openPage($invoice, $gateway, 'other_1');
                $this->otherPage(paid: false);
            }

            foreach (range(1, 2) as $ignored) {
                $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing('success');
            }

            $this->assertSame([Invoice::STATUS_PENDING, null], array_values($invoice->fresh()->only('status', 'paid_at')));
            $this->assertCount(1, $this->unapplied($invoice));
            Event::assertNotDispatched(InvoiceCompleted::class);
            if ($newPage) {
                $this->otherPage(paid: true);
                $this->returnFrom($invoice, $gateway);
                $this->assertSame([Invoice::STATUS_PAID, 'other_1'], array_values($invoice->fresh()->only('status', 'external_id')));
            }
        }

        private function otherPage(bool $paid): void
        {
            $this->otherPagePaid = $paid;
            self::$stancerPayments['other_1'] = ['id' => 'other_1', 'status' => $paid ? 'captured' : 'expired', 'amount' => 10000, 'currency' => 'eur'];
            Http::fake([
                '*/v0.1/checkouts/other_1' => fn () => Http::response(['id' => 'other_1', 'status' => $this->otherPagePaid ? 'PAID' : 'PENDING', 'amount' => 100, 'currency' => 'EUR']),
                '*/online-checkout/payment-links/other_1' => Http::response(['payment_link' => ['id' => 'other_1', 'order_id' => 'other_order']]),
                '*/orders/other_order' => fn () => Http::response(['order' => ['state' => $this->otherPagePaid ? 'COMPLETED' : 'OPEN', 'total_money' => ['amount' => 10000, 'currency' => 'EUR']]]),
            ]);
        }

        /** Its page can still be open when staff delete the invoice. */
        #[DataProvider('references')]
        public function test_a_payment_made_after_the_invoice_was_deleted_is_told_to_staff(string $gateway, string $payment): void
        {
            Event::fake([InvoiceCompleted::class]);
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $invoice->fresh()->delete();
            $this->fakePayment($gateway, 10000, 'EUR');

            $this->actingAs(Customer::factory()->create())->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]))->assertForbidden();
            $this->assertSame([], $this->unapplied($invoice));
            foreach (range(1, 2) as $ignored) {
                $this->returnFrom($invoice, $gateway)->assertNotFound()->assertSessionMissing(['success', 'error', 'warning']);
            }

            $this->assertSame([[$gateway, $payment, '100.00', 'EUR']], $this->unapplied($invoice));
            $stored = Invoice::withTrashed()->find($invoice->id);
            $this->assertSame([true, Invoice::STATUS_PENDING, null], [$stored->trashed(), $stored->status, $stored->paid_at]);
            Event::assertNotDispatched(InvoiceCompleted::class);
        }

        #[TestWith(['balance'])]
        #[TestWith(['none'])]
        public function test_the_return_address_of_a_deleted_invoice_settles_nothing(string $gateway): void
        {
            Gateway::updateOrCreate(['uuid' => $gateway], ['name' => $gateway, 'status' => 'active']);
            $invoice = $this->invoice('balance');
            $invoice->customer->update(['balance' => 100]);
            $invoice->update(['paymethod' => $gateway] + ($gateway === 'none' ? ['total' => 0] : []));
            $invoice->delete();

            $this->returnFrom($invoice, $gateway)->assertNotFound();

            $this->assertSame([Invoice::STATUS_PENDING, 100.0], [Invoice::withTrashed()->find($invoice->id)->status, (float) $invoice->customer->fresh()->balance]);
        }

        #[TestWith([['status' => 'hidden']])]
        #[TestWith([['minimal_amount' => 500]])]
        public function test_a_payment_made_before_the_gateway_was_closed_settles_the_invoice(array $settings): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, 'square', 'pay_1');
            Gateway::where('uuid', 'square')->update($settings);
            $this->fakePayment('square', 10000, 'EUR');

            $this->returnFrom($invoice, 'square')->assertRedirect(route('front.invoices.show', $invoice))->assertSessionHas('success')->assertSessionMissing('error');

            $this->assertSame([[], Invoice::STATUS_PAID], [$this->unapplied($invoice), $invoice->fresh()->status]);
        }

        #[TestWith(['stancer', 'refused'])]
        #[TestWith(['stancer', 'expired'])]
        #[TestWith(['sumup', 'FAILED'])]
        #[TestWith(['square', 'OPEN'])]
        public function test_an_unpaid_page_of_another_gateway_changes_nothing(string $gateway, string $status): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, $gateway, 'pay_1');
            $this->openPage($invoice, $gateway === 'square' ? 'sumup' : 'square', 'pay_2');
            self::$stancerPayment = ['id' => 'pay_1', 'status' => $status, 'amount' => 10000, 'currency' => 'eur'];
            Http::fake([
                '*/v0.1/checkouts/pay_1' => Http::response(['id' => 'pay_1', 'status' => $status, 'amount' => 100, 'currency' => 'EUR']),
                '*/online-checkout/payment-links/pay_1' => Http::response(['payment_link' => ['id' => 'pay_1', 'order_id' => 'ord_1']]),
                '*/orders/ord_1' => Http::response(['order' => ['state' => $status, 'total_money' => ['amount' => 10000, 'currency' => 'EUR']]]),
            ]);
            $lines = $invoice->logs()->count();

            $this->returnFrom($invoice, $gateway)->assertRedirect(route('front.invoices.show', $invoice))->assertSessionMissing(['success', 'error', 'warning']);

            $this->assertSame([Invoice::STATUS_PENDING, 'pay_2', $lines], [$invoice->fresh()->status, $invoice->fresh()->external_id, $invoice->logs()->count()]);
        }

        public function test_only_who_may_pay_the_invoice_has_its_payments_read(): void
        {
            $invoice = $this->invoice('balance');
            $this->openPage($invoice, 'square', 'pay_1');
            $invoice->fresh()->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete();
            $this->fakePayment('square', 10000, 'EUR');

            $this->actingAs(Customer::factory()->create())->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'square']))->assertForbidden();

            $this->assertSame([], $this->unapplied($invoice));
            Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/pay_1'));
        }

        public function test_a_return_reads_the_last_pages_only(): void
        {
            $invoice = $this->invoice('stripe');
            foreach (range(1, 7) as $page) {
                InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'square', 'external_id' => 'page_'.$page]);
            }
            Http::fake(['*/online-checkout/payment-links/*' => Http::response([], 404)]);

            $this->returnFrom($invoice, 'square')->assertRedirect(route('front.invoices.show', $invoice));

            $this->assertSame(['page_7', 'page_6', 'page_5', 'page_4', 'page_3'], Http::recorded(fn ($request) => str_contains($request->url(), '/payment-links/'))->map(fn ($pair) => basename($pair[0]->url()))->values()->all());
        }

        private function comeBack(Invoice $invoice): TestResponse
        {
            return $this->actingAs($invoice->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $invoice->paymethod]));
        }

        private function invoice(string $gateway, string $status = Invoice::STATUS_PENDING): Invoice
        {
            return Invoice::factory()->create([
                'customer_id' => Customer::factory()->create()->id,
                'status' => $status,
                'currency' => 'EUR',
                'subtotal' => 100,
                'tax' => 0,
                'total' => 100,
                'paymethod' => $gateway,
                'external_id' => $gateway === 'balance' ? null : 'pay_1',
            ]);
        }

        private function fakePayment(string $gateway, int $amountMinor, string $currency): void
        {
            self::$stancerPayment = [];
            match ($gateway) {
                'sumup' => Http::fake(['*/v0.1/checkouts/pay_1' => Http::response(['id' => 'pay_1', 'status' => 'PAID', 'amount' => $amountMinor / 100, 'currency' => $currency, 'transaction_id' => 'txn_1'])]),
                'square' => Http::fake([
                    '*/online-checkout/payment-links/pay_1' => Http::response(['payment_link' => ['id' => 'pay_1', 'order_id' => 'ord_1']]),
                    '*/orders/ord_1' => Http::response(['order' => ['id' => 'ord_1', 'state' => 'COMPLETED', 'total_money' => ['amount' => $amountMinor, 'currency' => $currency]]]),
                ]),
                'stancer' => self::$stancerPayment = ['id' => 'pay_1', 'status' => 'captured', 'amount' => $amountMinor, 'currency' => strtolower($currency)],
            };
        }
    }
}
