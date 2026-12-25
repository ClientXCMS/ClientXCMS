# Credentials in an extension's API

The application API of the core leaves the credentials out of its responses: any field whose name points to a password, a token, a secret or a key, at any depth. An extension follows the same rule with one method in its service provider:

```php
class ExampleServiceProvider extends BaseAddonServiceProvider
{
    protected function apiWithoutCredentials(): bool
    {
        return true;
    }
}
```

It applies to every JSON response of the routes registered while the provider boots, when they belong to the `api` middleware group or sit under `api/application` or `api/client`. Pages and other routes are not concerned.

- The list of names is the one of the core, `App\Http\Middleware\WithoutCredentials::namesCredential()`. A field that only tells a state, with a boolean value such as `password_expires`, is kept.
- A validation error (422) keeps the name of the refused field.
- A route that returns a credential on purpose, such as the one that issues a key, opts out: `->withoutMiddleware(\App\Http\Middleware\WithoutCredentials::class)`.

## An extension that declares nothing

Its responses do not change. Once a day for each route, verb and set of fields, the log names the credentials a successful response returned, never their values:

```
extensions.api_route.credentials_returned {"method":"GET","route":"api/application/example/{id}","fields":["password"]}
```

Read this entry before you declare the method: each field it names will leave the response.

## Supporting earlier versions of the core

A core before 2.18 ignores the method: the same extension still loads there, and its responses do not change.
