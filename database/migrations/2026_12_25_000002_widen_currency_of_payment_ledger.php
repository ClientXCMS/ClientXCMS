<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['payment_transactions', 'e_reporting_entries'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('currency')->change());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            // A longer currency does not fit the former column: the table that holds one keeps the wide column.
            if (! DB::table($table)->whereRaw('CHAR_LENGTH(currency) > 3')->exists()) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->char('currency', 3)->change());
            }
        }
    }
};
