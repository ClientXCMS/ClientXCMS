<?php

namespace Tests\Feature\Admin\Provisioning;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceShowFieldIdsTest extends TestCase
{
    use RefreshDatabase;

    private function showPage(): DOMXPath
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['product_id' => $this->createProductModel()->id]);
        $html = $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->getContent();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//form[contains(@action, "/upgrade")]')->length);

        return $xpath;
    }

    public function test_the_upgrade_form_does_not_reuse_the_edit_form_field_ids(): void
    {
        $xpath = $this->showPage();

        $this->assertSame(1, $xpath->query('//*[@id="type"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="product_id"]')->length);
        $this->assertSame(1, $xpath->query('//label[@for="type"]')->length);
        $this->assertSame(1, $xpath->query('//label[@for="product_id"]')->length);
    }

    public function test_each_upgrade_field_is_named_by_its_own_label(): void
    {
        $xpath = $this->showPage();

        foreach (['upgrade_product_id' => 'product_id', 'upgrade_type' => 'type'] as $id => $name) {
            $select = $xpath->query('//form[contains(@action, "/upgrade")]//select[@id="'.$id.'"]');
            $this->assertSame(1, $select->length, $id);
            $this->assertSame($name, $select->item(0)->getAttribute('name'));
            $this->assertSame(1, $xpath->query('//label[@for="'.$id.'"]')->length, $id);
        }
        $this->assertSame(
            __('provisioning.admin.services.upgrade.upgrade_type'),
            trim($xpath->query('//label[@for="upgrade_type"]')->item(0)->textContent)
        );
    }
}
