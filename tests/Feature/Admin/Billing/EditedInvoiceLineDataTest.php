<?php

namespace Tests\Feature\Admin\Billing;

use App\Abstracts\AbstractProductData;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class EditedInvoiceLineDataTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    private Invoice $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $customer = Customer::factory()->create();
        $this->service = $this->createServiceModel($customer->id, prices: ['monthly' => 10, 'annually' => 100])->refresh();
        $this->draft = InvoiceService::createFreshInvoice($customer->id, 'USD', 'Draft');
    }

    #[TestWith([[]])]
    #[TestWith([['billing' => '']])]
    public function test_a_renewal_edited_by_staff_renews_the_period_it_was_made_for(array $fields): void
    {
        InvoiceService::appendServiceOnExistingInvoice($this->service, $this->draft, 'annually');
        $expiresAt = $this->service->expires_at->copy();
        $line = $this->draft->items()->firstOrFail();
        $data = $line->data;

        $this->edit($line, $fields);

        $edited = $line->fresh();
        $this->performAdminAction('POST', route('admin.invoices.validate', $this->draft))->assertSessionHas('success');
        $this->draft->fresh()->complete();
        $this->assertSame($expiresAt->addYear()->toDateString(), $this->service->fresh()->expires_at->toDateString());
        $this->assertSame([$data, 80.0], [$edited->data, $edited->unit_price_ht]);
    }

    public function test_an_option_line_edited_by_staff_keeps_its_value_and_its_end_date(): void
    {
        $data = ['value' => '4', 'key' => 'memory', 'months' => 1, 'expires_at' => '10-04-27 14:05'];
        $line = $this->line('config_option', $this->createOptionModel()->id, $data);

        $this->edit($line);

        $this->assertEquals($data, $line->fresh()->data);
    }

    public function test_a_product_line_edited_by_staff_keeps_what_its_form_does_not_ask(): void
    {
        $line = $this->line('service', $this->createProductModel()->id, ['billing' => 'annually', 'options' => ['memory' => '4'], 'note' => 'kept']);

        $this->edit($line, ['billing' => '']);
        $this->assertHas(['billing' => 'annually', 'options' => ['memory' => '4'], 'note' => 'kept'], $line);

        $this->edit($line, ['billing' => 'monthly']);
        $this->assertHas(['billing' => 'monthly', 'options' => ['memory' => '4'], 'note' => 'kept'], $line);
    }

    public function test_a_field_of_the_product_form_left_empty_by_staff_is_cleared(): void
    {
        app('extension')->addProductType(new RecordingProductType(new RecordingServerType, new class extends AbstractProductData
        {
            protected array $parameters = ['hostname', 'backup'];

            public function validate(): array
            {
                return ['hostname' => 'required|string', 'backup' => 'nullable|string'];
            }
        }));
        $product = $this->createProductModel();
        $product->update(['type' => RecordingServerType::UUID]);
        $line = $this->line('service', $product->id, ['billing' => 'monthly', 'hostname' => 'old', 'backup' => 'on', 'note' => 'kept']);

        $this->edit($line, ['billing' => 'monthly', 'hostname' => 'new']);

        $this->assertHas(['billing' => 'monthly', 'hostname' => 'new', 'note' => 'kept'], $line);
        $this->assertArrayNotHasKey('backup', $line->fresh()->data);
    }

    private function line(string $type, int $relatedId, array $data): InvoiceItem
    {
        return $this->draft->items()->create([
            'name' => 'Line', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
            'type' => $type, 'related_id' => $relatedId, 'data' => $data,
        ]);
    }

    private function edit(InvoiceItem $line, array $fields = []): void
    {
        $this->performAdminAction('PATCH', route('admin.invoices.updateitem', [$this->draft, $line]), $fields + [
            'name' => 'Line', 'quantity' => 1, 'unit_price_ht' => 80, 'unit_price_ttc' => 96, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'coupon_id' => 'none',
        ])->assertRedirect()->assertSessionHas('success');
    }

    private function assertHas(array $expected, InvoiceItem $line): void
    {
        $this->assertSame($expected, array_intersect_key(array_replace($expected, $line->fresh()->data), $expected));
        $this->assertSame([], array_diff_key($expected, $line->fresh()->data));
    }
}
