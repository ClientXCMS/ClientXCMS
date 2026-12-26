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
 * Year: 2026
 */

use App\Models\Billing\InvoiceItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Codes saved by earlier versions are still in clear; the query builder also reaches deleted rows and items of issued invoices, whose model refuses any data change.
    public function up(): void
    {
        if (! Schema::hasColumn('invoice_items', 'data')) {
            return;
        }
        DB::table('invoice_items')
            ->select(['id', 'data'])
            ->where('data', 'like', '%"auth_code"%')
            ->chunkById(500, function ($items) {
                DB::transaction(function () use ($items) {
                    foreach ($items as $item) {
                        $data = json_decode((string) $item->data, true);
                        if (! is_array($data) || ! is_string($data['auth_code'] ?? null) || $data['auth_code'] === '') {
                            continue;
                        }
                        DB::table('invoice_items')->where('id', $item->id)->update(['data' => json_encode(InvoiceItem::protectData($data))]);
                    }
                });
            });
    }

    // The application already reads the encrypted form, so a rollback never needs the code in clear again.
    public function down(): void {}
};
