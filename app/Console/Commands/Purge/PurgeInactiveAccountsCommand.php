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

namespace App\Console\Commands\Purge;

use App\Models\Account\Customer;
use App\Notifications\Account\AccountPurgeReminder;
use App\Services\Account\AccountDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PurgeInactiveAccountsCommand extends Command
{
    private const REASON = 'gdpr_inactive';

    /** No account is deleted sooner than this after its first notice, even when its period ended long ago. */
    private const NOTICE_DAYS = 30;

    private const REMINDERS = [self::NOTICE_DAYS, 7, 1];

    protected $signature = 'purge:inactive-accounts {--dry-run}';

    protected $description = 'Delete GDPR-eligible inactive customer accounts (storage limitation)';

    public static function isTurnedOn(): bool
    {
        return (int) setting('gdpr_purge_inactive_days', 0) > 0 && setting('gdpr_purge_scheduled', false);
    }

    public function handle(AccountDeletionService $deleter): int
    {
        $days = (int) setting('gdpr_purge_inactive_days', 0);
        if ($days <= 0) {
            $this->info('gdpr_purge_inactive_days is disabled - nothing to do.');

            return self::SUCCESS;
        }

        $skipWithInvoices = (bool) setting('gdpr_purge_skip_with_invoice', true);
        $dryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();
        $cutoff = $now->copy()->subDays($days > self::NOTICE_DAYS ? $days - self::NOTICE_DAYS : $days);
        $purged = 0;
        $reminded = 0;
        $scanned = 0;

        // Stream candidates in chunks to keep memory bounded on installs
        // with very large customer bases.
        Customer::query()
            ->whereNull('deleted_at')
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_login')
                    ->orWhere('last_login', '<', $cutoff);
            })
            ->where('created_at', '<', $cutoff)
            ->when($skipWithInvoices, function ($q) {
                $q->whereDoesntHave('invoices', function ($i) {
                    $i->whereNotNull('paid_at');
                });
            })
            ->whereDoesntHave('services', function ($s) {
                $s->whereIn('status', [
                    \App\Models\Provisioning\Service::STATUS_ACTIVE,
                    \App\Models\Provisioning\Service::STATUS_PENDING,
                ]);
            })
            ->orderBy('id')
            ->chunkById(100, function ($chunk) use (
                $deleter, $now, $days, $dryRun,
                &$purged, &$reminded, &$scanned
            ) {
                foreach ($chunk as $customer) {
                    $scanned++;
                    if (! $deleter->canDelete($customer)) {
                        continue;
                    }
                    $reference = $customer->last_login ?? $customer->created_at;
                    $noticedAt = $this->reminderSentAt($customer, self::NOTICE_DAYS, $reference) ?? $now;
                    $eligibleAt = $reference->copy()->addDays($days)->max($noticedAt->copy()->addDays(self::NOTICE_DAYS));
                    $daysLeft = (int) ceil($now->floatDiffInDays($eligibleAt, false));

                    if ($daysLeft <= 0) {
                        $purged += (int) $this->processDelete($customer, $deleter, $dryRun, $reference);
                    } elseif ($this->sendMilestoneReminder($customer, $daysLeft, $reference, $now, $dryRun)) {
                        $reminded++;
                    }
                }
            });

        $this->info(sprintf('Purged: %d, reminded: %d, candidates scanned: %d (dry-run=%s)',
            $purged, $reminded, $scanned, $dryRun ? 'yes' : 'no'));

        return self::SUCCESS;
    }

    private function processDelete(Customer $customer, AccountDeletionService $deleter, bool $dryRun, Carbon $reference): bool
    {
        $this->line(sprintf('[PURGE] #%d (last_login=%s)', $customer->id, $reference->toDateString()));

        if ($dryRun) {
            return true;
        }

        try {
            return $deleter->delete($customer, false, self::REASON);
        } catch (\Throwable $e) {
            logger()->error('gdpr.purge.delete_failed', [
                'customer_id' => $customer->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /** A notice sent before the last sign-in belongs to a past period. */
    private function reminderSentAt(Customer $customer, int $milestone, Carbon $reference): ?Carbon
    {
        $sentAt = $customer->getMetadata("gdpr_purge_reminder_{$milestone}");
        $sentAt = $sentAt === null ? null : Carbon::parse($sentAt);

        return $sentAt?->greaterThan($reference) ? $sentAt : null;
    }

    private function sendMilestoneReminder(Customer $customer, int $daysLeft, Carbon $reference, Carbon $now, bool $dryRun): bool
    {
        foreach (self::REMINDERS as $milestone) {
            if ($daysLeft > $milestone || $this->reminderSentAt($customer, $milestone, $reference) !== null) {
                continue;
            }
            $this->line(sprintf('[REMIND %d] #%d', $milestone, $customer->id));
            if ($dryRun) {
                return true;
            }
            try {
                $customer->notify(new AccountPurgeReminder($daysLeft));
                $customer->attachMetadata("gdpr_purge_reminder_{$milestone}", $now->toIso8601String());
            } catch (\Throwable $e) {
                logger()->warning('gdpr.purge.reminder_failed', [
                    'customer_id' => $customer->id,
                    'days_left' => $daysLeft,
                    'error' => $e->getMessage(),
                ]);
            }

            return true;
        }

        return false;
    }
}
