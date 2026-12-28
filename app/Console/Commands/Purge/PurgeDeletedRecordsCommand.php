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

use App\Models\Admin\Admin;
use App\Models\Helpdesk\SupportAttachment;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Services\Account\AvatarService;
use App\Services\Core\RetentionSchedule;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class PurgeDeletedRecordsCommand extends Command
{
    private const MAX_CHUNK = 1000;

    private const ATTACHMENTS_FOLDER = 'helpdesk/attachments/';

    protected $signature = 'purge:deleted-records
                            {--dry-run : Count the records without writing anything}
                            {--chunk=100 : Records read at a time, 1000 at most}';

    protected $description = 'Erase for good the records deleted for longer than their retention period';

    public static function isTurnedOn(): bool
    {
        return (bool) setting('purge_deleted_records', false);
    }

    public function handle(AvatarService $avatars): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_CHUNK]]);
        if ($chunk === false) {
            $this->error(sprintf('The chunk must be between 1 and %d.', self::MAX_CHUNK));

            return self::INVALID;
        }
        foreach (RetentionSchedule::CONTRACT as $model) {
            $this->process($this->overdue($model), $chunk, fn (Model $record) => $this->erase($record));
        }
        $this->process($this->overdue(Admin::class)->where('email', 'not like', 'deleted-%'), $chunk, fn (Admin $staff) => $this->eraseIdentity($staff, $avatars));

        return self::SUCCESS;
    }

    private function overdue(string $model): Builder
    {
        return $model::onlyTrashed()->where('deleted_at', '<', now()->subYears(RetentionSchedule::CONTRACT_YEARS));
    }

    private function process(Builder $records, int $chunk, callable $erase): void
    {
        $name = class_basename($records->getModel());
        if ($this->option('dry-run')) {
            $this->line(sprintf('%s: %d to erase', $name, $records->count()));

            return;
        }
        $erased = $kept = 0;
        $records->chunkById($chunk, function ($found) use ($erase, &$erased, &$kept) {
            foreach ($found as $record) {
                try {
                    DB::transaction(fn () => $erase($record));
                    $erased++;
                } catch (QueryException $e) {
                    if (! Str::startsWith((string) $e->getCode(), '23')) {
                        throw $e;
                    }
                    // Still referred to by an accounting document.
                    $kept++;
                }
            }
        });
        $this->line(sprintf('%s: %d erased, %d kept', $name, $erased, $kept));
    }

    /** Without the model events: they would cancel invoices and move the stock a second time. */
    private function erase(Model $record): void
    {
        if ($record instanceof SupportAttachment) {
            $this->eraseFile($record);
        } elseif ($record instanceof SupportMessage) {
            // The database would delete the files of an open ticket along with the message.
            SupportAttachment::withTrashed()->where('message_id', $record->id)->toBase()->update(['message_id' => null]);
        } elseif ($record instanceof SupportTicket) {
            SupportAttachment::withTrashed()->where('ticket_id', $record->id)->get()->each(fn (SupportAttachment $attachment) => $this->eraseFile($attachment));
            SupportMessage::withTrashed()->where('ticket_id', $record->id)->toBase()->delete();
        }
        $record::onlyTrashed()->whereKey($record->getKey())->toBase()->delete();
    }

    private function eraseFile(SupportAttachment $attachment): void
    {
        $path = (string) $attachment->path;
        if (Str::startsWith($path, self::ATTACHMENTS_FOLDER) && ! Str::contains($path, '..')) {
            File::delete(storage_path('app/'.$path));
        }
    }

    private function eraseIdentity(Admin $staff, AvatarService $avatars): void
    {
        Admin::onlyTrashed()->whereKey($staff->id)->toBase()->update([
            'email' => 'deleted-'.$staff->id.'@clientxcms.com',
            'username' => 'Deleted', 'firstname' => 'Deleted', 'lastname' => 'Deleted', 'password' => 'deleted',
            'signature' => null, 'last_login' => null, 'last_login_ip' => null, 'remember_token' => null,
            'security_question_id' => null, 'security_answer' => null, 'avatar_path' => null,
        ]);
        $staff->metadata()->delete();
        $avatars->purge($staff);
    }
}
