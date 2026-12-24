<?php

use App\Models\Account\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $minutes = (int) config('sanctum.expiration');
        if ($minutes <= 0) {
            return;
        }
        $end = "DATE_ADD(created_at, INTERVAL {$minutes} MINUTE)";

        // The end that the limit already gave to these keys, written down: none ends sooner.
        DB::table('personal_access_tokens')
            ->where('tokenable_type', (new Customer)->getMorphClass())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhereRaw("expires_at > {$end}"))
            ->update(['expires_at' => DB::raw($end)]);
    }

    public function down(): void
    {
        // The keys keep the end they already had: nothing to give back.
    }
};
