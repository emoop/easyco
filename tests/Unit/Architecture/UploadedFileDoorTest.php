<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use EasyCo\Media\Storage\UploadedFileType;
use Tests\TestCase;

/**
 * SEC-MEDIA (validation-architecture.md §3.3, «the type and stored name of an uploaded file»): the door is `EasyCo\Media\Storage\UploadedFileType`, asked by `MediaStorageAdapter::store()`.
 *  - no file is written to a disk outside the pinned call sites; a new one fails here until somebody looks at it and adds it on purpose, with its reason;
 *  - the callers of the adapter, and of its path-given sibling `storeAt()`, are pinned;
 *  - the stored name and extension are made in the door, never from the client's name;
 *  - the list of types is named in one place;
 *  - a file field never stores on its own;
 *  - the web servers' rules for /storage carry the same extensions as the door.
 */
class UploadedFileDoorTest extends TestCase
{
    /**
     * Every file of app/ and the packages that writes a file to a disk, with the number of write calls. Each is either the door itself, a file the SERVER makes (generated CSS, a thumbnail, a logo
     * made from decoded pixels), a rewrite of an already stored file at the same path, or a private disk.
     */
    private const PINNED_WRITERS = [
        'packages/EasyCo/Media/src/Storage/LaravelMediaStorageAdapter.php' => 2, // THE DOOR: store() (a server-made name, the extension of the detected type) and storeAt() (a path chosen by the caller; its only caller is pinned below)
        'app/Console/Commands/StripMediaMetadata.php' => 1, // rewrites an already stored picture at the SAME path with its metadata removed; the extension does not change
        'app/Http/Controllers/Storefront/CookiePreviewController.php' => 1, // generated stylesheet
        'app/Http/Controllers/Storefront/DesignPreviewController.php' => 1, // generated stylesheet
        'app/Http/Controllers/Storefront/FooterPreviewController.php' => 1, // generated stylesheet
        'app/Http/Controllers/Storefront/HeaderPreviewController.php' => 1, // generated stylesheet
        'app/Mail/MailThumbnails.php' => 1, // a JPEG the server encodes
        'app/Privacy/BuildPrivacyExportJob.php' => 1, // the private disk («local»), never web-reachable
        'app/Settings/SiteLogoWriter.php' => 1, // PNG / WebP / ICO files the server encodes from decoded pixels
        'app/Storefront/Appearance/AppearanceCompiler.php' => 1, // generated stylesheet
    ];

    /** @var array<string, string>|null */
    private static ?array $sources = null;

