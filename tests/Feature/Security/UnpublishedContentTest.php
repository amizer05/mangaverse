<?php

namespace Tests\Feature\Security;

use App\Models\Chapter;
use App\Models\Manga;
use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * T11 - Information disclosure: unpublished (draft or scheduled) news and
 * chapters could be opened by their ID in the API, and news also on the
 * website. Admins must still be able to manage drafts.
 */
class UnpublishedContentTest extends TestCase
{
    use RefreshDatabase;

    private News $published;

    private News $draft;

    private News $scheduled;

    private Manga $manga;

    private Chapter $chapterPublished;

    private Chapter $chapterDraft;

    private Chapter $chapterScheduled;

    protected function setUp(): void
    {
        parent::setUp();

        $this->published = News::create(['title' => 'Published news', 'content' => 'visible', 'published_at' => now()->subDay()]);
        $this->draft = News::create(['title' => 'Draft news SECRET', 'content' => 'not visible', 'published_at' => null]);
        $this->scheduled = News::create(['title' => 'Scheduled news SECRET', 'content' => 'not yet', 'published_at' => now()->addDays(5)]);

        $this->manga = Manga::factory()->create(['cover_image' => 'manga-covers/x.jpg']);
        $base = ['manga_id' => $this->manga->id, 'language' => 'EN', 'page_count' => 0];
        $this->chapterPublished = Chapter::create($base + ['chapter_number' => 1, 'title' => 'Published chapter', 'is_published' => true, 'published_at' => now()->subDay()]);
        $this->chapterDraft = Chapter::create($base + ['chapter_number' => 2, 'title' => 'Draft chapter SECRET', 'is_published' => false, 'published_at' => null]);
        $this->chapterScheduled = Chapter::create($base + ['chapter_number' => 3, 'title' => 'Scheduled chapter SECRET', 'is_published' => true, 'published_at' => now()->addDays(5)]);
    }

    // ---- News: API -------------------------------------------------------

    public function test_api_shows_published_news(): void
    {
        $this->getJson("/api/v1/news/{$this->published->id}")->assertOk();
    }

    public function test_api_returns_404_for_draft_and_scheduled_news(): void
    {
        $this->getJson("/api/v1/news/{$this->draft->id}")->assertNotFound()->assertDontSee('SECRET');
        $this->getJson("/api/v1/news/{$this->scheduled->id}")->assertNotFound()->assertDontSee('SECRET');
    }

    public function test_api_news_list_hides_unpublished(): void
    {
        $this->getJson('/api/v1/news')->assertOk()->assertSee('Published news')->assertDontSee('SECRET');
    }

    public function test_api_cannot_comment_on_unpublished_news(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/v1/news/{$this->draft->id}/comments", ['content' => 'hi'])->assertNotFound();
        $this->assertDatabaseCount('news_comments', 0);
    }

    // ---- News: website ---------------------------------------------------

    public function test_website_shows_published_news(): void
    {
        $this->get("/news/{$this->published->id}")->assertOk()->assertSee('Published news');
    }

    public function test_website_returns_404_for_draft_and_scheduled_news(): void
    {
        $this->get("/news/{$this->draft->id}")->assertNotFound();
        $this->get("/news/{$this->scheduled->id}")->assertNotFound();
    }

    public function test_website_cannot_comment_on_unpublished_news(): void
    {
        $this->actingAs(User::factory()->create())
            ->post("/news/{$this->scheduled->id}/comments", ['content' => 'hi'])
            ->assertNotFound();
        $this->assertDatabaseCount('news_comments', 0);
    }

    // ---- Chapters: API ---------------------------------------------------

    public function test_api_shows_published_chapter(): void
    {
        $this->getJson("/api/v1/mangas/{$this->manga->slug}/chapters/{$this->chapterPublished->id}")->assertOk();
    }

    public function test_api_returns_404_for_draft_and_scheduled_chapters(): void
    {
        $this->getJson("/api/v1/mangas/{$this->manga->slug}/chapters/{$this->chapterDraft->id}")
            ->assertNotFound()->assertDontSee('SECRET');
        $this->getJson("/api/v1/mangas/{$this->manga->slug}/chapters/{$this->chapterScheduled->id}")
            ->assertNotFound()->assertDontSee('SECRET');

        // a refused request must not count as a view
        $this->assertSame(0, $this->chapterDraft->fresh()->views);
    }

    public function test_api_chapter_list_hides_scheduled(): void
    {
        $this->getJson("/api/v1/mangas/{$this->manga->slug}/chapters")
            ->assertOk()->assertSee('Published chapter')->assertDontSee('SECRET');
    }

    // ---- Chapters: website -----------------------------------------------

    public function test_website_returns_404_for_scheduled_chapter(): void
    {
        $this->get("/mangas/{$this->manga->slug}/chapters/{$this->chapterScheduled->id}")->assertNotFound();
        $this->get("/mangas/{$this->manga->slug}/chapters/{$this->chapterDraft->id}")->assertNotFound();
    }

    public function test_home_page_does_not_list_scheduled_chapter_titles(): void
    {
        $this->get('/')->assertOk()->assertSee('Published chapter')->assertDontSee('Scheduled chapter SECRET');
    }

    // ---- Admins can still manage drafts ----------------------------------

    public function test_admin_can_open_and_edit_unpublished_news(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->get("/admin/news/{$this->draft->id}")->assertOk();
        $this->actingAs($admin)->get("/admin/news/{$this->scheduled->id}/edit")->assertOk();
    }

    public function test_admin_api_can_read_unpublished_news(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->getJson("/api/v1/admin/news/{$this->draft->id}")->assertOk()->assertSee('Draft news SECRET');
    }

    public function test_admin_chapter_queries_are_not_filtered(): void
    {
        // The admin chapter pages (/admin/mangas/{manga}/chapters, /admin/chapters/{id})
        // already returned HTTP 500 before our changes (route names do not match
        // the ->shallow() resource), so they cannot be tested through the UI.
        // T11 only filters public queries: the admin side still sees all chapters.
        $this->assertSame(3, $this->manga->chapters()->count());
        $this->assertSame(1, $this->manga->chapters()->published()->count());
    }
}
