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

use App\Models\Provisioning\Service;
use Illuminate\Console\Command;

class UnsuspendPaidServicesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'services:unsuspend-paid';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'This command will open again the services paid late whose module did not confirm the unsuspension.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Running services:unsuspend-paid at '.now()->format('Y-m-d H:i:s'));
        foreach (Service::getItemsByMetadata(Service::UNSUSPENSION_DUE)->modelKeys() as $id) {
            // Read again one by one: a slow panel leaves the staff time to suspend one of them.
            $service = Service::find($id);
            if ($service === null) {
                continue;
            }
            try {
                $result = $service->retryUnsuspension();
            } catch (\Throwable $e) {
                report($e);
                $this->error($id.' : '.$e->getMessage());

                continue;
            }
            if ($result === null) {
                $this->info($id.' : nothing to open');
            } elseif ($result->success) {
                $this->info($id.' : '.$result->message);
            } else {
                $this->error($id.' : '.$result->message);
            }
        }

        return self::SUCCESS;
    }
}
