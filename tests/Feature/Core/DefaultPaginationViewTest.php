<?php

namespace Tests\Feature\Core;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

class DefaultPaginationViewTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/pagination-'.uniqid();
        $this->writeView('list', '{{ $items->links() }}');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_an_extension_view_renders_links_without_naming_a_view(): void
    {
        $html = $this->renderExtensionView();

        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertStringContainsString('?page=2', $html);
        $this->assertSame((string) $this->paginator()->links('shared.layouts.pagination'), $html);
    }

    public function test_links_render_with_a_theme_that_has_no_pagination_view(): void
    {
        $this->app->instance('theme', new class
        {
            public function getTheme(): mixed
            {
                return null;
            }
        });
        view()->getFinder()->setPaths([resource_path('views')]);

        $this->assertFalse(view()->exists('shared.layouts.pagination'));
        $this->assertStringContainsString('?page=2', $this->renderExtensionView());
    }

    public function test_the_pagination_view_of_the_theme_is_kept(): void
    {
        $this->writeView('shared/layouts/pagination', 'theme layout');
        view()->getFinder()->prependLocation($this->directory);
        $this->assertStringContainsString('theme layout', $this->renderExtensionView());

        view()->getFinder()->flush();
        $this->writeView('shared/pagination/default', 'theme default {{ $paginator->total() }}');
        $this->assertStringContainsString('theme default 30', $this->renderExtensionView());
    }

    private function renderExtensionView(): string
    {
        view()->addNamespace('pagination-extension', $this->directory);

        return view('pagination-extension::list', ['items' => $this->paginator()])->render();
    }

    private function paginator(): LengthAwarePaginator
    {
        return new LengthAwarePaginator(range(1, 10), 30, 10, 1);
    }

    private function writeView(string $name, string $content): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname("{$this->directory}/{$name}"));
        $files->put("{$this->directory}/{$name}.blade.php", $content);
    }
}
