<?php

namespace Tests\Unit\Architecture;

/**
 * SEC-MEDIA: finds the lines of a PHP source that WRITE a file to a disk, in a source that deals with files at all. Used by UploadedFileDoorTest (and tested by it).
 *
 * A source is «in scope» when it names the Storage facade, an uploaded file, a file field or a Livewire upload (a `->put(` on a cache or a session in a file that has none of these is not a file
 * write). Comments and the text of strings are blanked first, so a word in a comment or a message is never a hit. A hit is a call of `put`, `putFile`, `putFileAs`, `store`, `storeAs`,
 * `storePublicly`, `storePubliclyAs`, `writeStream`, `append`, `prepend`, `move`, `save`, `toFile` or `extractTo` on an object (`->`) or on the Storage facade, or of the functions, with or without ONE leading backslash (`\copy(` is the global function; `Foo\copy(` is not),
 * `file_put_contents`, `move_uploaded_file`, `copy`, `rename`, `fwrite`, `fputs` and `symlink`. (A static call on another class, `Cache::put(`, `HelpLink::append(`, a date's `->copy()` and a method
 * that is merely named `copy`, a repository's `->save($aggregate)` and a model's argument-less `->save()` are not file writes.) A source is also in scope when it names an injected filesystem (`Filesystem`, `FilesystemAdapter`, `FilesystemManager`).
 */
final class UploadWriteScanner
{
    private const SCOPE = '/Storage::|\bUploadedFile\b|->file\(|\bFileUpload\b|\bWithFileUploads\b|->getRealPath\(|\bFilesystem\b|\bFilesystemAdapter\b|\bFilesystemManager\b/';

    private const WRITE = '/(?:->|\bStorage::)(put|putFile|putFileAs|store|storeAs|storePublicly|storePubliclyAs|writeStream|append|prepend|move|save|toFile|extractTo)\s*\(|(?<![\w>:$\\\\])(?<!function )\\\\?(file_put_contents|move_uploaded_file|copy|rename|fwrite|fputs|symlink)\s*\(/';

    /** A repository's `->save($aggregate)` and a model's `->save()` without an argument store a database row, not a file (a file save always names where). */
    private const NOT_A_FILE = '/(?:Repository::class\)|\$repository|\$repo)\s*->save\s*\(|->save\(\s*\)/';

    /** @return list<array{line: int, call: string}> */
    public static function writes(string $source): array
    {
        $code = self::blank($source);

        if (preg_match(self::SCOPE, $code) !== 1) {
            return [];
        }

        $hits = [];

        foreach (explode("\n", $code) as $index => $line) {
            $line = preg_replace(self::NOT_A_FILE, '', $line) ?? $line;

            if (preg_match_all(self::WRITE, $line, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $hits[] = ['line' => $index + 1, 'call' => $match[1] !== '' ? $match[1] : $match[2]];
                }
            }
        }

        return $hits;
    }

    /** The source with its comments, strings and inline HTML blanked (the line breaks stay, so line numbers are kept). */
    public static function blank(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                $out .= $token;

                continue;
            }

            [$id, $text] = $token;
            $out .= match ($id) {
                T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML => str_repeat("\n", substr_count($text, "\n")),
                default => $text,
            };
        }

        return $out;
    }
}
