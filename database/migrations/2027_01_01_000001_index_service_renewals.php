<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'service_renewals_service_id_index' => ['service_id'],
        'service_renewals_invoice_id_index' => ['invoice_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('service_renewals', $columns)) {
                Schema::table('service_renewals', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('service_renewals', $name)) {
                Schema::table('service_renewals', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
