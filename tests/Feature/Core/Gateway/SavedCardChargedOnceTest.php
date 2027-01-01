<?php

namespace Tests\Feature\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\StripeType;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Account\AccountDeletionService;
use App\Services\Billing\SavedPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Mollie\Api\MollieApiClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\MollieAccountStub;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\Fixtures\Gateway\StripeAccountStub;
use Tests\Fixtures\ReopensInvoice;
use Tests\TestCase;

/** Asked twice, a payment by a saved method is taken once. */
class SavedCardChargedOnceTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;
    use ReopensInvoice;

    private StripeAccountStub $stripe;

    private MollieAccountStub $mollie;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        [ScriptedGatewayType::$charges, ScriptedGatewayType::$answer, ScriptedGatewayType::$onCharge] = [[], 'paid', null];
        foreach (['STRIPE_PRIVATE_KEY' => 'sk_test_proof', 'STRIPE_PUBLIC_KEY' => 'pk_test_proof', 'MOLLIE_KEY' => 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM'] as $key => $value) {
            $this->setEnvValue($key, $value);
        }
        ApiRequestor::setHttpClient($this->stripe = new StripeAccountStub);
        $client = new MollieApiClient($this->mollie = new MollieAccountStub);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
        $this->invoice = $this->createInvoice(['paymethod' => 'balance']);
        $this->invoice->customer->attachMetadata('mollie_customer_id', 'cst_1');
    }

    private function charge(GatewayTypeInterface $gateway, string $card = 'card_1'): GatewayPayInvoiceResultDTO
    {
        return SavedPaymentService::charge(Invoice::find($this->invoice->id), $gateway, new PaymentMethodSourceDTO($card, 'visa', '4242', '12', '30', $this->invoice->customer_id, $gateway->uuid()));
    }

    private function assertPaidWith(string $payment): void
    {
        $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($this->invoice->fresh()->only('status', 'external_id')));
        $this->assertSame([$payment], $this->logged(InvoiceLog::PAID_INVOICE));
        $this->assertSame([], $this->logged(...InvoiceLog::PAYMENTS_TO_CHECK));
    }

    private function logged(string ...$status): array
    {
        return $this->invoice->logs()->whereIn('status', $status)->get()->map(fn (InvoiceLog $log) => $log->context['external_id'])->all();
    }

    public function test_a_second_request_during_the_charge_takes_nothing(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $second = null;
        ScriptedGatewayType::$onCharge = function () use (&$second) {
            ScriptedGatewayType::$onCharge = null;
            $second = $this->charge(new ScriptedGatewayType);
        };

        $first = $this->charge(new ScriptedGatewayType);

        $this->assertTrue($first->success);
        $this->assertSame(['warning', __('store.checkout.payment_in_progress')], $second->notice());
        $this->assertCount(1, ScriptedGatewayType::$charges);
        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    public function test_a_request_that_waited_for_the_first_payment_takes_nothing(): void
    {
        $waiting = Invoice::find($this->invoice->id);
        $this->charge(new ScriptedGatewayType);

        try {
            SavedPaymentService::charge($waiting, new ScriptedGatewayType, new PaymentMethodSourceDTO('card_1', 'visa', '4242', '12', '30', $waiting->customer_id, ScriptedGatewayType::UUID));
            $this->fail('A paid invoice was charged.');
        } catch (WrongPaymentException $e) {
            $this->assertSame(__('client.invoices.invoice_not_payable'), $e->getMessage());
        }

        $this->assertCount(1, ScriptedGatewayType::$charges);
    }

    public function test_a_failed_charge_lets_the_next_one_start(): void
    {
        ScriptedGatewayType::$answer = new \RuntimeException('unreachable');
        rescue(fn () => $this->charge(new ScriptedGatewayType), report: false);
        ScriptedGatewayType::$answer = 'paid';

        $this->assertTrue($this->charge(new ScriptedGatewayType)->success);
        $this->assertCount(2, ScriptedGatewayType::$charges);
    }

    public function test_a_refused_charge_is_left_to_its_caller(): void
    {
        ScriptedGatewayType::$answer = new WrongPaymentException('refused');

        $this->expectExceptionObject(ScriptedGatewayType::$answer);
        $this->charge(new ScriptedGatewayType);
    }

    #[TestWith(['card_1', 0])]
    #[TestWith(['card_2', 0])]
    #[TestWith(['card_1', 48])]
    public function test_a_stripe_payment_whose_answer_was_lost_settles_the_invoice_at_the_next_request(string $card, int $hours): void
    {
        $this->stripe->answers = false;
        $this->assertFalse($this->charge(new StripeType)->success);
        $this->assertSame(Invoice::STATUS_PENDING, $this->invoice->fresh()->status);
        $this->stripe->answers = true;
        $this->travel($hours)->hours();

        $this->assertTrue($this->charge(new StripeType, $card)->success);

        $this->assertCount(1, $this->stripe->charges);
        $this->assertPaidWith('pi_1');
    }

    public function test_a_stripe_payment_already_taken_for_another_total_is_told_to_staff(): void
    {
        $this->stripe->answers = false;
        $this->charge(new StripeType);
        $this->stripe->answers = true;
        Invoice::whereKey($this->invoice->id)->update(['total' => 80]);

        $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new StripeType)->notice());

        $this->assertCount(1, $this->stripe->charges);
        $this->assertSame([Invoice::STATUS_PENDING, ['pi_1']], [$this->invoice->fresh()->status, $this->logged(InvoiceLog::PAYMENT_MISMATCH)]);
    }

    /** Stripe may still be working on the first request: the same key cannot charge twice. */
    #[TestWith([1, 1])]
    #[TestWith([120, 2])]
    public function test_a_stripe_request_that_was_not_answered_is_sent_again_with_its_key(int $minutes, int $keys): void
    {
        $this->stripe->reachable = false;
        $this->charge(new StripeType);
        $this->stripe->reachable = true;
        $this->travel($minutes)->minutes();

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertCount($keys, array_unique($this->stripe->charges));
        $this->assertStringContainsString($this->invoice->uuid, $this->stripe->charges[0]);
        $this->assertPaidWith('pi_1');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_nothing_is_charged_while_stripe_does_not_tell_where_the_first_payment_stands(bool $answered): void
    {
        [$this->stripe->status, $this->stripe->answers] = ['processing', $answered];
        $this->charge(new StripeType);
        [$this->stripe->answers, $this->stripe->readable] = [true, false];
        $this->travel(2)->hours();

        $notice = $this->charge(new StripeType)->notice();

        $this->assertSame([1, Invoice::STATUS_PENDING, ['error', 'Too many requests']], [count($this->stripe->charges), $this->invoice->fresh()->status, $notice]);
    }

    #[TestWith(['invoice_uuid', 'another-invoice'])]
    #[TestWith(['attempt', '1'])]
    public function test_the_payment_of_another_request_does_not_settle_the_invoice(string $key, string $value): void
    {
        $this->stripe->reachable = false;
        $this->charge(new StripeType);
        $this->stripe->reachable = true;
        $metadata = ['invoice_uuid' => $this->invoice->uuid, 'attempt' => SavedPaymentService::unansweredAttempt($this->invoice, 'stripe')];
        $this->stripe->intents['other'] = ['id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 10000, 'currency' => 'eur', 'status' => 'succeeded', 'metadata' => [$key => $value] + $metadata];

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertPaidWith('pi_2');
    }

    public function test_a_declined_card_can_be_charged_again(): void
    {
        $this->stripe->status = 'declined';
        $this->assertSame(['error', 'Your card was declined.'], $this->charge(new StripeType)->notice());
        $this->travel(1)->seconds();
        $this->stripe->status = 'succeeded';

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertCount(2, array_unique($this->stripe->charges));
        $this->assertPaidWith('pi_1');
    }

    public function test_a_stripe_payment_in_progress_is_followed_until_it_settles_the_invoice(): void
    {
        $this->stripe->setStatus('processing');
        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['warning', __('store.checkout.payment_in_progress')], $this->charge(new StripeType)->notice());
        }
        $this->assertSame(['pi_1'], $this->logged(InvoiceLog::PENDING_INVOICE));
        $this->assertSame([Invoice::STATUS_PENDING, 'stripe', 'card_1'], array_values($this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
        $this->stripe->setStatus('succeeded');

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertCount(1, $this->stripe->charges);
        $this->assertPaidWith('pi_1');
    }

    public function test_a_card_is_charged_again_once_stripe_gave_up_the_first_payment(): void
    {
        $this->stripe->setStatus('processing');
        $this->charge(new StripeType);
        $this->stripe->setStatus('canceled');
        $this->stripe->status = 'succeeded';
        $this->travel(1)->seconds();

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertCount(2, $this->stripe->charges);
        $this->assertPaidWith('pi_2');
    }

    #[TestWith(['canceled'])]
    #[TestWith(['succeeded'])]
    public function test_the_answer_lost_after_a_first_payment_settles_the_invoice_at_the_next_request(string $first): void
    {
        $this->stripe->setStatus('processing');
        $this->charge(new StripeType);
        $this->stripe->setStatus($first);
        if ($first === 'succeeded') {
            $this->charge(new StripeType);
            $this->reopen($this->invoice);
        }
        [$this->stripe->status, $this->stripe->answers] = ['succeeded', false];
        $this->travel(1)->seconds();
        $this->assertFalse($this->charge(new StripeType)->success);
        $this->stripe->answers = true;
        $this->travel(48)->hours();

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertCount(2, $this->stripe->charges);
        $this->assertSame([Invoice::STATUS_PAID, 'pi_2'], array_values($this->invoice->fresh()->only('status', 'external_id')));
    }

    /** @return array<string, array> */
    public static function closings(): array
    {
        $cases = [];
        foreach (['pi_1' => StripeType::class, 'tr_1' => MollieType::class] as $payment => $gateway) {
            $cases[$gateway.', cancelled'] = [$gateway, $payment, fn (Invoice $invoice) => $invoice->cancel(), Invoice::STATUS_CANCELLED, 'error'];
            $cases[$gateway.', paid another way'] = [$gateway, $payment, fn (Invoice $invoice) => $invoice->fill(['paymethod' => 'paypal_method', 'external_id' => 'other_1'])->complete(), Invoice::STATUS_PAID, 'error'];
        }

        return $cases;
    }

    #[DataProvider('closings')]
    public function test_the_customer_is_told_what_became_of_an_invoice_closed_during_the_charge(string $gateway, string $payment, \Closure $close, string $status, string $notice): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->onCharge = $this->mollie->onCharge = fn () => $close($this->invoice->fresh());

        $this->assertSame([$notice, __('store.checkout.payment_to_check')], $this->charge(new $gateway)->notice());

        $this->assertSame([$status, [$payment]], [$this->invoice->fresh()->status, $this->logged(InvoiceLog::PAYMENT_NOT_APPLIED)]);
    }

    /** The notification of a gateway can come before its answer. */
    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_a_charge_announced_before_its_answer_is_told_as_paid(string $gateway, string $payment): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->onCharge = $this->mollie->onCharge = fn () => $this->invoice->fresh()->fill(['paymethod' => (new $gateway)->uuid(), 'external_id' => $payment])->complete();

        $this->assertSame(['success', __('admin.invoices.paidsuccess')], $this->charge(new $gateway)->notice());

        $this->assertPaidWith($payment);
    }

    /** An extension can name its payment on the invoice that it settled, and leave it to the core to store it. */
    public function test_the_reference_named_after_the_payment_is_stored(): void
    {
        $gateway = new class extends ScriptedGatewayType
        {
            public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
            {
                $invoice->complete();

                return new GatewayPayInvoiceResultDTO(true, 'paid', $invoice->fill(['external_id' => 'tr_1']), $sourceDTO);
            }
        };

        $this->charge($gateway);

        $this->assertPaidWith('tr_1');
    }

    /** @return array<string, array> */
    public static function answers(): array
    {
        $cases = [];
        foreach (self::closings() as $name => [$gateway, , $close]) {
            foreach (['processing' => 'open', 'succeeded' => 'paid', 'canceled' => 'failed'] as $stripe => $mollie) {
                $cases[$name.', '.$mollie] = [$gateway, $close, $stripe, $mollie];
            }
        }

        return $cases;
    }

    #[DataProvider('answers')]
    public function test_a_charge_leaves_the_payment_method_of_an_invoice_closed_meanwhile(string $gateway, \Closure $close, string $stripe, string $mollie): void
    {
        [$this->stripe->status, $this->mollie->status] = [$stripe, $mollie];
        $closed = [];
        $stored = fn () => $this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id', 'external_id');
        $this->stripe->onCharge = $this->mollie->onCharge = function () use ($close, &$closed, $stored) {
            $close($this->invoice->fresh());
            $closed = $stored();
        };

        $this->charge(new $gateway);

        $this->assertNotEmpty($closed);
        $this->assertSame($closed, $stored());
    }

    #[TestWith([StripeType::class, 'pi_2'])]
    #[TestWith([MollieType::class, 'tr_2'])]
    public function test_a_card_is_charged_again_for_an_invoice_reopened_after_its_payment(string $gateway, string $payment): void
    {
        $this->mollie->status = 'paid';
        $this->charge(new $gateway);
        $this->reopen($this->invoice);
        $this->travel(1)->seconds();

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($this->invoice->fresh()->only('status', 'external_id')));
    }

    public function test_a_mollie_debit_in_progress_is_followed_until_it_settles_the_invoice(): void
    {
        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['warning', __('store.checkout.payment_in_progress')], $this->charge(new MollieType)->notice());
        }
        $this->assertSame(['tr_1'], $this->logged(InvoiceLog::PENDING_INVOICE));
        $this->mollie->setStatus('paid');

        $this->assertTrue($this->charge(new MollieType)->success);

        $this->assertCount(1, $this->mollie->payments);
        $this->assertPaidWith('tr_1');
    }

    #[TestWith(['failed'])]
    #[TestWith(['canceled'])]
    #[TestWith(['expired'])]
    public function test_a_mandate_is_debited_again_once_mollie_gave_up_the_first_debit(string $status): void
    {
        $this->charge(new MollieType);
        $this->mollie->setStatus($status);
        $this->mollie->status = 'paid';
        $this->travel(1)->seconds();

        $this->assertTrue($this->charge(new MollieType)->success);

        $this->assertCount(2, $this->mollie->payments);
        $this->assertPaidWith('tr_2');
    }

    public function test_a_debit_that_mollie_refuses_at_once_is_not_announced_as_received(): void
    {
        $this->mollie->status = 'failed';

        $this->assertSame(['error', __('store.checkout.wrong_payment')], $this->charge(new MollieType)->notice());

        $this->assertSame([], $this->logged(InvoiceLog::PENDING_INVOICE));
    }

    #[TestWith(['paid', 0, 1])]
    #[TestWith(['paid', 48, 1])]
    #[TestWith(['open', 48, 1])]
    #[TestWith(['failed', 48, 2])]
    public function test_a_mollie_debit_whose_answer_was_lost_is_followed_at_the_next_request(string $status, int $hours, int $debits): void
    {
        $this->mollie->answers = false;
        $this->assertFalse($this->charge(new MollieType)->success);
        $this->mollie->answers = true;
        $this->mollie->setStatus($status);
        $this->mollie->status = 'paid';
        $this->travel($hours)->hours();

        $this->assertSame($status === 'open' ? 'warning' : 'success', $this->charge(new MollieType)->notice()[0]);

        $this->assertCount($debits, $this->mollie->payments);
        $this->assertSame($status === 'open' ? [] : ['tr_'.$debits], $this->logged(InvoiceLog::PAID_INVOICE));
        $this->assertSame($status === 'open' ? ['tr_1'] : [], $this->logged(InvoiceLog::PENDING_INVOICE));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_nothing_is_debited_while_mollie_does_not_tell_where_the_first_debit_stands(bool $answered): void
    {
        $this->mollie->answers = $answered;
        $this->charge(new MollieType);
        [$this->mollie->answers, $this->mollie->readable] = [true, false];
        $this->travel(48)->hours();

        $this->assertSame('error', $this->charge(new MollieType)->notice()[0]);

        $this->assertCount(1, $this->mollie->payments);
    }

    /** Mollie may still be working on the first request: the same key cannot debit twice. */
    #[TestWith([1, 1])]
    #[TestWith([120, 2])]
    public function test_a_mollie_request_that_was_not_answered_is_sent_again_with_its_key(int $minutes, int $keys): void
    {
        $this->mollie->status = 'paid';
        $this->mollie->reachable = false;
        $this->charge(new MollieType);
        $this->mollie->reachable = true;
        $this->travel($minutes)->minutes();

        $this->assertTrue($this->charge(new MollieType)->success);

        $this->assertCount($keys, array_unique($this->mollie->requests));
        $this->assertPaidWith('tr_1');
    }

    #[TestWith(['invoice_uuid', 'another-invoice'])]
    #[TestWith(['attempt', '1'])]
    public function test_the_mollie_debit_of_another_request_does_not_settle_the_invoice(string $key, string $value): void
    {
        $this->mollie->status = 'paid';
        $this->mollie->reachable = false;
        $this->charge(new MollieType);
        $this->mollie->reachable = true;
        $metadata = ['invoice_uuid' => $this->invoice->uuid, 'attempt' => SavedPaymentService::unansweredAttempt($this->invoice, 'mollie')];
        $this->mollie->payments['other'] = ['resource' => 'payment', 'id' => 'tr_1', 'status' => 'paid', 'paidAt' => now()->toIso8601String(), 'sequenceType' => 'recurring', 'amount' => ['currency' => 'EUR', 'value' => '100.00'], 'metadata' => [$key => $value] + $metadata];

        $this->assertTrue($this->charge(new MollieType)->success);

        $this->assertPaidWith('tr_2');
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_a_payment_of_the_previous_account_of_the_shop_does_not_hold_back_a_charge(string $gateway): void
    {
        InvoiceLog::log($this->invoice, InvoiceLog::PENDING_INVOICE, ['gateway' => (new $gateway)->uuid(), 'external_id' => 'tr_unknown']);
        $this->mollie->status = 'paid';

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    #[TestWith([StripeType::class, 'pi_2'])]
    #[TestWith([MollieType::class, 'tr_2'])]
    public function test_a_card_is_charged_again_once_staff_dealt_with_the_first_payment(string $gateway, string $second): void
    {
        [$this->stripe->status, $this->mollie->status] = ['processing', 'open'];
        $this->charge(new $gateway);
        Invoice::whereKey($this->invoice->id)->update(['total' => 80]);
        $this->stripe->setStatus('succeeded');
        $this->mollie->setStatus('paid');
        foreach (range(1, 2) as $ignored) {
            $this->assertFalse($this->charge(new $gateway)->success);
        }
        $this->travel(1)->seconds();
        $this->invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->markAsChecked($this->createAdminModel());

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([Invoice::STATUS_PAID, $second], array_values($this->invoice->fresh()->only('status', 'external_id')));
        $this->assertSame([$second], $this->logged(InvoiceLog::PAID_INVOICE));
    }

    #[TestWith([StripeType::class, 'pi_1', 'pi_2'])]
    #[TestWith([MollieType::class, 'tr_1', 'tr_2'])]
    public function test_a_charge_whose_answer_was_lost_no_longer_counts_once_staff_dealt_with_it(string $gateway, string $first, string $second): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->answers = $this->mollie->answers = false;
        $this->charge(new $gateway);
        $this->stripe->answers = $this->mollie->answers = true;
        $this->invoice->fresh()->cancel();
        $this->invoice->recordUnappliedPayment($first, 100, 'EUR', (new $gateway)->uuid());
        $this->invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->sole()->markAsChecked($this->createAdminModel());
        $this->reopen($this->invoice);
        $this->travel(1)->seconds();

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([Invoice::STATUS_PAID, $second], array_values($this->invoice->fresh()->only('status', 'external_id')));
    }

    /** The invoice was closed during its first charge, which waits for staff. */
    private function reopenedInvoice(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->onCharge = $this->mollie->onCharge = fn () => $this->invoice->fresh()->cancel();
        $this->charge(new $gateway);
        $this->stripe->onCharge = $this->mollie->onCharge = null;
        $this->reopen($this->invoice);
        $this->travel(1)->seconds();
    }

    private function payments(): int
    {
        return count($this->stripe->intents) + count($this->mollie->payments);
    }

    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_a_payment_that_waits_for_staff_settles_the_reopened_invoice(string $gateway, string $payment): void
    {
        $this->reopenedInvoice($gateway);
        $this->assertSame([$payment], $this->logged(InvoiceLog::PAYMENT_NOT_APPLIED));

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([Invoice::STATUS_PAID, $payment], array_values($this->invoice->fresh()->only('status', 'external_id')));
        $this->assertSame([1, [$payment]], [$this->payments(), $this->logged(InvoiceLog::PAID_INVOICE)]);

        $this->reopen($this->invoice);
        $this->assertTrue($this->charge(new $gateway)->success);
        $this->assertSame(2, $this->payments());
    }

    #[TestWith([StripeType::class, 'pi_2'])]
    #[TestWith([MollieType::class, 'tr_2'])]
    public function test_nothing_is_charged_until_staff_check_a_payment_of_another_amount(string $gateway, string $second): void
    {
        $this->reopenedInvoice($gateway);
        Invoice::whereKey($this->invoice->id)->update(['total' => 80]);

        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new $gateway)->notice());
        }
        $this->assertSame([1, Invoice::STATUS_PENDING], [$this->payments(), $this->invoice->fresh()->status]);

        $this->invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertTrue($this->charge(new $gateway)->success);
        $this->assertSame([2, $second], [$this->payments(), $this->invoice->fresh()->external_id]);
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_nothing_is_charged_until_staff_check_the_payment_of_another_gateway(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $this->invoice->recordUnappliedPayment('pay_1', 100, 'EUR', 'paypal_method');

        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new $gateway)->notice());
        }
        $this->assertSame([0, Invoice::STATUS_PENDING], [$this->payments(), $this->invoice->fresh()->status]);

        $this->invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertTrue($this->charge(new $gateway)->success);
        $this->assertSame([1, Invoice::STATUS_PAID], [$this->payments(), $this->invoice->fresh()->status]);
    }

    /** A gateway of an extension knows nothing of the payments that staff check. */
    #[TestWith(['stripe'])]
    #[TestWith([ScriptedGatewayType::UUID])]
    public function test_the_gateway_of_an_extension_is_not_asked_until_staff_checked_the_payment(string $receivedBy): void
    {
        $this->invoice->recordUnappliedPayment('pay_1', 100, 'EUR', $receivedBy);
        $before = $this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id', 'external_id');

        $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new ScriptedGatewayType)->notice());
        $this->assertSame([[], $before], [ScriptedGatewayType::$charges, $this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id', 'external_id')]);

        $this->invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertTrue($this->charge(new ScriptedGatewayType)->success);
        $this->assertCount(1, ScriptedGatewayType::$charges);
    }

    public function test_the_payment_of_another_gateway_that_settled_the_invoice_does_not_hold_back_a_charge(): void
    {
        $this->invoice->recordUnappliedPayment('pay_1', 100, 'EUR', 'paypal_method');
        $this->assertTrue($this->invoice->fresh()->fill(['paymethod' => 'paypal_method', 'external_id' => 'pay_1'])->complete());
        $this->reopen($this->invoice);

        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertSame(1, $this->payments());
    }

    /** @return array<string, array> */
    public static function moneyGivenBack(): array
    {
        return [
            'stripe, whole' => [StripeType::class, '100.00', 'amountRefunded'],
            'stripe, part' => [StripeType::class, '40.00', 'amountRefunded'],
            'mollie, whole' => [MollieType::class, '100.00', 'amountRefunded'],
            'mollie, part' => [MollieType::class, '40.00', 'amountRefunded'],
            'mollie, charged back' => [MollieType::class, '100.00', 'amountChargedBack'],
        ];
    }

    private function giveBack(string $amount, string $field = 'amountRefunded'): void
    {
        $this->stripe->refunded = (int) ((float) $amount * 100);
        $this->mollie->payments = array_map(fn (array $payment) => [$field => ['currency' => 'EUR', 'value' => $amount]] + $payment, $this->mollie->payments);
    }

    #[DataProvider('moneyGivenBack')]
    public function test_nothing_is_charged_until_staff_check_a_payment_that_was_given_back(string $gateway, string $amount, string $field): void
    {
        $this->reopenedInvoice($gateway);
        $this->giveBack($amount, $field);

        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new $gateway)->notice());
        }
        $this->assertSame([1, Invoice::STATUS_PENDING], [$this->payments(), $this->invoice->fresh()->status]);

        $this->invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertTrue($this->charge(new $gateway)->success);
        $this->assertSame([2, Invoice::STATUS_PAID], [$this->payments(), $this->invoice->fresh()->status]);
    }

    #[TestWith([StripeType::class, true])]
    #[TestWith([StripeType::class, false])]
    #[TestWith([MollieType::class, true])]
    #[TestWith([MollieType::class, false])]
    public function test_a_payment_given_back_before_it_settled_the_invoice_leaves_it_to_pay(string $gateway, bool $answered): void
    {
        [$this->stripe->status, $this->mollie->status] = $answered ? ['processing', 'open'] : ['succeeded', 'paid'];
        $this->stripe->answers = $this->mollie->answers = $answered;
        $this->charge(new $gateway);
        $this->stripe->answers = $this->mollie->answers = true;
        $this->stripe->setStatus('succeeded');
        $this->mollie->setStatus('paid');
        $this->giveBack('100.00');
        $this->travel(1)->seconds();

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([2, []], [$this->payments(), $this->logged(...InvoiceLog::PAYMENTS_TO_CHECK)]);
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_staff_read_what_is_left_of_a_payment_given_back_in_part(string $gateway): void
    {
        [$this->stripe->status, $this->mollie->status] = ['processing', 'open'];
        $this->charge(new $gateway);
        $this->stripe->setStatus('succeeded');
        $this->mollie->setStatus('paid');
        $this->giveBack('40.00');

        $this->assertFalse($this->charge(new $gateway)->success);

        $this->assertSame([1, '60.00'], [$this->payments(), $this->invoice->logs()->where('status', InvoiceLog::PAYMENT_MISMATCH)->sole()->context['amount']]);
    }

    /** A gateway may no longer know the payment, after a change of key for instance. */
    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_nothing_is_charged_until_staff_check_a_payment_that_the_gateway_does_not_settle(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $this->invoice->recordMismatchedPayment('tr_unknown', 100, 'EUR', (new $gateway)->uuid());

        foreach (range(1, 2) as $ignored) {
            $this->assertSame(['error', __('store.checkout.payment_to_check')], $this->charge(new $gateway)->notice());
        }
        $this->assertSame(0, $this->payments());

        $this->invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertTrue($this->charge(new $gateway)->success);
    }

    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_a_payment_that_waits_for_staff_is_found_behind_a_later_one(string $gateway, string $payment): void
    {
        $this->reopenedInvoice($gateway);
        $this->invoice->recordMismatchedPayment('checked_1', 12, 'EUR', (new $gateway)->uuid());
        $this->invoice->logs()->where('context->external_id', 'checked_1')->sole()->markAsChecked($this->createAdminModel());
        InvoiceLog::log($this->invoice, InvoiceLog::PENDING_INVOICE, ['gateway' => (new $gateway)->uuid(), 'external_id' => 'tr_given_up']);

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([1, $payment], [$this->payments(), $this->invoice->fresh()->external_id]);
    }

    /** The request sent before the invoice was closed never reached the gateway. */
    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_a_payment_that_waits_for_staff_settles_the_invoice_after_a_request_without_an_answer(string $gateway, string $payment): void
    {
        $this->reopenedInvoice($gateway);
        $this->invoice->attachMetadata('saved_payment_attempt_'.(new $gateway)->uuid(), (string) now()->getTimestampMs());

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([1, $payment], [$this->payments(), $this->invoice->fresh()->external_id]);
    }

    /** A customer who pays the invoice of another one with their own card. */
    private function subUser(): Customer
    {
        $customer = Customer::factory()->create();
        $customer->attachMetadata('mollie_customer_id', 'cst_2');

        return $customer;
    }

    private function chargeCardOf(Customer $customer, GatewayTypeInterface $gateway): GatewayPayInvoiceResultDTO
    {
        return SavedPaymentService::charge(Invoice::find($this->invoice->id), $gateway, new PaymentMethodSourceDTO('card_of_'.$customer->id, 'visa', '4242', '12', '30', $customer->id, $gateway->uuid()));
    }

    /** @return array<int, string> the customer of each payment at the gateway */
    private function payers(): array
    {
        return [...array_column($this->stripe->intents, 'customer'), ...array_column($this->mollie->payments, 'customerId')];
    }

    private function atTheGateway(Customer $customer, string $gateway): string
    {
        return $gateway === MollieType::class ? $customer->getMetadata('mollie_customer_id') : StripeAccountStub::customerOf($customer->email);
    }

    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_the_customer_of_the_saved_method_pays_the_invoice(string $gateway, string $payment): void
    {
        $this->mollie->status = 'paid';
        $subUser = $this->subUser();

        $this->assertTrue($this->chargeCardOf($subUser, new $gateway)->success);

        $this->assertPaidWith($payment);
        $this->assertSame([$this->atTheGateway($subUser, $gateway)], $this->payers());
        $this->assertSame('card_of_'.$subUser->id, $this->invoice->fresh()->payment_method_id);
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_the_card_of_a_closed_account_is_not_charged(string $gateway): void
    {
        $subUser = $this->subUser();
        $subUser->delete();
        $subUser->attachMetadata('mollie_customer_id', 'cst_2');

        $message = rescue(fn () => $this->chargeCardOf($subUser, new $gateway)->message, fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertSame(__('store.checkout.wrong_payment'), $message);
        $this->assertSame([[], []], [$this->payers(), $this->stripe->customers]);
        $this->assertSame(Invoice::STATUS_PENDING, $this->invoice->fresh()->status);
    }

    /** Each one pays from their own account at the gateway: the first payment is looked for where it was made. */
    #[TestWith([StripeType::class, 'pi_1', true, 0])]
    #[TestWith([StripeType::class, 'pi_1', true, 48])]
    #[TestWith([StripeType::class, 'pi_1', false, 48])]
    #[TestWith([MollieType::class, 'tr_1', true, 0])]
    #[TestWith([MollieType::class, 'tr_1', true, 48])]
    #[TestWith([MollieType::class, 'tr_1', false, 48])]
    public function test_a_payment_whose_answer_was_lost_settles_the_invoice_at_the_request_of_someone_else(string $gateway, string $payment, bool $ownerFirst, int $hours): void
    {
        $this->mollie->status = 'paid';
        $payers = [$this->invoice->customer, $this->subUser()];
        [$first, $second] = $ownerFirst ? $payers : array_reverse($payers);
        $this->stripe->answers = $this->mollie->answers = false;
        $this->assertFalse($this->chargeCardOf($first, new $gateway)->success);
        $this->stripe->answers = $this->mollie->answers = true;
        $this->travel($hours)->hours();

        $this->assertTrue($this->chargeCardOf($second, new $gateway)->success);

        $this->assertPaidWith($payment);
        $this->assertSame([$this->atTheGateway($first, $gateway)], $this->payers());
    }

    /** The gateway may still be working on the first request. */
    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_someone_else_pays_once_the_first_request_can_no_longer_be_taken(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $subUser = $this->subUser();
        $this->stripe->reachable = $this->mollie->reachable = false;
        $this->charge(new $gateway);
        $this->stripe->reachable = $this->mollie->reachable = true;

        $this->assertSame(['error', __('store.checkout.payment_in_progress')], $this->chargeCardOf($subUser, new $gateway)->notice());
        $this->assertSame([[], 1], [$this->payers(), count($this->stripe->charges) + count($this->mollie->requests)]);

        $this->travel(120)->minutes();
        $this->assertTrue($this->chargeCardOf($subUser, new $gateway)->success);
        $this->assertSame([$this->atTheGateway($subUser, $gateway)], $this->payers());
    }

    /** @return array<string, array> */
    public static function changesOfAccount(): array
    {
        $close = fn (Customer $customer) => app(AccountDeletionService::class)->delete($customer);
        $move = fn (Customer $customer) => $customer->update(['email' => 'moved@example.com']);

        return [
            'stripe, sub-user closes' => [StripeType::class, 'pi_1', false, $close],
            'stripe, sub-user moves' => [StripeType::class, 'pi_1', false, $move],
            'stripe, owner moves' => [StripeType::class, 'pi_1', true, $move],
            'mollie, sub-user closes' => [MollieType::class, 'tr_1', false, $close],
            'mollie, sub-user moves' => [MollieType::class, 'tr_1', false, $move],
        ];
    }

    /** The attempt names the account that was charged, whatever becomes of its customer here. */
    #[DataProvider('changesOfAccount')]
    public function test_a_payment_whose_answer_was_lost_is_found_after_its_payer_changed_their_account(string $gateway, string $payment, bool $ownerFirst, \Closure $change): void
    {
        $this->mollie->status = 'paid';
        $first = $ownerFirst ? $this->invoice->customer : $this->subUser();
        $account = $this->atTheGateway($first, $gateway);
        $this->stripe->answers = $this->mollie->answers = false;
        $this->chargeCardOf($first, new $gateway);
        $this->stripe->answers = $this->mollie->answers = true;
        $accounts = $this->stripe->customers;
        $change($first->fresh());
        $this->travel(2)->hours();

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertPaidWith($payment);
        $this->assertSame([$account], $this->payers());
        $this->assertSame($accounts, $this->stripe->customers);
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_an_attempt_made_with_the_previous_account_of_the_shop_does_not_hold_back_a_charge(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->answers = $this->mollie->answers = false;
        $this->charge(new $gateway);
        $this->stripe->answers = $this->mollie->answers = true;
        [$this->stripe->customers, $this->stripe->intents, $this->mollie->payments, $this->mollie->known] = [[], [], [], false];
        $this->travel(2)->hours();

        $this->assertTrue($this->charge(new $gateway)->success);

        $this->assertSame([1, Invoice::STATUS_PAID], [$this->payments(), $this->invoice->fresh()->status]);
    }

    /** Written by an earlier version, without an account: only the owner could pay then. */
    private function forgetTheAccountOfTheAttempt(string $gateway): void
    {
        $uuid = (new $gateway)->uuid();
        $time = (string) (int) SavedPaymentService::unansweredAttempt($this->invoice, $uuid);
        $this->invoice->attachMetadata('saved_payment_attempt_'.$uuid, $time);
        $earlier = fn (array $payment) => array_replace_recursive($payment, ['metadata' => ['attempt' => $time]]);
        $this->stripe->intents = array_map($earlier, $this->stripe->intents);
        $this->mollie->payments = array_map($earlier, $this->mollie->payments);
    }

    #[TestWith([StripeType::class, 'pi_1'])]
    #[TestWith([MollieType::class, 'tr_1'])]
    public function test_an_attempt_without_an_account_is_looked_for_with_the_owner(string $gateway, string $payment): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->answers = $this->mollie->answers = false;
        $this->charge(new $gateway);
        $this->stripe->answers = $this->mollie->answers = true;
        $this->forgetTheAccountOfTheAttempt($gateway);
        $this->travel(2)->hours();

        $this->assertTrue($this->chargeCardOf($this->subUser(), new $gateway)->success);

        $this->assertPaidWith($payment);
        $this->assertSame([$this->atTheGateway($this->invoice->customer, $gateway)], $this->payers());
    }

    #[TestWith([StripeType::class])]
    #[TestWith([MollieType::class])]
    public function test_the_key_of_an_attempt_without_an_account_is_left_to_expire(string $gateway): void
    {
        $this->mollie->status = 'paid';
        $this->stripe->reachable = $this->mollie->reachable = false;
        $this->charge(new $gateway);
        $this->stripe->reachable = $this->mollie->reachable = true;
        $this->forgetTheAccountOfTheAttempt($gateway);
        $subUser = $this->subUser();

        $this->assertSame(__('store.checkout.payment_in_progress'), $this->chargeCardOf($subUser, new $gateway)->message);
        $this->assertSame([], $this->payers());

        $this->invoice->customer->detachMetadata('mollie_customer_id');
        $this->travel(2)->hours();
        $this->assertTrue($this->chargeCardOf($subUser, new $gateway)->success);
        $this->assertSame([$this->atTheGateway($subUser, $gateway)], $this->payers());
    }

    public function test_a_payment_made_on_the_page_of_mollie_settles_the_reopened_invoice(): void
    {
        $this->mollie->payments['page'] = ['resource' => 'payment', 'id' => 'tr_1', 'status' => 'paid', 'paidAt' => now()->toIso8601String(), 'sequenceType' => 'oneoff', 'amount' => ['currency' => 'EUR', 'value' => '100.00']];
        $this->invoice->recordUnappliedPayment('tr_1', 100, 'EUR', 'mollie');

        $this->assertTrue($this->charge(new MollieType)->success);

        $this->assertSame([1, 'tr_1'], [$this->payments(), $this->invoice->fresh()->external_id]);
    }

    public function test_a_debit_accepted_on_the_page_of_stripe_is_followed(): void
    {
        $this->stripe->intents['page'] = ['id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 10000, 'currency' => 'eur', 'status' => 'processing', 'application_fee_amount' => 0];
        $this->createGateway('stripe');
        $this->postStripeEvent(['payment_status' => 'unpaid', 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_intent' => 'pi_1', 'metadata' => ['invoice_id' => $this->invoice->id, 'invoice_uuid' => $this->invoice->uuid, 'shop' => config('app.url')]])->assertOk();

        $this->assertSame(['warning', __('store.checkout.payment_in_progress')], $this->charge(new StripeType)->notice());
        $this->stripe->setStatus('succeeded');
        $this->assertTrue($this->charge(new StripeType)->success);

        $this->assertSame([], $this->stripe->charges);
        $this->assertPaidWith('pi_1');
    }

    /** The card of one provider is not charged while another one has yet to confirm the payment that it took. */
    #[TestWith([StripeType::class, MollieType::class])]
    #[TestWith([MollieType::class, StripeType::class])]
    #[TestWith([StripeType::class, ScriptedGatewayType::class])]
    public function test_a_payment_in_progress_holds_back_the_other_gateways(string $first, string $second): void
    {
        [$this->stripe->status, $this->mollie->status] = ['processing', 'open'];
        $this->charge(new $first);

        $this->assertSame(['warning', __('store.checkout.payment_in_progress')], $this->charge(new $second)->notice());

        $this->assertSame([1, []], [$this->payments(), ScriptedGatewayType::$charges]);
        $this->assertSame((new $first)->uuid(), $this->invoice->fresh()->paymethod);
    }

    /** A debit started before its history named it is known by the reference of the invoice only. */
    #[TestWith(['recurring', 'open', 1])]
    #[TestWith(['oneoff', 'pending', 1])]
    #[TestWith(['oneoff', 'open', 2])]
    public function test_a_page_left_open_does_not_hold_back_a_debit(string $sequence, string $status, int $payments): void
    {
        $this->mollie->payments['past'] = ['resource' => 'payment', 'id' => 'tr_1', 'status' => $status, 'sequenceType' => $sequence];
        $this->invoice->update(['external_id' => 'tr_1', 'paymethod' => 'mollie']);

        $this->assertSame('warning', $this->charge(new MollieType)->notice()[0]);

        $this->assertCount($payments, $this->mollie->payments);
    }
}
