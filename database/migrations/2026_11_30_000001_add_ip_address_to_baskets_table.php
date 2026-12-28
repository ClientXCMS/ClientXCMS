<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ip_address column was added to the original create_baskets_table migration, so installs created before
     * that change never got it. CustomerObserver::deleting() updates it: without the column, deleting a customer
     * account fails with "Unknown column 'ip_address'".
     */
    public function up(): void
    {
        if (Schema::hasTable('baskets') && ! Schema::hasColumn('baskets', 'ip_address')) {
            Schema::table('baskets', function (Blueprint $table) {
                $table->string('ip_address')->nullable()->after('user_id');
            });
        }
    }

    public function down(): void
    {
        // The column belongs to the original schema: nothing to revert.
    }
};
