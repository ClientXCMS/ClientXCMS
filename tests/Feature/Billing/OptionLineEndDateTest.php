<?php

namespace Tests\Feature\Billing;

use App\DTO\Store\ConfigOptionDTO;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\BasketRow;
use App\Services\Billing\InvoiceService;
use App\Services\Store\RecurringService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionLineEndDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seconds are not kept on an option line: a frozen clock away from a full minute shows it.
        $this->travelTo(now()->setTime(14, 5, 42));
    }

    public function test_an_option_line_carries_the_end_of_its_own_period_to_the_minute(): void
    {
        $option = $this->createOptionModel('text', 'key', ['quarterly' => 30]);
        $end = app(RecurringService::class)->addFromNow('quarterly');

        $data = (new ConfigOptionDTO($option, 'x', $end))->data('USD', 'quarterly');

        $this->assertSame(['value' => 'x', 'key' => 'key', 'months' => 3, 'expires_at' => $end->format('d-m-y H:i')], $data);
    }

    public function test_an_option_line_carries_the_end_date_it_is_given_in_the_same_form(): void
    {
        $option = $this->createOptionModel('text', 'key', ['monthly' => 10]);
        $given = now()->addDays(7);

        $data = (new ConfigOptionDTO($option, 'x', app(RecurringService::class)->addFromNow('monthly')))->data('USD', 'monthly', $given);

        $this->assertSame($given->format('d-m-y H:i'), $data['expires_at']);
    }

    public function test_an_option_line_without_any_end_date_ends_now(): void
    {
        $option = $this->createOptionModel('text', 'key', ['monthly' => 10]);

        $data = (new ConfigOptionDTO($option, 'x'))->data('USD', 'monthly');

        $this->assertSame(now()->format('d-m-y H:i'), $data['expires_at']);
    }

    public function test_a_one_time_option_line_carries_no_end_date(): void
    {
        $option = $this->createOptionModel('text', 'key', ['onetime' => 25]);
        $end = app(RecurringService::class)->addFromNow('monthly');

        $data = (new ConfigOptionDTO($option, 'x', $end))->data('USD', 'monthly', now()->addDays(7));

        $this->assertSame(['value' => 'x', 'key' => 'key', 'months' => 0, 'expires_at' => null], $data);
    }

    public function test_a_product_ordered_with_an_option_gets_an_option_ending_with_its_service(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $customer = $this->createCustomerModel();
        [$product, $option] = $this->createProductModelWithOption();
        $basket = $this->createBasketForCustomer($customer);
        $row = BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'billing' => 'monthly',
            'currency' => 'USD',
            'options' => '{}',
            'data' => '{}',
        ]);
        $row->addOption('key', 'value');
        $this->be($customer);

        InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel())->complete();

        $service = Service::sole();
        $delivered = ConfigOptionService::where('service_id', $service->id)->sole();
        $this->assertSame($option->id, $delivered->config_option_id);
        $this->assertSame(now()->addMonth()->toDateTimeString(), $service->expires_at->toDateTimeString());
        $this->assertSame(now()->addMonth()->toDateTimeString(), $delivered->expires_at?->toDateTimeString());
    }
}
