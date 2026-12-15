<?php

namespace EasyCo\Media\Exceptions;

use RuntimeException;

/**
 * Thrown by UploadedFileType (and so by MediaStorageAdapter::store()) for a file whose type, found in its CONTENT, is not on the list of types the media library takes. Nothing is stored. The
 * callers turn it into a validation message (a form field error, an API 422), never a 500. The message is the shop's own text (`lang/{bg,en}/media.php`, key `type_not_allowed`) when the app has
 * one, else the Bulgarian default.
 */
final class UnsupportedFileTypeException extends RuntimeException
{
    public const MESSAGE_BG = 'Този вид файл не се приема — качете снимка (JPEG, PNG, WebP, GIF) или видео (MP4, WebM, MOV).';

    public static function notOnTheList(): self
    {
        $translated = function_exists('app') && app()->bound('translator') ? trans('media.type_not_allowed') : null;

        return new self(is_string($translated) && $translated !== 'media.type_not_allowed' ? $translated : self::MESSAGE_BG);
    }
}
