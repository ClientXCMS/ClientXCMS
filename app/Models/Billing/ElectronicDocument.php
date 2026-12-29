<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

class ElectronicDocument extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    /** Longer than any call to a provider: past it, an attempt without an answer has stopped. */
    public const ATTEMPT_SECONDS = 600;

    /** The provider has not settled the invoice yet, so it is asked again: our statuses, then the words of the providers that are stored untranslated. */
    public const IN_PROGRESS = [self::STATUS_PENDING, self::STATUS_SUBMITTED, 'processing', 'sent'];

    /** The answers that say the provider keeps the invoice. */
    private const HELD = [...self::IN_PROGRESS, self::STATUS_DELIVERED, 'received', 'accepted', 'approved', 'not_delivered'];

    protected $fillable = [
        'documentable_type', 'documentable_id', 'provider', 'provider_document_id',
        'format', 'status', 'idempotency_key', 'payload_sha256',
        'structured_document_path', 'submitted_at', 'delivered_at', 'rejected_at',
        'last_error_code', 'last_error_message', 'raw_response',
    ];

    protected $casts = [
        'raw_response' => 'array',
        'submitted_at' => 'datetime',
        'delivered_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function documentable()
    {
        return $this->morphTo();
    }

    public function events()
    {
        return $this->hasMany(ElectronicDocumentEvent::class);
    }

    /** The provider answered with its own reference and did not clearly turn the document down: it is not sent again without a request. */
    public function scopeAccepted($query)
    {
        return $query->whereNotNull('provider_document_id')->whereNotIn('status', [self::STATUS_FAILED, self::STATUS_REJECTED]);
    }

    /** The provider said that it keeps the document: it is not sent again, even on request. */
    public function scopeHeld($query)
    {
        return $query->accepted()->whereIn('status', self::HELD);
    }

    public function isBeingSent(): bool
    {
        return $this->status === self::STATUS_SUBMITTED && $this->provider_document_id === null && (bool) $this->submitted_at?->gt(now()->subSeconds(self::ATTEMPT_SECONDS));
    }

    /** The attempt stopped before the provider answered, so nothing else will end it. */
    public function scopeInterrupted($query)
    {
        return $query->where('status', self::STATUS_SUBMITTED)->whereNull('provider_document_id')->where('submitted_at', '<=', now()->subSeconds(self::ATTEMPT_SECONDS));
    }

    public static function idempotencyKey(Invoice|CreditNote $document, string $provider, string $payloadHash): string
    {
        return hash('sha256', implode('|', [$provider, $document::class, $document->getKey(), $document->identifier(), $payloadHash]));
    }
}
