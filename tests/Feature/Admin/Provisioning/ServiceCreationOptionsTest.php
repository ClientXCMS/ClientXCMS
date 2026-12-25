<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Billing\ConfigOption;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceCreationOptionsTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = $this->createProductModel();
        $this->customerId = $this->createCustomerModel()->id;
        $this->option(ConfigOption::TYPE_TEXT, 'hostname', ['required' => true]);
        $this->option(ConfigOption::TYPE_NUMBER, 'memory', ['min_value' => 2, 'max_value' => 8]);
        $this->option(ConfigOption::TYPE_DROPDOWN, 'system');
    }

    #[DataProvider('refusedOptions')]
    public function test_a_service_is_not_created_with_an_option_that_an_order_would_refuse(array $options, string $field, string $button): void
    {
        $response = $this->create($options, $button)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertStringContainsString('Name of '.substr($field, 8), $response->json('errors')[$field][0]);
        $this->assertSame(0, Service::count());
    }

    public static function refusedOptions(): array
    {
        return [
            'mandatory option left empty' => [['hostname' => ''], 'options.hostname', 'create'],
            'mandatory option missing' => [[], 'options.hostname', 'create'],
            'number under its minimum' => [['hostname' => 'vps', 'memory' => '1'], 'options.memory', 'create'],
            'number over its maximum' => [['hostname' => 'vps', 'memory' => '9'], 'options.memory', 'create'],
            'value out of the list' => [['hostname' => 'vps', 'system' => 'other'], 'options.system', 'create'],
            'imported service' => [['hostname' => ''], 'options.hostname', 'import'],
        ];
    }

    #[DataProvider('malformedFields')]
    public function test_a_field_sent_in_another_shape_is_refused_by_the_form(array $sent, string $field): void
    {
        // The first of each exists: a list must not be read as its number.
        Product::whereKey(1)->exists() || $this->product->replicate()->forceFill(['id' => 1])->save();
        Server::whereKey(1)->exists() || Server::factory()->create(['id' => 1]);

        $this->performAdminAction('POST', route('admin.services.store'), $sent + [
            'name' => 'New service', 'customer_id' => $this->customerId, 'type' => 'none', 'product_id' => 'none', 'currency' => 'USD',
            'billing' => 'monthly', 'server_id' => 'none', 'create' => true, 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(0, Service::count());
    }

    public static function malformedFields(): array
    {
        return [
            'list of products' => [['product_id' => ['1', '2']], 'product_id'],
            'empty list of products' => [['product_id' => []], 'product_id'],
            'list of servers' => [['server_id' => ['1']], 'server_id'],
            'prices in a text' => [['pricing' => 'ten'], 'pricing'],
        ];
    }

    #[DataProvider('malformedPages')]
    public function test_the_creation_page_goes_back_when_its_address_names_nothing_that_exists(array $query): void
    {
        $response = $this->performAdminAction('GET', route('admin.services.create', $query + ['customer_id' => $this->customerId, 'type' => 'none', 'product_id' => $this->product->id]));

        $response->assertRedirect()->assertSessionHas('error', __('provisioning.admin.services.invalid_customer'));
    }

    public static function malformedPages(): array
    {
        return ['products' => [['product_id' => ['1', '2']]], 'customers' => [['customer_id' => ['1', '2']]], 'types' => [['type' => ['none']]], 'unknown product' => [['product_id' => '999999']]];
    }

    public function test_a_service_is_created_with_the_options_that_follow_their_rules(): void
    {
        $this->create(['hostname' => 'vps', 'memory' => '4', 'system' => 'test'])->assertSessionHasNoErrors();

        $this->assertSame(['hostname' => 'vps', 'memory' => '4', 'system' => 'test'], Service::sole()->configoptions()->pluck('value', 'key')->all());
    }

    public function test_a_service_without_a_product_has_no_option_to_fill(): void
    {
        $this->create([], 'create', 'none')->assertSessionHasNoErrors();

        $this->assertSame(1, Service::count());
    }

    public function test_the_page_shown_after_a_refusal_keeps_what_was_typed_and_says_why(): void
    {
        $this->option(ConfigOption::TYPE_CHECKBOX, 'backup', ['default_value' => 'true']);
        $this->option(ConfigOption::TYPE_CHECKBOX, 'monitoring');
        $input = [
            'name' => 'Typed name', 'billing' => 'quarterly', 'currency' => 'USD', 'max_renewals' => '7',
            'options' => ['hostname' => '', 'memory' => '9', 'system' => 'second', 'monitoring' => 'true'],
            'pricing' => ['monthly' => ['price' => '12.34']],
        ];
        ConfigOption::where('key', 'system')->sole()->options()->create(['value' => 'second', 'friendly_name' => 'Second', 'hidden' => false]);
        $this->withSession(['_old_input' => $input, 'errors' => (new ViewErrorBag)->put('default', validator($input, ['options.hostname' => 'required'])->errors())]);

        $page = $this->performAdminAction('GET', route('admin.services.create', ['customer_id' => $this->customerId, 'type' => 'none', 'product_id' => $this->product->id]))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$page);
        $xpath = new \DOMXPath($dom);
        $value = fn (string $name) => $xpath->evaluate('string(//input[@name="'.$name.'"]/@value)');

        $this->assertSame(['Typed name', '7', '9', '12.34'], [$value('name'), $value('max_renewals'), $value('options[memory]'), $value('pricing[monthly][price]')]);
        $this->assertSame('quarterly', $xpath->evaluate('string(//select[@id="billing"]/option[@selected]/@value)'));
        $this->assertSame('second', $xpath->evaluate('string(//select[@name="options[system]"]/option[@selected]/@value)'));
        $this->assertSame(['options[monitoring]'], array_map(fn ($box) => $box->getAttribute('name'), iterator_to_array($xpath->query('//input[starts-with(@name, "options[")][@checked]'))));
        $this->assertStringContainsString('hostname', $xpath->evaluate('string(//*[@id="options-errors"][@role="alert"])'));
    }

    public function test_the_page_opened_for_a_new_service_proposes_the_default_values(): void
    {
        $this->option(ConfigOption::TYPE_CHECKBOX, 'backup', ['default_value' => 'true']);

        $page = $this->performAdminAction('GET', route('admin.services.create', ['customer_id' => $this->customerId, 'type' => 'none', 'product_id' => $this->product->id]))->assertOk();

        $this->assertMatchesRegularExpression('/<input[^>]*name="options\[backup\]"[^>]*checked/s', $page->getContent());
        $page->assertDontSee('options-errors');
    }

    private function option(string $type, string $key, array $attributes = []): void
    {
        $option = $this->createOptionModel($type, $key);
        $option->forceFill(['name' => 'Name of '.$key] + $attributes)->save();
        $option->products()->attach($this->product);
    }

    private function create(array $options, string $button = 'create', int|string|null $product = null): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.store'), [
            'name' => 'New service', 'customer_id' => $this->customerId, 'type' => 'none', 'product_id' => $product ?? $this->product->id, 'currency' => 'USD',
            'billing' => 'monthly', 'server_id' => 'none', $button => true, 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]], 'options' => $options,
        ]);
    }
}
