<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServicePriceEditTest extends TestCase
{
    use RefreshDatabase;

    /** The product costs 10 for a month and 100 for a year, with a setup fee of 5 for a month. */
    public static function edits(): array
    {
        $same = ['monthly' => ['price' => '10', 'setup' => '5'], 'quarterly' => ['price' => null], 'annually' => ['price' => '100']];

        return [
            'the price of the product again' => [15, $same, [10.0, null, 100.0, 5.0]],
            'another price' => [15, ['monthly' => ['price' => '12', 'setup' => '5']] + $same, [12.0, null, 100.0, 5.0]],
            'nothing changed without a price of its own' => [null, $same, null],
            'the same amounts written otherwise' => [null, ['monthly' => ['price' => '10.00', 'setup' => '5,00'], 'annually' => ['price' => '100', 'setup' => '']] + $same, null],
            'a setup fee made free' => [null, ['annually' => ['price' => '100', 'setup' => '0']] + $same, [10.0, null, 100.0, 5.0]],
            'two amounts exchanged' => [null, ['monthly' => ['price' => '100', 'setup' => '5'], 'annually' => ['price' => '10']] + $same, [100.0, null, 10.0, 5.0]],
            'an amount of another period' => [null, ['quarterly' => ['price' => '10']] + $same, [10.0, 10.0, 100.0, 5.0]],
            'a period removed' => [null, ['annually' => ['price' => null]] + $same, [10.0, null, null, 5.0]],
            'a period made free' => [null, ['quarterly' => ['price' => '0']] + $same, [10.0, 0.0, 100.0, 5.0]],
            'another setup fee' => [null, ['monthly' => ['price' => '10', 'setup' => '10']] + $same, [10.0, null, 100.0, 10.0]],
            'nothing changed in a form without the setup fees' => [null, ['monthly' => ['price' => '10'], 'annually' => ['price' => '100']], null],
            'another price in a form without the setup fees' => [null, ['monthly' => ['price' => '12'], 'annually' => ['price' => '100']], [12.0, null, 100.0, null]],
            'a setup fee left empty' => [null, ['monthly' => ['price' => '10', 'setup' => '']] + $same, [10.0, null, 100.0, null]],
        ];
    }

    #[DataProvider('edits')]
    public function test_a_service_keeps_the_price_typed_by_the_staff(?int $own, array $typed, ?array $kept): void
    {
        $product = $this->createProductModel('active', 5, ['monthly' => 10, 'annually' => 100, 'setup_monthly' => 5]);
        $service = $this->createServiceModel(Customer::factory()->create()->id, 'active', $own === null ? [] : ['monthly' => $own]);
        $service->update(['product_id' => $product->id, 'billing' => 'monthly']);
        $form = ['customer_id' => $service->customer_id, 'name' => 'Service', 'type' => 'none', 'status' => 'active', 'billing' => 'monthly', 'product_id' => $product->id, 'server_id' => 'none', 'currency' => 'USD', 'expires_at' => $service->expires_at->toDateTimeString(), 'pricing' => $typed];

        $this->performAdminAction('PUT', route('admin.services.update', $service), $form, ['admin.manage_services', 'admin.show_services'])->assertSessionHasNoErrors();

        $row = Pricing::where(['related_type' => 'service', 'related_id' => $service->id])->first();
        $this->assertSame($kept, $row === null ? null : array_map(fn ($amount) => $amount === null ? null : (float) $amount, [$row->monthly, $row->quarterly, $row->annually, $row->setup_monthly]));
        $this->assertEquals($kept[0] ?? 10, Service::find($service->id)->renewalPrice()->price_ht);
    }
}
