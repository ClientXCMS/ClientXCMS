<?php

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Js;
use Tests\TestCase;

/**
 * Blade cuts the expression of the json directive at each comma and reads what follows as encoding options,
 * which replace the default ones. The js directive takes the whole expression.
 */
class ScriptValueEncodingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_view_writes_a_value_with_a_comma_through_the_js_directive(): void
    {
        $this->assertSame(["@json(old('a', \$b))"], $this->cutDirectives("@json(\$a) @json(old('a', \$b)) @js(old('a', \$b)), @json(f(g()))"));

        $found = [];
        foreach ([resource_path('views'), resource_path('themes/default')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if (str_ends_with($file->getFilename(), '.blade.php') && ($cut = $this->cutDirectives($file->getContents())) !== []) {
                    $found[$file->getRelativePathname()] = $cut;
                }
            }
        }

        $this->assertSame([], $found, 'Write @js(...) instead of @json(...) when the expression holds a comma.');
    }

    public function test_the_description_of_a_product_reaches_its_code_editor_encoded(): void
    {
        $description = '<!--<script>x("1", \'2\')</script>';
        $product = $this->createProductModel();
        $product->forceFill(['description' => $description])->saveQuietly();

        $page = $this->performAdminAction('GET', route('admin.products.show', $product))->assertOk()->getContent();

        $this->assertStringContainsString('value: '.Js::from($description)->toHtml().',', $page);
    }

    /** @return list<string> */
    private function cutDirectives(string $view): array
    {
        preg_match_all('/@json\s*(\((?:[^()]|(?1))*\))/', $view, $directives);

        return array_values(preg_grep('/,/', $directives[0]));
    }
}
