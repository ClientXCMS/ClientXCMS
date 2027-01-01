<?php

namespace Tests\Feature\Models;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServiceRenewalIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_renewals_are_indexed_once_by_service_and_by_invoice_whatever_was_there_before(): void
    {
        $this->assertSame([1, 1], $this->indexes());
        $migration = require database_path('migrations/2027_01_01_000001_index_service_renewals.php');

        $migration->up();
        $this->assertSame([1, 1], $this->indexes());

        $migration->down();
        $this->assertSame([0, 0], $this->indexes());

        Schema::table('service_renewals', fn (Blueprint $table) => $table->index('service_id', 'added_by_hand'));
        $migration->up();
        $this->assertSame([1, 1], $this->indexes());

        $migration->down();
        $this->assertSame([1, 0], $this->indexes());

        Schema::table('service_renewals', fn (Blueprint $table) => $table->dropIndex('added_by_hand'));
        $migration->up();
        $this->assertSame([1, 1], $this->indexes());
    }

    private function indexes(): array
    {
        $columns = array_column(Schema::getIndexes('service_renewals'), 'columns');

        return [count(array_keys($columns, ['service_id'])), count(array_keys($columns, ['invoice_id']))];
    }
}
