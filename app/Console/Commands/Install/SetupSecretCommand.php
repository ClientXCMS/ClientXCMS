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
