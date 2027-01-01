<?php

namespace App\Models\Billing;

use App\DTO\Billing\Accounting\AccountingExportResult;
use Illuminate\Database\Eloquent\Model;

class AccountingExport extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_WAITING_PAYMENT = 'waiting_payment';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_MANUAL_REVIEW = 'manual_review';

    /** Longer than any call to a provider: past it, an export without an answer has stopped. */
    public const ATTEMPT_SECONDS = 600;

    private const SETTLED = [self::STATUS_COMPLETED, self::STATUS_SUBMITTED, self::STATUS_WAITING_PAYMENT];

    protected $fillable = ['exportable_type', 'exportable_id', 'provider', 'event_type', 'status', 'idempotency_key', 'payload_sha256', 'external_id', 'last_error_code', 'last_error_message', 'response', 'submitted_at', 'completed_at'];

    protected $casts = ['response' => 'encrypted:array', 'submitted_at' => 'datetime', 'completed_at' => 'datetime'];

    public function exportable()
    {
        return $this->morphTo();
    }

    /** The provider has it, or the payment will bring it: it is not made again. */
    public function isSettled(): bool
    {
        return in_array($this->status, self::SETTLED, true);
    }

    public function isBeingMade(): bool
    {
        return ! $this->isSettled() && (bool) $this->submitted_at?->gt(now()->subSeconds(self::ATTEMPT_SECONDS));
    }

    /** Never answered since a first run started it. An attempt in progress keeps the others out. */
    public function scopeInterrupted($query)
    {
        return $query->where('status', self::STATUS_PENDING)->whereNull('payload_sha256')->where('created_at', '<=', now()->subSeconds(self::ATTEMPT_SECONDS));
    }

    /** False when another run is making it. One statement, so that two runs at once cannot both start. */
    public function startAttempt(): bool
    {
        $started = static::whereKey($this->id)
            ->where(fn ($query) => $query->whereNull('submitted_at')->orWhere('submitted_at', '<=', now()->subSeconds(self::ATTEMPT_SECONDS)))
            ->update(['submitted_at' => now()]) === 1;
        $this->refresh();

        return $started;
    }

    public function answered(AccountingExportResult $result, string $payloadHash): void
    {
        $this->status = $result->status;
        $this->update(['external_id' => $result->externalId, 'payload_sha256' => $payloadHash, 'response' => $result->response, 'submitted_at' => $this->isSettled() ? now() : null, 'completed_at' => $result->status === self::STATUS_COMPLETED ? now() : null, 'last_error_code' => null, 'last_error_message' => null]);
    }

    public function failed(\Throwable $exception): void
    {
        $this->update(['status' => self::STATUS_FAILED, 'submitted_at' => null, 'last_error_code' => class_basename($exception), 'last_error_message' => $exception->getMessage()]);
    }
}
