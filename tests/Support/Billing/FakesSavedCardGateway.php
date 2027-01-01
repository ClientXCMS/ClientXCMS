<?php

namespace Tests\Support\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;

// Gateway double: every customer owns one saved card "card_<id>", each charge settles the invoice and records the card owner id in $charged; a Throwable failure is raised, a string failure declines the charge.
trait FakesSavedCardGateway
{
    protected array $charged = [];

    protected function fakeSavedCardGateway(\Throwable|string|null $failure = null): Gateway
    {
        $type = \Mockery::mock(GatewayTypeInterface::class);
        $type->shouldReceive('sourceForm')->andReturn('<form></form>');
        $type->shouldReceive('getSources')->andReturnUsing(fn (Customer $customer) => [
            new PaymentMethodSourceDTO('card_'.$customer->id, 'visa', '4242', '12', '2030', $customer->id, 'savedcard'),
        ]);
        $type->shouldReceive('addSource')->andReturnUsing(function () use ($failure) {
            if ($failure instanceof \Throwable) {
                throw $failure;
            }
        });
        $type->shouldReceive('payInvoice')->andReturnUsing(function (Invoice $invoice, PaymentMethodSourceDTO $source) use ($failure) {
            if ($failure instanceof \Throwable) {
                throw $failure;
            }
            if ($failure !== null) {
                return new GatewayPayInvoiceResultDTO(false, $failure, $invoice, $source);
            }
            $this->charged[] = $source->customerId;
            $invoice->complete();

            return new GatewayPayInvoiceResultDTO(true, 'succeeded', $invoice, $source);
        });
        $this->app->instance('tests.savedcard-gateway', $type);
        app(PaymentTypeService::class)->add('savedcard', 'tests.savedcard-gateway');
        $gateway = Gateway::create(['name' => 'Saved card', 'uuid' => 'savedcard', 'status' => 'active']);
        GatewayService::forgotAvailable();

        return $gateway;
    }
}
