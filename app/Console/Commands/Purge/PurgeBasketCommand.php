<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Console\Commands\Purge;

use App\Models\Store\Basket\Basket;
use Illuminate\Console\Command;

class PurgeBasketCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:purge-basket {batchSize=100}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge unused basket records from the database.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Purging unused basket records from the database...');

        $this->purgeBasket();

        $this->info('Basket records purged successfully.');

        return self::SUCCESS;
    }

    private function purgeBasket()
    {
        $batchSize = $this->argument('batchSize');
        $this->info('Purging basket records in batches of '.$batchSize.'...');
        $limit = now()->subWeeks(2);
        $baskets = Basket::where('created_at', '<', $limit)->whereNull('completed_at')->whereNull('user_id')->get();
        $nb = $baskets->count();
        $this->info('Found '.$nb.' basket records to purge.');
        foreach ($baskets as $basket) {
            $basket->items()->delete();
            $basket->delete();
        }
        $this->info('Purged '.$nb.' basket records.');
    }
}
