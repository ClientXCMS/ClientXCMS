<?php

namespace Tests\Feature\Admin\Store;

use App\Models\Store\Coupon;
use App\Models\Store\CouponUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Each button of the page of a coupon does what it says, as a browser submits it. */
class CouponFormTest extends TestCase
{
    use RefreshDatabase;

    private Coupon $coupon;

    /** @var array<int, CouponUsage> */
    private array $uses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->coupon = $this->createCoupon(['code' => 'WELCOME', 'is_global' => true], ['monthly' => 20]);
        $this->uses = array_map(fn (string $date) => CouponUsage::create([
            'coupon_id' => $this->coupon->id, 'customer_id' => $this->createCustomerModel()->id, 'used_at' => $date, 'amount' => 2,
        ]), ['2026-12-01', '2026-12-02', '2026-12-03']);
    }

    public function test_saving_the_page_keeps_the_coupon_and_its_uses(): void
    {
        $this->press(fn (array $button) => str_contains($button['class'] ?? '', 'btn-primary') && ! isset($button['type']), ['code' => 'RENAMED'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNotSoftDeleted($this->coupon);
        $this->assertSame('RENAMED', $this->coupon->fresh()->code);
        $this->assertSame(3, CouponUsage::where('coupon_id', $this->coupon->id)->count());
    }

    public function test_deleting_a_use_deletes_this_one_only(): void
    {
        foreach ($this->uses as $deleted => $use) {
            $this->press(fn (array $button) => str_contains($button['aria-label'] ?? $button['text'], __('global.delete')) && $this->deletes($button, $use))
                ->assertSessionHas('success');

            $this->assertDatabaseMissing('coupon_usages', ['id' => $use->id]);
            $this->assertSame(2 - $deleted, CouponUsage::where('coupon_id', $this->coupon->id)->count());
            $this->assertNotSoftDeleted($this->coupon);
        }
    }

    /** Read out of the table, the button still says which use it deletes. */
    public function test_the_delete_button_names_the_use(): void
    {
        $names = array_column(array_filter($this->page()['buttons'], fn (array $button) => str_starts_with($button['form'] ?? '', 'delete-usage-')), 'aria-label');

        $this->assertCount(3, array_unique($names));
        foreach ($this->uses as $use) {
            $this->assertContains(__('global.delete').' : '.$use->customer->excerptFullName().', '.$use->used_at->format('d/m/y H:i'), $names);
        }
    }

    private function deletes(array $button, CouponUsage $use): bool
    {
        return ($this->page()['forms'][$button['owner']]['action'] ?? null) === route('admin.coupons.deleteusage', $use);
    }

    /** Submits the form of the first button that matches, with the fields a browser would send. */
    private function press(\Closure $matches, array $typed = []): TestResponse
    {
        $page = $this->page();
        $button = collect($page['buttons'])->first($matches);
        $this->assertNotNull($button, 'the button is on the page');
        $form = $page['forms'][$button['owner']];
        parse_str(implode('&', $form['fields']), $fields);

        return $this->post($form['action'], $typed + $fields)->assertRedirect();
    }

    /**
     * The forms and the buttons as the HTML standard reads them: a form opened inside another one is ignored,
     * the first closing tag ends the one that is open, and a "form" attribute wins over the place in the page.
     */
    private function page(): array
    {
        $html = $this->performAdminAction('GET', route('admin.coupons.show', $this->coupon))->assertOk()->getContent();
        preg_match_all('#<(/?)(form|input|select|option|button)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>([^<]*)#', $html, $tags, PREG_SET_ORDER);
        $forms = $buttons = $fields = [];
        $open = $select = null;
        foreach ($tags as $index => [, $closing, $tag, $rest, $text]) {
            preg_match_all('#([\w-]+)(?:="([^"]*)")?#', $rest, $found, PREG_SET_ORDER);
            $attributes = [];
            foreach ($found as $attribute) {
                $attributes[$attribute[1]] ??= html_entity_decode($attribute[2] ?? '', ENT_QUOTES);
            }
            if ($tag === 'form') {
                if ($closing) {
                    $open = null;
                } elseif ($open === null) {
                    $open = $attributes['id'] ?? 'form-'.$index;
                    $forms[$open] = ['action' => $attributes['action'] ?? '', 'fields' => []];
                }
            } elseif ($tag === 'select') {
                $select = $closing ? null : ['name' => $attributes['name'] ?? null, 'owner' => $attributes['form'] ?? $open];
            } elseif ($tag === 'button' && ! $closing) {
                $buttons[] = $attributes + ['owner' => $attributes['form'] ?? $open, 'text' => trim($text)];
            } elseif ($tag === 'input' && isset($attributes['name']) && (! in_array($attributes['type'] ?? '', ['checkbox', 'radio'], true) || isset($attributes['checked']))) {
                $fields[] = [$attributes['form'] ?? $open, $attributes['name'], $attributes['value'] ?? 'on'];
            } elseif ($tag === 'option' && ! $closing && $select && $select['name'] && isset($attributes['selected'])) {
                $fields[] = [$select['owner'], $select['name'], $attributes['value'] ?? trim($text)];
            }
        }
        foreach ($fields as [$owner, $name, $value]) {
            if (isset($forms[$owner])) {
                $forms[$owner]['fields'][] = urlencode($name).'='.urlencode($value);
            }
        }

        return ['forms' => $forms, 'buttons' => $buttons];
    }
}
