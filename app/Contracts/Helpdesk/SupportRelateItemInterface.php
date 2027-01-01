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

namespace App\Contracts\Helpdesk;

interface SupportRelateItemInterface
{
    public function relatedName(): string;

    public function relatedLink(): string;

    public function relatedIcon(): string;

    public function relatedType(): string;

    public function relatedId(): int;
}
