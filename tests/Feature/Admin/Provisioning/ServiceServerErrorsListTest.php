<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceServerErrorsListTest extends TestCase
{
    use RefreshDatabase;

    private const LIST_URL = '/admin/services?filter%5Bserver_error%5D=1';

    private function service(string $status, ?string $error = null, bool $refusedRenewal = false): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, $status);
        $service->forceFill(['delivery_errors' => $error])->saveQuietly();
        if ($refusedRenewal) {
            $service->attachMetadata(Service::REFUSED_RENEWAL_KEY, json_encode(['billings' => ['monthly'], 'message' => 'Refused', 'failed_at' => null]));
        }

        return $service;
    }

    private function listedIds(string $url): array
    {
        $response = $this->performAdminAction('GET', $url, [], ['admin.show_services'])->assertOk();

        return collect($response->viewData('items')->items())->pluck('id')->sort()->values()->all();
    }

    private function widget(array $permissions)
    {
        $response = $this->performAdminAction('GET', '/admin/dashboard', [], $permissions)->assertOk();

        return [collect($response->viewData('widgets'))->firstWhere('uuid', 'services_server_errors'), $response];
    }

    public function test_the_list_shows_the_services_waiting_for_the_team_after_a_server_error(): void
    {
        $pending = $this->service('pending', 'Node full');
        $active = $this->service('active', 'Refused', true);
        $suspended = $this->service('suspended', 'Refused', true);
        $this->service('pending');
        $this->service('pending', '');
        $this->service('active');

        $this->assertSame([$pending->id, $active->id, $suspended->id], $this->listedIds(self::LIST_URL));
    }

    public function test_an_error_already_overcome_or_a_service_that_ended_is_not_listed(): void
    {
        $this->service('active', 'An old delivery error');
        $this->service('expired', 'Refused', true);
        $this->service('cancelled', 'Node full');

        $this->assertSame([], $this->listedIds(self::LIST_URL));
    }

    public function test_a_service_without_a_price_for_its_period_is_listed_until_its_renewal_is_invoiced(): void
    {
        $product = $this->createProductModel('active', 5, ['annually' => 100]);
        $service = $this->service('active');
        $service->update(['product_id' => $product->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);
        $service->pricing()->forceDelete();
        PricingService::forgot();
        $this->assertSame([], $this->listedIds(self::LIST_URL));

        $this->artisan('services:renewals')->assertSuccessful();
        $this->assertSame([$service->id], $this->listedIds(self::LIST_URL));

        $service->fresh()->update(['cancelled_at' => now()]);
        $this->assertSame([], $this->listedIds(self::LIST_URL));

        $service->fresh()->update(['cancelled_at' => null]);
        $this->createPriceModel($service->id, 'USD', ['monthly' => 9], 'service');
        $this->artisan('services:renewals')->assertSuccessful();
        $this->assertNotNull($service->fresh()->invoice_id);
        $this->assertSame([], $this->listedIds(self::LIST_URL));
    }

    public function test_the_filter_combines_with_the_status_filter(): void
    {
        $this->service('pending', 'Node full');
        $active = $this->service('active', 'Refused', true);

        $this->assertSame([$active->id], $this->listedIds(self::LIST_URL.'&filter%5Bstatus%5D=active'));
    }

    public function test_the_dashboard_counts_them_and_links_to_the_list(): void
    {
        $this->service('pending', 'Node full');
        $this->service('active', 'Refused', true);
        $this->service('active', 'An old delivery error');

        [$widget, $response] = $this->widget(['admin.show_services']);

        $this->assertNotNull($widget);
        $this->assertSame(2, $widget->value());
        $this->assertCount($widget->value(), $this->listedIds($widget->url));
        $response->assertSee('href="'.e($widget->url).'"', false);
    }

    public function test_the_counter_follows_the_permission_to_see_the_services(): void
    {
        [$widget] = $this->widget(['admin.show_invoices']);

        $this->assertNull($widget);
    }

    public function test_a_counter_without_a_link_stays_a_plain_title(): void
    {
        [, $response] = $this->widget(['admin.manage_services']);
        $services = collect($response->viewData('widgets'))->firstWhere('uuid', 'services');

        $this->assertNull($services->url);
        $response->assertSee(__('provisioning.active_services'));
        $response->assertDontSee('href=""', false);
    }

    public function test_the_list_can_be_searched_by_creation_date(): void
    {
        $old = $this->service('active');
        Service::whereKey($old->id)->toBase()->update(['created_at' => now()->subYear()]);
        $recent = $this->service('active');

        $this->assertSame([$recent->id], $this->listedIds('/admin/services?filter%5Bdate_from%5D='.now()->subWeek()->toDateString()));
    }
}
