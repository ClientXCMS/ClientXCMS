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

namespace App\View\Components\Provisioning;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class ServiceDaysRemaining extends Component
{
    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        if (request()->is(admin_prefix('*'))) {
            return view('admin.components.provisioning.service-days-remaining');
        }

        return view('components.provisioning.service-days-remaining');
    }
}
