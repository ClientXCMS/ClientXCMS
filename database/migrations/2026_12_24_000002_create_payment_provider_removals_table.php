<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_provider_removals')) {
            return;
        }
        Schema::create('payment_provider_removals', function (Blueprint $table) {
            $table->id();
            $table->string('gateway');
            $table->unsignedBigInteger('customer_id');
            $table->text('reference')->nullable();
            $table->string('error')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index('payment_provider_removals_next_attempt_at_index');
            $table->timestamp('abandoned_at')->nullable()->index('payment_provider_removals_abandoned_at_index');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_provider_removals');
    }
};
