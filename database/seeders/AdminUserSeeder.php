<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Creates the first administrator from ADMIN_EMAIL / ADMIN_PASSWORD in .env.
 *
 * Security (T1): no hardcoded or default password, seeding fails loudly
 * when the values are missing or too weak, and the password is never printed.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('admin.email');
        $password = config('admin.password');
        $minLength = (int) config('admin.password_min_length', 12);

        if (blank($email) || blank($password)) {
            throw new RuntimeException(
                'Admin account not created: set ADMIN_EMAIL and ADMIN_PASSWORD in .env before seeding. '
                .'There is no default admin password.'
            );
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Admin account not created: ADMIN_EMAIL is not a valid e-mail address.');
        }

        if (mb_strlen($password) < $minLength) {
            throw new RuntimeException("Admin account not created: ADMIN_PASSWORD must be at least {$minLength} characters long.");
        }

        User::updateOrCreate(
            ['email' => $email],
            [
                'name' => config('admin.name'),
                'username' => config('admin.username'),
                'password' => Hash::make($password),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]
        );

        // Only the e-mail address is shown; the password never leaves .env.
        $this->command?->info("Admin user ready: {$email} (password from ADMIN_PASSWORD, not shown).");
    }
}
