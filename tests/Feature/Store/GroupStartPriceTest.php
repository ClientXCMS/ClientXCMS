<?php

namespace Tests\Feature\Store;

use App\Models\Admin\Setting;
use App\Models\Store\Group;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GroupStartPriceTest extends TestCase
{
    use RefreshDatabase;

    public static function catalogues(): array
    {
        return [
            'only the products sold in the currency are compared' => [[['EUR' => ['monthly' => 20]], ['USD' => ['monthly' => 5]]], [20, 'EUR', 'monthly']],
            'whatever their order' => [[['USD' => ['monthly' => 5]], ['EUR' => ['monthly' => 20]]], [20, 'EUR', 'monthly']],
            'a group not sold in it shows one other currency' => [[['USD' => ['monthly' => 9]], ['GBP' => ['monthly' => 5]], ['USD' => ['monthly' => 8]]], [8, 'USD', 'monthly']],
            'the period is the one of the amount' => [[['EUR' => ['monthly' => 10]], ['EUR' => ['annually' => 50]]], [10, 'EUR', 'monthly']],
            'whatever the order of the periods' => [[['EUR' => ['annually' => 50]], ['EUR' => ['monthly' => 60, 'annually' => 40]]], [50, 'EUR', 'annually']],
            'a free product' => [[['EUR' => ['monthly' => 10]], ['EUR' => ['monthly' => 0]]], [0, 'EUR', 'monthly']],
            'no price' => [[[]], [0, 'EUR', 'monthly']],
        ];
    }

    #[DataProvider('catalogues')]
    public function test_a_group_starts_at_its_lowest_price_in_the_currency(array $products, array $expected): void
    {
        Setting::updateSettings(['store_currency' => 'CAD']);
        $group = $this->createGroupModel();
        foreach ($products as $prices) {
            $product = $this->createProductModel('active', 1, []);
            foreach ($prices as $currency => $amounts) {
                $this->createPriceModel($product->id, $currency, $amounts);
            }
        }

        $price = Group::find($group->id)->startPrice(null, 'EUR');

        $this->assertEquals($expected, [$price->price, $price->currency, $price->recurring]);
    }
}
