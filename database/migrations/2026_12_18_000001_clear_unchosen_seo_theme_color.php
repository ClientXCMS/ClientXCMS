<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // A color input always sends black when left untouched, and this value was never applied before.
    public function up(): void
    {
        if (DB::table('settings')->where('name', 'seo_themecolor')->where('value', '#000000')->delete() > 0) {
            Cache::forget('settings');
        }
    }

    public function down(): void
    {
        // The cleared value had no effect on any page: leaving it absent keeps the previous behaviour.
    }
};
