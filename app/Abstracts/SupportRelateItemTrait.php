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

namespace App\Abstracts;

trait SupportRelateItemTrait
{
    public function relatedName(): string
    {
        return 'Related Name';
    }

    public function relatedId(): int
    {
        return $this->id;
    }

    public function relatedLink(): string
    {
        return route('admin.'.$this->relatedType().'s.show', $this->relatedId());
    }

    public function relatedIcon(): string
    {
        switch ($this->relatedType()) {
            case 'invoice':
                return 'bi bi-file-earmark-text';
            case 'service':
                return 'bi bi-cube';
            default:
                return 'bi bi-question-circle';
        }
    }

    public function relatedType(): string
    {
        return strtolower(class_basename($this));
    }
}
