<?php

namespace Tests\Feature\Store;

use App\Models\Account\Customer;
use App\Models\Billing\InvoiceItem;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Core\LocaleService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\ServerOrderData;
use Tests\TestCase;

class OrderFormPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const SAVED = [
        'hostname' => 'vps-1',
        'password' => 'Chosen-word-1',
        'root_password' => 'Chosen-word-2',
        'slots' => ['a' => ['password' => 'Chosen-word-3', 'size' => 'small']],
    ];

    private const LEFT_EMPTY = [
        'hostname' => 'vps-2',
        'password' => '',
        'root_password' => '',
        'slots' => ['a' => ['password' => '', 'size' => 'large']],
    ];

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        app('extension')->addProductType(new RecordingProductType(new RecordingServerType, new ServerOrderData));
        $this->product = $this->createProductModel();
        $this->product->update(['type' => RecordingServerType::UUID]);
        $this->seed(GatewaySeeder::class);
        Basket::$basket = null;
    }

    public function test_the_form_of_a_draft_line_asks_again_for_the_passwords_and_says_they_are_kept(): void
    {
        $line = $this->line(self::SAVED);

        $page = $this->performAdminAction('GET', route('admin.invoices.show', $line->invoice))->assertOk();

        $this->assertAsksAgain($page);
    }

    public function test_a_password_left_empty_on_a_draft_line_keeps_the_chosen_one(): void
    {
        $line = $this->line(self::SAVED);

        $this->edit($line, self::LEFT_EMPTY)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertKept($line->fresh()->data);
    }

    public function test_a_password_typed_on_a_draft_line_replaces_the_chosen_one(): void
    {
        $line = $this->line(self::SAVED);

        $this->edit($line, ['password' => 'Another-word'] + self::LEFT_EMPTY)->assertSessionHas('success');

        $this->assertSame(['Another-word', 'Chosen-word-2'], [$line->fresh()->data['password'], $line->fresh()->data['root_password']]);
    }

    public function test_a_draft_line_without_a_password_still_asks_for_one(): void
    {
        $line = $this->line(['hostname' => 'vps-1']);

        $this->performAdminAction('GET', route('admin.invoices.show', $line->invoice))->assertOk()->assertDontSee(__('store.config.password_kept'));
        $this->edit($line, self::LEFT_EMPTY)->assertSessionHasErrors('password');

        $this->assertSame(['hostname' => 'vps-1'], $line->fresh()->data);
    }

    public function test_a_refused_draft_line_keeps_what_was_typed_except_the_passwords(): void
    {
        $line = $this->line(self::SAVED);

        $this->edit($line, ['name' => '', 'password' => 'Typed-word-1', 'root_password' => 'Typed-word-2', 'slots' => ['a' => ['password' => 'Typed-word-3', 'size' => 'large']]] + self::LEFT_EMPTY)->assertSessionHasErrors('name');

        $this->assertSame('vps-2', session()->getOldInput('hostname'));
        $this->assertSame('large', session()->getOldInput('slots.a.size'));
        $this->assertStringNotContainsString('-word-', json_encode(session()->getOldInput()));
    }

    public function test_the_basket_form_asks_again_for_the_passwords_and_says_they_are_kept(): void
    {
        $this->row(self::SAVED);

        $this->assertAsksAgain($this->get(route('front.store.basket.config', $this->product))->assertOk());
    }

    public function test_the_basket_form_says_nothing_of_a_password_before_one_is_chosen(): void
    {
        $this->get(route('front.store.basket.config', $this->product))->assertOk()
            ->assertSee('name="password"', false)->assertDontSee(__('store.config.password_kept'));
    }

    public function test_a_password_left_empty_in_the_basket_keeps_the_chosen_one(): void
    {
        $row = $this->row(self::SAVED);

        $this->order(self::LEFT_EMPTY)->assertRedirect(route('front.store.basket.show'));

        $this->assertKept($row->fresh()->data);
    }

    public function test_any_other_answer_left_empty_in_the_basket_is_cleared(): void
    {
        $row = $this->row(self::SAVED);

        $this->order(['slots' => ['a' => ['password' => '', 'size' => '']]] + self::LEFT_EMPTY)->assertRedirect(route('front.store.basket.show'));

        $this->assertEquals(['password' => 'Chosen-word-3', 'size' => null], $row->fresh()->data['slots']['a']);
    }

    public function test_a_password_typed_in_the_basket_replaces_the_chosen_one(): void
    {
        $row = $this->row(self::SAVED);

        $this->order(['password' => 'Another-word'] + self::LEFT_EMPTY)->assertRedirect(route('front.store.basket.show'));

        $this->assertSame(['Another-word', 'Chosen-word-2'], [$row->fresh()->data['password'], $row->fresh()->data['root_password']]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_price_preview_accepts_a_password_left_empty_once_one_is_chosen(bool $chosen): void
    {
        $this->row($chosen ? self::SAVED : ['hostname' => 'vps-1']);

        $preview = $this->postJson(route('front.store.basket.config.preview', $this->product), $this->orderFields(self::LEFT_EMPTY))->assertOk();

        $this->assertSame($chosen ? [] : ['password'], array_keys($preview->json('errors')));
        $this->assertStringNotContainsString('Chosen-word', $preview->getContent());
    }

    public function test_a_password_left_empty_is_only_taken_from_the_basket_of_the_visitor(): void
    {
        $other = Basket::create(['user_id' => null, 'uuid' => 'another-basket', 'completed_at' => null]);
        $this->row(self::SAVED, $other);

        $this->order(self::LEFT_EMPTY)->assertSessionHas('error');

        $this->assertSame(1, BasketRow::count());
    }

    private function assertAsksAgain(TestResponse $page): void
    {
        $page->assertSee('value="vps-1"', false)->assertSee('name="password"', false)->assertDontSee('Chosen-word');
        $this->assertSame(1, substr_count($page->getContent(), e(__('store.config.password_kept'))));
    }

    private function assertKept(array $data): void
    {
        $this->assertSame(['vps-2', 'Chosen-word-1', 'Chosen-word-2'], [$data['hostname'], $data['password'], $data['root_password']]);
        $this->assertEquals(['a' => ['password' => 'Chosen-word-3', 'size' => 'large']], $data['slots']);
    }

    private function line(array $data): InvoiceItem
    {
        return InvoiceService::createFreshInvoice(Customer::factory()->create()->id, 'USD', 'Draft')->items()->create([
            'name' => 'Line', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
            'type' => 'service', 'related_id' => $this->product->id, 'data' => $data,
        ]);
    }

    private function edit(InvoiceItem $line, array $fields): TestResponse
    {
        return $this->be($this->createAdminWithPermissions(['admin.manage_invoices']), 'admin')->patch(route('admin.invoices.updateitem', [$line->invoice, $line]), $fields + [
            'name' => 'Line', 'quantity' => 1, 'unit_price_ht' => 80, 'unit_price_ttc' => 96, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'coupon_id' => 'none',
        ]);
    }

    private function row(array $data, ?Basket $basket = null): BasketRow
    {
        return BasketRow::create(['basket_id' => ($basket ?? Basket::getBasket())->id, 'product_id' => $this->product->id, 'currency' => 'USD', 'billing' => 'monthly', 'data' => $data]);
    }

    private function order(array $fields): TestResponse
    {
        return $this->post(route('front.store.basket.config', $this->product), $this->orderFields($fields));
    }

    private function orderFields(array $fields): array
    {
        return $fields + ['currency' => 'USD', 'billing' => 'monthly'];
    }
}
