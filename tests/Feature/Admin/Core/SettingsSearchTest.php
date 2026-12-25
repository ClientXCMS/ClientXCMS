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

    private function search(string $query): array
    {
        $links = $this->performAdminAction('GET', route('admin.intelligent_search', ['q' => $query]))->assertOk()->json('*.link');

        return array_map(fn (string $link) => basename($link), $links);
    }
}
