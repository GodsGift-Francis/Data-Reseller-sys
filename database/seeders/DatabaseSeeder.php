<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Use PreviewSeeder on a new hosted database; create the owner privately.');
        }

        $this->call([
            RoleSeeder::class,
            SettingsSeeder::class,
            NetworkSeeder::class,
            ProductSeeder::class,
        ]);

        $owner = User::updateOrCreate(
            ['email' => env('OWNER_EMAIL', 'owner@datari.app')],
            [
                'name' => env('OWNER_NAME', 'Datari Owner'),
                'password' => env('OWNER_PASSWORD', 'change-me-now'),
                'phone' => '+233537054673',
                'is_active' => true,
            ],
        );

        $owner->syncRoles([Role::SuperAdmin->value]);

        $this->command->warn('Owner account: ' . $owner->email . '. Change the password immediately.');
    }
}
