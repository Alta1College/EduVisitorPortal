<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use App\Support\ForkPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Mark:RollCallGroup lets teachers and other staff mark their group (and wardens the staff) in a
 * running roll call. The roll_call_marker role carries only that permission; it can be given
 * at Entra sign-in through ROLL_CALL_MARKER_GROUP_IDS. Admins get the permission too.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate(ForkPermissions::MARK_ROLL_CALL_GROUP, 'web');
        Role::findOrCreate(ForkPermissions::ROLL_CALL_MARKER_ROLE, 'web')->givePermissionTo(ForkPermissions::MARK_ROLL_CALL_GROUP);

        Role::query()->where('name', 'admin')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo(ForkPermissions::MARK_ROLL_CALL_GROUP));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::query()->where('name', ForkPermissions::ROLL_CALL_MARKER_ROLE)->where('guard_name', 'web')->delete();
        Permission::query()->where('name', ForkPermissions::MARK_ROLL_CALL_GROUP)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
