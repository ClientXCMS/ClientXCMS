<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\DelegablePanelProductType;
use Tests\TestCase;

class ServiceTabAccessTest extends TestCase
{
    use RefreshDatabase;

    private Customer $guest;

    private Service $service;

    /** @var list<array{string, array}> */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOffers(['vps.console' => 'Open the console']);
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->forceFill(['type' => 'vps', 'status' => Service::STATUS_ACTIVE])->saveQuietly();
        Event::listen(MessageLogged::class, function (MessageLogged $log) {
            if ($log->level === 'warning' && str_starts_with($log->message, 'provisioning.')) {
                $this->warnings[] = [$log->message, $log->context];
            }
        });
        $this->guest = Customer::factory()->create(['email' => 'guest@example.com', 'email_verified_at' => now()]);
    }

    public function test_the_owner_opens_and_sees_every_tab_of_the_module(): void
    {
        $this->actingAs($this->service->customer);

        $this->assertTabOpens('console', 'Content of the console');
        $this->assertTabOpens('notes', 'Content of the notes');
        $this->assertTabsListed(['console', 'notes', 'files', 'billing']);
        $this->assertSame([], $this->warnings, 'The owner needs no permission.');
    }

    public function test_an_invited_person_opens_a_tab_with_the_permission_of_this_tab(): void
    {
        $this->invite(['service.show', 'vps.console']);

        $this->assertTabOpens('console', 'Content of the console');
        $this->assertTabsListed(['console', 'notes', 'files']);
    }

    public function test_an_invited_person_without_the_permission_of_a_tab_neither_opens_nor_sees_it(): void
    {
        $this->invite(['service.show']);

        $this->assertTabNotFound('console');
        $this->assertTabNotFound('billing');
        $this->assertTabsListed(['notes', 'files']);
    }

    public function test_a_tab_whose_permission_cannot_be_shared_opens_with_the_right_to_see_the_service(): void
    {
        $this->invite(['service.show']);
        $this->assertTabOpens('files', 'Content of the files');

        CustomerAccountAccess::query()->update(['permissions' => ['vps.console']]);
        $this->assertTabNotFound('files');
        $tab = $this->service->productType()->panel()->getTab($this->service, 'files');
        $this->assertFalse($tab->isAllowedFor($this->guest, $this->service));
    }

    public function test_a_permission_that_cannot_be_shared_is_logged_once_a_day_without_naming_anyone(): void
    {
        $this->invite(['service.show']);
        $line = ['provisioning.tab_permission_not_offered', ['type' => 'vps', 'permission' => 'vps.files']];

        $this->assertTabOpens('files', 'Content of the files');
        $this->assertTabsListed(['notes', 'files']);
        $this->assertSame([$line], $this->warnings);

        $this->travel(25)->hours();
        $this->assertTabOpens('files', 'Content of the files');
        $this->assertSame([$line, $line], $this->warnings);
    }

    public function test_a_tab_needs_its_permission_as_soon_as_the_module_offers_it(): void
    {
        $this->moduleOffers(['vps.console' => 'Open the console', 'vps.files' => 'Manage the files']);
        $this->invite(['service.show']);
        $this->assertTabNotFound('files');
        $this->assertTabsListed(['notes']);

        CustomerAccountAccess::query()->update(['permissions' => ['service.show', 'vps.files']]);
        $this->assertTabOpens('files', 'Content of the files');
        $this->assertSame([], $this->warnings);
    }

    public function test_a_tab_without_a_permission_needs_the_right_to_see_the_service(): void
    {
        $this->invite(['service.show']);
        $this->assertTabOpens('notes', 'Content of the notes');

        CustomerAccountAccess::query()->update(['permissions' => ['vps.console']]);
        $this->assertTabNotFound('notes');
        $this->assertTabNotFound('console');
    }

    public function test_an_unknown_tab_is_not_found(): void
    {
        $this->actingAs($this->service->customer);
        $this->assertTabNotFound('unknown');

        $this->service->forceFill(['type' => 'none'])->saveQuietly();
        $this->assertTabNotFound('console');
    }

    public function test_a_tab_made_for_the_staff_is_not_found_in_the_customer_area(): void
    {
        $this->actingAs($this->service->customer);
        $this->assertTabNotFound('staff');
        $this->invite(['service.show']);
        $this->assertTabNotFound('staff');

        $this->performAdminAction('GET', route('admin.services.tab', ['service' => $this->service, 'tab' => 'staff']))
            ->assertOk()->assertSee('Content for the staff');
    }

    private function moduleOffers(array $permissions): void
    {
        app('extension')->addProductType(new DelegablePanelProductType('vps', fn () => $permissions, [
            ['uuid' => 'console', 'permission' => 'vps.console'],
            ['uuid' => 'notes'],
            ['uuid' => 'files', 'permission' => 'vps.files'],
            ['uuid' => 'billing', 'permission' => 'invoice.show'],
            ['uuid' => 'staff', 'permission' => 'vps.staff', 'admin' => true],
        ]));
    }

    private function invite(array $permissions): void
    {
        CustomerAccountAccess::create(['owner_customer_id' => $this->service->customer_id, 'sub_customer_id' => $this->guest->id, 'permissions' => $permissions, 'all_services' => true]);
        $this->actingAs($this->guest);
    }

    private function assertTabOpens(string $tab, string $content): void
    {
        $this->get($this->tabUrl($tab))->assertOk()->assertSee($content);
        $this->assertSame($content, $this->getJson($this->statusUrl($tab))->assertOk()->json('panel_html'));
    }

    private function assertTabNotFound(string $tab): void
    {
        $this->get($this->tabUrl($tab))->assertNotFound();
        $this->getJson($this->statusUrl($tab))->assertNotFound();
    }

    private function assertTabsListed(array $expected): void
    {
        foreach ([route('front.services.show', ['service' => $this->service]), $this->tabUrl('notes')] as $url) {
            $page = $this->get($url)->assertOk();
            foreach (['console', 'notes', 'files', 'billing', 'staff'] as $tab) {
                $assertion = in_array($tab, $expected, true) ? 'assertSee' : 'assertDontSee';
                $page->$assertion('Tab '.$tab);
            }
        }
    }

    private function tabUrl(string $tab): string
    {
        return route('front.services.tab', ['service' => $this->service, 'tab' => $tab]);
    }

    private function statusUrl(string $tab): string
    {
        return route('front.services.status', ['service' => $this->service, 'panel' => 1, 'tab' => $tab]);
    }
}
