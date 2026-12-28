<?php

namespace Tests\Feature\Content;

use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class TypedContentRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_view_renders_formatted_content_without_active_markup(): void
    {
        $typed = '<p>An <strong>answer</strong> with <a href="https://example.com">a link</a></p>'
            .'<script>alert(1)</script><img src="x.png" onerror="alert(1)"><a href="javascript:alert(1)">run</a>';

        $html = Blade::render('{{ rich_text($typed) }}', ['typed' => $typed]);

        $this->assertStringContainsString('<p>An <strong>answer</strong> with <a href="https://example.com">a link</a></p>', $html);
        foreach (['<script', 'alert(1)', 'onerror', 'javascript:'] as $active) {
            $this->assertStringNotContainsString($active, $html);
        }
    }

    public function test_a_view_renders_plain_text_as_typed_with_its_line_breaks(): void
    {
        $html = Blade::render('{{ multiline_text($typed) }}', ['typed' => "First <script>alert(1)</script>\nSecond \"line\""]);

        $this->assertSame("First &lt;script&gt;alert(1)&lt;/script&gt;<br />\nSecond &quot;line&quot;", $html);
    }

    public function test_an_absent_content_renders_nothing(): void
    {
        $this->assertSame('||', Blade::render('|{{ rich_text(null) }}{{ multiline_text(null) }}|'));
    }

    public function test_the_views_of_the_core_clean_the_formatted_content_they_show(): void
    {
        $typed = 'Kept <strong>format</strong><script>typedScript()</script>';
        $this->performAdminAction('GET', '/admin/dashboard');
        $product = $this->createProductModel();
        $product->forceFill(['description' => $typed])->save();
        Setting::updateSettings(['theme_footer_description' => $typed, 'theme_footer_topheberg' => $typed]);

        $pages = [
            'product' => view('admin.store.groups.products.product', ['product' => $product->fresh()])->render(),
            'pinned' => view('admin.store.groups.products.pinned', ['product' => $product->fresh(), 'item' => $product])->render(),
            'shop product' => view('shared.products.product', ['product' => $product->fresh()])->render(),
            'shop pinned' => view('shared.products.pinned', ['product' => $product->fresh()])->render(),
            'footer' => view('layouts.footer')->render(),
        ];

        foreach ($pages as $page => $html) {
            $this->assertSame($page === 'footer' ? 2 : 1, substr_count($html, 'Kept <strong>format</strong>'), $page);
            $this->assertStringNotContainsString('typedScript', $html, $page);
        }
    }
}
