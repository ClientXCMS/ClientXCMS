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

namespace App\Services\Billing;

use App\Abstracts\AbstractGatewayType;
use App\Models\Billing\Gateway;
use App\Models\Billing\PaymentProviderRemoval;

class PaymentProviderRemovalService
{
    // Hours to wait before each retry: as many retries as delays, then the operator takes over.
    private const RETRY_HOURS = [1, 6, 24, 72, 168];

    private const BATCH = 50;

    /**
     * Without a reference nothing can be tried again: the removal goes straight to the operator.
     */
    public function record(string $gateway, int $customerId, array $references, string $error): void
    {
        foreach ($references ?: [null] as $reference) {
            $removal = PaymentProviderRemoval::create([
                'gateway' => $gateway,
                'customer_id' => $customerId,
                'reference' => $reference,
                'error' => $error,
                'next_attempt_at' => now()->addHours(self::RETRY_HOURS[0]),
            ]);
            if ($reference === null) {
                $this->abandon($removal);
            }
        }
    }

    public function retryDue(): void
    {
        PaymentProviderRemoval::whereNull('abandoned_at')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(self::BATCH)
            ->get()
            ->each(fn (PaymentProviderRemoval $removal) => $this->retry($removal));
    }

    public function retry(PaymentProviderRemoval $removal): void
    {
        $attempt = $removal->attempts + 1;
        // Counted before the call: two runs never take the same removal, and a run cut short still counts.
        $taken = PaymentProviderRemoval::whereKey($removal->id)
            ->where('attempts', $removal->attempts)
            ->whereNull('abandoned_at')
            ->update(['attempts' => $attempt, 'next_attempt_at' => now()->addHours(self::RETRY_HOURS[$attempt] ?? 24)]);
        if ($taken === 0) {
            return;
        }
        $removal->refresh();
        if ($attempt > count(self::RETRY_HOURS)) {
            $this->abandon($removal);

            return;
        }
        try {
            (new Gateway(['uuid' => $removal->gateway]))->paymentType()->forgetReference($removal->reference, $removal->customer_id);
            $removal->delete();
        } catch (\Throwable $e) {
            $removal->update(['error' => AbstractGatewayType::errorSummary($e)]);
            if ($attempt === count(self::RETRY_HOURS)) {
                $this->abandon($removal);
            }
        }
    }

    public function restartAbandoned(): void
    {
        PaymentProviderRemoval::whereNotNull('abandoned_at')->whereNotNull('reference')
            ->update(['attempts' => 0, 'abandoned_at' => null, 'next_attempt_at' => now()]);
    }

    public function close(array $ids): int
    {
        return PaymentProviderRemoval::whereNotNull('abandoned_at')->whereKey($ids)->delete();
    }

    private function abandon(PaymentProviderRemoval $removal): void
    {
        $removal->update(['abandoned_at' => now(), 'next_attempt_at' => null]);
        logger()->critical('Payment provider data of a deleted account must be removed by hand.', $removal->only(['id', 'gateway', 'customer_id', 'reference', 'error']));
    }
}
