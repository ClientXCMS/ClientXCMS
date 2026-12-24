<?php

namespace Tests\Feature\Api\Application;

use App\Http\Controllers\Api\AbstractApiController;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Store\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

class ListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function listedIds(string $resource, string $query): array
    {
        $ids = $this->performAction('GET', "/api/application/{$resource}?{$query}")->assertOk()->json('data.*.id');
        sort($ids);

        return $ids;
    }

    public function test_an_identifier_filter_returns_only_that_identifier(): void
    {
        foreach ([501, 5010, 5501] as $id) {
            Customer::factory()->create(['id' => $id]);
        }
        $invoice = Invoice::factory()->create(['customer_id' => 501]);
        $other = Invoice::factory()->create(['customer_id' => 5010]);
        Invoice::factory()->create(['customer_id' => 5501]);

        $this->assertSame([501], $this->listedIds('customers', 'filter[id]=501'));
        $this->assertSame([$invoice->id], $this->listedIds('invoices', 'filter[customer_id]=501'));
        $this->assertSame([$invoice->id, $other->id], $this->listedIds('invoices', 'filter[customer_id]=501,5010'));
    }

    public function test_a_closed_value_filter_matches_the_whole_value(): void
    {
        $customer = Customer::factory()->create();
        $service = $this->createServiceModel($customer->id, 'active');
        $cancelled = ActionLog::log(ActionLog::SERVICE_CANCELLED, null, 1);
        ActionLog::log(ActionLog::SERVICE_UNCANCELLED, null, 1);

        $this->assertSame([$service->id], $this->listedIds('services', 'filter[status]=active'));
        $this->assertSame([], $this->listedIds('services', 'filter[status]=act'));
        $this->assertSame([$cancelled->id], $this->listedIds('logs', 'filter[action]=service_cancelled'));
        $this->assertSame([], $this->listedIds('logs', 'filter[action]=cancelled'));
    }

    public function test_a_boolean_filter_separates_true_from_false(): void
    {
        $pinned = $this->createProductModel();
        $pinned->forceFill(['pinned' => true])->save();
        $plain = $this->createProductModel();

        $this->assertSame([$pinned->id], $this->listedIds('products', 'filter[pinned]=true'));
        $this->assertSame([$plain->id], $this->listedIds('products', 'filter[pinned]=false'));
    }

    public function test_an_amount_filter_compares_the_amount(): void
    {
        $price = Pricing::factory()->create(['monthly' => 3.99]);
        Pricing::factory()->create(['monthly' => 13.99]);
        Customer::factory()->create();
        $invoice = Invoice::factory()->create();
        $invoice->forceFill(['total' => 24.9])->saveQuietly();
        Invoice::factory()->create()->forceFill(['total' => 124.9])->saveQuietly();

        $this->assertSame([$price->id], $this->listedIds('pricings', 'filter[monthly]=3.99'));
        $this->assertSame([$invoice->id], $this->listedIds('invoices', 'filter[total]=24.9'));
    }

    public function test_text_and_dates_are_still_searched_by_part(): void
    {
        $customer = Customer::factory()->create(['email' => 'jeanne@example.com', 'firstname' => 'Jeanne']);
        $customer->forceFill(['created_at' => '2024-02-03 10:11:12'])->saveQuietly();
        Customer::factory()->create(['email' => 'paul@example.org', 'firstname' => 'Paul']);
        $ticket = SupportTicket::factory()->create(['subject' => 'Panne du serveur web']);
        SupportTicket::factory()->create(['subject' => 'Question de facturation']);

        $this->assertSame([$customer->id], $this->listedIds('customers', 'filter[email]=example.com'));
        $this->assertSame([$customer->id], $this->listedIds('customers', 'filter[firstname]=jean'));
        $this->assertSame([$customer->id], $this->listedIds('customers', 'filter[created_at]=2024-02-03'));
        $this->assertSame([$ticket->id], $this->listedIds('tickets', 'filter[subject]=serveur'));
    }

    public function test_an_empty_filter_does_not_narrow_the_list(): void
    {
        $customer = Customer::factory()->create();
        $service = $this->createServiceModel($customer->id);

        $this->assertSame([$service->id], $this->listedIds('services', 'filter[status]='));
    }

    public function test_every_filter_and_sort_of_a_list_is_a_column_of_its_table(): void
    {
        $checked = 0;
        $unknown = [];
        foreach (File::allFiles(app_path('Http/Controllers/Api')) as $file) {
            $class = 'App\\Http\\Controllers\\Api\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! is_subclass_of($class, AbstractApiController::class)) {
                continue;
            }
            $checked++;
            $defaults = (new ReflectionClass($class))->getDefaultProperties();
            $columns = Schema::getColumnListing((new $defaults['model'])->getTable());
            $declared = array_merge($defaults['filters'], $defaults['amountFilters'], $defaults['sorts']);
            foreach (array_diff($declared, $columns) as $name) {
                $unknown[] = class_basename($class).': '.$name;
            }
        }

        $this->assertSame(13, $checked);
        $this->assertSame([], $unknown);
    }

    public function test_the_log_is_filtered_by_a_short_or_a_full_model_name(): void
    {
        $customer = ActionLog::log(ActionLog::OTHER, Customer::class, 1);
        $invoice = ActionLog::log(ActionLog::OTHER, Invoice::class, 1);
        ActionLog::log(ActionLog::OTHER, 'App\\Models\\Account\\CustomerNote', 1);
        ActionLog::log(ActionLog::OTHER, 'App\\Models\\Account\\FormerCustomer', 1);

        $this->assertSame([$customer->id], $this->listedIds('logs', 'filter[model]=Customer'));
        $this->assertSame([$customer->id], $this->listedIds('logs', 'filter[model]='.urlencode(Customer::class)));
        $this->assertSame([$customer->id, $invoice->id], $this->listedIds('logs', 'filter[model]=Customer,Invoice'));
        $this->assertSame([], $this->listedIds('logs', 'filter[model]=Custom%25'));
    }
}
