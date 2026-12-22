<?php

namespace Tests\Fixtures;

use App\Models\Store\Product;
use Carbon\Carbon;

class FakeFreetrialConfig
{
    /** @var array<int, self> */
    private static array $configs = [];

    public function __construct(public int $id, public ?Product $product, public string $type = 'trial', public int $trial_days = 7)
    {
        self::$configs[$id] = $this;
    }

    public static function find(int $id): ?self
    {
        return self::$configs[$id] ?? null;
    }

    public function endDate(): Carbon
    {
        return Carbon::now()->addDays($this->trial_days);
    }
}
