<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * T1 - Spoofing: hardcoded default admin password.
 */
class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_fails_when_admin_password_is_missing(): void
    {
        config(['admin.email' => 'admin@example.test', 'admin.password' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_PASSWORD');

        try {
            $this->seed(AdminUserSeeder::class);
        } finally {
            $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
        }
    }

    public function test_seeding_fails_when_admin_email_is_missing(): void
    {
        config(['admin.email' => '', 'admin.password' => 'a-long-test-password-123']);

        $this->expectException(RuntimeException::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_seeding_fails_when_admin_password_is_too_short(): void
    {
        config(['admin.email' => 'admin@example.test', 'admin.password' => 'short']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 12 characters');
        $this->seed(AdminUserSeeder::class);
    }

    public function test_admin_is_created_from_config_and_password_is_never_printed(): void
    {
        $password = 'test-only-'.bin2hex(random_bytes(8));
        config(['admin.email' => 'admin@example.test', 'admin.password' => $password]);

        Artisan::call('db:seed', ['--class' => AdminUserSeeder::class, '--force' => true]);
        $output = Artisan::output();

        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $this->assertTrue($admin->is_admin);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertStringContainsString('admin@example.test', $output);
        $this->assertStringNotContainsString($password, $output);
    }

    public function test_seeder_source_contains_no_hardcoded_admin_credentials(): void
    {
        $source = file_get_contents(database_path('seeders/DatabaseSeeder.php'))
            .file_get_contents(database_path('seeders/AdminUserSeeder.php'));

        $this->assertStringNotContainsString('admin@ehb.be', $source);
        $this->assertDoesNotMatchRegularExpression("/Hash::make\\(\\s*'/", $source);
    }
}
