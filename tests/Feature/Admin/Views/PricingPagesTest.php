<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Account\Customer;
use App\Models\Provisioning\ConfigOptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PricingPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_creation_of_an_option_opens_and_calculates_its_prices(): void
    {
        $this->assertPricesAreUsable(route('admin.configoptions.create'));
    }

    public function test_the_option_of_a_service_opens_and_calculates_its_prices(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $option = $this->createOptionModel();
        $serviceOption = new ConfigOptionService;
        $serviceOption->forceFill(['config_option_id' => $option->id, 'service_id' => $service->id, 'value' => 'test', 'key' => $option->key])->save();

        $this->assertPricesAreUsable(route('admin.configoptions_services.show', $serviceOption));
    }

    public static function views(): array
    {
        $root = dirname(__DIR__, 4).'/resources/views/admin/';
        $views = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('#admin[/.]shared[/.]pricing[/.]table#', file_get_contents($file->getPathname()))) {
                $views[substr($file->getPathname(), strlen($root))] = [$file->getPathname()];
            }
        }

        return $views;
    }

    #[DataProvider('views')]
    public function test_a_page_with_a_pricing_table_brings_its_script_and_its_calculator(string $path): void
    {
        $view = File::get($path);

        $this->assertStringContainsString("Vite::asset('resources/global/js/admin/pricing.js')", $view);
        $this->assertMatchesRegularExpression('#admin[/.]shared[/.]pricing[/.]collapse|id="calculatorBtn"#', $view);
    }

    private function assertPricesAreUsable(string $url): void
    {
        $html = $this->performAdminAction('GET', $url, [], ['admin.manage_configoptions'])->assertOk()->getContent();

        $this->assertStringContainsString('<script src="'.e(Vite::asset('resources/global/js/admin/pricing.js')).'" type="module">', $html);
        foreach (['pricingtable', 'showmorepricingbtn', 'calculator', 'calculatorBtn'] as $id) {
            $this->assertSame(1, substr_count($html, 'id="'.$id.'"'), $id);
        }
        // Outside of the form: its percentage is no field of the option.
        $this->assertGreaterThan(strrpos(substr($html, 0, strpos($html, 'id="calculator"')), '<form'), strrpos(substr($html, 0, strpos($html, 'id="calculator"')), '</form>'));
    }
}
