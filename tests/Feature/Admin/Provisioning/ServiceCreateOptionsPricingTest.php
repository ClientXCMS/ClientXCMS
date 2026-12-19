<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceCreateOptionsPricingTest extends TestCase
{
    use RefreshDatabase;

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
}
