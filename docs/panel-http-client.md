# Reaching a panel from a module

`App\Services\Provisioning\PanelHttpClient` (core 2.18 and later) gives a module the HTTP client of a server:

```php
$response = PanelHttpClient::for($server)
    ->withToken($server->password)
    ->get('https://'.$server->address.':'.$server->port.'/api/nodes');
```

It returns a Laravel `PendingRequest`, already set up:

- The certificate of the panel is verified, unless the staff accepted an unverified one for this server. A module cannot switch the verification off itself: it no longer needs a setting of its own.
- Redirections are not followed: a 3xx answer is returned as it is.
- The target is checked before each request. Private networks are allowed; the machine itself, link-local and reserved addresses are refused, unless the server holds the metadata `accept_reserved_address`.
- The connection is limited to 10 seconds and the request to 30. `timeout()` changes it for a long operation.

A refused target, an unreachable panel and a certificate that cannot be verified all throw `Illuminate\Http\Client\ConnectionException`, with a message the staff can read.

The client does not choose the scheme: build an `https` address.

## The setting of the server

The page of a server shows "Accept an unverified certificate". The choice is stored in the server metadata `accept_unverified_certificate`; read it with `$server->acceptsUnverifiedCertificate()`.

A module that did not verify certificates before marks its existing servers in a migration, so that they stay connected: set the metadata to `true` on the servers of its type that do not hold it yet.

## The connection test

`testConnection(array $params)` receives the fields of the form. `PanelHttpClient::testedServer($params)` turns them into an unsaved `Server` that follows the settings of the stored server and the choice made in the form:

```php
public function testConnection(array $params): ConnectionResponse
{
    $server = PanelHttpClient::testedServer($params);

    return new ConnectionResponse(PanelHttpClient::for($server)->get('https://'.$server->address.'/')->toPsrResponse());
}
```

## Supporting earlier versions of the core

Check `class_exists(PanelHttpClient::class)` and keep the client of the module as the fallback.
