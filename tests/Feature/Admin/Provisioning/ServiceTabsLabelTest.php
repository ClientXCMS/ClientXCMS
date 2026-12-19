<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceTabsLabelTest extends TestCase
{
    use RefreshDatabase;

    private function tablistLabels(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $labels = [];
        foreach ((new DOMXPath($dom))->query('//*[@role="tablist"]') as $tablist) {
            $labels[] = $tablist->getAttribute('aria-label');
        }

        return $labels;
    }

    public function test_the_service_page_tabs_are_named_by_a_translated_label(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $html = $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->getContent();

        $this->assertSame([__('provisioning.admin.services.show.tabs_label')], $this->tablistLabels($html));
        $this->assertNotSame('provisioning.admin.services.show.tabs_label', __('provisioning.admin.services.show.tabs_label'));
    }

    public function test_the_service_creation_tabs_are_named_by_a_translated_label(): void
    {
        $url = route('admin.services.create', ['customer_id' => Customer::factory()->create()->id, 'type' => 'none', 'product_id' => 'none']);
        $html = $this->performAdminAction('GET', $url)->assertOk()->getContent();

        $this->assertSame([__('provisioning.admin.services.create.tabs_label')], $this->tablistLabels($html));
        $this->assertNotSame('provisioning.admin.services.create.tabs_label', __('provisioning.admin.services.create.tabs_label'));
    }
}
