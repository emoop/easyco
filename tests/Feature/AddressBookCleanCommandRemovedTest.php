<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * VAL-4d.2 (owner decision): the one-off address-book cleanup command (`addresses:clean-book`, CHK-PP-3) is deleted, not rewritten. It wrote the
 * `addresses` table directly; nothing replaces it. This keeps it gone: artisan does not know it, and no command class of that name is left.
 */
class AddressBookCleanCommandRemovedTest extends TestCase
{
    public function test_artisan_no_longer_has_the_address_book_cleanup_command(): void
    {
        $this->assertArrayNotHasKey('addresses:clean-book', Artisan::all());
        $this->assertFileDoesNotExist(dirname(__DIR__, 2).'/app/Console/Commands/CleanAddressBook.php');
    }

    public function test_calling_it_is_an_unknown_command(): void
    {
        $this->expectException(\Symfony\Component\Console\Exception\CommandNotFoundException::class);

        Artisan::call('addresses:clean-book', ['--apply' => true]);
    }
}
