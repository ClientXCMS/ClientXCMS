<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_items') && ! Schema::hasColumn('invoice_items', 'delivering_at')) {
            Schema::table('invoice_items', function (Blueprint $table) {
                $table->timestamp('delivering_at')->nullable()->after('delivered_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice_items', 'delivering_at')) {
            Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn('delivering_at'));
        }
    }
};
