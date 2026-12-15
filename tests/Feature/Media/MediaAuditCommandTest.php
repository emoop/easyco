<?php

namespace Tests\Feature\Media;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SEC-MEDIA: `easyco:media-audit` lists the files whose extension is not served or does not match the type found in the content. It only reports: nothing is deleted or changed.
 */
class MediaAuditCommandTest extends TestCase
{
    use BuildsImageFixtures;

    private const MP4 = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41\x00\x00\x00\x08free";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_clean_files_are_not_listed_and_the_exit_code_is_zero(): void
    {
        $disk = Storage::disk('public');
        $disk->put('uploads/2026/12/a.png', $this->png());
        $disk->put('uploads/2026/12/b.jpg', $this->jpeg());
        $disk->put('uploads/2026/12/c.JPG', $this->jpeg());
        $disk->put('uploads/2026/12/d.jpeg', $this->jpeg());
        $disk->put('uploads/2026/12/e.mp4', self::MP4.str_repeat("\x05", 100));
        $disk->put('appearance/tokens-abc.css', ':root{--a:1}');
        $disk->put('.gitignore', "*\n");

        $this->artisan('easyco:media-audit')
            ->expectsOutputToContain('Прегледани файлове: 6. За проверка: 0.')
            ->assertExitCode(0);
    }

    public function test_a_file_whose_extension_is_not_served_is_listed(): void
    {
        $disk = Storage::disk('public');
        $disk->put('uploads/2026/12/a.html', self::MP4.str_repeat("\x05", 100));
        $disk->put('uploads/2026/12/b.php', self::MP4.str_repeat("\x05", 100));
        $disk->put('uploads/2026/12/c', self::MP4.str_repeat("\x05", 100));
        $disk->put('uploads/2026/12/d.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->artisan('easyco:media-audit')
            ->expectsOutputToContain('uploads/2026/12/a.html | .html | video/mp4 | extension_not_on_the_list')
            ->expectsOutputToContain('uploads/2026/12/b.php | .php | video/mp4 | extension_not_on_the_list')
            ->expectsOutputToContain('uploads/2026/12/c | . | video/mp4 | extension_not_on_the_list')
            ->expectsOutputToContain('uploads/2026/12/d.svg | .svg | image/svg+xml | extension_not_on_the_list')
            ->expectsOutputToContain('За проверка: 4.')
            ->assertExitCode(1);
    }

    public function test_a_file_whose_content_is_not_of_the_type_its_extension_names_is_listed(): void
    {
        $disk = Storage::disk('public');
        $disk->put('uploads/2026/12/a.png', $this->jpeg());
        $disk->put('uploads/2026/12/b.css', self::MP4.str_repeat("\x05", 100));
        $disk->put('uploads/2026/12/c.jpg', '<!DOCTYPE html><html><body>x</body></html>');
        $disk->put('uploads/2026/12/d.mp4', $this->png());

        $this->artisan('easyco:media-audit')
            ->expectsOutputToContain('uploads/2026/12/a.png | .png | image/jpeg | extension_differs_from_type')
            ->expectsOutputToContain('uploads/2026/12/b.css | .css | video/mp4 | extension_differs_from_type')
            ->expectsOutputToContain('uploads/2026/12/c.jpg | .jpg | text/html | type_not_on_the_list')
            ->expectsOutputToContain('uploads/2026/12/d.mp4 | .mp4 | image/png | extension_differs_from_type')
            ->assertExitCode(1);
    }

    public function test_it_only_reports_nothing_is_deleted_or_changed(): void
    {
        $disk = Storage::disk('public');
        $disk->put('uploads/2026/12/a.html', 'page');
        $disk->put('uploads/2026/12/b.png', $this->jpeg());
        $before = ['uploads/2026/12/a.html' => 'page', 'uploads/2026/12/b.png' => $this->jpeg()];

        $this->artisan('easyco:media-audit')->assertExitCode(1);

        $this->assertEqualsCanonicalizing(array_keys($before), $disk->allFiles());

        foreach ($before as $path => $content) {
            $this->assertSame($content, $disk->get($path));
        }
    }

    public function test_another_disk_can_be_named(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('uploads/x.html', '<!DOCTYPE html><html><body>x</body></html>');
        Storage::disk('public')->put('uploads/ok.png', $this->png());

        $this->artisan('easyco:media-audit', ['--disk' => 's3'])
            ->expectsOutputToContain('uploads/x.html | .html | text/html | extension_not_on_the_list')
            ->assertExitCode(1);
    }
}
