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
use App\Models\Admin\Admin;
use Illuminate\Console\Command;

class HashSecurityAnswersCommand extends Command
{
    private const MAX_CHUNK = 1000;

    protected $signature = 'security-answers:hash
                            {--dry-run : Count the answers without writing anything}
                            {--chunk=100 : Accounts read at a time, 1000 at most}';

    protected $description = 'Hash the security answers saved before they were stored hashed';

    public function handle(): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_CHUNK]]);
        if ($chunk === false) {
            $this->error(sprintf('The chunk must be between 1 and %d.', self::MAX_CHUNK));

            return self::INVALID;
        }

        foreach ([Customer::class, Admin::class] as $model) {
            $this->hashAnswers($model, $chunk, (bool) $this->option('dry-run'));
        }

        return self::SUCCESS;
    }

    /**
     * @param  class-string<Customer|Admin>  $model
     */
    private function hashAnswers(string $model, int $chunk, bool $dryRun): void
    {
        $converted = $already = 0;
        $model::withTrashed()->select(['id', 'security_answer'])->whereNotNull('security_answer')
            ->chunkById($chunk, function ($accounts) use (&$converted, &$already, $dryRun) {
                foreach ($accounts as $account) {
                    if (! $account->hasUnhashedSecurityAnswer()) {
                        $already++;
                    } elseif ($dryRun || $account->hashStoredSecurityAnswer()) {
                        $converted++;
                    }
                }
            });

        $this->line(sprintf('%s: %d answer(s) %s, %d already hashed.', (new $model)->getTable(), $converted, $dryRun ? 'would be hashed' : 'hashed', $already));
    }
}
