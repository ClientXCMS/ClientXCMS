<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // A key older than the configured limit was refused whatever its own end: it stays so, and its end says when it stopped.
    public function up(): void
    {
        $minutes = (int) config('sanctum.expiration');
        if ($minutes <= 0) {
            return;
        }
        $end = "DATE_ADD(created_at, INTERVAL {$minutes} MINUTE)";

        DB::table('personal_access_tokens')
            ->where('created_at', '<=', now()->subMinutes($minutes))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhereRaw("expires_at > {$end}"))
            // Used after the limit: accepted by its own end since the update.
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhereRaw("last_used_at <= {$end}"))
            ->update(['expires_at' => DB::raw($end)]);
    }

    public function down(): void
    {
        // The dated keys were already refused: nothing to give back.
    }
};
