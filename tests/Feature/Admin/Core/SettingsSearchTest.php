<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Controllers\Admin\Settings\SettingsSecurityController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SettingsSearchTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['Sécurité'])]
    #[TestWith(['sécurité'])]
    #[TestWith(['SÉCURITÉ'])]
    #[TestWith(['securite'])]
    #[TestWith(['设置'])]
    public function test_a_settings_page_is_found_whatever_the_case_and_the_accents(string $query): void
    {
        app('settings')->addCardItem('security', 'found', 'Sécurité 高级设置', 'Description', 'bi bi-lock', [SettingsSecurityController::class, 'showSecurity'], 'admin.manage_settings');

        $this->assertContains('found', $this->search($query));
        $this->assertNotContains('found', $this->search('facturation'));
    }

    public function test_the_search_offers_only_the_settings_pages_that_the_role_opens(): void
    {
        foreach (['offered' => 'admin.manage_personalization', 'reserved' => 'admin.manage_settings'] as $page => $permission) {
            app('settings')->addCardItem('security', $page, 'Example page', 'Description', 'bi bi-lock', [SettingsSecurityController::class, 'showSecurity'], $permission);
        }

        $this->assertSame(['offered'], $this->search('example page', ['admin.manage_personalization']));
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'security', 'uuid' => 'reserved']), [], ['admin.manage_personalization'])->assertForbidden();
        $this->assertSame(['offered', 'reserved'], $this->search('example page', ['admin.manage_personalization', 'admin.manage_settings']));
    }

    private function search(string $query, array $permissions = ['*']): array
    {
        $links = $this->performAdminAction('GET', route('admin.intelligent_search', ['q' => $query]), [], $permissions)->assertOk()->json('*.link');

        return array_map(fn (string $link) => basename($link), $links);
    }
}