    /** @return array<string, string> relative path => source, of every PHP file of app/ and the packages */
    private function sources(): array
    {
        if (self::$sources !== null) {
            return self::$sources;
        }

        $sources = [];

        foreach ([base_path('app'), ...glob(base_path('packages/EasyCo/*/src'))] as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return self::$sources = $sources;
    }

    /** @return list<string> the files whose code matches; comments are blanked, and strings too unless `$strings` (a MIME type is a string) */
    private function filesMatching(string $pattern, bool $strings = false): array
    {
        $found = [];

        foreach ($this->sources() as $path => $source) {
            if (preg_match($pattern, $strings ? self::withoutComments($source) : UploadWriteScanner::blank($source)) === 1) {
                $found[] = $path;
            }
        }

        sort($found);

        return $found;
    }

    private static function withoutComments(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            $out .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1]) : $token;
        }

        return $out;
    }

    // ---- no write outside the pinned call sites ------------------------------------------------------------------------------------

    public function test_a_file_is_written_to_a_disk_only_from_the_pinned_call_sites(): void
    {
        $actual = [];

        foreach ($this->sources() as $path => $source) {
            $writes = UploadWriteScanner::writes($source);
            $writes !== [] && $actual[$path] = count($writes);
        }

        ksort($actual);
        $pinned = self::PINNED_WRITERS;
        ksort($pinned);

        $this->assertSame($pinned, $actual, 'A file write appeared (or went) outside the pinned call sites. An uploaded file is stored only through MediaStorageAdapter::store(), which asks UploadedFileType; see validation-architecture.md §3.3.');
    }

    public function test_the_adapters_store_is_called_only_from_the_pinned_callers(): void
    {
        $this->assertSame(
            [
                'app/Http/Controllers/Api/MediaController.php',
                'app/Media/MediaUploader.php',
                'packages/EasyCo/Media/src/Storage/MediaUpload.php',
            ],
            $this->filesMatching('/(?:storage|app\(MediaStorageAdapter::class\))->store\(/'),
            'MediaStorageAdapter::store() takes an uploaded file: the HTTP API, the media uploader (admin library, picker, import) and the form helper are its callers.',
        );
    }

    public function test_the_path_given_write_has_one_caller_and_it_is_a_server_made_variant(): void
    {
        $this->assertSame(['packages/EasyCo/Media/src/Image/LaravelMediaImageProcessor.php'], $this->filesMatching('/->storeAt\(/'));
    }

    // ---- the stored name and extension are made in the door ------------------------------------------------------------------------

    public function test_the_adapter_asks_the_door_for_the_type_the_extension_and_the_name(): void
    {
        $adapter = UploadWriteScanner::blank((string) file_get_contents(base_path('packages/EasyCo/Media/src/Storage/LaravelMediaStorageAdapter.php')));

        $this->assertStringContainsString('UploadedFileType::assertAllowed($content)', $adapter);
        $this->assertStringContainsString('UploadedFileType::extensionFor($mime', $adapter);
        $this->assertStringContainsString('UploadedFileType::storedName($extension)', $adapter);
        $this->assertStringNotContainsString('Str::uuid', $adapter, 'the stored name is made in the door');
        $this->assertDoesNotMatchRegularExpression('/pathinfo\(\s*\$originalFilename/', $adapter, 'the client name gives no extension');

        // the type is asked BEFORE anything is written
        $this->assertLessThan(strpos($adapter, '->put($path'), strpos($adapter, 'UploadedFileType::assertAllowed($content)'));
    }

    public function test_the_extension_of_a_client_file_name_is_read_nowhere(): void
    {
        $this->assertSame([], $this->filesMatching('/getClientOriginalExtension|guessClientExtension|guessExtension/'));
        $this->assertSame(
            ['app/Console/Commands/MediaAudit.php', 'app/Console/Commands/StripMediaMetadata.php', 'packages/EasyCo/Media/src/Image/LaravelMediaImageProcessor.php'],
            $this->filesMatching('/PATHINFO_EXTENSION/'),
            'only files that read the extension of a path the SERVER made (a stored file, a variant of it): the audit, the strip command, the variant maker',
        );
    }

    public function test_the_list_of_types_is_named_in_one_place(): void
    {
        $this->assertSame(['packages/EasyCo/Media/src/Storage/UploadedFileType.php'], $this->filesMatching("/'video\\/webm'/", strings: true));
        $this->assertSame(['packages/EasyCo/Media/src/Storage/UploadedFileType.php'], $this->filesMatching("/'image\\/heic'/", strings: true));
    }

    // ---- a file field never stores on its own ----------------------------------------------------------------------------------------

    public function test_a_file_upload_field_does_not_store_and_a_livewire_upload_has_one_user(): void
    {
        $this->assertSame(['app/Filament/Resources/MediaResource/Pages/ListMedia.php'], $this->filesMatching('/FileUpload::make\(/'));
        $this->assertStringContainsString('->storeFiles(false)', $this->sources()['app/Filament/Resources/MediaResource/Pages/ListMedia.php'], 'the field only hands the bytes to MediaUploader');
        $this->assertSame(['app/Livewire/MediaPickerBrowser.php'], $this->filesMatching('/\bWithFileUploads\b/'));
    }

    // ---- the web servers carry the door's extensions ---------------------------------------------------------------------------------

    /** @return list<string> */
    private function extensionsOf(string $alternation): array
    {
        $names = array_map(static fn (string $part): string => $part === 'jpe?g' ? 'jpg' : $part, explode('|', $alternation));
        $names[] = 'jpeg';

        return array_values(array_unique($names));
    }

    public function test_nginx_serves_under_storage_only_the_extensions_of_the_door_and_never_sniffs(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx/default.conf.template'));

        $this->assertSame(1, preg_match('#location ~\* \^/storage/\(\?!\.\*\\\\\.\(\?:([^)]+)\)\$\) \{\s*return 404;#', $conf, $deny), 'the allowlist rule for /storage');
        $this->assertEqualsCanonicalizing(UploadedFileType::servedExtensions(), $this->extensionsOf($deny[1]));
        $this->assertSame(2, substr_count($conf, 'add_header X-Content-Type-Options "nosniff" always;'), 'the videos and stylesheets of /storage, and the pictures');
        $this->assertLessThan(strpos($conf, 'location ~* \.(?:jpe?g|png'), strpos($conf, 'location ~* ^/storage/(?!'), 'the allowlist comes before the pictures rule');
    }

    public function test_nginx_refuses_a_script_name_anywhere_in_the_path_and_that_rule_comes_before_the_allowlist(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx/default.conf.template'));
        $rule = 'location ~* ^/storage/.*\.(php|phtml|phar|php[0-9])($|/) {';

        $this->assertStringContainsString($rule, $conf);
        $this->assertMatchesRegularExpression('/'.preg_quote($rule, '/').'\s*return 404;\s*\}/', $conf);
        $this->assertLessThan(strpos($conf, 'location ~* ^/storage/(?!'), strpos($conf, $rule), 'the script-name rule comes before the allowlist');

        // the pattern is the one nginx runs (PCRE, case-insensitive): a script name followed by more path is matched, a plain picture is not
        $pattern = '#^/storage/.*\.(php|phtml|phar|php[0-9])($|/)#i';
        $this->assertSame(1, preg_match($pattern, '/storage/uploads/2026/12/a.php'));
        $this->assertSame(1, preg_match($pattern, '/storage/uploads/2026/12/a.PHP5/more/b.jpg'));
        $this->assertSame(1, preg_match($pattern, '/storage/uploads/2026/12/a.phtml/'));
        $this->assertSame(0, preg_match($pattern, '/storage/uploads/2026/12/a.jpg'));
    }

    public function test_nginx_sets_no_header_outside_a_location_that_the_storage_locations_would_drop(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx/default.conf.template'));
        $code = preg_replace('/^\s*#.*$/m', '', $conf);
        $outside = preg_replace('/location[^{]*\{[^{}]*\}/', '', (string) $code);

        // add_header in a location REPLACES every add_header of the server block, so a server-level header would be lost on /storage. There is none, and no include other than fastcgi_params.
        $this->assertStringNotContainsString('add_header', (string) $outside, 'a header set at the server level would be dropped by the /storage locations: put it in a snippet and include it there');
        preg_match_all('/^\s*include\s+([^;]+);/m', (string) $code, $includes);
        $this->assertSame(['fastcgi_params'], array_values(array_unique(array_map('trim', $includes[1]))), 'the only include');
    }

    public function test_the_storage_stylesheets_and_videos_keep_the_caching_they_had(): void
    {
        $conf = (string) file_get_contents(base_path('docker/nginx/default.conf.template'));

        $this->assertSame(1, preg_match('/location ~\* \^\/storage\/\.\*\\\.\(\?:mp4\|webm\|mov\|css\)\$ \{([^}]*)\}/', $conf, $block));
        $this->assertStringNotContainsString('expires', $block[1], 'they were served by the generic location with no expiry; that stays');
        $this->assertStringNotContainsString('Cache-Control', $block[1]);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff" always', $block[1]);
    }

    public function test_livewire_temporary_uploads_are_on_a_private_disk_and_only_the_stored_pictures_are_previewable(): void
    {
        // what Livewire resolves outside the tests (under the tests it swaps in a fake disk): the configured disk, else the default one
        $name = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');
        $disk = (array) config("filesystems.disks.{$name}");

        $this->assertNotSame([], $disk, "the temporary upload disk [$name] exists");
        $this->assertNotSame('public', $disk['visibility'] ?? 'private', 'not a public disk');
        $this->assertArrayNotHasKey('url', $disk, 'a disk with a public URL is web-reachable');

        $root = str_replace('\\', '/', (string) ($disk['root'] ?? ''));
        $this->assertStringNotContainsString('/storage/app/public', $root);
        $this->assertStringNotContainsString(str_replace('\\', '/', public_path()), $root.'/');

        // the picture extensions the door can write, and the `.jpeg` spelling of a JPEG
        $pictures = ['jpeg'];

        foreach (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'] as $mime => $stored) {
            $pictures[] = UploadedFileType::extensionFor($mime, $stored);
        }

        $previewable = (array) config('livewire.temporary_file_upload.preview_mimes');

        $this->assertSame([], array_values(array_diff($previewable, $pictures)), 'only picture formats the library stores: no vector, bitmap, audio or video preview');
        $this->assertNotContains('svg', $previewable);
    }

    public function test_the_public_storage_folder_has_an_htaccess_that_stops_scripts_and_sniffing(): void
    {
        $path = base_path('storage/app/public/.htaccess');
        $this->assertFileExists($path);
        $htaccess = (string) file_get_contents($path);

        $this->assertSame(1, preg_match('#<FilesMatch "\^\(\?!\.\*\\\\\.\(\?i:([^)]+)\)\$\)">\s*Require all denied\s*</FilesMatch>#', $htaccess, $allow), 'only the served extensions, the rest is denied');
        $this->assertEqualsCanonicalizing(UploadedFileType::servedExtensions(), $this->extensionsOf($allow[1]));

        foreach (['RemoveHandler .php', 'RemoveType .php', 'php_flag engine off', 'AcceptPathInfo Off', 'Header always set X-Content-Type-Options "nosniff"'] as $directive) {
            $this->assertStringContainsString($directive, $htaccess, $directive);
        }

        // the denial really keeps pages and scripts out and lets the served names in (the pattern is the one Apache runs)
        $pattern = '/^(?!.*\.(?i:'.$allow[1].')$)/';

        foreach (['a.html', 'a.htm', 'a.xhtml', 'a.php', 'a.phtml', 'a.phar', 'a.svg', 'a.mp4.html', 'a.php.mp4.html', 'noext', '.htaccess', 'a.mp4.php'] as $name) {
            $this->assertSame(1, preg_match($pattern, $name), "$name is denied");
        }

        foreach (['a.png', 'a.JPG', 'a.jpeg', 'a.mp4', 'a.webm', 'a.mov', 'a.webp', 'a.gif', 'a.css', 'a.ico', 'a.php.png'] as $name) {
            $this->assertSame(0, preg_match($pattern, $name), "$name is served");
        }
    }

    public function test_the_htaccess_is_not_ignored_by_git(): void
    {
        $ignore = (string) file_get_contents(base_path('storage/app/public/.gitignore'));

        $this->assertStringContainsString('!.htaccess', $ignore);
    }

    // ---- the scanner itself ----------------------------------------------------------------------------------------------------------

    public function test_the_scanner_finds_a_write_to_a_disk_in_a_file_that_deals_with_files(): void
    {
        $source = <<<'PHP'
<?php
use Illuminate\Support\Facades\Storage;
final class A {
    public function a($file): void
    {
        Storage::disk('public')->put('x/a.html', $file);
        Storage::disk('public')->putFile('x', $file);
        Storage::disk('public')->putFileAs('x', $file, 'n');
        $file->store('x', 'public');
        $file->storeAs('x', 'n');
        $file->storePublicly('x');
        $file->storePubliclyAs('x', 'n');
        $stream->writeStream('x', $r);
        file_put_contents('/x', 'y');
        move_uploaded_file('a', 'b');
    }
}
PHP;

        $this->assertSame(
            ['put', 'putFile', 'putFileAs', 'store', 'storeAs', 'storePublicly', 'storePubliclyAs', 'writeStream', 'file_put_contents', 'move_uploaded_file'],
            array_column(UploadWriteScanner::writes($source), 'call'),
        );
        $this->assertSame(6, UploadWriteScanner::writes($source)[0]['line']);
        $this->assertSame(['put'], array_column(UploadWriteScanner::writes("<?php\nStorage::put('a', 'b');\n"), 'call'), 'the facade, called statically');
    }

    public function test_the_scanner_ignores_comments_strings_and_files_that_do_not_deal_with_files(): void
    {
        $comment = <<<'PHP'
<?php
use Illuminate\Support\Facades\Storage;
// Storage::disk('public')->put('a', 'b');
/** $file->store('x') and ->putFile( are what we forbid */
$message = "->put( is written here";
$other = '->storeAs( too';
PHP;
        $cache = "<?php\nCache::store('database')->put('k', 1);\n\$session->put('a', 2);\n";
        $static = "<?php\nuse Illuminate\\Support\\Facades\\Storage;\nCache::put('k', 1);\nHelpLink::append([]);\nStash::put('a');\n\$now->copy()->addDay();\n";

        $this->assertSame([], UploadWriteScanner::writes($comment));
        $this->assertSame([], UploadWriteScanner::writes($cache), 'a cache or a session is not a disk');
        $this->assertSame([], UploadWriteScanner::writes($static), 'a static call on another class, and a date copy, are not file writes');
    }

    public function test_the_scanner_finds_the_other_ways_to_write_a_file(): void
    {
        $head = "<?php\nuse Illuminate\\Contracts\\Filesystem\\Filesystem;\n";

        foreach (['$image->save($path);' => 'save', '$image->toFile($path);' => 'toFile', '$zip->extractTo($dir);' => 'extractTo', 'copy($from, $to);' => 'copy', 'rename($from, $to);' => 'rename', 'fwrite($h, $bytes);' => 'fwrite', 'fputs($h, $bytes);' => 'fputs', 'symlink($a, $b);' => 'symlink', '$files->append($p, $x);' => 'append'] as $code => $call) {
            $this->assertSame([$call], array_column(UploadWriteScanner::writes($head.$code."\n"), 'call'), $code);
        }
    }

    public function test_the_scanner_sees_a_filesystem_that_is_injected_not_only_the_facade(): void
    {
        foreach (['Filesystem', 'FilesystemAdapter', 'FilesystemManager'] as $type) {
            $source = "<?php\nfinal class A { public function __construct(private \\Illuminate\\Filesystem\\{$type} \$disk) {} public function a(): void { \$this->disk->put('a', 'b'); } }\n";

            $this->assertSame(['put'], array_column(UploadWriteScanner::writes($source), 'call'), $type);
        }

        $this->assertSame([], UploadWriteScanner::writes("<?php\n\$cache->put('a', 'b');\n"), 'no filesystem named: not in scope');
    }

    public function test_the_scanner_keeps_its_guards_for_the_new_calls(): void
    {
        $source = "<?php\nuse Illuminate\\Support\\Facades\\Storage;\n\$now->copy()->addDay();\n\$this->copy(\$a);\nfunction rename(\$a) {}\nStash::rename('a');\n\$p->copy('a');\n"
            ."\$block->save();\napp(ProductRepository::class)->save(\$product);\n\$repository->save(new Tag());\n\$repo->save(\$x);\n";

        $this->assertSame([], UploadWriteScanner::writes($source), 'a date copy, a method named copy, a declaration, a static call, a model save and a repository save are not file writes');
    }

    /** TEST-WIN: a fully-qualified call of a global function is a write like the plain call. */
    public function test_the_scanner_sees_a_global_function_called_with_a_leading_backslash(): void
    {
        $head = "<?php\nuse Illuminate\\Contracts\\Filesystem\\Filesystem;\n";

        foreach (['file_put_contents', 'move_uploaded_file', 'copy', 'rename', 'fwrite', 'fputs', 'symlink'] as $function) {
            foreach (["\\{$function}(\$a, \$b);", "\\{$function} (\$a, \$b);", "\$x = \\{$function}(\$a, \$b);", "if (! \\{$function}(\$a, \$b)) {}", "return \\{$function}(\$a);", "foo(\\{$function}(\$a));"] as $code) {
                $this->assertSame([$function], array_column(UploadWriteScanner::writes($head.$code."\n"), 'call'), $code);
            }
        }

        $this->assertSame([['line' => 4, 'call' => 'copy']], UploadWriteScanner::writes($head."\n\\copy(\$a, \$b);\n"), 'the line number is that of the call');
    }

    /** TEST-WIN: what the leading-backslash rule must still NOT match. */
    public function test_the_scanner_still_ignores_a_namespaced_function_a_method_a_static_call_and_a_declaration(): void
    {
        $head = "<?php\nuse Illuminate\\Contracts\\Filesystem\\Filesystem;\n";

        foreach ([
            'Foo\\copy($a, $b);' => 'a namespaced function',
            '\\Foo\\copy($a, $b);' => 'a fully-qualified namespaced function',
            '\\Foo\\Bar\\file_put_contents($a, $b);' => 'a deeper namespace',
            '$x->copy($a);' => 'a method',
            '$x?->rename($a);' => 'a nullsafe method',
            'X::copy($a);' => 'a static call',
            '\\X::copy($a);' => 'a static call on a fully-qualified class',
            'function copy($a) {}' => 'a declaration',
            'public function rename($a) {}' => 'a method declaration',
            'function \\copy($a) {}' => 'a declaration with a backslash',
            '$copy($a);' => 'a variable function',
            'my_copy($a);' => 'a longer name',
            'use function Foo\\copy;' => 'an import',
        ] as $code => $why) {
            $this->assertSame([], UploadWriteScanner::writes($head.$code."\n"), $why);
        }
    }

    public function test_the_scanner_counts_every_call_on_a_line_and_keeps_line_numbers(): void
    {
        $source = "<?php\n// one\n\n\$d = Storage::disk('public'); \$d->put('a', 1); \$d->put('b', 2);\n\$d->append('c', 'x');\n";

        $this->assertSame([['line' => 4, 'call' => 'put'], ['line' => 4, 'call' => 'put'], ['line' => 5, 'call' => 'append']], UploadWriteScanner::writes($source));
    }
}
