<?php

namespace Tests\Feature\Errors;

use App\Contracts\Store\ProductConfigInterface;
use App\Core\License\License;
use App\Core\License\LicenseGateway;
use App\Exceptions\AccountLinkRequiredException;
use App\Http\Controllers\Admin\Store\GroupController;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Group;
use Database\Seeders\AdminSeeder;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\ThrowingProductType;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class StaffErrorMessageTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private const DETAIL = 'SQLSTATE[HY000] <b>/srv/app/storage</b>';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.debug', false);
        Exceptions::fake();
    }

    #[DataProvider('failingActions')]
    public function test_an_unexpected_failure_shows_a_generic_message_and_is_recorded_once(string $action): void
    {
        $response = $this->{$action}();

        $this->assertSame(__('global.unexpected_error'), $this->shownTo($response));
        Exceptions::assertReportedCount(1);
    }

    #[DataProvider('failingActions')]
    public function test_debug_mode_shows_the_detail_to_the_staff(string $action): void
    {
        config()->set('app.debug', true);

        $this->assertStringContainsString(self::DETAIL, $this->shownTo($this->{$action}()));
    }

    public static function failingActions(): array
    {
        return collect([
            'listGroups', 'listGroupsInBackground', 'cloneGroup', 'updateService', 'renewService', 'deliverService', 'reinstallService',
            'payInvoice', 'updateCore', 'updateCoreInBackground', 'linkLicense',
        ])->mapWithKeys(fn (string $action) => [$action => [$action]])->all();
    }

    public function test_a_product_page_shows_a_failed_configuration_form_as_text(): void
    {
        app('extension')->addProductType(new class(new \RuntimeException(self::DETAIL)) extends ThrowingProductType
        {
            public function __construct(private \Throwable $configFailure)
            {
                parent::__construct($configFailure);
            }

            public function config(): ?ProductConfigInterface
            {
                throw $this->configFailure;
            }
        });
        $product = $this->createProductModel();
        $product->update(['type' => ThrowingProductType::UUID]);
        $url = route('admin.products.show', $product);

        $this->performAdminAction('GET', $url)->assertOk()->assertSee(__('global.unexpected_error'))->assertDontSee('SQLSTATE');
        config()->set('app.debug', true);
        $this->performAdminAction('GET', $url)->assertOk()->assertSee(self::DETAIL)->assertDontSee(self::DETAIL, false);
    }

    public function test_an_unreadable_log_link_shows_a_generic_message(): void
    {
        $this->performAdminAction('GET', route('admin.history.index', ['l' => 'unreadable']))
            ->assertSessionHas('error', __('global.unexpected_error'));
    }

    #[DataProvider('translationDownloads')]
    public function test_a_failed_translation_download_shows_a_generic_message(string $route, array $parameters, bool $json): void
    {
        Http::fake(['*' => Http::response('', 403)]);
        Cache::forever('locales', collect(['fr_FR' => ['key' => 'fr_FR', 'name' => 'Français', 'flag' => 'fr', 'is_downloaded' => true, 'is_default' => true, 'is_enabled' => true]]));

        $response = $json ? $this->performAdminAction('POST', route($route, $parameters)) : $this->submit(route($route, $parameters));

        $this->assertSame(__('global.unexpected_error'), $this->shownTo($response));
        $json && $response->assertStatus(422);
        Exceptions::assertReported(fn (\Exception $e) => str_contains($e->getMessage(), 'could not be downloaded'));
    }

    public static function translationDownloads(): array
    {
        return [
            'one locale' => ['admin.locales.download', ['locale' => 'fr_FR'], false],
            'every locale' => ['admin.update.translations', [], false],
            'every locale in background' => ['admin.update.translations', [], true],
        ];
    }

    public function test_a_reason_the_staff_can_act_on_stays_readable(): void
    {
        $this->useLicense(new AccountLinkRequiredException);
        $this->submit(route('admin.update'))->assertSessionHas('error', __('admin.license.link_required'));

        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['billing' => 'onetime']);
        $this->performAdminAction('POST', route('admin.services.renew', $service), ['invoice_id' => 'none', 'billing' => 'onetime'])
            ->assertSessionHas('error', 'Cannot create invoice for onetime billing');

        $invoice = $this->pendingInvoice();
        $this->performAdminAction('POST', route('admin.invoices.pay', $invoice), ['source' => 'removed_card'])
            ->assertSessionHas('error', __('store.checkout.payment_method_not_found'));
        Exceptions::assertNothingReported();
    }

    private function shownTo(TestResponse $response): string
    {
        return (string) ($response->baseResponse instanceof JsonResponse
            ? ($response->json('error') ?? $response->json('message'))
            : session('error'));
    }

    // performAdminAction() always asks for JSON: a form gets its message in the session.
    private function submit(string $url): TestResponse
    {
        $this->seed(AdminSeeder::class);

        return $this->be(Admin::first(), 'admin')->post($url);
    }

    private function listGroups(): TestResponse
    {
        $this->app->bind(GroupController::class, fn () => new class(self::DETAIL) extends GroupController
        {
            public function __construct(private string $detail) {}

            protected function queryIndex(): LengthAwarePaginator
            {
                throw new \RuntimeException($this->detail);
            }
        });

        return $this->performAdminAction('GET', route('admin.groups.index'));
    }

    private function listGroupsInBackground(): TestResponse
    {
        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->listGroups()->assertStatus(500);
    }

    private function cloneGroup(): TestResponse
    {
        $group = $this->createGroupModel();
        Group::creating(fn () => throw new \RuntimeException(self::DETAIL));

        return $this->performAdminAction('PUT', route('admin.groups.clone', $group));
    }

    private function updateService(): TestResponse
    {
        $service = $this->serviceWithDriver(new RecordingServerType);
        Service::updating(fn () => throw new \RuntimeException(self::DETAIL));

        return $this->performAdminAction('PUT', route('admin.services.update', $service), [
            'name' => 'Renamed', 'customer_id' => $service->customer_id, 'type' => $service->type, 'status' => 'pending', 'currency' => 'USD', 'billing' => 'monthly', 'product_id' => 'none', 'server_id' => 'none',
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ]);
    }

    private function renewService(): TestResponse
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        Invoice::creating(fn () => throw new \RuntimeException(self::DETAIL));

        return $this->performAdminAction('POST', route('admin.services.renew', $service), ['invoice_id' => 'none', 'billing' => 'monthly']);
    }

    private function deliverService(): TestResponse
    {
        $service = $this->serviceWithDriver(new RecordingServerType);
        Service::updating(fn () => throw new \RuntimeException(self::DETAIL));

        return $this->performAdminAction('POST', route('admin.services.delivery', $service));
    }

    private function reinstallService(): TestResponse
    {
        $driver = new RecordingServerType;
        $driver->expireFailure = new \RuntimeException(self::DETAIL);

        return $this->performAdminAction('POST', route('admin.services.reinstall', $this->serviceWithDriver($driver)));
    }

    private function payInvoice(): TestResponse
    {
        $this->fakeSavedCardGateway(new \RuntimeException(self::DETAIL));
        $invoice = $this->pendingInvoice();

        return $this->performAdminAction('POST', route('admin.invoices.pay', $invoice), ['source' => 'card_'.$invoice->customer_id]);
    }

    private function pendingInvoice(): Invoice
    {
        $customer = $this->createCustomerModel();

        return Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'subtotal' => 40, 'tax' => 0, 'total' => 40]);
    }

    private function updateCore(bool $json = false): TestResponse
    {
        $this->useLicense(new \RuntimeException(self::DETAIL));

        return $json ? $this->performAdminAction('POST', route('admin.update')) : $this->submit(route('admin.update'));
    }

    private function updateCoreInBackground(): TestResponse
    {
        return $this->updateCore(true)->assertStatus(500);
    }

    private function linkLicense(): TestResponse
    {
        $this->useLicense(new ClientException(self::DETAIL, new Request('POST', '/checker'), new Response(403, [], '{"message":"refused"}')));

        return $this->performAdminAction('GET', route('licensing.return', ['code' => 'code']));
    }

    private function serviceWithDriver(RecordingServerType $driver): Service
    {
        app('extension')->addProductType(new RecordingProductType($driver));
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'pending');
        $service->type = RecordingServerType::UUID;
        $service->saveQuietly();

        return $service;
    }

    private function useLicense(\Exception $failure): void
    {
        $this->app->instance('license', new class($failure) extends LicenseGateway
        {
            public function __construct(private \Exception $failure)
            {
                parent::__construct();
            }

            public function getAccessToken(string $code)
            {
                return ['access_token' => 'access', 'refresh_token' => 'refresh'];
            }

            public function getLicense(?string $token = null, bool $force = false): License
            {
                throw $this->failure;
            }

            public function download(string $uuid, $resource)
            {
                throw $this->failure;
            }
        });
    }
}
