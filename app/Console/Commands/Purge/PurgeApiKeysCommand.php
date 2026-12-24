<?php

namespace App\Console\Commands\Purge;

use App\Models\Admin\Admin;
use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class PurgeApiKeysCommand extends Command
{
    private const BATCH = 1000;

    // An ended team key stays on its page long enough to be renewed.
    private const TEAM_KEY_DAYS = 30;

    protected $signature = 'clientxcms:purge-api-keys';

    protected $description = 'Delete the API keys that have reached their end.';

    public function handle(): int
    {
        $deleted = 0;
        do {
            $batch = PersonalAccessToken::where('expires_at', '<=', now())
                ->where(fn ($query) => $query->where('tokenable_type', '!=', (new Admin)->getMorphClass())
                    ->orWhere('expires_at', '<=', now()->subDays(self::TEAM_KEY_DAYS)))
                ->limit(self::BATCH)
                ->delete();
            $deleted += $batch;
        } while ($batch === self::BATCH);

        $this->info("Deleted {$deleted} API keys.");

        return self::SUCCESS;
    }
}
