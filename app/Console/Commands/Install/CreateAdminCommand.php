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

use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use Illuminate\Console\Command;

class CreateAdminCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:install-admin {--email=} {--password=} {--firstname=} {--lastname=}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create the admin user for the clientxcms application';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if ($this->option('firstname') && $this->option('lastname')) {
            $username = $this->option('firstname').' '.$this->option('lastname');
        } else {
            $username = $this->ask('Admin username');
        }
        $role = Role::where('is_default', true)->first();
        if (! $role) {
            $this->error('No default role found. Please create a role first.');

            return;
        }
        Admin::create([
            'username' => $username,
            'email' => $this->option('email') ?? $this->ask('Admin email'),
            'password' => $this->option('password') ?? $this->secret('Admin password'),
            'firstname' => $this->option('firstname') ?? $this->ask('Admin firstname'),
            'lastname' => $this->option('lastname') ?? $this->ask('Admin lastname'),
            'role_id' => $role->id,
        ]);
        $this->info('Admin user created successfully.');
    }
}
