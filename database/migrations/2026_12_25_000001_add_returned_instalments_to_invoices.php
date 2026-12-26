<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'paid_from_balance')) {
            Schema::table('invoices', fn (Blueprint $table) => $table->decimal('paid_from_balance', 10, 2)->nullable()->after('balance'));
        }
        if (! Schema::hasColumn('invoices', 'balance_returned_at')) {
            Schema::table('invoices', fn (Blueprint $table) => $table->timestamp('balance_returned_at')->nullable()->after('paid_from_balance'));
        }
    }

    public function down(): void
    {
        foreach (['paid_from_balance', 'balance_returned_at'] as $column) {
            if (Schema::hasColumn('invoices', $column)) {
                Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
