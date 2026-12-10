<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Store\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A pricing row of a customer's service, of an option of that service or of a coupon is governed by the services or
 * coupons permission (role and token ability), not only by manage_products.
 */
class PricingApiRelatedPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function apiAs(Admin $admin, array $abilities, string $method, string $url, array $data = [])
    {
        app('auth')->forgetGuards();

        return $this->withToken($admin->createToken('t', $abilities)->plainTextToken)->json($method, $url, $data);
    }

    public function test_products_only_staff_cannot_touch_service_or_coupon_pricings(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_PRODUCTS]);
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'active', ['monthly' => 10]);
        $servicePricing = Pricing::where('related_id', $service->id)->where('related_type', 'service')->firstOrFail();
        $coupon = $this->createCouponModel('percent', ['monthly' => 10]);
        $couponPricing = Pricing::where('related_id', $coupon->id)->where('related_type', 'coupon')->firstOrFail();
        $all = ['pricings:store', 'pricings:update', 'pricings:delete'];

        $this->apiAs($admin, $all, 'POST', "/api/application/pricings/{$servicePricing->id}",
            ['related_id' => $service->id, 'related_type' => 'service', 'currency' => 'USD', 'monthly' => 0.01])->assertForbidden();
        $this->apiAs($admin, $all, 'POST', "/api/application/pricings/{$couponPricing->id}",
            ['related_id' => $coupon->id, 'related_type' => 'coupon', 'currency' => 'USD', 'monthly' => 100])->assertForbidden();
        // Moving the row to a product type does not help either.
        $this->apiAs($admin, $all, 'POST', "/api/application/pricings/{$servicePricing->id}",
            ['related_id' => $service->id, 'related_type' => 'product', 'currency' => 'USD', 'monthly' => 0.01])->assertForbidden();
        $this->apiAs($admin, $all, 'POST', '/api/application/pricings',
            ['related_id' => $service->id, 'related_type' => 'service', 'currency' => 'EUR', 'monthly' => 0.01])->assertForbidden();
        $this->apiAs($admin, $all, 'DELETE', "/api/application/pricings/{$couponPricing->id}")->assertForbidden();

        $this->assertSame(10.0, (float) $servicePricing->fresh()->monthly);
        $this->assertSame(10.0, (float) $couponPricing->fresh()->monthly);
        $this->assertSame(0, Pricing::where('related_type', 'service')->where('currency', 'EUR')->count());

        // Product pricings still work for this role.
        $product = $this->createProductModel('active', 1, ['monthly' => 5]);
        $productPricing = Pricing::where('related_id', $product->id)->where('related_type', 'product')->firstOrFail();
        $this->apiAs($admin, $all, 'POST', "/api/application/pricings/{$productPricing->id}",
            ['related_id' => $product->id, 'related_type' => 'product', 'currency' => $productPricing->currency, 'monthly' => 7])->assertOk();
        $this->assertSame(7.0, (float) $productPricing->fresh()->monthly);
    }

    public function test_service_pricing_needs_services_role_and_token_ability(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_PRODUCTS, Permission::MANAGE_SERVICES, Permission::MANAGE_COUPONS]);
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'active', ['monthly' => 10]);
        $servicePricing = Pricing::where('related_id', $service->id)->where('related_type', 'service')->firstOrFail();
        $body = ['related_id' => $service->id, 'related_type' => 'service', 'currency' => 'USD', 'monthly' => 12];

        $this->apiAs($admin, ['pricings:update'], 'POST', "/api/application/pricings/{$servicePricing->id}", $body)->assertForbidden();
        $this->apiAs($admin, ['pricings:update', 'services:update'], 'POST', "/api/application/pricings/{$servicePricing->id}", $body)->assertOk();
        $this->assertSame(12.0, (float) $servicePricing->fresh()->monthly);

        $coupon = $this->createCouponModel('percent', ['monthly' => 10]);
        $couponPricing = Pricing::where('related_id', $coupon->id)->where('related_type', 'coupon')->firstOrFail();
        $this->apiAs($admin, ['*'], 'POST', "/api/application/pricings/{$couponPricing->id}",
            ['related_id' => $coupon->id, 'related_type' => 'coupon', 'currency' => 'USD', 'monthly' => 20])->assertOk();
        $this->assertSame(20.0, (float) $couponPricing->fresh()->monthly);
    }

    public function test_service_option_pricing_needs_services_access(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $serviceOption = ConfigOptionService::create([
            'config_option_id' => $this->createOptionModel('text', 'ram')->id, 'service_id' => $service->id, 'key' => 'ram', 'value' => '4',
        ]);
        $this->createPriceModel($serviceOption->id, 'USD', ['monthly' => 5], 'config_options_service');
        $pricing = Pricing::where('related_id', $serviceOption->id)->where('related_type', 'config_options_service')->firstOrFail();

        $productsOnly = $this->createAdminWithPermissions([Permission::MANAGE_PRODUCTS]);
        $this->apiAs($productsOnly, ['pricings:delete'], 'DELETE', "/api/application/pricings/{$pricing->id}")->assertForbidden();
        $this->assertTrue(Pricing::whereKey($pricing->id)->exists());

        $servicesStaff = $this->createAdminWithPermissions([Permission::MANAGE_PRODUCTS, Permission::MANAGE_SERVICES]);
        $this->apiAs($servicesStaff, ['pricings:delete', 'services:update'], 'DELETE', "/api/application/pricings/{$pricing->id}")->assertOk();
        $this->assertFalse(Pricing::whereKey($pricing->id)->exists());
    }
}
