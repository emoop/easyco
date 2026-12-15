<?php

namespace Tests\Unit\Media;

use EasyCo\Media\Exceptions\UnsupportedFileTypeException;
use EasyCo\Media\Storage\UploadedFileType;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SEC-MEDIA: the owner of «the type and the stored name of an uploaded file». The type comes from the content; the list is closed; the extension is the canonical one of the type.
 */
class UploadedFileTypeTest extends TestCase
{
    private const MP4 = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41\x00\x00\x00\x08free";

    private const MOV = "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  \x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    private const WEBM = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x02\x42\x85\x81\x02";

    /** The types the media library takes, exactly (nothing is added by SEC-MEDIA). */
    public function test_the_list_is_the_one_the_media_library_takes(): void
    {
        $this->assertSame(
            ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/heic', 'image/heif', 'video/mp4', 'video/webm', 'video/quicktime'],
            UploadedFileType::mimes(),
        );
        $this->assertSame(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/heic', 'image/heif'], UploadedFileType::imageMimes());
        $this->assertSame(['video/mp4', 'video/webm', 'video/quicktime'], UploadedFileType::videoMimes());
    }

    public function test_no_vector_type_is_on_the_list(): void
    {
        foreach (['image/svg+xml', 'text/html', 'application/xhtml+xml', 'application/pdf', 'text/plain', 'image/bmp', 'video/x-matroska'] as $mime) {
            $this->assertFalse(UploadedFileType::isImage($mime), $mime);
            $this->assertFalse(UploadedFileType::isVideo($mime), $mime);
        }
    }

    /** @return array<string, array{string, string|null}> */
    public static function contents(): array
    {
        return [
            'mp4' => [self::MP4, 'video/mp4'],
            'mov' => [self::MOV, 'video/quicktime'],
            'webm' => [self::WEBM, 'video/webm'],
            'png' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1F\x15\xC4\x89", 'image/png'],
            'gif' => ['GIF89a'."\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF!\xF9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", 'image/gif'],
            'page' => ['<!DOCTYPE html><html><body>x</body></html>', null],
            'vector picture' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>', null],
            'plain text' => ['plain bytes', null],
            'empty' => ['', null],
            'a video container that is not on the list' => ["\x1A\x45\xDF\xA3\x93\x42\x82\x88matroska\x42\x87\x81\x01", null],
        ];
    }

    #[DataProvider('contents')]
    public function test_the_type_comes_from_the_content_and_only_a_listed_type_is_returned(string $content, ?string $expected): void
    {
        $this->assertSame($expected, UploadedFileType::detect($content));
    }

    public function test_assert_allowed_refuses_what_is_not_on_the_list(): void
    {
        $this->assertSame('video/mp4', UploadedFileType::assertAllowed(self::MP4));

        $this->expectException(UnsupportedFileTypeException::class);
        UploadedFileType::assertAllowed('<html></html>');
    }

    public function test_the_extension_of_a_video_is_the_canonical_one_of_its_type(): void
    {
        foreach (['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'] as $mime => $extension) {
            $this->assertSame($extension, UploadedFileType::extensionFor($mime), $mime);
            $this->assertSame($extension, UploadedFileType::extensionFor($mime, 'jpg'), 'a video never takes a picture extension');
        }
    }

    public function test_a_picture_takes_the_extension_of_the_format_that_is_stored_and_has_none_of_its_own(): void
    {
        $this->assertSame('jpg', UploadedFileType::extensionFor('image/heic', 'jpg'));
        $this->assertSame('jpg', UploadedFileType::extensionFor('image/avif', 'jpg'));
        $this->assertSame('png', UploadedFileType::extensionFor('image/png', 'png'));
        $this->assertSame('webp', UploadedFileType::extensionFor('image/webp', 'webp'));
        $this->assertSame('gif', UploadedFileType::extensionFor('image/gif', 'gif'));
    }

    public function test_a_picture_with_no_stored_format_or_an_unknown_one_is_refused_never_given_its_own_extension(): void
    {
        foreach (['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/heic', 'image/heif'] as $mime) {
            foreach ([null, 'html', 'heic', 'heif', 'avif', ''] as $stored) {
                try {
                    UploadedFileType::extensionFor($mime, $stored);
                    $this->fail("$mime with stored format ".var_export($stored, true).' was given an extension');
                } catch (UnsupportedFileTypeException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_an_extension_for_a_type_that_is_not_on_the_list_is_refused(): void
    {
        $this->expectException(UnsupportedFileTypeException::class);
        UploadedFileType::extensionFor('text/html');
    }

    public function test_the_stored_name_is_random_and_carries_only_the_given_extension(): void
    {
        $first = UploadedFileType::storedName('mp4');
        $second = UploadedFileType::storedName('mp4');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.mp4$/', $first);
        $this->assertNotSame($first, $second);
    }

    public function test_a_file_on_disk_is_typed_from_its_first_bytes(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'uft');
        file_put_contents($path, self::MP4.str_repeat("\x00", 4096));

        try {
            $this->assertSame('video/mp4', UploadedFileType::detectedMimeOfFile($path));
            $this->assertNull(UploadedFileType::detectedMimeOfFile($path.'-missing'));
        } finally {
            @unlink($path);
        }
    }

    public function test_an_extension_matches_the_type_in_any_case_and_jpeg_counts_for_a_jpeg(): void
    {
        $this->assertTrue(UploadedFileType::matches('image/jpeg', 'JPG'));
        $this->assertTrue(UploadedFileType::matches('image/jpeg', 'jpeg'));
        $this->assertTrue(UploadedFileType::matches('video/mp4', 'MP4'));
        $this->assertFalse(UploadedFileType::matches('video/mp4', 'html'));
        $this->assertFalse(UploadedFileType::matches('image/png', 'jpg'));
        $this->assertFalse(UploadedFileType::matches('text/html', 'html'));
    }

    public function test_a_type_has_a_name_for_a_message(): void
    {
        $this->assertSame('PNG', UploadedFileType::label('image/png'));
        $this->assertSame('WebP', UploadedFileType::label('image/webp'));
        $this->assertSame('video/mp4', UploadedFileType::label('video/mp4'), 'a type without a name is shown as it is');
    }

    public function test_every_extension_the_door_can_write_is_served(): void
    {
        $written = ['jpg', 'png', 'webp', 'gif'];

        foreach (UploadedFileType::videoMimes() as $mime) {
            $written[] = UploadedFileType::extensionFor($mime);
        }

        foreach (array_unique($written) as $extension) {
            $this->assertContains($extension, UploadedFileType::servedExtensions(), "a .$extension file is stored and must be served");
        }

        foreach (['heic', 'heif'] as $never) {
            $this->assertNotContains($never, $written, "a .$never file is never written: such a picture is converted or refused");
        }
    }
}
