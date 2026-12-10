<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'admin.manage_queues';

    private const GRANTED_FROM = 'admin.show_logs';

    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => self::PERMISSION,
                'label' => 'permissions.manage_queues',
                'group' => 'permissions.technical',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $sourceId = DB::table('permissions')->where('name', self::GRANTED_FROM)->value('id');
        if ($sourceId === null) {
            return;
        }

        $alreadyGranted = DB::table('permission_role')->where('permission_id', $permissionId)->pluck('role_id');
        $rows = DB::table('permission_role')->where('permission_id', $sourceId)->pluck('role_id')
            ->diff($alreadyGranted)
            ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()])
            ->values()->all();

        if ($rows !== []) {
            DB::table('permission_role')->insert($rows);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');
        if ($permissionId === null) {
            return;
        }

        DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        DB::table('permissions')->where('id', $permissionId)->delete();
    }
};
