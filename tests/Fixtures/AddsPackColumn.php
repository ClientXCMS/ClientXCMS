<?php

namespace Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait AddsPackColumn
{
    use RefreshDatabase;

    protected function afterRefreshingDatabase(): void
    {
        // The column of the pack addon. Adding it ends the transaction of the test, opened again here.
        if (! Schema::hasColumn('services', 'pack_id')) {
            Schema::table('services', fn (Blueprint $table) => $table->unsignedBigInteger('pack_id')->nullable());
            DB::connection()->getPdo()->beginTransaction();
        }
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }
}
