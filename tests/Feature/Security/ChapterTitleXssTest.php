<?php

namespace Tests\Feature\Security;

use App\Models\Chapter;
use App\Models\Manga;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T12 - Tampering (stored XSS): chapter titles were printed with {!! !!}
 * on the home page, so HTML/JavaScript in a title ran in every visitor's
 * browser.
 */
class ChapterTitleXssTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<img src=x id="t12-xss" onerror="alert(1)">';

    public function test_chapter_title_is_escaped_on_home_page(): void
    {
        $manga = Manga::factory()->create(['cover_image' => 'manga-covers/x.jpg']);
        Chapter::create([
            'manga_id' => $manga->id,
            'chapter_number' => 1,
            'language' => 'EN',
            'title' => self::PAYLOAD,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        $response = $this->get('/')->assertOk();

        // The raw tag must not be in the page ...
        $response->assertDontSee(self::PAYLOAD, false);
        // ... only its escaped, harmless text version.
        $response->assertSee(e(self::PAYLOAD), false);
    }

    public function test_no_unescaped_output_of_model_data_in_views(): void
    {
        // Every remaining {!! !!} in our own views must be either escaped
        // first with e() or a fixed translation string.
        $allowed = [
            '/^nl2br\(e\(\$[a-z_]+->[a-z_]+\)\)$/',   // escaped, then only <br> added
            "/^__\\('[A-Za-z. ]+'\\)$/",                 // translation string from lang files
        ];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        $problems = [];
        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/\{!!\s*(.*?)\s*!!\}/s', file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $expr) {
                $ok = array_filter($allowed, fn ($re) => preg_match($re, $expr));
                if (! $ok) {
                    $problems[] = str_replace(resource_path('views').'/', '', $file->getPathname()).': {!! '.$expr.' !!}';
                }
            }
        }

        $this->assertSame([], $problems, "Unescaped output found:\n".implode("\n", $problems));
    }

    public function test_admin_manga_search_escapes_external_api_data(): void
    {
        // resources/views/mangas/index.blade.php builds HTML from the external
        // manga API with innerHTML: every manga.* value must be escaped.
        $view = file_get_contents(resource_path('views/mangas/index.blade.php'));
        $this->assertStringContainsString('function escapeHtml(value)', $view);

        $start = strpos($view, 'resultsDiv.innerHTML = data.data.map');
        $end = strpos($view, ".join('')", $start);
        $this->assertNotFalse($start);
        $template = substr($view, $start, $end - $start);

        // Remove every escapeHtml(...) and Number(...) call (one level of nested parentheses).
        $stripped = preg_replace('/(escapeHtml|Number)\((?:[^()]|\([^()]*\))*\)/', 'SAFE', $template);

        // What is left of manga.* may only be used as a condition: "manga.x ?"
        // ("?." is optional chaining, i.e. a value, not a condition).
        preg_match_all('/manga\.\w+(?!\w)(?!\s*\?(?!\.))/', $stripped, $unsafe);

        $this->assertSame([], $unsafe[0], 'Unescaped API data in innerHTML template');
    }
}
