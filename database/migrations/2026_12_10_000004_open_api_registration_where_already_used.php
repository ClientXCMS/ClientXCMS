<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2026
 */

use App\Services\Core\ApiAccessService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SETTING = 'allow_api_registration';

    // Sign-up through the client API is now off by default; installs where it already worked keep it.
    public function up(): void
    {
        if (DB::table('settings')->where('name', self::SETTING)->exists()) {
            return;
        }
        $apiOpen = ! in_array($this->stored(ApiAccessService::settingName(ApiAccessService::SCOPE_CLIENT)), [null, '', '0', 'false'], true);
        $signUpOpen = $this->stored('allow_registration') !== 'false';
        DB::table('settings')->insert(['name' => self::SETTING, 'value' => $apiOpen && $signUpOpen ? 'true' : 'false']);
        Cache::forget('settings');
    }

    public function down(): void
    {
        DB::table('settings')->where('name', self::SETTING)->delete();
        Cache::forget('settings');
    }

    private function stored(string $name): ?string
    {
        return DB::table('settings')->where('name', $name)->value('value');
    }
};
