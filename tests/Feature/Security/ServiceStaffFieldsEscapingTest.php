<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Service fields edited by services staff are plain text: the delivery error shown in
 * the admin alert and the description shown to the customer must be escaped.
 */
class ServiceStaffFieldsEscapingTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_errors_are_escaped_in_the_admin_alert(): void
    {
        $this->withoutVite();
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['status' => 'pending', 'delivery_errors' => 'Provisioning failed <script>fetch("/admin/staffs/create")</script>']);

        $page = $this->performAdminAction('GET', route('admin.services.show', ['service' => $service]));

        $page->assertOk();
        $page->assertDontSee('<script>fetch("/admin/staffs/create")</script>', false);
        $page->assertSee('Provisioning failed &lt;script&gt;', false);
    }

    public function test_description_is_escaped_for_the_customer_with_line_breaks_kept(): void
    {
        $this->withoutVite();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $service->update(['description' => "Welcome <img src=x onerror=alert(document.cookie)>\nSecond line"]);

        $page = $this->actingAs($customer, 'web')->get(route('front.services.show', ['service' => $service->uuid]));

        $page->assertOk();
        $page->assertDontSee('<img src=x onerror', false);
        $page->assertSee('Welcome &lt;img src=x onerror=alert(document.cookie)&gt;<br />', false);
        $page->assertSee('Second line');
    }
}
