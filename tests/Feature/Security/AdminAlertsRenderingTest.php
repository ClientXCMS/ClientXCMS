<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAlertsRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_alerts_show_flash_markup_as_text_and_keep_simple_formatting(): void
    {
        $this->performAdminAction('GET', route('admin.customers.index'));
        $message = '<img src=x onerror=alert(1)>Flash <b>kept</b> <a href="/admin/customers">link</a>';

        foreach (['success', 'error', 'warning', 'info'] as $type) {
            $this->be(Admin::first(), 'admin')
                ->withSession([$type => $message])
                ->get(route('admin.customers.index'))
                ->assertOk()
                ->assertSee('Flash <b>kept</b>', false)
                ->assertDontSee('<img src=x onerror', false)
                ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
                ->assertSee('<a href="/admin/customers" class="underline">link</a>', false);
        }
    }
}
