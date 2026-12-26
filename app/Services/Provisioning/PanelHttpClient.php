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

namespace App\Services\Provisioning;

use App\Models\Metadata;
use App\Models\Provisioning\Server;
use App\Rules\PublicHttpUrl;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * The HTTP client a module uses to reach the panel of a server: docs/panel-http-client.md.
 */
class PanelHttpClient
{
    public const CONNECT_TIMEOUT = 10;

    public const TIMEOUT = 30;

    public static function for(Server $server): PendingRequest
    {
        return Http::connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->withoutRedirecting()
            ->withMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $server) {
                $addresses = self::addresses($request->getUri(), $server);
                if ($addresses === []) {
                    return Create::rejectionFor(new ConnectException(__('provisioning.admin.servers.target_not_allowed'), $request));
                }
                // The name is not resolved again: the connection goes to the addresses that were checked.
                $options['curl'][CURLOPT_RESOLVE] = self::resolution($request->getUri(), $addresses);
                $options['verify'] = $server->acceptsUnverifiedCertificate() ? false : (($options['verify'] ?? true) ?: true);

                return $handler($request, $options)->otherwise(fn (mixed $reason) => Create::rejectionFor(self::explained($reason, $request)));
            });
    }

    /**
     * The unsaved server described by the parameters of testConnection(), with the settings of the server the test was opened from.
     */
    public static function testedServer(array $params): Server
    {
        $server = (new Server)->fill($params);
        $stored = isset($params['server_id']) ? Server::find($params['server_id']) : null;
        $settings = $stored?->metadata ?? $server->newCollection();
        $key = Server::UNVERIFIED_CERTIFICATE_METADATA_KEY;
        if (isset($params[$key])) {
            $choice = new Metadata(['key' => $key, 'value' => $params[$key] ? 'true' : 'false']);
            $settings = $settings->reject(fn (Metadata $setting) => $setting->key === $key)->push($choice);
        }

        return $server->setRelation('metadata', $settings);
    }

    /** @return string[] empty when one of the addresses of the target is refused */
    private static function addresses(UriInterface $uri, Server $server): array
    {
        $addresses = PublicHttpUrl::resolveHost($uri->getHost());
        if (filter_var($server->getMetadata(Server::RESERVED_ADDRESS_METADATA_KEY), FILTER_VALIDATE_BOOL)) {
            return $addresses;
        }

        return collect($addresses)->every(fn (string $ip) => PublicHttpUrl::isPublicIp($ip, true)) ? $addresses : [];
    }

    /** @return string[] */
    private static function resolution(UriInterface $uri, array $addresses): array
    {
        if ($addresses === [trim($uri->getHost(), '[]')]) {
            return [];
        }
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        return [$uri->getHost().':'.$port.':'.implode(',', $addresses)];
    }

    private static function explained(mixed $reason, RequestInterface $request): mixed
    {
        $context = $reason instanceof RequestException || $reason instanceof ConnectException ? $reason->getHandlerContext() : [];
        if (($context['errno'] ?? null) !== CURLE_SSL_CACERT) {
            return $reason;
        }

        return new ConnectException(__('provisioning.admin.servers.certificate_not_verified', ['reason' => $context['error'] ?? '-']), $request, $reason, $context);
    }
}
