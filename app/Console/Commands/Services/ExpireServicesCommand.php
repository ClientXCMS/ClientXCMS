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

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

class ExpireServicesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'services:expire';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'This command will expire services that are due for expiration.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Running services:expire at '.now()->format('Y-m-d H:i:s'));

        $successful = $this->eachOf(Service::getShouldExpire(), fn (Service $service) => $this->tell($service, $service->expire()), 'disable_expiration');
        $successful = $this->eachOf(Service::getShouldSuspend(), fn (Service $service) => $this->tell($service, $service->suspendForExpiry()), 'disable_suspension') && $successful;
        $successful = $this->eachOf(Service::getShouldCancel(), function (Service $service) {
            $service->markAsCancelled();
            $this->info('Service '.$service->id.' has been marked as cancelled.');
        }) && $successful;
        $successful = $this->eachOf(Service::getShouldHidden(), function (Service $service) {
            $service->update(['status' => Service::STATUS_HIDDEN]);
            $this->info('Service '.$service->id.' has been marked as hidden.');
        }) && $successful;
        $this->info('Finished running services:expire at '.now()->format('Y-m-d H:i:s'));

        return $successful ? self::SUCCESS : self::FAILURE;
    }

    // An error on a service is reported, and never keeps the next ones from being processed.
    // $turnedOffBy is the setting of a service that keeps it out of this step.
    private function eachOf(iterable $services, \Closure $process, ?string $turnedOffBy = null): bool
    {
        $successful = true;
        foreach ($services as $service) {
            try {
                $stored = $service->fresh();
                if ($stored === null || $this->hasMoved($service, $stored) || ($turnedOffBy && $stored->metadata()->where('key', $turnedOffBy)->exists())) {
                    $this->info($service->id.' : changed since the task started, left for the next run.');

                    continue;
                }
                $process($stored);
            } catch (\Throwable $e) {
                $successful = false;
                report($e);
                $this->error($service->id.' : '.$e->getMessage());
            }
        }

        return $successful;
    }

    // A service paid, reactivated or kept while the task was working is no longer the one that was due.
    private function hasMoved(Service $listed, Service $stored): bool
    {
        $due = ['status', 'expires_at', 'cancelled_at', 'is_cancelled', 'deleted_at'];

        return Arr::only($listed->getAttributes(), $due) !== Arr::only($stored->getAttributes(), $due);
    }

    // A refusal of the server is told without making the task fail.
    private function tell(Service $service, ServiceStateChangeDTO $result): void
    {
        $line = $service->id.' : '.$result->message;
        $result->success ? $this->info($line) : $this->error($line);
    }
}
