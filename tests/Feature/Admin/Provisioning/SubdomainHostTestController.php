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

namespace Tests\Feature\Admin\Provisioning;

use Illuminate\Foundation\Testing\RefreshDatabase;

class SubdomainHostTestController extends \Tests\TestCase
{
    const API_URL = 'admin/subdomains-hosts';

    use RefreshDatabase;

    public function test_admin_subdomain_host_index(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $subdomainHost = \App\Models\Provisioning\SubdomainHost::create([
            'domain' => 'test.com',
        ]);
        $response = $this->actingAs($admin, 'admin')->get(self::API_URL);
        $response->assertStatus(200);
    }

    public function test_admin_subdomain_host_get(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $subdomainHost = \App\Models\Provisioning\SubdomainHost::create([
            'domain' => 'test.com',
        ]);
        $response = $this->actingAs($admin, 'admin')->get(self::API_URL.'/'.$subdomainHost->id);
        $response->assertStatus(200);
    }

    public function test_admin_subdomain_host_update(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $subdomainHost = \App\Models\Provisioning\SubdomainHost::create([
            'domain' => 'test.com',
        ]);
        $response = $this->actingAs($admin, 'admin')->put(self::API_URL.'/'.$subdomainHost->id, [
            'domain' => 'test2.com',
        ]);
        $response->assertRedirect();
    }

    public function test_admin_subdomain_host_delete(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = \App\Models\Admin\Admin::first();
        $subdomainHost = \App\Models\Provisioning\SubdomainHost::create([
            'domain' => 'test.com',
        ]);
        $response = $this->actingAs($admin, 'admin')->delete(self::API_URL.'/'.$subdomainHost->id);
        $response->assertRedirect();
    }
}
