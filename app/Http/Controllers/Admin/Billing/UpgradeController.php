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

namespace App\Http\Controllers\Admin\Billing;

use App\Http\Controllers\Admin\AbstractCrudController;
use App\Models\Billing\Upgrade;

class UpgradeController extends AbstractCrudController
{
    protected array $sort = ['created_at' => 'desc'];

    protected string $model = Upgrade::class;

    protected string $viewPath = 'admin.billing.upgrades';

    protected string $translatePrefix = 'billing.admin.upgrades';

    protected string $routePath = 'admin.billing.upgrades';

    protected ?string $managedPermission = 'admin.manage_services';

    public function getSearchFields()
    {
        return [
            'customer_id' => __('global.customer'),
            'service_id' => __('global.service'),
            'old_product_id' => __('provisioning.admin.services.upgrade.old_product'),
            'new_product_id' => __('provisioning.admin.services.upgrade.new_product'),
        ];
    }
}
