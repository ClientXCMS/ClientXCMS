<?php

namespace Tests\Feature\Architecture;

use App\Http\Controllers\Admin\AbstractCrudController;
use App\Models\Admin\Permission;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CheckedPermissionsExistTest extends TestCase
{
    private const NAMED_CHECK = '/(?:staff_has_permission|staff_aborts_permission|hasPermission|->can)\(\s*\'(admin\.[a-z0-9_]+)\'/';

    /** Declared by the extension that the views show them for. */
    private const OF_EXTENSIONS = ['admin.show_gatekeeper', 'admin.manage_gatekeeper'];

    private function declared(): array
    {
        return array_column(json_decode(File::get(resource_path('permissions.json')), true), 'name');
    }

    public function test_the_actions_of_the_admin_controllers_check_a_declared_permission(): void
    {
        $unknown = [];
        $checked = 0;
        foreach (File::allFiles(app_path('Http/Controllers/Admin')) as $file) {
            $class = 'App\\Http\\Controllers\\Admin\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! is_subclass_of($class, AbstractCrudController::class)) {
                continue;
            }
            preg_match_all('/->checkPermission\(\s*\'([^\']+)\'/', $file->getContents(), $actions);
            foreach (array_unique($actions[1]) as $action) {
                $checked++;
                $names = $this->permissionsOf($class, $action);
                if (array_diff($names, $this->declared()) !== []) {
                    $unknown[] = class_basename($class).' '.$action.': '.implode(', ', $names);
                }
            }
        }

        $this->assertGreaterThan(50, $checked);
        $this->assertSame([], $unknown);
    }

    public function test_the_permissions_checked_by_name_are_declared(): void
    {
        $names = [];
        foreach ([...File::allFiles(app_path()), ...File::allFiles(resource_path('views')), ...File::allFiles(base_path('routes'))] as $file) {
            preg_match_all(self::NAMED_CHECK, $file->getContents(), $matches);
            preg_match_all('/\bPermission::([A-Z][A-Z0-9_]+)\b/', $file->getContents(), $constants);
            $names = [...$names, ...$matches[1], ...array_map(fn (string $constant) => constant(Permission::class.'::'.$constant), $constants[1])];
        }

        $this->assertNotEmpty($names);
        $this->assertSame([], array_values(array_diff(array_unique($names), $this->declared(), self::OF_EXTENSIONS, [Permission::ALLOWED])));
    }

    /** A managed permission opens every action of its controller. */
    private function permissionsOf(string $class, string $action): array
    {
        $controller = new \ReflectionClass($class);
        $instance = $controller->newInstanceWithoutConstructor();
        $managed = $controller->getProperty('managedPermission')->getValue($instance);
        if ($managed !== null) {
            return [$managed];
        }
        $table = (new ($controller->getProperty('model')->getValue($instance)))->getTable();

        return (array) ($controller->getMethod('getPermissions')->invoke($instance, $table)[$action] ?? $action);
    }
}
