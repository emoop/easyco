<?php

namespace Tests\Feature\Media;

use EasyCo\Media\Contracts\MediaStorageAdapter;
use EasyCo\Media\Exceptions\ImageNotCleanableException;
use EasyCo\Media\Image\MetadataStripper;
use EasyCo\Media\Image\StripResult;
use EasyCo\Media\Storage\UploadedFileType;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SEC-MEDIA.1: what is stored for the pictures that are not handled byte by byte (AVIF, HEIC, HEIF). They are converted to a JPEG when this server can decode them and refused when it cannot; a file of
 * their own format is never written, so there is never a stored file the web server would not serve.
 */
class PictureFormatsStoredTest extends TestCase
{
    use BuildsImageFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /** @return array<string, array{string, string}> brand => expected type */
    public static function brands(): array
    {
        return [
            'heic' => ['heic', 'image/heic'],
            'heix' => ['heix', 'image/heic'],
            'heim' => ['heim', 'image/heif'],
            'heis' => ['heis', 'image/heif'],
            'mif1' => ['mif1', 'image/heif'],
            'avif' => ['avif', 'image/avif'],
            'avis' => ['avis', 'image/avif'],
        ];
    }

    private function container(string $brand): string
    {
        return "\x00\x00\x00\x18ftyp{$brand}\x00\x00\x00\x00mif1{$brand}".str_repeat("\x07", 400);
    }

    #[DataProvider('brands')]
    public function test_the_brand_is_found_in_the_content_and_is_a_picture_to_convert(string $brand, string $mime): void
    {
        $content = $this->container($brand);

        $this->assertSame($mime, UploadedFileType::detect($content));
        $this->assertSame('heif', (new MetadataStripper)->detect($content), 'the cleaner takes it for a picture that is converted, not for a video');
    }

    public function test_a_converted_picture_is_a_jpg_and_a_picture_left_in_its_own_format_has_no_extension(): void
    {
        $this->assertSame('jpg', (new StripResult('x', 'converted'))->extension());
        $this->assertNull((new StripResult('x', 'unknown'))->extension());
        $this->assertNull((new StripResult('x', 'video'))->extension());
    }

    #[DataProvider('brands')]
    public function test_such_a_picture_is_converted_to_a_jpeg_or_refused_and_never_stored_in_its_own_format(string $brand, string $mime): void
    {
        $adapter = app(MediaStorageAdapter::class);
        $this->assertSame($mime, UploadedFileType::detect($this->container($brand)), 'a type on the list, so the cleaning decides');

        try {
            $stored = $adapter->store($this->container($brand), "photo.{$brand}");
        } catch (ImageNotCleanableException) {
            $this->assertSame([], Storage::disk('public')->allFiles(), 'refused: nothing is written');

            return;
        }

        $this->assertStringEndsWith('.jpg', $stored->path);
        $this->assertStringStartsWith("\xFF\xD8\xFF", Storage::disk('public')->get($stored->path));
    }

    public function test_a_real_avif_is_stored_as_a_jpeg_when_this_server_can_decode_it(): void
    {
        if (! function_exists('imageavif') || ! (gd_info()['AVIF Support'] ?? false)) {
            $this->markTestSkipped('this server cannot write an AVIF picture');
        }

        $avif = $this->capture(fn () => imageavif($this->gd()));
        $this->assertSame('image/avif', UploadedFileType::detect($avif));

        $stored = app(MediaStorageAdapter::class)->store($avif, 'picture.avif');

        $this->assertStringEndsWith('.jpg', $stored->path);
        $this->assertStringStartsWith("\xFF\xD8\xFF", Storage::disk('public')->get($stored->path));
        $this->assertSame('image/jpeg', $stored->details->mime);
    }

    public function test_no_stored_extension_of_the_door_is_a_picture_format_that_is_not_served(): void
    {
        foreach (UploadedFileType::imageMimes() as $mime) {
            foreach (['jpg', 'png', 'webp', 'gif'] as $stored) {
                $this->assertContains(UploadedFileType::extensionFor($mime, $stored), UploadedFileType::servedExtensions(), "$mime stored as $stored");
            }
        }
    }
}
