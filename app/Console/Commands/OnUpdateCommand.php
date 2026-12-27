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

namespace App\Console\Commands;

use App\Http\Controllers\Concerns\ManagesSettingUploads;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OnUpdateCommand extends Command
{
    use ManagesSettingUploads;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clientxcms:on-update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'On update command for CLIENTXCMS.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if (Schema::hasColumn('customers', 'notes') && Schema::hasTable('customer_notes')) {
            $migratedCount = 0;
            \App\Models\Account\Customer::whereNotNull('notes')
                ->where('notes', '!=', '')
                ->chunk(100, function ($customers) use (&$migratedCount) {
                    foreach ($customers as $customer) {
                        if (\App\Models\Account\CustomerNote::where('customer_id', $customer->id)->exists()) {
                            continue;
                        }
                        \App\Models\Account\CustomerNote::create([
                            'customer_id' => $customer->id,
                            'author_id' => null, // Unknown author
                            'content' => $customer->notes,
                            'created_at' => $customer->updated_at ?? now(),
                            'updated_at' => $customer->updated_at ?? now(),
                        ]);
                        $migratedCount++;
                    }
                });
            if ($migratedCount > 0) {
                $this->info("Migrated {$migratedCount} customer notes to the new table.");
            }
        }

        $this->cleanupBrandImages();

        $this->info('CLIENTXCMS is up to date.');
    }

    private function cleanupBrandImages(): void
    {
        $fields = ['app_logo', 'app_favicon', 'app_logo_text'];

        $this->cleanupUnusedUploads(
            $fields,
            collect($fields)->map(fn (string $field) => setting($field))->filter()->all()
        );
    }
}
