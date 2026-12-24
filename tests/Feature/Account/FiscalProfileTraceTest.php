<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FiscalProfileTraceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'BE', 'valid' => false]), '*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create(['country' => 'FR', 'region' => 'Rhône', 'address' => '1 rue du Test', 'city' => 'Lyon', 'zipcode' => '69001']);
    }

    public function test_the_check_of_a_vat_number_is_limited_for_each_customer_on_the_site_and_the_api(): void
    {
        $this->actingAs($this->customer);
        foreach (range(1, 10) as $number) {
            $this->put(route('front.billing-profile.update'), $this->business('BE010000000'.$number))->assertSessionHasErrors(['vat_number' => __('einvoicing.profile.vat_number_invalid')]);
        }
        $this->assertSame(10, $this->checks());

        $this->put(route('front.billing-profile.update'), $this->business('BE0200000000'))->assertSessionHasErrors(['vat_number' => __('einvoicing.profile.vat_number_throttled', ['minutes' => 10])]);
        $this->put(route('front.billing-profile.update'), $this->business(null))->assertSessionHasNoErrors();
        Sanctum::actingAs($this->customer, ['client-api']);
        $this->putJson('/api/client/profile/fiscal', $this->business('BE0300000000'))->assertStatus(429)->assertJsonValidationErrors('vat_number');

        $this->assertSame(10, $this->checks());
        $this->assertNull($this->customer->fresh()->vat_number);
        $this->assertSame('Example SARL', $this->customer->fresh()->legal_name);
    }

    public function test_a_number_waiting_for_its_confirmation_never_blocks_the_profile(): void
    {
        $this->customer->forceFill(['customer_type' => 'business', 'legal_name' => 'Example SARL', 'siren' => '123456789', 'vat_number' => 'BE0123456789'])->save();
        $this->actingAs($this->customer);

        foreach (range(1, 12) as $city) {
            $this->put(route('front.billing-profile.update'), ['city' => 'City '.$city] + $this->business('BE0123456789'))->assertSessionHasNoErrors();
        }

        $this->assertSame('City 12', $this->customer->fresh()->city);
    }

    public function test_the_change_of_the_company_country_by_staff_is_recorded(): void
    {
        $data = ['company_country' => 'DE'] + $this->business(null);

        $this->performAdminAction('PUT', route('admin.customers.fiscal-profile.update', $this->customer), $data, ['admin.show_invoices'])->assertForbidden();
        $this->assertCount(0, $this->countryChanges());

        $this->performAdminAction('PUT', route('admin.customers.fiscal-profile.update', $this->customer), $data, ['admin.manage_customers', 'admin.show_customers'])->assertRedirect()->assertSessionHasNoErrors();
        $this->performAdminAction('PUT', route('admin.customers.fiscal-profile.update', $this->customer), $data, ['admin.manage_customers', 'admin.show_customers']);

        $log = $this->countryChanges()->sole();
        $this->assertSame([auth('admin')->id(), null], [$log->staff_id, $log->customer_id]);
        $this->assertSame([['company_country', null, 'DE']], $log->entries->map(fn ($entry) => [$entry->attribute, $entry->old_value, $entry->new_value])->all());
    }

    public function test_the_change_of_their_country_by_a_customer_is_recorded_until_their_account_is_deleted(): void
    {
        Sanctum::actingAs($this->customer, ['client-api']);
        $this->putJson('/api/client/profile', ['country' => 'BE'])->assertOk();

        $log = $this->countryChanges()->sole();
        $this->assertSame([null, $this->customer->id], [$log->staff_id, $log->customer_id]);
        $this->assertSame([['country', 'FR', 'BE']], $log->entries->map(fn ($entry) => [$entry->attribute, $entry->old_value, $entry->new_value])->all());

        $this->customer->fresh()->delete();
        $this->assertCount(0, $this->countryChanges());
    }

    public function test_the_api_accepts_the_same_countries_as_the_site(): void
    {
        Sanctum::actingAs($this->customer, ['client-api']);

        foreach (['ZZ', 'France', '', null] as $country) {
            $this->putJson('/api/client/profile', ['country' => $country])->assertStatus(422)->assertJsonValidationErrors('country');
            $this->putJson('/api/client/profile/fiscal', ['country' => $country] + $this->business(null))->assertStatus(422)->assertJsonValidationErrors('country');
        }
        $this->putJson('/api/client/profile', ['city' => 'Paris'])->assertOk();

        $this->assertSame(['FR', 'Paris'], [$this->customer->fresh()->country, $this->customer->fresh()->city]);
    }

    private function business(?string $vatNumber): array
    {
        return [
            'customer_type' => 'business', 'legal_name' => 'Example SARL', 'siren' => '123456789', 'vat_number' => $vatNumber,
            'address' => '1 rue du Test', 'zipcode' => '69001', 'city' => 'Lyon', 'region' => 'Rhône', 'country' => 'FR',
        ];
    }

    private function checks(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'ec.europa.eu'))->count();
    }

    private function countryChanges()
    {
        return ActionLog::where('action', ActionLog::RESOURCE_UPDATED)->where('model', Customer::class)->where('model_id', $this->customer->id)
            ->with('entries')->get()->filter(fn ($log) => $log->entries->whereIn('attribute', ['country', 'company_country'])->isNotEmpty())->values();
    }
}
