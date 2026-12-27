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

namespace App\Services\Mail;

/**
 * The outcome of rewriting one template: what it became, and what was left
 * alone because translating it would have been a guess.
 */
final readonly class TemplateConversion
{
    /**
     * @param  list<string>  $untouched  constructs a human still has to decide on
     */
    public function __construct(
        public string $before,
        public string $after,
        public array $untouched,
    ) {}

    public function changed(): bool
    {
        return $this->before !== $this->after;
    }

    public function isComplete(): bool
    {
        return $this->untouched === [];
    }
}
