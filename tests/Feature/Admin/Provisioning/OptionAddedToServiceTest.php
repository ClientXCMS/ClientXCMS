<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OptionAddedToServiceTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->createServiceModel($this->createCustomerModel()->id)->refresh();
        $this->service->update(['product_id' => $this->createProductModel()->id]);
    }

    #[TestWith(['text', 'value', 10.0])]
    #[TestWith(['dropdown', 'large', 9.0])]
    #[TestWith(['radio', 'large', 9.0])]
    public function test_an_option_added_by_staff_renews_at_the_price_of_its_value(string $type, string $value, float $price): void
    {
        $option = $this->option($type);
        $catalogue = $this->catalogue();

        $this->add($option, $value)->assertSessionHas('success');

        $added = ConfigOptionService::sole();
        $own = Pricing::where('related_type', 'config_options_service')->sole();
        $this->assertSame([$added->id, 'USD', $price], [$own->related_id, $own->currency, (float) $own->monthly]);
        $this->assertSame($catalogue, $this->catalogue());

        Pricing::where('related_type', '!=', 'config_options_service')->where('related_type', 'like', 'config_option%')->update(['monthly' => 50]);
        $line = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->items()->where('type', 'config_option_service')->sole();
        $this->assertSame($price, $line->unit_price_ht);
    }

    public function test_an_option_added_by_staff_takes_the_price_in_the_currency_of_the_service(): void
    {
        $option = $this->option('text');
        $this->createPriceModel($option->id, 'EUR', ['monthly' => 8], 'config_option');
        $this->service->update(['currency' => 'EUR']);

        $this->add($option, 'value')->assertSessionHas('success');

        $own = Pricing::where('related_type', 'config_options_service')->sole();
        $this->assertSame(['EUR', 8.0], [$own->currency, (float) $own->monthly]);
    }

    public function test_adding_an_option_is_refused_without_its_permission(): void
    {
        $url = route('admin.configoptions_services.store');
        $data = ['value' => 'value', 'config_option_id' => $this->option('text')->id, 'service_id' => $this->service->id];

        $this->performAdminAction('POST', $url, $data, ['admin.manage_invoices'])->assertForbidden();

        $this->assertSame(0, ConfigOptionService::count());
    }

    private function option(string $type): ConfigOption
    {
        $option = $this->createOptionModel($type, 'key', ['monthly' => 10]);
        if ($type !== 'text') {
            $large = ConfigOptionsOption::create(['config_option_id' => $option->id, 'value' => 'large', 'friendly_name' => 'Large', 'hidden' => false]);
            $this->createPriceModel($large->id, 'USD', ['monthly' => 9], 'config_options_option');
        }
        $option->products()->attach($this->service->product_id);

        return $option->fresh();
    }

    private function add(ConfigOption $option, string $value): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.configoptions_services.store'), ['value' => $value, 'config_option_id' => $option->id, 'service_id' => $this->service->id]);
    }

    private function catalogue(): array
    {
        return Pricing::where('related_type', '!=', 'config_options_service')->orderBy('id')->get()->toArray();
    }
}
