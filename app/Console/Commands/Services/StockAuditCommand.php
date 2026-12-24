<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Console\Commands\Services;

use App\Contracts\Store\ProductTypeInterface;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StockAuditCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'services:stock-audit';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compare the stock of offers with automatic stock to the units held by their services, without changing anything.';

    /**
     * The console command help text.
     *
     * @var string
     */
    protected $help = 'Reads the whole action_logs table once, because it has no index on the model: on a large history, run it outside busy hours.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $products = Product::query()->without('metadata')
            ->whereHas('metadata', fn ($query) => $query->where('key', 'auto_stock')->where('value', '!=', ''))
            ->orderBy('id')
            ->get(['id', 'name', 'stock']);
        if ($products->isEmpty()) {
            $this->info('No offer uses automatic stock.');

            return self::SUCCESS;
        }

        $units = $this->unitsByProduct($products->modelKeys());
        $this->table(
            ['ID', 'Offer', 'Recorded stock', 'Units in service', 'Gap', 'To check'],
            $products->map(fn (Product $product) => [
                $product->id,
                $product->name,
                $product->stock == Product::UNLIMITED_STOCK ? 'unlimited' : $product->stock,
                (int) ($units[$product->id]->in_service ?? 0),
                (int) ($units[$product->id]->gap ?? 0),
                (int) ($units[$product->id]->to_check ?? 0),
            ])->all()
        );
        $this->line('Gap: units still held by ended or deleted services, missing from the recorded stock.');
        $this->line('To check: services cancelled before units were recorded, whose unit may or may not have been given back.');
        $this->line('Nothing was changed.');

        return self::SUCCESS;
    }

    /** Aggregated by the database: the services are never loaded. */
    private function unitsByProduct(array $productIds): Collection
    {
        $serverless = $this->typesWithoutServer();
        $noServer = $serverless === [] ? 'FALSE' : 'services.type IN ('.implode(', ', array_fill(0, count($serverless), '?')).')';
        // Without a record, a unit is judged on what the application did then: only an expiration logged on a server gave it back for sure.
        $units = DB::table('services')
            ->leftJoinSub($this->loggedExpirations(), 'expirations', 'expirations.service_id', '=', 'services.id')
            ->leftJoinSub($this->undelivered(), 'undelivered', 'undelivered.service_id', '=', 'services.id')
            ->whereIn('services.product_id', $productIds)
            ->select('services.product_id')
            ->selectRaw("services.deleted_at IS NULL AND services.status NOT IN ('cancelled', 'expired', 'hidden') AS running")
            ->selectRaw("CASE
                WHEN services.holds_stock = 1 THEN 'held'
                WHEN services.holds_stock = 0 OR services.status = 'pending' OR undelivered.service_id IS NOT NULL THEN 'none'
                WHEN {$noServer} THEN 'held'
                WHEN services.status IN ('expired', 'hidden') AND expirations.service_id IS NOT NULL THEN 'none'
                WHEN services.is_cancelled = 1 AND services.cancelled_at IS NOT NULL THEN 'unknown'
                ELSE 'held'
            END AS unit", $serverless);

        return DB::query()->fromSub($units, 'units')
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw("SUM(unit = 'held' AND running) AS in_service")
            ->selectRaw("SUM(unit = 'held' AND NOT running) AS gap")
            ->selectRaw("SUM(unit = 'unknown') AS to_check")
            ->get()
            ->keyBy('product_id');
    }

    private function loggedExpirations(): Builder
    {
        return DB::table('action_logs')
            ->where('model', Service::class)
            ->where('action', ActionLog::SERVICE_EXPIRED)
            ->selectRaw('DISTINCT CAST(model_id AS UNSIGNED) AS service_id');
    }

    private function undelivered(): Builder
    {
        return DB::table('metadata')
            ->where('model_type', Service::class)
            ->where('key', 'awaiting_delivery')
            ->where('value', '1')
            ->selectRaw('DISTINCT model_id AS service_id');
    }

    private function typesWithoutServer(): array
    {
        return app('extension')->getProductTypes()
            ->filter(fn (ProductTypeInterface $type) => rescue(fn () => $type->server() === null, false))
            ->keys()->all();
    }
}
