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
 * Year: 2025
 */

namespace App\Services\Core;

class HostResolver
{
    /**
     * @return string[] the IPv4 and IPv6 addresses of $host, empty when it does not resolve
     */
    public function resolve(string $host): array
    {
        // Clients connect over IPv6 as well, so an AAAA record is checked like an A record.
        $ipv6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...(gethostbynamel($host) ?: []), ...$ipv6]));
    }
}
