<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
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
