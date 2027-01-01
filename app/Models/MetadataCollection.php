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

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * @extends Collection<int, Metadata>
 */
class MetadataCollection extends Collection
{
    public function toArray()
    {
        return $this->serializable()->toArray();
    }

    public function jsonSerialize(): array
    {
        return $this->serializable()->jsonSerialize();
    }

    private function serializable(): BaseCollection
    {
        return $this->toBase()->reject(fn (Metadata $metadata) => Metadata::isHiddenFromSerialization($metadata->key))->values();
    }
}
