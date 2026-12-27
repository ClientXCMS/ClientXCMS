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

namespace App\Observers;

use App\Models\Admin\Permission;
use App\Models\Helpdesk\SupportDepartment;

class SupportDepartmentObserver
{
    public function created(SupportDepartment $department)
    {
        Permission::create([
            'name' => "admin.manage_tickets_department.{$department->id}",
            'group' => 'permissions.helpdesk',
            'label' => 'permissions.manage_tickets_department',
        ]);
    }

    public function updating(SupportDepartment $department)
    {
        Permission::updateOrCreate([
            'name' => "admin.manage_tickets_department.{$department->id}",
            'group' => 'permissions.helpdesk',
            'label' => 'permissions.manage_tickets_department',
        ]);
    }

    public function deleted(SupportDepartment $department)
    {
        Permission::where('name', "admin.manage_tickets_department.{$department->id}")->delete();
    }
}
