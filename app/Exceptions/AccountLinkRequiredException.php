<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2026
 */

namespace App\Exceptions;

/**
 * Raised when a feature needs a linked CLIENTXCMS account (marketplace
 * downloads, core updates) on an install running without one.
 */
class AccountLinkRequiredException extends LicenseInvalidException
{
    public function __construct()
    {
        parent::__construct(__('admin.license.link_required'));
    }
}
