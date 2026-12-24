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

namespace App\Console\Commands\Billing;

use App\Services\Billing\PaymentProviderRemovalService;
use Illuminate\Console\Command;

class RetryPaymentProviderRemovals extends Command
{
    protected $signature = 'payments:retry-removals
                            {--abandoned : Start again the removals that were given up}
                            {--done=* : Close the given abandoned removals, once removed by hand at the provider}';

    protected $description = 'Try again to remove the data of deleted accounts from the payment providers.';

    public function handle(PaymentProviderRemovalService $removals): int
    {
        if ($this->option('done')) {
            $this->info($removals->close($this->option('done')).' removal(s) closed.');

            return self::SUCCESS;
        }
        if ($this->option('abandoned')) {
            $removals->restartAbandoned();
        }
        $removals->retryDue();

        return self::SUCCESS;
    }
}
