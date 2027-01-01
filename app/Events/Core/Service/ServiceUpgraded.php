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

namespace App\Events\Core\Service;

use App\Models\Billing\Upgrade;
use App\Models\Store\Product;

class ServiceUpgraded extends ServiceEvent
{
    public Product $old;

    public Product $new;

    public Upgrade $upgrade;

    public function __construct(Upgrade $upgrade)
    {
        parent::__construct($upgrade->service);
        $this->old = $upgrade->oldProduct;
        $this->new = $upgrade->newProduct;
        $this->upgrade = $upgrade;
    }
}
