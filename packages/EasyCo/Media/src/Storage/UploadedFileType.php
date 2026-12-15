<?php

namespace EasyCo\Media\Storage;

use EasyCo\Media\Exceptions\UnsupportedFileTypeException;
use finfo;
use Illuminate\Support\Str;

/**
 * SEC-MEDIA — the ONE owner of «the type and the stored name of an uploaded file» (validation-architecture.md §3.3).
 *
 *  - The type is found from the CONTENT (finfo), never from the client's file name or the client's MIME.
 *  - The list is closed: the types the media library takes — JPEG, PNG, WebP, GIF (+ AVIF / HEIC where the server decodes them) and MP4, WebM, MOV. Anything else is refused before a byte is written.
 *  - The stored extension is the canonical one of the detected type (or of what is stored, for a picture that was converted); the client's extension is never used.
 *  - The stored name is made here: a random UUID and that extension, nothing from the client.
 *
 * Every write of an uploaded file to a public disk goes through MediaStorageAdapter::store(), which asks this class (tests/Unit/Architecture/UploadedFileDoorTest pins that).
 */
final class UploadedFileType
{
    /** The pictures the library takes: MIME type => the extension of a file of that type. */
    private const IMAGES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
    ];

    /** The videos the library takes. */
    private const VIDEOS = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
    ];

    /** The names of types in a message («PNG и WebP»). A type without a name here is shown as its MIME type. */
    private const LABELS = ['image/png' => 'PNG', 'image/webp' => 'WebP', 'image/jpeg' => 'JPEG', 'image/gif' => 'GIF', 'image/avif' => 'AVIF', 'image/heic' => 'HEIC'];

    /**
     * The extensions a file under /storage may have when it is SERVED (the nginx rule of docker/nginx/default.conf.template and storage/app/public/.htaccess carry the same list; a test compares
     * them): what the door stores, `.jpeg` / upper case from before the door, and the stylesheets and icons the app makes itself.
     */
    private const SERVED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico', 'mp4', 'webm', 'mov', 'css'];

    /** The extensions of pictures that are stored in the format of the content itself (a converted picture is stored as JPEG). */
    private const STORED_IMAGE_EXTENSIONS = ['jpg', 'png', 'webp', 'gif'];

    /** @return list<string> */
    public static function imageMimes(): array
    {
        return array_keys(self::IMAGES);
    }

    /** @return list<string> */
    public static function videoMimes(): array
    {
        return array_keys(self::VIDEOS);
    }

    /** Every type on the list: the pictures, then the videos. @return list<string> */
    public static function mimes(): array
    {
        return [...self::imageMimes(), ...self::videoMimes()];
    }

    public static function isImage(?string $mime): bool
    {
        return $mime !== null && isset(self::IMAGES[$mime]);
    }

    public static function isVideo(?string $mime): bool
    {
        return $mime !== null && isset(self::VIDEOS[$mime]);
    }

    /** The type finfo finds in the content, on the list or not (null when it finds none). */
    public static function detectedMime(string $content): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return is_string($mime) && $mime !== '' ? $mime : null;
    }

    /** The same, read from the first bytes of a file on disk (nothing is loaded whole: used before the size check). */
    public static function detectedMimeOfFile(string $path): ?string
    {
        $mime = is_file($path) ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        return is_string($mime) && $mime !== '' ? $mime : null;
    }

    /** The type of the content when it is on the list, else null. */
    public static function detect(string $content): ?string
    {
        $mime = self::detectedMime($content);

        return self::isImage($mime) || self::isVideo($mime) ? $mime : null;
    }

    /**
     * @return string the detected type, which is on the list
     *
     * @throws UnsupportedFileTypeException the content is not of a type on the list
     */
    public static function assertAllowed(string $content): string
    {
        return self::detect($content) ?? throw UnsupportedFileTypeException::notOnTheList();
    }

    /**
     * The extension of the stored file. A picture is ALWAYS stored in a format the cleaning produced (`$storedPictureExtension`: JPEG, PNG, WebP or GIF; a converted AVIF / HEIC picture is a `.jpg`),
     * so a picture type has no extension of its own here: when the cleaning left none, the file is refused rather than stored under an extension that is never served. A video takes the canonical
     * extension of its detected type. The client's name never takes part.
     *
     * @throws UnsupportedFileTypeException a picture that has no stored format, or a type that is not on the list
     */
    public static function extensionFor(string $mime, ?string $storedPictureExtension = null): string
    {
        if (self::isImage($mime)) {
            return $storedPictureExtension !== null && in_array($storedPictureExtension, self::STORED_IMAGE_EXTENSIONS, true) ? $storedPictureExtension : throw UnsupportedFileTypeException::notOnTheList();
        }

        return self::VIDEOS[$mime] ?? throw UnsupportedFileTypeException::notOnTheList();
    }

    /** The name of a type for a message: «PNG», «WebP» ... */
    public static function label(string $mime): string
    {
        return self::LABELS[$mime] ?? $mime;
    }

    /** @return list<string> */
    public static function servedExtensions(): array
    {
        return self::SERVED_EXTENSIONS;
    }

    /** Does a file of the detected type `$mime` carry the extension `$extension` (any case)? `.jpeg` counts for a JPEG: files stored before the door may have it. */
    public static function matches(string $mime, string $extension): bool
    {
        $extension = strtolower($extension);
        $canonical = self::IMAGES[$mime] ?? self::VIDEOS[$mime] ?? null;

        return $canonical !== null && ($extension === $canonical || ($mime === 'image/jpeg' && $extension === 'jpeg'));
    }

    /** The name a stored file gets: a random UUID and the extension. */
    public static function storedName(string $extension): string
    {
        return Str::uuid()->toString().'.'.$extension;
    }
}
