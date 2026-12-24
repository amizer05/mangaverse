<?php

namespace Tests\Feature\Security;

use App\Models\Manga;
use App\Models\News;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Regression tests for threats T4-T8 and T14 of the security report. */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logFile = tempnam(sys_get_temp_dir(), 'seclog');
        config(['logging.channels.security' => ['driver' => 'single', 'path' => $this->logFile]]);
        Log::forgetChannel('security');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('security');
        @unlink($this->logFile);

        parent::tearDown();
    }

    private function securityLog(): string
    {
        return file_get_contents($this->logFile);
    }

    public function test_t4_api_login_is_rate_limited(): void
    {
        $user = User::factory()->create();
        $attempt = fn () => $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong']);

        for ($i = 0; $i < 5; $i++) {
            $attempt()->assertStatus(422);
        }

        $attempt()->assertStatus(429);
        $this->assertStringContainsString('auth.lockout', $this->securityLog());
    }

    public function test_t4_api_registration_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/register', [])->assertStatus(422);
        }

        $this->postJson('/api/v1/register', [])->assertStatus(429);
    }

    public function test_t5_api_tokens_expire(): void
    {
        $token = User::factory()->create()->createToken('api-token')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/user')->assertOk();

        $this->travel(8)->days();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_t5_changing_the_password_revokes_all_tokens(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('api-token');
        $other->createToken('api-token');

        $this->actingAs($user)->put('/password', [
            'current_password' => 'password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_t5_other_profile_changes_keep_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('api-token');

        $user->update(['about_me' => 'Hello']);

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_t6_private_fields_are_only_shown_to_owner_and_admin(): void
    {
        $owner = User::factory()->create(['birthday' => '1999-04-12']);
        $other = User::factory()->create(['birthday' => null]);
        $admin = User::factory()->create(['birthday' => null, 'is_admin' => true]);

        $this->getJson("/api/v1/users/{$owner->username}")->assertOk()->assertJsonMissingPath('data.birthday');
        $this->get("/users/{$owner->username}")->assertOk()->assertDontSee('April 12, 1999');

        $this->actingAs($other)->get("/profile/{$owner->id}")->assertOk()
            ->assertDontSee($owner->email)->assertDontSee('April 12, 1999');

        foreach ([$owner, $admin] as $allowed) {
            $this->actingAs($allowed)->get("/profile/{$owner->id}")->assertOk()
                ->assertSee($owner->email)->assertSee('April 12, 1999');
        }
    }

    public function test_t7_contact_form_limits_length_and_rate(): void
    {
        $data = ['name' => 'Test', 'email' => 'a@example.test', 'subject' => 'Hello', 'message' => 'Hello there'];

        $this->postJson('/api/v1/contact', ['message' => str_repeat('A', 2001)] + $data)
            ->assertStatus(422)->assertJsonValidationErrors('message');
        $this->postJson('/api/v1/contact', $data)->assertCreated();
        $this->postJson('/api/v1/contact', $data)->assertCreated();
        $this->postJson('/api/v1/contact', $data)->assertStatus(429);
    }

    public function test_t7_page_size_is_capped(): void
    {
        foreach (['news', 'mangas'] as $list) {
            $this->getJson("/api/v1/$list?per_page=100000")->assertOk()->assertJsonPath('meta.per_page', 100);
            $this->getJson("/api/v1/$list?per_page=-5")->assertOk()->assertJsonPath('meta.per_page', 1);
            $this->getJson("/api/v1/$list")->assertOk()->assertJsonPath('meta.per_page', 15);
        }
    }

    public function test_t8_logins_are_logged_without_the_password(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'secret-guess']);
        $this->post('/login', ['email' => $user->email, 'password' => 'secret-guess']);
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

        $log = $this->securityLog();
        $this->assertSame(2, substr_count($log, 'auth.failed'));
        $this->assertSame(1, substr_count($log, 'auth.login'));
        $this->assertStringNotContainsString('secret-guess', $log);
    }

    public function test_t8_admin_actions_role_changes_and_deletions_are_logged(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/users')->assertForbidden();
        $this->actingAs($admin)->post("/admin/users/{$user->id}/toggle-admin")->assertRedirect();
        $this->actingAs($admin)->delete("/admin/users/{$user->id}")->assertRedirect();

        $log = $this->securityLog();
        foreach (['admin.denied', 'admin.action', 'user.role_changed', 'user.deleted'] as $event) {
            $this->assertStringContainsString($event, $log);
        }
    }

    public function test_t14_unverified_users_cannot_open_the_dashboard(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/verify-email');
    }

    public function test_t14_comments_and_favorites_need_a_verified_email(): void
    {
        $news = News::factory()->create(['published_at' => now()->subDay()]);
        $manga = Manga::factory()->create();
        $unverified = User::factory()->unverified()->create();

        $this->actingAs($unverified)->post("/news/{$news->id}/comments", ['content' => 'hi'])->assertRedirect('/verify-email');
        $this->actingAs($unverified)->post("/mangas/{$manga->slug}/favorite")->assertRedirect('/verify-email');
        $this->actingAs($unverified, 'sanctum');
        $this->postJson("/api/v1/news/{$news->id}/comments", ['content' => 'hi'])->assertForbidden();
        $this->postJson("/api/v1/mangas/{$manga->slug}/favorite")->assertForbidden();
        $this->getJson('/api/v1/user')->assertOk(); // the account itself stays usable, e.g. to correct the address
        $this->assertDatabaseCount('news_comments', 0);
        $this->assertDatabaseCount('favorites', 0);

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->postJson("/api/v1/news/{$news->id}/comments", ['content' => 'hi'])->assertCreated();
        $this->postJson("/api/v1/mangas/{$manga->slug}/favorite")->assertSuccessful();
    }

    public function test_t14_api_registration_sends_a_verification_mail(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/register', [
            'name' => 'New User', 'username' => 'newuser', 'email' => 'new@example.test',
            'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertCreated();

        Notification::assertSentTo(User::firstWhere('email', 'new@example.test'), VerifyEmail::class);
    }

    public function test_t14_changing_the_email_through_the_api_requires_new_verification(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api-token')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/user', ['email' => 'changed@example.test'])->assertOk();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_t14_accounts_created_by_an_admin_are_already_verified(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $data = ['name' => 'Staff', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'];

        $this->actingAs($admin)->post('/admin/users', $data + ['username' => 'web', 'email' => 'web@example.test'])->assertRedirect();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/users', $data + ['username' => 'api', 'email' => 'api@example.test'])->assertCreated();

        $this->assertNotNull(User::firstWhere('email', 'web@example.test')->email_verified_at);
        $this->assertNotNull(User::firstWhere('email', 'api@example.test')->email_verified_at);
    }
}
