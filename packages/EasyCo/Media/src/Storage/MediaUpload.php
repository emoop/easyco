<?php

namespace EasyCo\Media\Storage;

use EasyCo\Media\Contracts\MediaStorageAdapter;
use EasyCo\Media\Exceptions\ImageNotCleanableException;
use EasyCo\Media\Exceptions\UnsupportedFileTypeException;
use Illuminate\Validation\ValidationException;

/**
 * The one way an admin form stores an uploaded file (ML-0): through MediaStorageAdapter::store() (which strips the metadata of an image), with a picture that cannot be cleaned, or a file of a type that is not on the list (UploadedFileType), turned into a
 * FIELD ERROR of the form (a ValidationException on the field's state path) instead of an exception the person sees as a 500.
 */
final class MediaUpload
{
    /** The stored path. @throws ValidationException on the `$field` when the picture cannot be cleaned or the type is not on the list (nothing is stored then) */
    public static function path(string $content, string $originalFilename, string $field): string
    {
        try {
            return app(MediaStorageAdapter::class)->store($content, $originalFilename)->path;
        } catch (ImageNotCleanableException|UnsupportedFileTypeException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }
}
