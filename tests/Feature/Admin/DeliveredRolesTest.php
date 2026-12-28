<?php

namespace Tests\Feature\Admin;

use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveredRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sales_role_of_a_new_store_charges_a_saved_payment_method_and_leaves_the_account_as_it_is(): void
    {
        Role::query()->delete();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $sales = Role::where('name', 'Commercial')->sole()->permissions->pluck('name');

        $this->assertEqualsCanonicalizing([Permission::MANAGE_INVOICES, Permission::SHOW_PAYMENT_METHODS], $sales->intersect([Permission::MANAGE_INVOICES, Permission::SHOW_PAYMENT_METHODS, Permission::MANAGE_CUSTOMERS])->all());
    }
}
