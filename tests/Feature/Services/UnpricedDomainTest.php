<?php

namespace Tests\Feature\Services;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\DomainTld;
use App\Models\Store\DomainTldPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UnpricedDomainTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->createCustomerModel();
        $this->domain = $this->createServiceModel($this->customer->id, 'active', []);
        $this->domain->type = 'domain';
        $this->domain->billing = 'annually';
        $this->domain->data = ['domain' => 'my-shop.example', 'tld' => '.example'];
        $this->domain->save();
    }

    public function test_the_client_api_answers_without_a_price(): void
    {
        $priced = $this->createServiceModel($this->customer->id);
        Sanctum::actingAs($this->customer, ['*']);

        $this->getJson('/api/client/services/'.$this->domain->id)->assertOk()
            ->assertJsonPath('data.id', $this->domain->id)->assertJsonPath('data.price_ht', null)->assertJsonPath('data.price_ttc', null);
        $prices = collect($this->getJson('/api/client/services')->assertOk()->json('data'))->pluck('price_ht', 'id');
        $this->assertNull($prices[$this->domain->id]);
        $this->assertEquals(10, $prices[$priced->id]);
    }

    #[DataProvider('clientPages')]
    public function test_the_client_area_says_that_the_price_is_unavailable(string $route, array $parameters): void
    {
        $parameters = array_map(fn () => $this->domain->uuid, $parameters);

        $this->actingAs($this->customer, 'web')->get(route($route, $parameters))->assertOk()->assertSee(__('client.services.price_unavailable'));
    }

    public static function clientPages(): array
    {
        return ['list' => ['front.services.index', []], 'service' => ['front.services.show', ['service' => '']], 'renewal' => ['front.services.renewal', ['service' => '']]];
    }

    public function test_the_staff_lists_say_that_the_price_is_unavailable(): void
    {
        $this->performAdminAction('GET', route('admin.services.index'))->assertOk()->assertSee(__('client.services.price_unavailable'));
        $this->performAdminAction('GET', route('admin.customers.show', $this->customer))->assertOk()->assertSee(__('client.services.price_unavailable'));
    }

    public function test_the_team_is_told_where_to_set_the_price_of_a_domain_that_was_not_renewed(): void
    {
        $this->domain->update(['expires_at' => now()->addDays(3)]);

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame(0, Invoice::count());
        $log = ActionLog::where('action', ActionLog::SERVICE_RENEWAL_UNPRICED)->sole();
        $this->assertStringEndsWith(__('provisioning.admin.services.renewals.no_price_domain_help'), $log->payload['message']);
    }

    public function test_a_missing_price_is_neither_free_nor_kept_once_the_price_exists(): void
    {
        $this->assertFalse($this->domain->isFree());
        $this->assertNull($this->domain->displayedPrice());

        $tld = DomainTld::create(['extension' => '.example', 'status' => 'active', 'default_nameservers' => ['ns1.example.net', 'ns2.example.net']]);
        DomainTldPrice::create(['domain_tld_id' => $tld->id, 'currency' => 'USD', 'action' => 'renew', 'billing' => 'annually', 'price' => 12, 'setup' => 0]);

        $this->assertEquals(12, $this->domain->fresh()->displayedPrice()->price_ht);
    }
}
