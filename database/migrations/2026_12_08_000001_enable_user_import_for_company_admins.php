<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::findOrCreate('import user', 'web');

        Role::query()->where('name', 'Admin')->where('guard_name', 'web')
            ->first()?->givePermissionTo($permission);
    }

    public function down(): void
    {
        Permission::query()->where('name', 'import user')->where('guard_name', 'web')->first()?->delete();
    }
};
