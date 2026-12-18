<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSkipLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_focusable_element_skips_to_the_main_content(): void
    {
        $this->assertSkipLinkReachesThePageContent($this->page(withPrompt: false));
    }

    public function test_skip_link_reaches_the_page_content_in_the_vertical_layout(): void
    {
        $this->assertSkipLinkReachesThePageContent($this->page(withPrompt: false, layout: Admin::LAYOUT_VERTICAL));
    }

    private function assertSkipLinkReachesThePageContent(\DOMXPath $xpath): void
    {
        $first = $xpath->query('//body//*[self::a[@href] or self::button or self::input[not(@type="hidden")] or self::select or self::textarea]')->item(0);
        $this->assertSame('a', $first->nodeName);
        $this->assertSame('#admin-content', $first->getAttribute('href'));
        $this->assertSame('a11y-skip-link', $first->getAttribute('class'));
        $this->assertSame(__('a11y.skip_to_content'), trim($first->textContent));
        $this->assertSame(1, $xpath->query('//*[@id="admin-content"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="admin-content"]//form[@id="admin-profile-form"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="admin-content"]//nav')->length);
        $this->assertSame(0, $xpath->query('//*[@id="admin-content"]//aside')->length);
    }

    public function test_skip_link_is_not_offered_while_the_layout_prompt_is_open(): void
    {
        $xpath = $this->page(withPrompt: true);

        $this->assertSame(1, $xpath->query('//*[@aria-labelledby="admin-layout-prompt-title"]')->length);
        $this->assertSame(0, $xpath->query('//a[contains(@class, "a11y-skip-link")]')->length);
        $this->assertSame(0, $xpath->query('//a[@href="#admin-content"]')->length);
    }

    private function page(bool $withPrompt, string $layout = Admin::LAYOUT_HORIZONTAL): \DOMXPath
    {
        $this->withoutVite();
        $this->seed(AdminSeeder::class);
        $admin = Admin::firstOrFail();
        $admin->forceFill(['admin_layout_prompted_at' => $withPrompt ? null : now(), 'admin_layout' => $layout])->save();

        $html = $this->actingAs($admin, 'admin')
            ->withSession(['show_admin_layout_prompt' => true])
            ->get(route('admin.staffs.profile'))
            ->assertOk()
            ->getContent();

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new \DOMXPath($document);
    }
}
