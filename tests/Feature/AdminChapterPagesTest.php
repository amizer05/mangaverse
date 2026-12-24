<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Manga;
use App\Models\User;
use App\Services\SafeImageDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\FakeTransportDownloader;
use Tests\Feature\Security\Support\TestImages;
use Tests\TestCase;

/**
 * Admin chapter management (list, show, edit, update, delete) with the
 * shallow resource routes, and the T2/T3/T11 protections on these pages.
 */
class AdminChapterPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Manga $manga;

    private Chapter $draft;

    private Chapter $scheduled;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->manga = Manga::factory()->create();
        $base = ['manga_id' => $this->manga->id, 'language' => 'EN', 'page_count' => 0];
        $this->draft = Chapter::create($base + ['chapter_number' => 1, 'title' => 'Draft chapter', 'is_published' => false]);
        $this->scheduled = Chapter::create($base + ['chapter_number' => 2, 'title' => 'Scheduled chapter', 'is_published' => true, 'published_at' => now()->addWeek()]);
    }

    public function test_admin_can_list_chapters_including_unpublished(): void
    {
        $this->actingAs($this->admin)
            ->get("/admin/mangas/{$this->manga->slug}/chapters")
            ->assertOk()
            ->assertSee('Draft chapter')
            ->assertSee('Scheduled chapter')
            ->assertSee(route('admin.chapters.show', $this->draft), false)
            ->assertSee(route('admin.chapters.edit', $this->draft), false);
    }

    public function test_admin_can_show_unpublished_chapter(): void
    {
        $this->actingAs($this->admin)
            ->get("/admin/chapters/{$this->draft->id}")
            ->assertOk()
            ->assertSee('Draft chapter')
            ->assertSee(route('admin.mangas.chapters.index', $this->manga), false);
    }

    public function test_admin_can_edit_scheduled_chapter(): void
    {
        $this->actingAs($this->admin)
            ->get("/admin/chapters/{$this->scheduled->id}/edit")
            ->assertOk()
            ->assertSee('Scheduled chapter')
            ->assertSee(route('admin.chapters.update', $this->scheduled), false);
    }

    public function test_admin_can_update_chapter(): void
    {
        $this->actingAs($this->admin)
            ->put("/admin/chapters/{$this->draft->id}", [
                'chapter_number' => 1,
                'title' => 'Renamed chapter',
                'language' => 'EN',
            ])
            ->assertRedirect(route('admin.mangas.chapters.index', $this->manga));

        $this->assertSame('Renamed chapter', $this->draft->fresh()->title);
    }

    public function test_admin_can_delete_chapter(): void
    {
        $this->actingAs($this->admin)
            ->delete("/admin/chapters/{$this->draft->id}")
            ->assertRedirect(route('admin.mangas.chapters.index', $this->manga));

        $this->assertModelMissing($this->draft);
    }

    public function test_regular_user_cannot_open_admin_chapter_pages(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)->get("/admin/mangas/{$this->manga->slug}/chapters")->assertForbidden();
        $this->actingAs($user)->get("/admin/chapters/{$this->draft->id}")->assertForbidden();
        $this->actingAs($user)->get("/admin/chapters/{$this->draft->id}/edit")->assertForbidden();
    }

    // ---- T11 on the public side for the same chapters ---------------------

    public function test_unpublished_chapters_stay_hidden_from_the_public(): void
    {
        $this->get("/mangas/{$this->manga->slug}/chapters/{$this->draft->id}")->assertNotFound();
        $this->getJson("/api/v1/mangas/{$this->manga->slug}/chapters/{$this->scheduled->id}")->assertNotFound();
    }

    // ---- T2 / T3 on the chapter pages -------------------------------------

    public function test_page_urls_refuse_php_content_and_internal_hosts_and_list_shows_the_reason(): void
    {
        $fake = new FakeTransportDownloader();
        $fake->body = TestImages::php();
        $this->app->instance(SafeImageDownloader::class, $fake);

        $this->actingAs($this->admin)
            ->followingRedirects()
            ->post("/admin/mangas/{$this->manga->slug}/chapters", [
                'chapter_number' => 3,
                'language' => 'EN',
                'page_urls' => [
                    'https://cdn.myanimelist.net/page.php',   // T2: PHP content
                    'https://169.254.169.254/latest/',         // T3: internal address / not allowed
                ],
            ])
            ->assertOk()
            ->assertSee('Some page URLs were refused (pages 1, 2)');

        $chapter = Chapter::where('chapter_number', 3)->firstOrFail();
        $this->assertSame(0, $chapter->pages()->count());
        $this->assertCount(1, $fake->fetched, 'Only the allowed host may be contacted.');
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_page_url_with_real_image_is_stored_with_extension_from_content(): void
    {
        $fake = new FakeTransportDownloader();
        $fake->body = TestImages::make('webp');
        $this->app->instance(SafeImageDownloader::class, $fake);

        $this->actingAs($this->admin)
            ->post("/admin/mangas/{$this->manga->slug}/chapters", [
                'chapter_number' => 4,
                'language' => 'EN',
                'page_urls' => ['https://cdn.myanimelist.net/page.php'],
            ])
            ->assertSessionHasNoErrors();

        $page = Chapter::where('chapter_number', 4)->firstOrFail()->pages()->firstOrFail();
        $this->assertStringEndsWith('page_1.webp', $page->image_path);
    }

    public function test_edit_upload_refuses_php_file(): void
    {
        $this->actingAs($this->admin)
            ->put("/admin/chapters/{$this->draft->id}", [
                'chapter_number' => 1,
                'language' => 'EN',
                'new_pages' => [UploadedFile::fake()->createWithContent('shell.php', TestImages::php())],
            ])
            ->assertSessionHasErrors('new_pages.0');

        $this->assertSame(0, $this->draft->pages()->count());
    }
}
