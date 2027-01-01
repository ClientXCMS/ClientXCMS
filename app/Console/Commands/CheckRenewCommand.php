<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CheckRenewCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:check-renew';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check renew';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if (! app('license')->isLinked()) {
            $this->info('No CLIENTXCMS account linked, nothing to check.');

            return self::SUCCESS;
        }
        $this->info('Checking renew...');
        $license = app('license')->getLicense(null, true);
        if (! $license->isValid()) {
            $this->info('License is invalid. Please renew your license.');
        } else {
            $this->info('License is valid. Thank you! New expiration date: '.$license->get('expire'));
            try {
                unlink(storage_path('suspended'));
            } catch (\Exception $e) {
            }
        }
    }
}
