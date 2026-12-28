<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'terms_accepted_at')) {
            Schema::table('customers', fn (Blueprint $table) => $table->timestamp('terms_accepted_at')->nullable());
        }
        if (! Schema::hasColumn('customers', 'terms_accepted_link')) {
            Schema::table('customers', fn (Blueprint $table) => $table->text('terms_accepted_link')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['terms_accepted_at', 'terms_accepted_link'] as $column) {
            if (Schema::hasColumn('customers', $column)) {
                Schema::table('customers', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
