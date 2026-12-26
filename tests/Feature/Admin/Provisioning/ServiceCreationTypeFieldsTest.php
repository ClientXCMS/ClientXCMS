<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Contracts\Store\ProductDataInterface;
use App\Exceptions\ExternalApiException;
use App\Models\ActionLog;
use App\Models\Metadata;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingImportService;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceCreationTypeFieldsTest extends TestCase
{
    use RefreshDatabase;

    private RecordingImportService $importer;

    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $data = $this->createStub(ProductDataInterface::class);
        $data->method('validate')->willReturn(['hostname' => 'required|string']);
        $data->method('parameters')->willReturnCallback(fn ($dto) => ['hostname' => $dto->parameters['hostname']]);
        $driver = new RecordingServerType;
        $driver->importer = $this->importer = new RecordingImportService;
        $this->importer->rules = ['account' => 'required|string'];
        app('extension')->addProductType(new RecordingProductType($driver, $data));
        $this->customerId = $this->createCustomerModel()->id;
    }

    public static function forms(): array
    {
        return ['creation' => ['create', 'hostname'], 'import' => ['import', 'account']];
    }

    #[DataProvider('forms')]
    public function test_nothing_is_created_while_a_field_of_the_type_is_refused(string $button, string $field): void
    {
        $before = $this->rows();

        $this->submit($button)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->submit($button)->assertUnprocessable();

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->importer->imported);
    }

    #[DataProvider('forms')]
    public function test_the_service_is_created_once_the_fields_of_the_type_are_accepted(string $button, string $field): void
    {
        $this->submit($button, [$field => 'vps-1'])->assertRedirect()->assertSessionHasNoErrors();

        $service = Service::sole();
        $this->assertSame($button === 'import' ? [[$service->id], 'vps-1', Service::STATUS_ACTIVE] : [[], null, Service::STATUS_PENDING], [$this->importer->imported, $this->importer->received['account'] ?? null, $service->status]);
        $this->assertSame($button === 'create' ? 'vps-1' : null, $service->data['hostname'] ?? null);
    }

    public function test_the_page_shows_the_refusal_and_keeps_what_was_typed(): void
    {
        $page = route('admin.services.create', ['customer_id' => $this->customerId, 'type' => RecordingServerType::UUID, 'product_id' => 'none']);

        $this->actingAs($this->createAdminModel(), 'admin')->from($page)->post(route('admin.services.store'), $this->form('create', ['name' => 'Typed name']))
            ->assertRedirect($page)->assertSessionHasErrors('hostname')->assertSessionHas('error', session('errors')->first('hostname'))
            ->assertSessionHasInput('name', 'Typed name');
    }

    public static function refusals(): array
    {
        return ['answer' => ['Account not found'], 'exception' => [new ExternalApiException('Account not found')]];
    }

    #[DataProvider('refusals')]
    public function test_nothing_is_kept_of_an_import_that_the_server_refuses(string|ExternalApiException $refusal): void
    {
        $this->importer->refusal = $refusal;
        $before = $this->rows();

        $this->submit('import', ['account' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors(['import' => 'Account not found']);

        $this->assertSame($before, $this->rows());
    }

    private function rows(): array
    {
        return [Service::withTrashed()->count(), Metadata::where('model_type', Service::class)->count(), Pricing::where('related_type', 'service')->count(), ActionLog::where('model', Service::class)->count()];
    }

    private function submit(string $button, array $fields = []): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.store'), $this->form($button, $fields));
    }

    private function form(string $button, array $fields): array
    {
        return $fields + [
            'name' => 'New service', 'customer_id' => $this->customerId, 'type' => RecordingServerType::UUID, 'product_id' => 'none', 'server_id' => 'none',
            'currency' => 'USD', 'billing' => 'monthly', $button => true, 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ];
    }
}
