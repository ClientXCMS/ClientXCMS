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
use Illuminate\Support\Facades\Artisan;

class CreateSwaggerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:create-swagger';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'This command will create a swagger file for the clientxcms project.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        app('extension')->autoload(app(), false);
        Artisan::call('l5-swagger:generate');
    }
}
