<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Admin\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FieldBorderContrastTest extends TestCase
{
    use RefreshDatabase;

    private const LIGHT_BORDER = 'border-gray-500';

    private const DARK_BORDER = 'dark:border-gray-400';

    public function test_text_fields_have_a_visible_border_in_both_themes(): void
    {
        $css = file_get_contents(resource_path('themes/default/css/app.scss'));

        $light = $this->ruleBody($css, '.input-text');
        $dark = $this->ruleBody($css, '.dark .input-text');

        $this->assertContains('border-gray-500', $light);
        $this->assertNotContains('border-gray-200', $light);
        $this->assertContains('border-gray-400', $dark);
        $this->assertNotContains('border-gray-700', $dark);
    }

    public function test_text_fields_keep_their_focus_ring_and_disabled_state(): void
    {
        $light = $this->ruleBody(file_get_contents(resource_path('themes/default/css/app.scss')), '.input-text');

        $this->assertContains('focus:border-primary', $light);
        $this->assertContains('focus:ring-primary', $light);
        $this->assertContains('disabled:opacity-50', $light);
        $this->assertContains('disabled:pointer-events-none', $light);
    }

    public function test_text_typed_in_a_dark_field_stays_readable(): void
    {
        $dark = $this->ruleBody(file_get_contents(resource_path('themes/default/css/app.scss')), '.dark .input-text');

        $this->assertContains('bg-gray-700', $dark);
        $this->assertContains('text-white', $dark);
        $this->assertNotContains('text-gray-400', $dark);
        $this->assertContains('placeholder:text-gray-300', $dark);
    }

    public function test_file_remove_box_has_a_visible_border(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.file', ['name' => 'app_logo', 'label' => 'Logo', 'canRemove' => true])"
        );

        $this->assertVisibleBorder($this->classesOf($html, '//input[@name="remove_app_logo"]'));
    }

    public function test_color_picker_has_a_visible_border(): void
    {
        $html = (string) $this->withViewErrors([])->blade(
            "@include('admin.shared.color', ['name' => 'seo_themecolor', 'label' => 'Couleur', 'value' => '#112233'])"
        );

        $this->assertVisibleBorder($this->classesOf($html, '//input[@type="color"]'));
    }

    public function test_select_all_boxes_of_an_existing_role_have_a_visible_border(): void
    {
        $role = Role::create(['name' => 'Support', 'level' => 10]);
        $this->seed(PermissionSeeder::class);

        $html = $this->performAdminAction('GET', route('admin.roles.show', $role))->assertOk()->getContent();

        $this->assertSelectAllBoxesHaveVisibleBorders($html);
    }

    public function test_select_all_boxes_of_a_new_role_have_a_visible_border(): void
    {
        $this->seed(PermissionSeeder::class);

        $html = $this->performAdminAction('GET', route('admin.roles.create'))->assertOk()->getContent();

        $this->assertSelectAllBoxesHaveVisibleBorders($html);
    }

    private function assertSelectAllBoxesHaveVisibleBorders(string $html): void
    {
        $boxes = $this->xpath($html)->query('//input[starts-with(@id, "selectAll_")]');

        $this->assertGreaterThan(0, $boxes->length);
        foreach ($boxes as $box) {
            $this->assertVisibleBorder(preg_split('/\s+/', trim($box->getAttribute('class'))));
        }
    }

    private function assertVisibleBorder(array $classes): void
    {
        $this->assertContains(self::LIGHT_BORDER, $classes);
        $this->assertContains(self::DARK_BORDER, $classes);
        $this->assertNotContains('border-gray-200', $classes);
        $this->assertNotContains('dark:border-gray-700', $classes);
    }

    private function classesOf(string $html, string $query): array
    {
        $nodes = $this->xpath($html)->query($query);
        $this->assertSame(1, $nodes->length);

        return preg_split('/\s+/', trim($nodes->item(0)->getAttribute('class')));
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new \DOMXPath($document);
    }

    private function ruleBody(string $css, string $selector): array
    {
        $found = preg_match('/^'.preg_quote($selector, '/').'\s*\{\s*@apply\s+([^;}]*)[;}]/m', $css, $matches);
        $this->assertSame(1, $found);

        return preg_split('/\s+/', trim($matches[1]));
    }
}
