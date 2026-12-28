<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Models\Helpdesk\SupportDepartment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PermissionKeyDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_pages_show_the_key_of_each_permission_next_to_its_label(): void
    {
        Permission::create(['name' => 'admin.manage_sample_extension', 'label' => 'Sample extension', 'group' => 'permissions.technical']);

        $create = $this->performAdminAction('GET', route('admin.roles.create'), [], [Permission::MANAGE_ROLES])->assertOk();
        $show = $this->get(route('admin.roles.show', ['role' => Role::first()]))->assertOk();

        foreach ([$create, $show] as $page) {
            $this->assertKeyFollowsLabel($page, __('permissions.show_payment_methods'), Permission::SHOW_PAYMENT_METHODS);
            $this->assertKeyFollowsLabel($page, 'Sample extension', 'admin.manage_sample_extension');
        }
    }

    public function test_api_key_page_shows_the_key_of_each_ability_next_to_its_label(): void
    {
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
        $page = $this->performAdminAction('GET', route('admin.api-keys.create'), [], [Permission::MANAGE_API_KEYS])->assertOk();

        $this->assertKeyFollowsLabel($page, __('global.listing'), 'customers:index');
    }

    public function test_customer_page_shows_the_key_of_each_shared_permission_next_to_its_label(): void
    {
        $owner = Customer::factory()->create();
        CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => Customer::factory()->create()->id,
            'permissions' => ['invoice.show'],
            'all_services' => true,
        ]);

        $page = $this->performAdminAction('GET', route('admin.customers.show', ['customer' => $owner]), [], [Permission::SHOW_CUSTOMERS, Permission::MANAGE_CUSTOMERS])->assertOk();

        $this->assertKeyFollowsLabel($page, __('permissions.subusers.invoice_show'), 'invoice.show');
    }

    public function test_staff_page_shows_the_key_of_each_permission_the_member_holds(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_STAFF, Permission::SHOW_PAYMENT_METHODS]);

        $page = $this->actingAs($admin, 'admin')->get(route('admin.staffs.show', ['staff' => $admin]))->assertOk();

        $this->assertKeyFollowsLabel($page, __('permissions.show_payment_methods'), Permission::SHOW_PAYMENT_METHODS, 'span');
    }

    public function test_staff_page_names_the_department_of_a_permission_limited_to_it(): void
    {
        $department = SupportDepartment::factory()->create();
        $key = 'admin.manage_tickets_department.'.$department->id;
        $admin = $this->createAdminWithPermissions([Permission::MANAGE_STAFF, $key]);

        $page = $this->actingAs($admin, 'admin')->get(route('admin.staffs.show', ['staff' => $admin]))->assertOk();

        $this->assertKeyFollowsLabel($page, __('permissions.manage_tickets_department', ['name' => $department->trans('name')]), $key, 'span');
    }

    public function test_profile_page_shows_the_key_of_each_permission_the_member_holds(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::SHOW_PAYMENT_METHODS]);

        $page = $this->actingAs($admin, 'admin')->get(route('admin.staffs.profile'))->assertOk();

        $this->assertKeyFollowsLabel($page, __('permissions.show_payment_methods'), Permission::SHOW_PAYMENT_METHODS, 'span');
    }

    private function assertKeyFollowsLabel(TestResponse $page, string $label, string $key, string $parent = 'label'): void
    {
        $this->assertSame(1, preg_match('/'.preg_quote(e($label), '/').'\s*<code[^>]*>'.preg_quote($key, '/').'<\/code>\s*(<\/span>\s*)?<\/'.$parent.'>/', $page->getContent()), $key);
    }
}
