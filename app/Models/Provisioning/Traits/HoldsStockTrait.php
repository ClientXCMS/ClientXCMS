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
use Carbon\Carbon;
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

    /** Called by ServiceObserver before a new product_id is stored: the unit goes back to the old offer, one is taken on the new. */
    public function moveStockUnitToNewOffer(): void
    {
        $this->withLockedStockUnit(function (?int $productId, bool $holds) {
            $keeps = ! $this->hasEnded($this->status, $this->cancelled_at) && ($holds || $this->wasDelivered());
            if ($productId == $this->product_id || ! $holds && ! $keeps) {
                return null;
            }
            if ($holds) {
                Product::addStock($productId);
            }

            // Stored with the stock move, so another copy of the service making the same change finds it done.
            return ['product_id' => $this->product_id, 'holds_stock' => $keeps && Product::removeStock($this->product_id)];
        });
    }

    private function moveStockUnit(bool $take): void
    {
        $this->withLockedStockUnit(function (?int $productId, bool $holds) use ($take) {
            if ($productId === null || $holds === $take) {
                return null;
            }

            return ['holds_stock' => $take ? Product::removeStock($productId) : ! Product::addStock($productId)];
        });
    }

    /** @param  callable(?int, bool): ?array  $move  receives the stored offer and whether a unit is held, returns the columns to store */
    private function withLockedStockUnit(callable $move): void
    {
        DB::transaction(function () use ($move) {
            $query = fn () => self::withTrashed()->whereKey($this->id)->toBase();
            $stored = $query()->lockForUpdate()->first(['product_id', 'holds_stock']);
            if ($stored === null) {
                return;
            }
            $values = $move($stored->product_id, (bool) ($stored->holds_stock ?? $this->holdsUnrecordedUnit()));
            if ($values !== null) {
                $query()->update($values);
            }
        });
    }

    /** Reads the state before the change being saved: units of services already ended are left to services:stock-audit. */
    private function holdsUnrecordedUnit(): bool
    {
        return $this->wasDelivered()
            && ! in_array($this->getOriginal('status'), [self::STATUS_EXPIRED, self::STATUS_HIDDEN], true)
            && ! ($this->getOriginal('is_cancelled') && $this->getOriginal('cancelled_at') !== null);
    }

    private function wasDelivered(): bool
    {
        return $this->getOriginal('status') !== self::STATUS_PENDING && $this->getMetadata('awaiting_delivery') !== '1';
    }

    private function isBackInService(): bool
    {
        return $this->status !== self::STATUS_PENDING
            && ! $this->hasEnded($this->status, $this->cancelled_at)
            && $this->hasEnded($this->getOriginal('status'), $this->getOriginal('cancelled_at'));
    }

    /** The scheduled task suspends a cancelled service once its period is over: it has still ended. */
    private function hasEnded(?string $status, ?Carbon $cancelledAt): bool
    {
        return in_array($status, self::ENDED_STATUSES, true)
            || $status === self::STATUS_SUSPENDED && $cancelledAt?->isPast();
    }
}
