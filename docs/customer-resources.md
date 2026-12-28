# Access to the resources of a customer

The core decides in one place whether the signed-in customer may use a resource. An extension asks the same policies instead of comparing `customer_id` itself.

```php
public function show(Service $service)
{
    $this->authorize('access', [$service, 'service.show']);
    // ...
}
```

| Resource | Ability | Who is allowed |
|---|---|---|
| `Service` | `access`, with a permission of `CustomerAccountAccess::SERVICE_PERMISSIONS` | the owner, and a sub-user who was given this permission on the service |
| `Service` | `own` | the owner alone |
| `Invoice` | `access`, with a permission of `CustomerAccountAccess::INVOICE_PERMISSIONS` | the owner, and a sub-user who was given this permission |
| `Invoice` | `own` | the owner alone |
| `SupportTicket` | `own` | the owner alone, a ticket is never shared |
| `SupportMessage` | `update`, with the ticket | the author of the message |

A hidden service and a draft invoice are available to nobody.

A refusal answers 404, exactly like a resource that does not exist: the caller cannot tell one from the other. In a view or a condition, `auth('web')->user()->can('access', [$service, 'service.renew'])` gives the answer without stopping the page.

These policies expect a customer: use them on routes behind the `auth` middleware or on the client API (`auth:sanctum`), not on administration pages.

They exist from version 2.18 of the core. An extension that supports earlier versions keeps `$customer->hasServicePermission($service, $permission)` and `$customer->hasInvoicePermission($invoice, $permission)`, which give the same answer there.
