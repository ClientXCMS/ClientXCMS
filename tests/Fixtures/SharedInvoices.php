<?php

namespace Tests\Fixtures;

use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Invoices that hold several services of $this->customer, and the locks taken on them. */
trait SharedInvoices
{
    private function draft(): Invoice
    {
        return InvoiceService::createFreshInvoice($this->customer->id, $this->invoice->currency, '');
    }

    /** What another request does right after this read, given by its start or by a pattern. */
    private function onceAfter(string $read, \Closure $change): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $read, $change) {
            if (! $done && ($read[0] === '/' ? preg_match($read, $query->sql) : str_starts_with($query->sql, $read))) {
                $done = true;
                $change();
            }
        });
    }

    private function renewableService(): Service
    {
        $service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 25, 'quarterly' => 60]);
        $service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);

        return $service;
    }

    private function serviceOn(Invoice $invoice): Service
    {
        $service = $this->renewableService();
        $invoice->addService($service->fresh());

        return $service->fresh();
    }

    /** The services and invoices locked by each transaction of this action, each at its first lock. Two actions that take them in the opposite order would stop one of both. */
    private function locksOf(\Closure $action): array
    {
        [$locks, $transaction] = [[], 0];
        // The transaction of the test itself is the first level.
        Event::listen(function (TransactionBeginning $event) use (&$transaction) {
            $transaction += $event->connection->transactionLevel() === 2 ? 1 : 0;
        });
        DB::listen(function (QueryExecuted $query) use (&$locks, &$transaction) {
            if (preg_match('/ from `(services|invoices)` where `\w+`\.`id` (?:= (\d+)|in \(([\d, ]+)\).* order by `id` asc).* for update/', $query->toRawSql(), $lock)) {
                $ids = array_map(intval(...), explode(',', $lock[3] ?? $lock[2]));
                sort($ids);
                $locks[$transaction] = array_merge($locks[$transaction] ?? [], array_map(fn (int $id) => "{$lock[1]} $id", $ids));
            }
        });
        $action();

        return array_values(array_unique(array_map(fn (array $taken) => array_values(array_unique($taken)), $locks), SORT_REGULAR));
    }
}
