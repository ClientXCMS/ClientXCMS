<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceCreateCurrencyContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_currency_list_stays_readable_in_the_dark_theme(): void
    {
        $url = route('admin.services.create', ['customer_id' => Customer::factory()->create()->id, 'type' => 'none', 'product_id' => 'none']);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->performAdminAction('GET', $url)->assertOk()->getContent());

        $select = (new DOMXPath($dom))->query('//select[@id="currency"]')->item(0);
        $this->assertNotNull($select);
        $classes = explode(' ', $select->getAttribute('class'));
        $this->assertContains('dark:text-white', $classes);
        $this->assertNotContains('dark:text-gray-400', $classes);
    }
}
