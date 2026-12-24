# Permissions of an extension's administration pages

The `admin` middleware checks that the request comes from an active staff member. It does not check what that staff member may do: each administration route of an extension declares the permission it needs.

## Declaring the permission

Add one method to the service provider of the extension:

```php
class ExampleServiceProvider extends BaseAddonServiceProvider
{
    protected function adminPermission()
    {
        return 'admin.manage_example';
    }

    public function boot(): void
    {
        Route::middleware(['web', 'admin'])
            ->prefix(admin_prefix('example'))
            ->name('admin.example.')
            ->group($this->addonPath('routes/admin.php'));
    }
}
```

Every route registered behind the `admin` middleware while the provider boots then requires that permission. A staff member whose role does not hold it gets a 403 before the controller runs. A role marked as administrator holds every permission.

- The permission is one your extension lists in its `permissions.json`, or one of the core.
- Return an array when several permissions open the extension: holding one of them is enough. A page that needs a precise one checks it itself, as below or in its controller.
- A page every staff member may open says so: `admin.allowed`.
- A core that does not know the method ignores it: the same extension still loads there, without the check.

A finer check inside the controller (`checkPermission()`, `staff_aborts_permission()`) still works and adds to the declaration.

## One permission for some routes only

A route or a group may name its own permission with the `permission` middleware. It then keeps it, and the permission of the provider does not apply to it:

```php
Route::delete('/{example}', [ExampleController::class, 'destroy'])
    ->middleware('permission:admin.delete_example');
```

Permissions separated by commas are all required; separated by `|`, one of them is enough. A controller that extends the core `Controller` may declare it in its constructor instead of the route file: `$this->middleware('permission:admin.manage_example');`.

The `permission` middleware exists from version 2.18 of the core: on an earlier version the route fails. Prefer the method of the provider when the extension supports earlier versions.

## Routes without a declaration

An administration route registered by an extension without any declaration still answers for now. When a role that is not administrator calls it, the application log receives one warning a day for that route and HTTP method:

```
extensions.admin_route.permission_not_declared {"method":"GET","route":"admin/example","action":"App\\Addons\\Example\\ExampleController@index"}
```

A later version will refuse these routes to every role that is not administrator. Add the declaration now, even when your controllers already check their permissions.

## Testing it

The trait `Tests\Support\Architecture\ProbesAdminRoutes` lists the administration routes registered outside the core (`extensionAdminRoutes()`) and calls one as a staff member without any permission (`refusalDefect()`), which returns null when the route answers 403 after asking for a permission. `tests/Feature/Architecture/ExtensionAdminRoutePermissionTest.php` shows how to use it.
