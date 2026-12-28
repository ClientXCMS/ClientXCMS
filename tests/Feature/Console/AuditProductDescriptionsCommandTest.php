<?php

namespace Tests\Feature\Console;

use App\Models\Store\Group;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuditProductDescriptionsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_names_what_leaves_each_description_and_its_translations(): void
    {
        $product = $this->product('Styled', '<li class="a"><i class="bi bi-check"></i> Fast</li><li style="color:red">Safe</li>');
        $product->saveTranslation('description', 'en_GB', '<iframe src="https://example.com"></iframe><p>Fast</p>');
        $product->saveTranslation('name', 'en_GB', '<b class="x">Name</b>');
        DB::table('translations')->insert(['model' => Group::class, 'model_id' => $product->id, 'key' => 'description', 'locale' => 'es_ES', 'content' => '<b class="x">Group</b>']);

        $output = $this->audit();

        $this->assertMatchesRegularExpression('/\| '.$product->id.' +\| Styled +\| - +\| class \(2\), style \(1\) +\|/', $output);
        $this->assertMatchesRegularExpression('/\| '.$product->id.' +\| Styled +\| en_GB +\| <iframe> \(1\), src \(1\) +\|/', $output);
        $this->assertStringContainsString('2 of 2 descriptions', $output);
    }

    #[TestWith(['Plain text, l\'été & "more" &nbsp; <3', 1])]
    #[TestWith(['<p>One<br>two</p><ul><li><strong>Fast</strong></li></ul><a href="https://example.com?a=1&b=2">link</a><img src="/x.png" alt="x">', 1])]
    #[TestWith([' ', 0])]
    public function test_a_description_shown_as_it_was_is_not_listed(string $description, int $read): void
    {
        $this->product('Plain', $description);

        $output = $this->audit();

        $this->assertStringNotContainsString('| Plain', $output);
        $this->assertStringContainsString("0 of {$read} descriptions", $output);
    }

    public function test_it_reads_every_product_and_writes_nothing(): void
    {
        foreach (range(1, 3) as $number) {
            $this->product('Styled '.$number, '<p class="a">'.$number.'</p>');
        }
        $before = [DB::table('products')->get(), DB::table('translations')->get()];

        foreach ([1, 0] as $chunk) {
            $this->assertStringContainsString('3 of 3 descriptions', $this->audit(['--chunk' => $chunk]));
        }

        $this->assertEquals($before, [DB::table('products')->get(), DB::table('translations')->get()]);
    }

    private function audit(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('products:audit-descriptions', ['--dry-run' => true] + $options));

        return Artisan::output();
    }

    // Written without the form, like the descriptions that were stored before it cleaned them.
    private function product(string $name, string $description): Product
    {
        $product = $this->createProductModel();
        DB::table('products')->where('id', $product->id)->update(['name' => $name, 'description' => $description]);

        return $product->fresh();
    }
}
