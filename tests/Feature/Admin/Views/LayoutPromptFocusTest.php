<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LayoutPromptFocusTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_behind_the_layout_prompt_is_inert(): void
    {
        $xpath = $this->page(promptedAt: null, flag: true);

        $this->assertSame(1, $xpath->query('//*[@role="dialog" and @aria-labelledby="admin-layout-prompt-title"]')->length);
        $this->assertTrue($this->single($xpath, '//body/header')->hasAttribute('inert'));
        $this->assertTrue($this->single($xpath, '//main[@id="content"]')->hasAttribute('inert'));
        $this->assertSame(2, $xpath->query('//*[@inert]')->length);
    }

    public function test_layout_prompt_sits_outside_the_inert_regions(): void
    {
        $html = $this->html(promptedAt: null, flag: true);

        $dialog = strpos($html, 'aria-labelledby="admin-layout-prompt-title"');
        $this->assertNotFalse($dialog);
        $this->assertGreaterThan(strrpos($html, '</main>'), $dialog);
        $this->assertGreaterThan(strrpos($html, '</header>'), $dialog);
        $this->assertSame(2, $this->xpath($html)->query('//*[@aria-labelledby="admin-layout-prompt-title"]//button[@type="submit"]')->length);
    }

    public function test_focus_starts_on_the_first_layout_choice(): void
    {
        $xpath = $this->page(promptedAt: null, flag: true);

        $autofocus = $xpath->query('//*[@autofocus]');
        $this->assertSame(1, $autofocus->length);
        $first = $xpath->query('//*[@aria-labelledby="admin-layout-prompt-title"]//button[@type="submit"]')->item(0);
        $this->assertTrue($first->isSameNode($autofocus->item(0)));
    }

    public function test_page_stays_interactive_without_the_session_prompt(): void
    {
        $xpath = $this->page(promptedAt: null, flag: false);

        $this->assertSame(0, $xpath->query('//*[@aria-labelledby="admin-layout-prompt-title"]')->length);
        $this->assertSame(0, $xpath->query('//*[@inert]')->length);
        $this->assertSame(1, $xpath->query('//main[@id="content"]')->length);
    }

    public function test_page_stays_interactive_once_a_layout_was_chosen(): void
    {
        $xpath = $this->page(promptedAt: now(), flag: true);

        $this->assertSame(0, $xpath->query('//*[@aria-labelledby="admin-layout-prompt-title"]')->length);
        $this->assertSame(0, $xpath->query('//*[@inert]')->length);
    }

    private function page(mixed $promptedAt, bool $flag): \DOMXPath
    {
        return $this->xpath($this->html($promptedAt, $flag));
    }

    private function html(mixed $promptedAt, bool $flag): string
    {
        $this->withoutVite();
        $this->seed(AdminSeeder::class);
        $admin = Admin::firstOrFail();
        $admin->forceFill(['admin_layout_prompted_at' => $promptedAt])->save();

        return $this->actingAs($admin, 'admin')
            ->withSession($flag ? ['show_admin_layout_prompt' => true] : [])
            ->get(route('admin.staffs.profile'))
            ->assertOk()
            ->getContent();
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new \DOMXPath($document);
    }

    private function single(\DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertSame(1, $nodes->length, $query);

        return $nodes->item(0);
    }
}
