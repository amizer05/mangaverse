<?php

namespace Tests\Feature\Security;

use App\Models\Manga;
use App\Models\User;
use App\Services\MangaApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * T10 - Elevation of privilege: any logged-in user could call the
 * "admin only" manga sync endpoint of the API.
 */
class MangaSyncAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC_URL = '/api/v1/admin/manga-api/sync';

    private const OLD_URL = '/api/v1/manga-api/sync';

    protected function setUp(): void
    {
        parent::setUp();
        // Never call the real Jikan API from these tests.
        $this->mock(MangaApiService::class, fn (MockInterface $m) => $m->shouldNotReceive('getMangaById', 'syncMangaFromApi', 'findAndSyncManga'));
    }

    public function test_guest_gets_401(): void
    {
        $this->postJson(self::SYNC_URL, ['mal_id' => 13])->assertStatus(401);
    }

    public function test_regular_user_gets_403(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => false]));

        $this->postJson(self::SYNC_URL, ['mal_id' => 13])->assertStatus(403);
    }

    public function test_old_unprotected_url_no_longer_exists(): void
    {
        $this->expectException(NotFoundHttpException::class);

        // Checks the route table itself, so a 404 from the controller
        // ("Manga not found") cannot make this test pass by accident.
        app('router')->getRoutes()->match(Request::create(self::OLD_URL, 'POST'));
    }

    public function test_admin_can_sync(): void
    {
        $manga = Manga::factory()->create();
        $this->mock(MangaApiService::class, function (MockInterface $m) use ($manga) {
            $m->shouldReceive('getMangaById')->once()->with(13)->andReturn(['mal_id' => 13, 'title' => $manga->title]);
            $m->shouldReceive('syncMangaFromApi')->once()->andReturn($manga);
        });

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->postJson(self::SYNC_URL, ['mal_id' => 13])
            ->assertStatus(201)
            ->assertJsonPath('message', 'Manga synced successfully');
    }
}
