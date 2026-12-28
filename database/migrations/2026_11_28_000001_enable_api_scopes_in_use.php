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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CLIENT_ABILITY = 'client-api';

    private const PENDING_2FA_TOKEN = '2fa-pending';

    /**
     * The API is now off by default. Installs that already issued tokens keep
     * the scopes those tokens use, so integrations (Discord bot, resellers,
     * licensing, mobile clients) keep working after the upgrade.
     */
    public function up(): void
    {
        $inUse = $this->scopesInUse();
        foreach (ApiAccessService::SCOPES as $scope) {
            $name = ApiAccessService::settingName($scope);
            if (DB::table('settings')->where('name', $name)->exists()) {
                continue;
            }
            DB::table('settings')->insert(['name' => $name, 'value' => in_array($scope, $inUse, true) ? 'true' : 'false']);
        }
        // Leftovers of the removed inbound email webhook.
        DB::table('settings')->whereIn('name', ['helpdesk_reply_mailbox', 'helpdesk_inbound_webhook_token'])->delete();
        Cache::forget('settings');
        Log::info('API scopes initialised from existing tokens.', ['enabled' => $inUse]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('name', array_map(
            fn (string $scope) => ApiAccessService::settingName($scope),
            ApiAccessService::SCOPES
        ))->delete();
    }

    /**
     * @return array<int, string>
     */
    private function scopesInUse(): array
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return [];
        }
        $scopes = [];
        $tokens = DB::table('personal_access_tokens')->where('name', '!=', self::PENDING_2FA_TOKEN)->get(['abilities']);
        foreach ($tokens as $token) {
            $abilities = json_decode((string) $token->abilities, true) ?: [];
            $scopes[] = in_array(self::CLIENT_ABILITY, $abilities, true)
                ? ApiAccessService::SCOPE_CLIENT
                : ApiAccessService::SCOPE_APPLICATION;
        }

        return array_values(array_unique($scopes));
    }
};
