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

namespace App\Models\Provisioning\Traits;

use App\Models\Store\Product;
use Illuminate\Support\Facades\DB;

/**
 * One unit of the offer stock follows the service: taken on delivery, given back when the service ends.
 * holds_stock: true = the service holds its unit, false = it holds none, null = delivered or ended before the column existed.
 */
trait HoldsStockTrait
{
    public function takeStockUnit(): void
    {
        $this->moveStockUnit(true);
    }

    public function releaseStockUnit(): void
    {
        $this->moveStockUnit(false);
    }

    /** Called by ServiceObserver on every status change, whatever the path. */
    public function syncStockUnit(): void
    {
        if (in_array($this->status, self::ENDED_STATUSES, true)) {
            $this->releaseStockUnit();
        } elseif ($this->isBackInService()) {
            $this->takeStockUnit();
        }
    }

    private function moveStockUnit(bool $take): void
    {
        if ($this->product_id == null) {
            return;
        }
        DB::transaction(function () use ($take) {
            $holds = self::withTrashed()->whereKey($this->id)->lockForUpdate()->value('holds_stock') ?? $this->holdsUnrecordedUnit();
            if ($holds === $take) {
                return;
            }
            $holds = $take ? Product::removeStock($this->product_id) : ! Product::addStock($this->product_id);
            self::withTrashed()->whereKey($this->id)->toBase()->update(['holds_stock' => $holds]);
        });
    }

    /** Reads the state before the change being saved: units of services already ended are left to services:stock-audit. */
    private function holdsUnrecordedUnit(): bool
    {
        return ! in_array($this->getOriginal('status'), [self::STATUS_PENDING, self::STATUS_EXPIRED, self::STATUS_HIDDEN], true)
            && ! ($this->getOriginal('is_cancelled') && $this->getOriginal('cancelled_at') !== null)
            && $this->getMetadata('awaiting_delivery') !== '1';
    }

    private function isBackInService(): bool
    {
        // The scheduled task suspends a cancelled service once its period is over: it has still ended.
        $ended = fn (?string $status, $cancelledAt) => in_array($status, self::ENDED_STATUSES, true)
            || $status === self::STATUS_SUSPENDED && $cancelledAt?->isPast();

        return $this->status !== self::STATUS_PENDING
            && ! $ended($this->status, $this->cancelled_at)
            && $ended($this->getOriginal('status'), $this->getOriginal('cancelled_at'));
    }
}
