<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // The page never had a field for this setting, so "0" is the only value it could store and down() can write it back.
    private const UNUSED = ['name' => 'helpdesk_smtp_enable', 'value' => '0'];

    public function up(): void
    {
        if (DB::table('settings')->where(self::UNUSED)->delete() > 0) {
            Cache::forget('settings');
        }
    }

    public function down(): void
    {
        if (DB::table('settings')->where('name', self::UNUSED['name'])->doesntExist()) {
            DB::table('settings')->insert(self::UNUSED);
            Cache::forget('settings');
        }
    }
};
