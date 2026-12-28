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

namespace App\Console\Commands;

use App\Services\Domain\StoredTransferCodes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EncryptTransferCodesCommand extends Command
{
    private const MAX_CHUNK = 1000;

    protected $signature = 'transfer-codes:encrypt
                            {--dry-run : Count the codes without writing anything}
                            {--chunk=100 : Rows read at a time, 1000 at most}';

    protected $description = 'Encrypt the domain transfer codes saved before they were stored encrypted';

    public function handle(StoredTransferCodes $codes): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_CHUNK]]);
        if ($chunk === false) {
            $this->error(sprintf('The chunk must be between 1 and %d.', self::MAX_CHUNK));

            return self::INVALID;
        }

        foreach (['baskets_rows', 'services'] as $table) {
            $this->encryptCodes($codes, $table, $chunk, (bool) $this->option('dry-run'));
        }

        return self::SUCCESS;
    }

    // The query builder also reaches deleted services, and reading through the models would already convert.
    private function encryptCodes(StoredTransferCodes $codes, string $table, int $chunk, bool $dryRun): void
    {
        $converted = $already = 0;
        DB::table($table)->select(['id', 'data'])->where('data', 'like', '%"auth\_code%')
            ->chunkById($chunk, function ($rows) use ($codes, $table, $dryRun, &$converted, &$already) {
                foreach ($rows as $row) {
                    if (StoredTransferCodes::isClear($row->data)) {
                        $converted += (int) ($dryRun || $codes->encrypt($table, $row->id, $row->data) !== null);
                    } elseif (StoredTransferCodes::isEncrypted($row->data)) {
                        $already++;
                    }
                }
            });

        $this->line(sprintf('%s: %d code(s) %s, %d already encrypted.', $table, $converted, $dryRun ? 'would be encrypted' : 'encrypted', $already));
    }
}
