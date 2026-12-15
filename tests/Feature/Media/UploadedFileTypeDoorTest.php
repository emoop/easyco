<?php

namespace Tests\Feature\Media;

use App\Media\MediaUploader;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use EasyCo\Media\Storage\MediaUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SEC-MEDIA: the type and the stored name of an uploaded file (validation-architecture.md §3.3). The stored extension comes from the type found in the CONTENT, whatever the client name says; a
 * type that is not on the list is refused with a field error and nothing is written. Real files on disk are used where the test goes through the HTTP layer: the fake file of the framework
 * reports its type from its name and would hide the difference.
 */
class UploadedFileTypeDoorTest extends TestCase
{
    use BuildsImageFixtures;
    use RefreshDatabase;

    private const MP4 = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41\x00\x00\x00\x08free";

    /** A video in a container that is not on the list (Matroska). */
    private const OTHER_VIDEO = "\x1A\x45\xDF\xA3\x93\x42\x82\x88matroska\x42\x87\x81\x01";

    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('bg');
        Storage::fake('public');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function real(string $clientName, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->temp[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    /** @return list<string> every file on the fake public disk */
    private function stored(): array
    {
        return Storage::disk('public')->allFiles();
    }

    /** @return array<string, array{string}> */
    public static function clientNames(): array
    {
        return [
            'html' => ['clip.html'],
            'htm' => ['clip.htm'],
            'php' => ['clip.php'],
            'phtml' => ['clip.phtml'],
            'image extension on a video' => ['clip.png'],
            'upper case' => ['CLIP.HTML'],
            'double extension' => ['clip.mp4.html'],
            'no extension' => ['clip'],
            'a name that is only an extension' => ['.htaccess'],
        ];
    }

    // ---- the stored extension is the one of the detected type ----------------------------------------------------------------------

    #[DataProvider('clientNames')]
    public function test_the_media_library_stores_the_extension_of_the_detected_type(string $clientName): void
    {
        $result = app(MediaUploader::class)->upload([['name' => $clientName, 'content' => self::MP4.str_repeat("\x05", 200)]]);

        $this->assertSame([], $result['refused']);
        $this->assertCount(1, $this->stored());
        $this->assertMatchesRegularExpression('#^uploads/\d{4}/\d{2}/[0-9a-f-]{36}\.mp4$#', $this->stored()[0]);
        $this->assertSame($this->stored()[0], MediaAssetModel::query()->value('path'));
    }

    #[DataProvider('clientNames')]
    public function test_the_api_stores_the_extension_of_the_detected_type(string $clientName): void
    {
        $this->actingAsAdministrator();

        $response = $this->postJson('/api/media', ['file' => $this->real($clientName, self::MP4.str_repeat("\x05", 200))]);

        $response->assertStatus(201);
        $this->assertCount(1, $this->stored());
        $this->assertMatchesRegularExpression('#^uploads/\d{4}/\d{2}/[0-9a-f-]{36}\.mp4$#', $this->stored()[0]);
        $this->assertStringEndsWith('.mp4', (string) $response->json('url'));
    }

    public function test_the_form_door_stores_the_extension_of_the_detected_type(): void
    {
        $path = MediaUpload::path(self::MP4.str_repeat("\x05", 200), 'clip.html', 'data.video');

        $this->assertMatchesRegularExpression('#^uploads/\d{4}/\d{2}/[0-9a-f-]{36}\.mp4$#', $path);
        $this->assertSame([$path], $this->stored());
    }

    public function test_a_picture_keeps_the_extension_of_what_is_stored_whatever_the_client_name_says(): void
    {
        $result = app(MediaUploader::class)->upload([['name' => 'photo.html', 'content' => $this->png()]]);

        $this->assertSame([], $result['refused']);
        $this->assertCount(1, $this->stored());
        $this->assertStringEndsWith('.png', $this->stored()[0]);
    }

    // ---- a type that is not on the list is refused, with a field error, and nothing is written -------------------------------------

    public function test_the_api_refuses_a_video_type_that_is_not_on_the_list_and_writes_nothing(): void
    {
        $this->actingAsAdministrator();

        $response = $this->postJson('/api/media', ['file' => $this->real('clip.mkv', self::OTHER_VIDEO.str_repeat("\x05", 200))]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('file');
        $this->assertSame([], $this->stored());
        $this->assertSame(0, MediaAssetModel::count());
    }

    public function test_the_api_refuses_a_vector_picture_and_writes_nothing(): void
    {
        $this->actingAsAdministrator();
        $vector = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400"/></svg>';

        $response = $this->postJson('/api/media', ['file' => $this->real('picture.png', $vector)]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('file');
        $this->assertSame([], $this->stored());
        $this->assertSame(0, MediaAssetModel::count());
    }

    public function test_the_form_door_refuses_a_type_that_is_not_on_the_list_with_a_field_error_and_writes_nothing(): void
    {
        try {
            MediaUpload::path(self::OTHER_VIDEO.str_repeat("\x05", 200), 'clip.mp4', 'data.video');
            $this->fail('A type that is not on the list was stored.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('data.video', $e->errors());
        }

        $this->assertSame([], $this->stored());
    }

    public function test_the_media_library_refuses_a_type_that_is_not_on_the_list_and_writes_nothing(): void
    {
        $result = app(MediaUploader::class)->upload([['name' => 'clip.mp4', 'content' => self::OTHER_VIDEO.str_repeat("\x05", 200)]]);

        $this->assertSame([], $result['stored']);
        $this->assertSame(['clip.mp4'], array_column($result['refused'], 'name'));
        $this->assertSame([], $this->stored());
    }

    public function test_bytes_that_only_claim_a_type_through_the_client_are_refused(): void
    {
        $this->actingAsAdministrator();

        $response = $this->postJson('/api/media', ['file' => $this->real('clip.mp4', str_repeat("\x00", 4000))]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('file');
        $this->assertSame([], $this->stored());
    }
}
