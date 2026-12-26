<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'action_logs_action_model_created_at_index' => ['action', 'model', 'created_at'],
        'action_logs_model_model_id_index' => ['model', 'model_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('action_logs', $columns)) {
                Schema::table('action_logs', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('action_logs', $name)) {
                Schema::table('action_logs', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
