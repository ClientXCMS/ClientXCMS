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

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Core\Domain\DomainServerType;
use App\Exceptions\CustomTargetRequiresCredentialsException;
use App\Models\Provisioning\Server;
use App\Rules\PublicHttpUrl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ServerConnectionTestPayload
{
    private const INHERITABLE = ['address', 'port', 'hostname'];

    private const CREDENTIALS = ['username', 'password'];

    // Drivers concatenate the port into their URL, so it must be a plain port number.
    public const PORT_RULES = ['nullable', 'integer', 'between:1,65535'];

    /**
     * Rules on the target a driver connects to: private networks stay allowed (hypervisors often live there), loopback, link-local and reserved addresses never are.
     */
    public static function targetRules(ServerTypeInterface $server): array
    {
        if (! self::connectsToTarget($server)) {
            return ['port' => self::PORT_RULES];
        }
        $host = function (string $attribute, mixed $value, Closure $fail) {
            $value = trim((string) $value);
            if ($value === '') {
                return;
            }
            $target = self::targetHost($value);
            $ips = $target === '' ? [] : PublicHttpUrl::resolveHost($target);
            if ($ips === [] || collect($ips)->contains(fn (string $ip) => ! PublicHttpUrl::isPublicIp($ip, true))) {
                $fail(__('provisioning.admin.servers.target_not_allowed'));
            }
        };

        return ['port' => self::PORT_RULES, 'address' => [$host], 'hostname' => [$host]];
    }

    /**
     * Target rules for a server being saved: a field is checked when it is new or changed, or when the type changes, so a server saved before these rules can still be edited.
     */
    public static function savedTargetRules(array $input, ?Server $stored = null): array
    {
        $type = $input['type'] ?? $stored?->type;
        $productType = app('extension')->getProductTypes()->first(fn ($productType) => $productType->server() !== null && $productType->uuid() === $type);
        if ($productType === null) {
            return [];
        }
        $rules = array_intersect_key(self::targetRules($productType->server()), array_flip(['address', 'hostname']));
        if ($stored !== null && $stored->type === $type) {
            $rules = array_filter($rules, fn (string $field) => ($input[$field] ?? null) !== $stored->getAttribute($field), ARRAY_FILTER_USE_KEY);
        }

        return array_map(fn (array $fieldRules) => ['bail', ...$fieldRules], $rules);
    }

    // Some modules expect a full web URL here; any other scheme is refused, since drivers that add their own scheme would connect to it as a host.
    private static function targetHost(string $value): string
    {
        if (! str_contains($value, '://')) {
            return $value;
        }

        return in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true) ? (string) parse_url($value, PHP_URL_HOST) : '';
    }

    /**
     * Runs the driver's connection test without following HTTP redirects: a redirect would lead it to a target these rules never checked.
     */
    public static function withoutRedirects(ServerTypeInterface $server, callable $test): mixed
    {
        if (! self::connectsToTarget($server)) {
            return $test();
        }
        // The factory exposes no getter for its global options: they are read so they can be put back as they were.
        $previous = (fn () => $this->globalOptions)->call(Http::getFacadeRoot());
        Http::globalOptions(fn () => [...value($previous), 'allow_redirects' => false]);
        try {
            return $test();
        } finally {
            Http::globalOptions($previous);
        }
    }

    // A domain server names a registrar in hostname; the registrar reaches its own fixed endpoints, never this address.
    private static function connectsToTarget(ServerTypeInterface $server): bool
    {
        return ! $server instanceof DomainServerType;
    }

    /**
     * What the driver needs to follow the settings of the server, as PanelHttpClient::testedServer() reads them.
     */
    public static function settings(Request $request, ?Server $stored): array
    {
        $key = Server::UNVERIFIED_CERTIFICATE_METADATA_KEY;
        $settings = $stored === null ? [] : ['server_id' => $stored->id];

        return $request->filled($key) ? $settings + [$key => $request->boolean($key)] : $settings;
    }

    /**
     * @throws CustomTargetRequiresCredentialsException
     */
    public function resolve(array $input, ?Server $server): array
    {
        if ($server === null) {
            return $input;
        }

        // Stored credentials only ever travel to the stored host and port: borrowing them for a target the caller chose would leak them.
        // Another type is another program reading them, with its own idea of what is secret.
        $customTarget = $this->targetsAnotherHost($input, $server, [...self::INHERITABLE, 'type']);

        if ($customTarget && $this->storesCredentials($server) && ! $this->hasCredentials($input)) {
            throw new CustomTargetRequiresCredentialsException;
        }

        $fields = $customTarget ? self::INHERITABLE : array_merge(self::INHERITABLE, self::CREDENTIALS);

        foreach ($fields as $field) {
            if (! $this->filled($input, $field)) {
                $input[$field] = $server->{$field};
            }
        }

        return $input;
    }

    public function requiresCredentials(array $input, Server $server): bool
    {
        return $this->targetsAnotherHost($input, $server, [...self::INHERITABLE, 'type']) && $this->storesCredentials($server);
    }

    private function targetsAnotherHost(array $input, Server $server, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->filled($input, $field) && $this->normalize($input[$field]) !== $this->normalize($server->{$field})) {
                return true;
            }
        }

        return false;
    }

    public function hasCredentials(array $input): bool
    {
        foreach (self::CREDENTIALS as $field) {
            if (! $this->filled($input, $field)) {
                return false;
            }
        }

        return true;
    }

    private function storesCredentials(Server $server): bool
    {
        foreach (self::CREDENTIALS as $field) {
            if (trim((string) $server->{$field}) !== '') {
                return true;
            }
        }

        return false;
    }

    private function filled(array $input, string $field): bool
    {
        return array_key_exists($field, $input) && trim((string) $input[$field]) !== '';
    }

    private function normalize(mixed $value): string
    {
        return strtolower(trim((string) $value));
    }
}
