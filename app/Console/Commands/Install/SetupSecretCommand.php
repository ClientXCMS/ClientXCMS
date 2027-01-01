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

namespace App\Console\Commands\Install;

use Illuminate\Console\Command;

class SetupSecretCommand extends Command
{
    protected $signature = 'clientxcms:install-secret';

    protected $description = 'Show the setup code asked by the web installer';

    public function handle(): int
    {
        if (is_installed()) {
            $this->error(__('install.setup_secret.already_installed'));

            return self::FAILURE;
        }
        $secret = app('installer')->setupSecret();
        if ($secret === '') {
            $this->error(__('install.setup_secret.unreadable'));

            return self::FAILURE;
        }
        $this->info(__('install.setup_secret.command'));
        $this->line($secret);

        return self::SUCCESS;
    }
}
