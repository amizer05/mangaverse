<?php

namespace Tests\Feature\Security;

use App\Exceptions\UnsafeImageException;
use App\Models\News;
use App\Models\User;
use App\Services\SafeImageDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Support\FakeTransportDownloader;
use Tests\Feature\Security\Support\TestImages;
use Tests\TestCase;

/**
 * T2 - Elevation of privilege: a .php file could be stored through image_url.
 */
class NewsImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransportDownloader $downloader;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->downloader = new FakeTransportDownloader();
        $this->app->instance(SafeImageDownloader::class, $this->downloader);
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_php_content_is_rejected_and_nothing_is_stored(): void
    {
        $this->downloader->body = TestImages::php();

        $this->actingAs($this->admin)
            ->post('/admin/news', [
                'title' => 'T2 test',
                'content' => 'test',
                'image_url' => 'https://cdn.myanimelist.net/poc.php',
            ])
            ->assertSessionHasErrors('image_url');

        $this->assertDatabaseMissing('news', ['title' => 'T2 test']);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_real_png_behind_a_php_url_is_stored_as_png(): void
    {
        $this->downloader->body = TestImages::make('png');

        $this->actingAs($this->admin)
            ->post('/admin/news', [
                'title' => 'T2 png',
                'content' => 'test',
                'image_url' => 'https://cdn.myanimelist.net/cover.php',
            ])
            ->assertSessionHasNoErrors();

        $image = News::where('title', 'T2 png')->value('image');
        $this->assertStringStartsWith('news-images/', $image);
        $this->assertStringEndsWith('.png', $image);
        Storage::disk('public')->assertExists($image);
    }

    public function test_update_rejects_php_content_and_keeps_old_image(): void
    {
        $news = News::create(['title' => 'Old', 'content' => 'x', 'image' => 'news-images/old.jpg']);
        $this->downloader->body = TestImages::php();

        $this->actingAs($this->admin)
            ->put("/admin/news/{$news->id}", [
                'title' => 'Old',
                'content' => 'x',
                'image_url' => 'https://cdn.myanimelist.net/poc.php',
            ])
            ->assertSessionHasErrors('image_url');

        $this->assertSame('news-images/old.jpg', $news->fresh()->image);
    }

    #[DataProvider('allowedTypes')]
    public function test_allowed_types_get_extension_from_content(string $type, string $mime): void
    {
        $result = $this->downloader->checkImage(TestImages::make($type));

        $this->assertSame($type, $result['extension']);
        $this->assertSame($mime, $result['mime']);
    }

    public static function allowedTypes(): array
    {
        return [
            'jpeg' => ['jpg', 'image/jpeg'],
            'png' => ['png', 'image/png'],
            'webp' => ['webp', 'image/webp'],
        ];
    }

    #[DataProvider('refusedContent')]
    public function test_other_content_is_refused(string $content): void
    {
        $this->expectException(UnsafeImageException::class);
        $this->downloader->checkImage($content);
    }

    public static function refusedContent(): array
    {
        return [
            'php code' => [TestImages::php()],
            'plain text' => ['hello'],
            'empty' => [''],
            'gif (not allowed)' => [TestImages::make('gif')],
            'html' => ['<html><script>alert(1)</script></html>'],
        ];
    }
}
