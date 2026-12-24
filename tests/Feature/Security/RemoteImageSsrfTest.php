<?php

namespace Tests\Feature\Security;

use App\Exceptions\UnsafeImageException;
use App\Models\Chapter;
use App\Models\Manga;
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
 * T3 - Information disclosure (SSRF): image_url accepted file://localhost/,
 * internal addresses and other schemes, so the server could read local files
 * (such as .env) or call internal services.
 */
class RemoteImageSsrfTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransportDownloader $downloader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->downloader = new FakeTransportDownloader();
        $this->downloader->body = TestImages::make('png');
        $this->app->instance(SafeImageDownloader::class, $this->downloader);
    }

    #[DataProvider('refusedUrls')]
    public function test_unsafe_urls_are_refused_before_any_request(string $url): void
    {
        try {
            $this->downloader->download($url);
            $this->fail("URL should have been refused: {$url}");
        } catch (UnsafeImageException) {
            $this->assertSame([], $this->downloader->fetched, 'No request may leave the server.');
        }
    }

    public static function refusedUrls(): array
    {
        return [
            'file://localhost (local file read)' => ['file://localhost/etc/hosts'],
            'file:/// (local file read)' => ['file:///etc/hosts'],
            'plain http' => ['http://cdn.myanimelist.net/a.png'],
            'gopher' => ['gopher://127.0.0.1:6379/_x'],
            'ftp' => ['ftp://cdn.myanimelist.net/a.png'],
            'loopback IP' => ['https://127.0.0.1/a.png'],
            'cloud metadata IP' => ['https://169.254.169.254/latest/meta-data/'],
            'host not on allow-list' => ['https://evil.example/a.png'],
            'credentials in URL' => ['https://user:pass@cdn.myanimelist.net/a.png'],
            'non-default port' => ['https://cdn.myanimelist.net:8443/a.png'],
            'look-alike host' => ['https://cdn.myanimelist.net.evil.example/a.png'],
        ];
    }

    #[DataProvider('internalAddresses')]
    public function test_allowed_host_resolving_to_internal_address_is_refused(string $ip): void
    {
        $this->downloader->dns['cdn.myanimelist.net'] = [$ip];

        $this->expectException(UnsafeImageException::class);
        $this->expectExceptionMessage('internal address');

        try {
            $this->downloader->download('https://cdn.myanimelist.net/a.png');
        } finally {
            $this->assertSame([], $this->downloader->fetched);
        }
    }

    public static function internalAddresses(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'private 10/8' => ['10.0.0.5'],
            'private 192.168/16' => ['192.168.1.10'],
            'private 172.16/12' => ['172.16.0.1'],
            'link-local / metadata' => ['169.254.169.254'],
            'carrier-grade NAT' => ['100.64.0.1'],
            'this network' => ['0.0.0.0'],
        ];
    }

    public function test_one_internal_ip_among_public_ones_is_refused(): void
    {
        $this->downloader->dns['cdn.myanimelist.net'] = ['93.184.216.34', '127.0.0.1'];

        $this->expectException(UnsafeImageException::class);
        $this->downloader->download('https://cdn.myanimelist.net/a.png');
    }

    public function test_connection_is_pinned_to_the_checked_ip(): void
    {
        $this->downloader->download('https://cdn.myanimelist.net/a.png');

        $this->assertSame(
            [['https://cdn.myanimelist.net/a.png', 'cdn.myanimelist.net', '93.184.216.34']],
            $this->downloader->fetched
        );
    }

    public function test_redirect_is_not_followed(): void
    {
        $this->downloader->status = 302;

        $this->expectException(UnsafeImageException::class);
        $this->expectExceptionMessage('HTTP 302');
        $this->downloader->download('https://cdn.myanimelist.net/a.png');
    }

    public function test_too_large_response_is_refused(): void
    {
        $small = new FakeTransportDownloader(maxBytes: 100);
        $small->body = TestImages::make('png').str_repeat("\0", 200);

        $this->expectException(UnsafeImageException::class);
        $this->expectExceptionMessage('maximum size');
        $small->download('https://cdn.myanimelist.net/a.png');
    }

    public function test_news_store_refuses_file_localhost_url(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post('/admin/news', [
                'title' => 'T3 test',
                'content' => 'test',
                'image_url' => 'file://localhost/etc/hosts',
            ])
            ->assertSessionHasErrors('image_url');

        $this->assertDatabaseMissing('news', ['title' => 'T3 test']);
        $this->assertSame([], $this->downloader->fetched);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_news_update_refuses_internal_address(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $news = News::create(['title' => 'Old', 'content' => 'x', 'image' => 'news-images/old.jpg']);

        $this->actingAs($admin)
            ->put("/admin/news/{$news->id}", [
                'title' => 'Old',
                'content' => 'x',
                'image_url' => 'https://169.254.169.254/latest/meta-data/',
            ])
            ->assertSessionHasErrors('image_url');

        $this->assertSame('news-images/old.jpg', $news->fresh()->image);
        $this->assertSame([], $this->downloader->fetched);
    }

    public function test_chapter_page_urls_are_checked_and_valid_pages_stored(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $manga = Manga::factory()->create();

        $this->actingAs($admin)
            ->post("/admin/mangas/{$manga->slug}/chapters", [
                'chapter_number' => 1,
                'language' => 'EN',
                'page_urls' => [
                    'https://cdn.myanimelist.net/page1.php',
                    'https://evil.example/page2.png',
                ],
            ])
            ->assertSessionHas('error');

        $chapter = Chapter::where('manga_id', $manga->id)->firstOrFail();
        $this->assertSame(1, $chapter->pages()->count());
        $this->assertSame(1, $chapter->page_count);
        $this->assertStringEndsWith('page_1.png', $chapter->pages()->first()->image_path);
        $this->assertCount(1, $this->downloader->fetched, 'The refused host must never be contacted.');
    }

    public function test_real_downloader_refuses_without_network(): void
    {
        // The configured instance from the container (not the fake).
        $real = new SafeImageDownloader(['cdn.myanimelist.net']);

        foreach (['file://localhost/etc/hosts', 'http://127.0.0.1/', 'https://127.0.0.1/', 'gopher://127.0.0.1/'] as $url) {
            try {
                $real->download($url);
                $this->fail("Refused URL was accepted: {$url}");
            } catch (UnsafeImageException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
