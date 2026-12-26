<?php

namespace Tests\Feature\Security;

use App\Models\Personalization\Section;
use App\Services\Core\LocaleService;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SectionPreviewAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->withoutVite();
    }

    private function createSection(): Section
    {
        $this->seed(ThemeSeeder::class);

        return Section::create([
            'uuid' => 'partners',
            'theme_uuid' => 'default',
            'path' => 'sections.partners',
            'is_active' => true,
            'url' => '/',
        ]);
    }

    public function test_staff_without_personalization_permission_cannot_preview_a_section(): void
    {
        $section = $this->createSection();

        $response = $this->performAdminAction('GET', route('admin.personalization.sections.preview', $section), [], ['admin.show_invoices']);

        $response->assertStatus(403);
        $this->assertStringNotContainsString('id="section-preview"', $response->getContent());
    }

    public function test_staff_with_personalization_permission_can_preview_a_section(): void
    {
        $section = $this->createSection();

        $response = $this->performAdminAction('GET', route('admin.personalization.sections.preview', $section), [], ['admin.manage_personalization']);

        $response->assertOk();
        $response->assertSee('id="section-preview"', false);
    }

    public function test_preview_renders_text_settings_as_escaped_text(): void
    {
        $section = $this->createSection();
        $section->setSetting('title', '<script>previewMarker()</script>', LocaleService::fetchCurrentLocale());

        $response = $this->performAdminAction('GET', route('admin.personalization.sections.preview', $section), [], ['admin.manage_personalization']);

        $response->assertOk();
        $response->assertSee('&lt;script&gt;previewMarker()&lt;/script&gt;', false);
        $response->assertDontSee('<script>previewMarker()</script>', false);
    }
}
