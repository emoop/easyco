<?php

namespace App\Console\Commands;

use EasyCo\Media\Storage\UploadedFileType;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan easyco:media-audit` — SEC-MEDIA: the files on the public disk whose extension is not one the app serves (UploadedFileType::servedExtensions()), or whose CONTENT is not of the
 * type their extension says. Files stored before the type door (UploadedFileType) may differ. REPORT ONLY: nothing is deleted, moved or
 * changed. The exit code is 1 when something is listed, so a script can notice.
 *
 * The type is read from the first bytes of each file (finfo), never from the name. A stylesheet must read as text and an icon as an icon; every other file must be of the type its extension names.
 * The names are made by the server (a random name), so printing them is safe.
 */
class MediaAudit extends Command
{
    protected $signature = 'easyco:media-audit {--disk= : The disk to look at (the public disk by default)}';

    protected $description = 'List the files on the public disk whose extension is not served, or does not match the type found in the content (report only, nothing is deleted)';

    /** What the stored folders hold that is not a media file. */
    private const IGNORED = ['.gitignore', '.htaccess'];

    private const HEAD_BYTES = 8192;

    public function handle(): int
    {
        $disk = (string) ($this->option('disk') ?: 'public');
        $storage = Storage::disk($disk);
        $checked = 0;
        $findings = [];

        foreach ($storage->allFiles() as $path) {
            if (in_array(basename($path), self::IGNORED, true)) {
                continue;
            }

            $checked++;
            $finding = $this->check($storage, $path);

            if ($finding !== null) {
                $findings[] = $finding;
                $this->line(sprintf('%s | .%s | %s | %s', $path, $finding['extension'], $finding['detected'] ?? '-', $finding['reason']));
            }
        }

        $this->line(sprintf('Прегледани файлове: %d. За проверка: %d. Нищо не е изтрито или променено.', $checked, count($findings)));
        Log::info('media.audit', ['disk' => $disk, 'checked' => $checked, 'listed' => count($findings)]);

        return $findings === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{extension: string, detected: string|null, reason: string}|null */
    private function check(Filesystem $storage, string $path): ?array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $detected = UploadedFileType::detectedMime($this->head($storage, $path));
        $finding = static fn (string $reason): array => ['extension' => $extension, 'detected' => $detected, 'reason' => $reason];

        if (! in_array($extension, UploadedFileType::servedExtensions(), true)) {
            return $finding('extension_not_on_the_list');
        }

        if ($extension === 'css') {
            return $detected === null || str_starts_with($detected, 'text/') || $detected === 'application/x-empty' ? null : $finding('extension_differs_from_type');
        }

        if ($extension === 'ico') {
            return in_array($detected, ['image/vnd.microsoft.icon', 'image/x-icon'], true) ? null : $finding('extension_differs_from_type');
        }

        if (! UploadedFileType::isImage($detected) && ! UploadedFileType::isVideo($detected)) {
            return $finding('type_not_on_the_list');
        }

        return UploadedFileType::matches((string) $detected, $extension) ? null : $finding('extension_differs_from_type');
    }

    /** The first bytes of a file (a video is never read whole). */
    private function head(Filesystem $storage, string $path): string
    {
        $stream = $storage->readStream($path);

        if (! is_resource($stream)) {
            return '';
        }

        $bytes = (string) fread($stream, self::HEAD_BYTES);
        fclose($stream);

        return $bytes;
    }
}
