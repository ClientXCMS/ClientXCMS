<?php

use App\Models\Admin\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NAMES = [
        'app_license_refresh_token',
        'helpdesk_webhook_url',
        'webhook_renewal_url',
        'store_checkout_webhook_url',
    ];

    public function up(): void
    {
        // Saving an unchanged value does not encrypt it (the model hook only runs on a dirty value).
        foreach (self::NAMES as $name) {
            $row = DB::table('settings')->where('name', $name)->first();
            if ($row === null || $row->value === null || $row->value === '' || $this->alreadyEncrypted($row->value)) {
                continue;
            }
            DB::table('settings')->where('name', $name)->update(['value' => encrypt($row->value, false)]);
        }

        DB::table('action_log_entries')
            ->whereIn('attribute', self::NAMES)
            ->whereIn('action_log_id', DB::table('action_logs')->select('id')->where('model', Setting::class))
            ->update(['old_value' => 'Encrypted', 'new_value' => 'Encrypted']);

        \Cache::forget('settings');
    }

    // The audit trail stays masked: the values it held are not kept anywhere.
    public function down(): void
    {
        foreach (self::NAMES as $name) {
            $row = DB::table('settings')->where('name', $name)->first();
            if ($row === null || $row->value === null || $row->value === '') {
                continue;
            }
            try {
                DB::table('settings')->where('name', $name)->update(['value' => decrypt($row->value, false)]);
            } catch (DecryptException) {
                // Already in clear, nothing to roll back for this one.
            }
        }

        \Cache::forget('settings');
    }

    private function alreadyEncrypted(string $value): bool
    {
        try {
            decrypt($value, false);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
