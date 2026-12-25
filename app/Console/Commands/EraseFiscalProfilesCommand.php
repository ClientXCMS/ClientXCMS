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
 * Year: 2025
 */

namespace App\Console\Commands;

use App\Models\Account\Customer;
use App\Services\Account\AvatarService;
use Illuminate\Console\Command;

class EraseFiscalProfilesCommand extends Command
{
    private const MAX_CHUNK = 1000;

    protected $signature = 'accounts:erase-fiscal-profiles
                            {--dry-run : Count the accounts without writing anything}
                            {--chunk=100 : Accounts written at a time, 1000 at most}';

    protected $description = 'Erase the personal and company details still held by the accounts already deleted';

    public function handle(AvatarService $avatars): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_CHUNK]]);
        if ($chunk === false) {
            $this->error(sprintf('The chunk must be between 1 and %d.', self::MAX_CHUNK));

            return self::INVALID;
        }

        $erased = Customer::ERASED_IDENTITY + Customer::ERASED_FISCAL_PROFILE;
        $accounts = Customer::onlyTrashed()->select(['id', 'avatar_path'])->where(function ($query) use ($erased) {
            foreach ($erased as $column => $value) {
                $value === null ? $query->orWhereNotNull($column) : $query->orWhere($column, '<>', $value);
            }
        });
        $dryRun = (bool) $this->option('dry-run');
        $count = 0;
        $accounts->chunkById($chunk, function ($accounts) use (&$count, $dryRun, $erased, $avatars) {
            $count += $accounts->count();
            if (! $dryRun) {
                Customer::onlyTrashed()->whereKey($accounts->modelKeys())->toBase()->update($erased);
                $accounts->each(fn (Customer $account) => $avatars->purge($account));
            }
        });
        $this->line(sprintf('%d deleted account(s) %s.', $count, $dryRun ? 'would be cleaned' : 'cleaned'));

        return self::SUCCESS;
    }
}
