<?php

namespace Tests\Feature\Content;

use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Store\Product;
use App\Services\Content\SafeHtml;
use App\Services\Core\LocaleService;
use App\Services\Core\TranslatableSettings;
use Database\Seeders\SupportDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LongContentTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMN_BYTES = 65535;

    // A setting that its page declares without a size rule: the declared ones are capped well below the column.
    private const PAGE_SETTING = 'long_content_page_text';

    public function test_a_long_content_is_cleaned_to_its_end_and_kept_whole(): void
    {
        $clean = app(SafeHtml::class)->sanitize($this->paragraphs(60000).'<script>alert(1)</script><p onclick="x()">The end</p>');

        $this->assertSame($this->paragraphs(60000).'<p>The end</p>', $clean);
    }

    public function test_a_long_ticket_message_is_displayed_whole(): void
    {
        $message = new SupportMessage(['message' => str_repeat("A line of log.\n", 4000).'The end']);

        $html = $message->formattedMessage();

        $this->assertSame(4000, substr_count($html, 'A line of log.'));
        $this->assertStringContainsString('The end', $html);
    }

    public function test_a_message_that_grows_too_much_once_formatted_is_shown_whole_as_plain_text(): void
    {
        $message = new SupportMessage(['message' => str_repeat('>', 9950).' <script>alert(1)</script> The end']);

        $html = $message->formattedMessage();

        $this->assertSame(nl2br(e($message->message)), $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    #[DataProvider('longMessages')]
    public function test_a_long_message_is_always_displayed_whole_at_a_bounded_cost(string $text): void
    {
        $message = new SupportMessage(['message' => $text.' The end']);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = microtime(true);

        $html = $message->formattedMessage();

        $this->assertLessThan(20 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertSame(nl2br(e($message->message)), $html);
    }

    public static function longMessages(): array
    {
        return [
            'quotes' => [str_repeat('>', 9900)],
            'spaced quotes' => [str_repeat('> ', 4950)],
            'bullets' => [str_repeat('+ ', 4950)],
            'tabbed bullets' => [str_repeat("+\t", 4950)],
            'numbers' => [str_repeat('12. ', 2475)],
            'quoted bullets' => [str_repeat('> - ', 2475)],
            'after a carriage return' => ["Hello\r".str_repeat('>', 9900)],
            'stars' => ['Hello '.str_repeat('*', 9900)],
            'more characters than a new message may hold' => [str_repeat('**a** ', 1700)],
        ];
    }

    #[DataProvider('messagesWithBackticks')]
    public function test_a_message_full_of_backticks_is_displayed_whole_at_a_bounded_cost(string $text): void
    {
        $start = microtime(true);

        $html = (new SupportMessage(['message' => $text.' The end']))->formattedMessage();

        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertSame(substr_count($text, '`'), substr_count($html, '`') + substr_count($html, '&#96;'));
        $this->assertStringContainsString('The end', $html);
    }

    public static function messagesWithBackticks(): array
    {
        return [
            'in a row' => ['Hello '.str_repeat('`', 9900)],
            'before a wide gap' => ['Hello '.str_repeat('\``x', 1000).str_repeat(' ', 5900).'x'],
        ];
    }

    #[DataProvider('formattedMessages')]
    public function test_a_usual_message_keeps_its_formatting(string $text, string $expected): void
    {
        $this->assertStringContainsString($expected, (new SupportMessage(['message' => $text]))->formattedMessage());
    }

    public static function formattedMessages(): array
    {
        return [
            'long conversation quoted' => [str_repeat('> ', 30).'**first**', '<strong>first</strong>'],
            'inline code' => ['Run `` php `x`  artisan `` now', '<code>php &#96;x&#96;  artisan</code>'],
            'inline code on two lines' => ["Run `php  \nartisan` now", '<code>php artisan</code>'],
            'separators' => ["**title**\n\n".str_repeat('-', 200)."\n\n".str_repeat('*', 200), '<strong>title</strong>'],
            'many quoted lines' => [str_repeat("> line\n", 500).'> **last**', '<strong>last</strong>'],
            'as long as a new message may be' => [str_pad('**é**', 10001, 'a'), '<strong>é</strong>'],
        ];
    }

    public function test_an_ordinary_long_message_keeps_its_formatting(): void
    {
        $message = new SupportMessage(['message' => str_repeat("- **item**\n", 900)]);

        $this->assertSame(900, substr_count($message->formattedMessage(), '<strong>item</strong>'));
    }

    public function test_a_long_product_description_is_stored_whole_and_clean(): void
    {
        $description = $this->paragraphs(60000);

        $this->saveProduct(null, $description.'<script>alert(1)</script>')->assertSessionHasNoErrors();
        $product = Product::where('name', 'Long product')->firstOrFail();
        $this->assertSame($description, $product->description);

        $product->update(['description' => 'short']);
        $this->saveProduct($product, $description.'<script>alert(1)</script>')->assertSessionHasNoErrors();
        $this->assertSame($description, $product->fresh()->description);
    }

    #[DataProvider('oversizedDescriptions')]
    public function test_a_product_description_larger_than_its_column_is_refused(string $description): void
    {
        $message = ['description' => __('validation.max_bytes', ['attribute' => 'description', 'max' => self::COLUMN_BYTES])];

        $this->saveProduct(null, $description)->assertUnprocessable()->assertJsonValidationErrors($message);
        $this->assertDatabaseMissing('products', ['name' => 'Long product']);

        $product = $this->createProductModel();
        $product->update(['description' => 'untouched']);
        $this->saveProduct($product, $description)->assertUnprocessable()->assertJsonValidationErrors($message);
        $this->assertSame('untouched', $product->fresh()->description);
    }

    public static function oversizedDescriptions(): array
    {
        return [
            'too many characters' => [str_repeat('a', self::COLUMN_BYTES + 1)],
            // Fewer characters than the limit, more bytes than the column.
            'accented characters' => [str_repeat('é', 40000)],
        ];
    }

    public function test_a_description_of_exactly_the_column_size_is_accepted(): void
    {
        $this->saveProduct(null, str_repeat('a', self::COLUMN_BYTES))->assertSessionHasNoErrors();

        $this->assertSame(self::COLUMN_BYTES, strlen(Product::where('name', 'Long product')->firstOrFail()->description));
    }

    public function test_a_long_translation_is_stored_whole_and_refused_beyond_its_column(): void
    {
        $product = $this->createProductModel();
        $locales = array_keys(LocaleService::getLocalesNames());
        $long = $this->paragraphs(60000);

        $this->saveTranslations($product, [$locales[0] => ['description' => $long]])->assertSessionHasNoErrors();
        $this->assertSame($long, $this->storedTranslation($locales[0]));

        $this->saveTranslations($product, [
            $locales[0] => ['description' => 'changed'],
            $locales[1] => ['description' => str_repeat('a', self::COLUMN_BYTES + 1)],
        ])->assertUnprocessable()->assertJsonValidationErrors("translations.{$locales[1]}.description");
        $this->assertSame($long, $this->storedTranslation($locales[0]));
    }

    public function test_a_long_translated_setting_is_stored_whole_and_refused_beyond_its_column(): void
    {
        Setting::updateSettings([self::PAGE_SETTING => 'Text']);
        [$locale, $other] = array_keys(LocaleService::getLocalesNames());
        $long = $this->paragraphs(60000);

        $this->saveSettingTranslations([$locale => $long])->assertSessionHasNoErrors();
        $this->assertSame($long, $this->storedTranslation($locale, self::PAGE_SETTING));

        $this->saveSettingTranslations([$locale => 'changed', $other => str_repeat('a', self::COLUMN_BYTES + 1)])
            ->assertUnprocessable()->assertJsonValidationErrors("translations.{$other}.".self::PAGE_SETTING);
        $this->assertSame($long, $this->storedTranslation($locale, self::PAGE_SETTING));
    }

    public function test_an_edited_ticket_message_follows_the_same_limit_as_a_new_one(): void
    {
        $this->seed(SupportDepartmentSeeder::class);
        $customer = $this->createCustomerModel();
        $ticket = SupportTicket::factory()->create(['customer_id' => $customer->id]);
        $ticket->addMessage('Original', $customer->id);
        $message = $ticket->messages()->firstOrFail();
        $url = route('front.support.messages.update', [$ticket, $message]);

        $this->actingAs($customer)->post($url, ['content' => str_repeat('a', 10001)])->assertSessionHasErrors('content');
        $this->assertSame('Original', $message->fresh()->message);

        $this->actingAs($customer)->post($url, ['content' => str_repeat('a', 10000)])->assertSessionHasNoErrors();
        $this->assertSame(10000, strlen($message->fresh()->message));
    }

    public function test_the_size_message_is_translated(): void
    {
        $this->assertNotSame('validation.max_bytes', trans('validation.max_bytes', [], 'fr'));
    }

    private function paragraphs(int $bytes): string
    {
        $paragraph = '<p>'.str_repeat('a', 93).'</p>';

        return str_repeat($paragraph, intdiv($bytes, strlen($paragraph)));
    }

    private function saveProduct(?Product $product, string $description)
    {
        $data = [
            'name' => 'Long product',
            'description' => $description,
            'status' => 'active',
            'group_id' => $product->group_id ?? $this->createGroupModel()->id,
            'stock' => 1,
            'type' => 'none',
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ];

        return $product === null
            ? $this->performAdminAction('POST', route('admin.products.store'), $data, [Permission::MANAGE_PRODUCTS])
            : $this->performAdminAction('PUT', route('admin.products.update', $product), $data, [Permission::MANAGE_PRODUCTS]);
    }

    private function saveTranslations(Product $product, array $translations)
    {
        return $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => Product::class, 'model_id' => $product->id, 'translations' => $translations,
        ], [Permission::MANAGE_PERSONALIZATION]);
    }

    private function saveSettingTranslations(array $values)
    {
        return $this->performAdminAction('POST', route('admin.translations.settings'), [
            'translations' => array_map(fn (string $value) => [self::PAGE_SETTING => $value], $values),
            'declared' => TranslatableSettings::declare([self::PAGE_SETTING]),
        ], [Permission::MANAGE_PERSONALIZATION]);
    }

    private function storedTranslation(string $locale, string $key = 'description'): ?string
    {
        return \DB::table('translations')->where('key', $key)->where('locale', $locale)->value('content');
    }
}
