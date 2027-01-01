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

namespace App\Events\Core\Customer;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched before a customer account is created (web + client API).
 * Listeners may refuse the registration with deny(): the controller then
 * returns the message instead of creating the account.
 */
class CustomerRegistering
{
    use Dispatchable;

    private ?string $denyMessage = null;

    /**
     * @param  array<string, mixed>  $data  validated registration data (no password)
     */
    public function __construct(
        public readonly array $data,
        public readonly ?string $ip,
    ) {}

    public function deny(string $message): void
    {
        $this->denyMessage ??= $message;
    }

    public function isDenied(): bool
    {
        return $this->denyMessage !== null;
    }

    public function message(): ?string
    {
        return $this->denyMessage;
    }
}
