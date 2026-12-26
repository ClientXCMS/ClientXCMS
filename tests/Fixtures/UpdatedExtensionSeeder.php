<?php

namespace Tests\Fixtures;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UpdatedExtensionSeeder extends Seeder
{
    public static ?string $requiredSetting = null;

    public static int $runs = 0;

    public function run(): void
    {
        self::$runs++;
        if (self::$requiredSetting !== null && DB::table('settings')->where('name', self::$requiredSetting)->doesntExist()) {
            throw new \RuntimeException('Seeder ran without the schema it needs');
        }
    }
}
