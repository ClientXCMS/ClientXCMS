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

namespace App\Rules;

use App\Addons\CloudflareSubdomains\CloudflareDNSManager;

class DomainIsNotRegisted implements \Illuminate\Contracts\Validation\Rule
{
    public function __construct(private bool $subdomain = false) {}

    public function passes($attribute, $value): bool
    {
        if ($value == null) {
            return true;
        }
        if ($this->subdomain) {
            $value = $value.request()->input('subdomain');
        }
        if (! preg_match('/^(?!:\/\/)(?=.{1,255}$)((.{1,63}\.){1,127}(?![0-9]*$)[a-z0-9-]+\.?)$/i', $value)) {
            return true;
        }
        $types = app('extension')->getProductTypes();
        foreach ($types as $type) {
            if ($type->server() != null) {
                $server = $type->server();
                if (method_exists($server, 'isDomainRegistered') && $server->isDomainRegistered($value)) {
                    return false;
                }
            }
        }
        if (app('extension')->extensionIsEnabled('cloudflaresubdomains')) {
            if (CloudflareDNSManager::existRecord($value)) {
                return false;
            }
        }

        return true;
    }

    public function message(): string
    {
        return __('validation.domain_is_registered');
    }
}
