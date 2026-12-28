<?php

namespace Tests\Feature\Admin\Settings;

use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The extension modal shows marketplace data (name, author, tags, description) as text,
 * and the Markdown description as HTML that the server has already sanitized.
 */
class ExtensionModalContentTest extends TestCase
{
    use RefreshDatabase;

    private function cardData(array $item): array
    {
        $catalog = [
            'groups' => [['uuid' => 'g1', 'name' => 'Group', 'icon' => 'bi bi-box']],
            'tags' => [],
            'items' => [$item + ['uuid' => 'demo-addon', 'type' => 'addon', 'group_uuid' => 'g1', 'author' => ['name' => 'Vendor'], 'tags' => []]],
        ];
        // The catalog is never downloaded under the testing environment: it is set on the manager as fetch() would.
        (fn () => $this->extensions = $catalog)->call(app('extension'));

        $html = $this->performAdminAction('GET', route('admin.settings.extensions.index'), [], [Permission::MANAGE_EXTENSIONS])->assertOk()->getContent();
        preg_match('/data-extension-uuid="demo-addon"[^>]*data-extension-data="([^"]*)"/s', $html, $match);
        $this->assertNotEmpty($match, 'extension card not rendered');

        return json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true);
    }

    public function test_marketplace_description_reaches_the_modal_as_sanitized_html(): void
    {
        $data = $this->cardData([
            'name' => 'Demo addon',
            'short_description' => 'Short',
            'description' => "**Fast** setup, [docs](https://docs.example/demo)\n\n<img src=x onerror=alert(1)> [click](javascript:alert(1))",
        ]);
        $description = $data['description_html'] ?? '';

        $this->assertSame('Demo addon', $data['api']['name']);
        $this->assertStringContainsString('<strong>Fast</strong>', $description);
        $this->assertStringContainsString('href="https://docs.example/demo"', $description);
        $this->assertSame(['onerror' => 0, 'javascript:' => 0], ['onerror' => substr_count($description, 'onerror'), 'javascript:' => substr_count($description, 'javascript:')]);
    }

    public function test_short_description_is_used_when_there_is_no_description(): void
    {
        $data = $this->cardData(['name' => 'Demo addon', 'short_description' => 'Only *short*', 'description' => '']);

        $this->assertStringContainsString('Only <em>short</em>', $data['description_html'] ?? '');
    }

    public function test_extension_modal_sets_marketplace_text_without_parsing_it_as_markup(): void
    {
        $script = file_get_contents(resource_path('global/js/admin/extensions.js'));
        $modal = substr($script, strpos($script, 'initModal()'));

        $this->assertSame([], array_values(array_filter(
            ['${api.', '${tag.', '${data.', 'marked.'],
            fn (string $interpolation) => str_contains($modal, $interpolation)
        )), 'marketplace fields interpolated into the modal markup');
    }
}
