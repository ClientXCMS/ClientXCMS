<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SAVED = 'days_before_creation_invoice_renewal';

    private const READ = 'days_before_creation_renewal_invoice';

    public function up(): void
    {
        $this->rename(self::SAVED, self::READ);
    }

    public function down(): void
    {
        $this->rename(self::READ, self::SAVED);
    }

    // A value already stored under the target name is the one in use: both rows are then left as they are.
    private function rename(string $from, string $to): void
    {
        if (DB::table('settings')->where('name', $to)->exists()) {
            return;
        }
        if (DB::table('settings')->where('name', $from)->update(['name' => $to]) > 0) {
            Cache::forget('settings');
        }
    }
};
