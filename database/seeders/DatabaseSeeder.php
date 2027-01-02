<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            SettingsSeeder::class,
            NetworkSeeder::class,
            ProductSeeder::class,
        ]);

        $email = (string) env('OWNER_EMAIL', 'owner@datari.app');
        $owner = User::where('email', $email)->first();

        if ($owner === null) {
            $password = (string) env('OWNER_PASSWORD', '');

            /* A known default owner password on a public admin panel is a
               breach with a login form. Locally the placeholder is a
               convenience; in production the operator must choose one. */
            if (app()->environment('production')
                && ($password === '' || $password === 'change-me-now')) {
                throw new RuntimeException(
                    'Set a real OWNER_PASSWORD in .env before seeding in production.'
                );
            }

            $owner = User::create([
                'name' => env('OWNER_NAME', 'Datari Owner'),
                'email' => $email,
                'password' => $password === '' ? 'change-me-now' : $password,
                'phone' => '+233537054673',
                'is_active' => true,
            ]);

            $this->command->warn('Owner account created: '.$owner->email.'. Enable 2FA at first login.');
        } else {
            /* Re-seeding must never reset the owner's password back to
               whatever .env happens to say today. */
            $this->command->warn('Owner account already exists: '.$owner->email.' (password untouched).');
        }

        $owner->syncRoles([Role::SuperAdmin->value]);
    }
}
