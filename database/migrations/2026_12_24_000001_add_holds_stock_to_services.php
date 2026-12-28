<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('services') && ! Schema::hasColumn('services', 'holds_stock')) {
            Schema::table('services', function (Blueprint $table) {
                $table->boolean('holds_stock')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('services', 'holds_stock')) {
            Schema::table('services', fn (Blueprint $table) => $table->dropColumn('holds_stock'));
        }
    }
};
