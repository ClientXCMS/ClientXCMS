<?php

namespace Tests\Feature\Store;

use App\Models\Billing\ConfigOption;
use App\Models\Store\Product;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TextareaOptionTest extends TestCase
{
    use RefreshDatabase;

    private const NOTE = "First line\nSecond line";

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = $this->createProductModel();
        $this->createOptionModel(ConfigOption::TYPE_TEXTAREA, 'server_note')->products()->attach($this->product);
    }

    // Fills the field exactly as the page names it, like a browser does.
    private function filledField(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new DOMXPath($dom);
        $field = $xpath->query('//textarea[starts-with(@name, "options[")]');
        $this->assertSame(1, $field->length);
        $label = $xpath->query('//label[@for="'.$field->item(0)->getAttribute('id').'"]');
        $this->assertSame('Test Option', trim($label->item(0)->textContent));
        parse_str(http_build_query([$field->item(0)->getAttribute('name') => self::NOTE]), $data);

        return $data;
    }

    public function test_the_text_typed_by_the_customer_is_kept_in_the_basket(): void
    {
        $url = route('front.store.basket.config', $this->product);
        $data = $this->filledField($this->withSession(['currency' => 'USD'])->get($url)->assertOk()->getContent());

        $this->post($url, $data + ['currency' => 'USD', 'billing' => 'monthly'])->assertRedirect(route('front.store.basket.show'));

        $options = DB::table('baskets_rows')->where('product_id', $this->product->id)->value('options');
        $this->assertSame(['server_note' => self::NOTE], json_decode($options, true));
    }

    public function test_the_text_typed_by_staff_is_kept_with_the_new_service(): void
    {
        $customer = $this->createCustomerModel();
        $url = route('admin.services.create', ['customer_id' => $customer->id, 'type' => 'none', 'product_id' => $this->product->id]);
        $data = $this->filledField($this->performAdminAction('GET', $url)->assertOk()->getContent());

        $this->performAdminAction('POST', route('admin.services.store'), $data + [
            'name' => 'With a note',
            'customer_id' => $customer->id,
            'type' => 'none',
            'product_id' => $this->product->id,
            'currency' => 'USD',
            'billing' => 'monthly',
            'server_id' => 'none',
            'create' => true,
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ])->assertSessionHasNoErrors();

        $serviceId = DB::table('services')->where('name', 'With a note')->value('id');
        $this->assertNotNull($serviceId);
        $this->assertSame([self::NOTE], DB::table('config_options_services')->where('service_id', $serviceId)->where('key', 'server_note')->pluck('value')->all());
    }
}
