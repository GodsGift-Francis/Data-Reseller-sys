<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role as RoleEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'view_products', 'manage_products',
            'view_orders', 'manage_orders',
            'view_customers', 'manage_customers',
            'view_campaigns', 'manage_campaigns',
            'view_analytics',
            'view_margins',          // owner only
            'manage_settings',
            'manage_users',
            'view_audit_logs',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission);
        }

        Role::findOrCreate(RoleEnum::SuperAdmin->value)->syncPermissions($permissions);

        Role::findOrCreate(RoleEnum::Admin->value)->syncPermissions([
            'view_products', 'manage_products',
            'view_orders', 'manage_orders',
            'view_customers', 'manage_customers',
            'view_campaigns', 'manage_campaigns',
            'view_analytics',
        ]);

        Role::findOrCreate(RoleEnum::Support->value)->syncPermissions([
            'view_products', 'view_orders', 'view_customers',
        ]);

        Role::findOrCreate(RoleEnum::Customer->value);
    }
}
