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

namespace App\Services\Account;

use Exception;

class AccountDeletionException extends Exception
{
    /**
     * The blocking reasons preventing deletion.
     */
    protected array $blockingReasons;

    public function __construct(string $message, array $blockingReasons = [], int $code = 0, ?Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->blockingReasons = $blockingReasons;
    }

    /**
     * Get the blocking reasons.
     */
    public function getBlockingReasons(): array
    {
        return $this->blockingReasons;
    }

    /**
     * Get the formatted blocking reasons as a string.
     */
    public function getFormattedReasons(): string
    {
        return (new AccountDeletionService)->formatBlockingReasons($this->blockingReasons);
    }
}
