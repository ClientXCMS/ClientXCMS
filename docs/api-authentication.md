# Who an API request belongs to

Every route in the `api` middleware group follows the same order:

1. **A key is sent** (`Authorization: Bearer ...`): the request belongs to the account of that key. The browser session is left aside: `auth('web')` and `auth('admin')` are empty, and the browser stays signed in. An unknown or ended key answers 401, even when the browser is signed in.
2. **No key is sent**: the request belongs to the account signed in to the browser, when it comes from a domain listed in `SANCTUM_STATEFUL_DOMAINS`.

A session is not enough for the core:

| Routes | With a key | With a session only |
|---|---|---|
| Core routes under `api/client` | the customer of the key | refused |
| Every authenticated route under `api/application` | the staff member of the key | refused |
| Extension routes under `api/client` | the customer of the key | accepted in 2.18 and named once a day in the log (`extensions.client_api.session_used`), to be refused later |

## In an extension

- Declare the route in the `api` group with `auth:sanctum`, then read the account with `$request->user()`. Do not read `auth('web')` or `auth('admin')` there.
- Call the client API with a key, not with the session of the browser.
- A route with its own guard, such as an OAuth server, keeps it: only the session cookie is left aside when a `Bearer` token is sent.
