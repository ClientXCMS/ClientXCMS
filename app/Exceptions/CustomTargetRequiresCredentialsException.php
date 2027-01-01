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

namespace App\Exceptions;

class CustomTargetRequiresCredentialsException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Enter the username and password when you test an address other than the one saved on this server.');
    }
}
