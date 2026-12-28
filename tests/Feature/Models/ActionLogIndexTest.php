<?php

namespace Tests\Feature\Models;

use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ActionLogIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_journal_is_indexed_once_however_often_the_migration_runs(): void
    {
        (require database_path('migrations/2026_12_25_000004_index_action_logs.php'))->up();

        $columns = array_column(Schema::getIndexes('action_logs'), 'columns');
        foreach ([['action', 'model', 'created_at'], ['model', 'model_id']] as $index) {
            $this->assertCount(1, array_keys($columns, $index), implode(', ', $index));
        }
    }

    // The column holds text: compared with a number, it is read without its index.
    public function test_the_history_of_a_record_is_looked_up_by_a_text_identifier(): void
    {
        $customer = $this->createCustomerModel();
        ActionLog::log(ActionLog::NEW_LOGIN, $customer::class, $customer->id);
        ActionLog::log(ActionLog::NEW_LOGIN, $customer::class, $customer->id + 1);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'balance' => 5]);
        DB::enableQueryLog();

        $this->assertSame([(string) $customer->id], $customer->getLogsAction(ActionLog::NEW_LOGIN)->pluck('model_id')->all());
        $this->assertContains((string) $customer->id, $customer->getLogsAction()->pluck('model_id')->all());
        $this->assertSame(0.0, $invoice->paidFromBalance());

        $lookups = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], '`action_logs`'));
        $this->assertCount(3, $lookups);
        foreach ($lookups as $lookup) {
            $this->assertContains((string) $customer->id, $lookup['bindings'], $lookup['query']);
        }
    }
}
