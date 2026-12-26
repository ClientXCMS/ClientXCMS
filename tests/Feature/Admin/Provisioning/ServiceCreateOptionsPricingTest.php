<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Store\ProductPriceDTO;
use App\Models\Account\Customer;
use App\Models\Billing\ConfigOption;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ServiceCreateOptionsPricingTest extends TestCase
{
    use RefreshDatabase;

    private ?Customer $customer = null;

    public function test_the_second_step_no_longer_runs_the_option_price_script(): void
    {
        $url = route('admin.services.create', ['customer_id' => Customer::factory()->create()->id, 'type' => 'none', 'product_id' => 'none']);
        $html = $this->performAdminAction('GET', $url)->assertOk()->getContent();

        $this->assertStringNotContainsString('window.pricings', $html);
        $this->assertStringNotContainsString('updateLabels(', $html);
        $this->assertStringNotContainsString('window.productTypes', $html);
    }

    public function test_the_first_step_keeps_matching_the_type_to_the_product(): void
    {
        $html = $this->performAdminAction('GET', route('admin.services.create'))->assertOk()->getContent();

        $this->assertStringContainsString("window.productTypes = JSON.parse('", $html);
        $this->assertStringContainsString("document.querySelector('#product_id').addEventListener('change'", $html);
        $script = substr($html, strpos($html, 'window.productTypes'));
        $this->assertStringContainsString('</script>', substr($script, 0, strpos($script, "document.querySelector('#product_id').value);") + 60));
    }

    public function test_each_option_shows_its_price_for_every_currency_and_recurrence(): void
    {
        $product = $this->createProductModel();
        $text = $this->createOptionModel(ConfigOption::TYPE_TEXT, 'note', ['monthly' => 4, 'annually' => 40, 'setup_annually' => 5]);
        $this->createPriceModel($text->id, 'EUR', ['monthly' => 3], 'config_option');
        $slider = $this->createOptionModel(ConfigOption::TYPE_SLIDER, 'disk', ['monthly' => 2]);
        $slider->update(['step' => 10, 'unit' => 'GB', 'name' => 'Disk']);
        $dropdown = $this->createOptionModel(ConfigOption::TYPE_DROPDOWN, 'system', ['monthly' => 99]);
        $dropdown->update(['name' => 'System']);
        foreach ([$text, $slider, $dropdown] as $position => $option) {
            $option->update(['sort_order' => $position]);
            $option->products()->attach($product);
        }
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        $this->customer = Customer::factory()->create(['country' => 'DE']);

        $xpath = $this->secondStep($product->id);
        $list = $xpath->query('//*[@id="options-prices"]')->item(0);
        $this->assertNotNull($list, 'the prices of the options are shown');
        $prices = json_decode($list->getAttribute('data-prices'), true);
        $per = ' ('.__('store.per').' 10 GB)';

        $this->assertStringContainsString('4.76', $prices[0]['USD']['monthly'], 'taxed at the rate of the customer of the service');
        $this->assertSame($this->message(4, 0, 'USD', 'monthly'), $prices[0]['USD']['monthly']);
        $this->assertSame($this->message(40, 5, 'USD', 'annually'), $prices[0]['USD']['annually']);
        $this->assertSame($this->message(3, 0, 'EUR', 'monthly'), $prices[0]['EUR']['monthly']);
        $this->assertSame($this->message(2, 0, 'USD', 'monthly').$per, $prices[1]['USD']['monthly']);
        $this->assertSame($this->message(10, 0, 'USD', 'monthly'), $prices[2]['USD']['monthly'], 'a choice has its own price');

        $shown = [];
        foreach ($xpath->query('//*[@id="options-prices"]/li') as $line) {
            $shown[] = preg_replace('/\s+/', ' ', trim($line->textContent));
        }
        $this->assertSame([
            'Test Option : '.$prices[0]['USD']['monthly'],
            'Disk : '.$prices[1]['USD']['monthly'],
            'System - Test Value : '.$prices[2]['USD']['monthly'],
        ], $shown);
    }

    public function test_no_price_list_is_shown_for_a_product_without_option(): void
    {
        $this->assertSame(0, $this->secondStep($this->createProductModel()->id)->query('//*[@id="options-prices"]')->length);
    }

    public function test_a_theme_that_still_includes_the_former_price_view_gets_an_empty_output(): void
    {
        $this->assertTrue(view()->exists('shared.js.options'));
        $this->assertSame('', trim(Blade::render("@include('shared.js.options')")));
    }

    private function message(float $price, float $setup, string $currency, string $recurring): string
    {
        return (new ProductPriceDTO($price, $setup, $currency, $recurring))->forCustomer($this->customer)->pricingMessage();
    }

    private function secondStep(int $productId): DOMXPath
    {
        $url = route('admin.services.create', ['customer_id' => ($this->customer ?? Customer::factory()->create())->id, 'type' => 'none', 'product_id' => $productId]);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->performAdminAction('GET', $url)->assertOk()->getContent());

        return new DOMXPath($dom);
    }
}
