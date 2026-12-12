<?php

namespace App\Services\Billing;

/**
 * A VIES answer: the status and, for a valid number, the ISO country it is registered in.
 */
final class VatNumberCheck
{
    public function __construct(
        public readonly string $status,
        public readonly ?string $country = null,
    ) {}

    public function isValid(): bool
    {
        return $this->status === VatNumberValidator::VALID;
    }
}
