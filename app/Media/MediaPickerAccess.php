<?php

namespace App\Media;

/**
 * Who may use the media picker (ML-2): whoever may upload a picture (MediaRights::UPLOAD: the content, the catalog or the taxonomy permission — a brand's logo is uploaded by whoever
 * manages brands). The picker's Livewire component checks it again on EVERY action, never only when it is drawn. WHAT a member may then change or delete is not decided here but per asset,
 * by MediaRights (SEC-5f): the picker picks, MediaRights says who may change what is picked.
 */
final class MediaPickerAccess
{
    public const PERMISSIONS = MediaRights::UPLOAD;

    public static function allowed(): bool
    {
        return MediaRights::mayUpload();
    }
}
