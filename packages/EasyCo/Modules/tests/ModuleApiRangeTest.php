<?php

namespace EasyCo\Modules\Tests;

use EasyCo\Modules\ModuleApiRange;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ModuleApiRangeTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function cases(): array
    {
        return [
            'exact, padded' => ['1.0', '1.0.0', true],
            'exact, other minor' => ['1.0', '1.1', false],
            'exact three parts' => ['1.2.3', '1.2.3', true],
            'exact three parts, other patch' => ['1.2.3', '1.2.4', false],
            'caret: same' => ['^1.0', '1.0', true],
            'caret: a later minor' => ['^1.0', '1.7', true],
            'caret: a later patch' => ['^1.2.3', '1.9.9', true],
            'caret: below' => ['^1.2', '1.1.9', false],
            'caret: next major' => ['^1.0', '2.0', false],
            'caret 0.x: next minor is breaking' => ['^0.3', '0.4.0', false],
            'caret 0.x: same minor' => ['^0.3', '0.3.9', true],
            'caret 0.0.x: only the patch' => ['^0.0.3', '0.0.4', false],
            'caret 0.0.x: itself' => ['^0.0.3', '0.0.3', true],
            'tilde two parts: later minor' => ['~1.2', '1.9.0', true],
            'tilde two parts: below' => ['~1.2', '1.1.0', false],
            'tilde two parts: next major' => ['~1.2', '2.0.0', false],
            'tilde three parts: later patch' => ['~1.2.3', '1.2.9', true],
            'tilde three parts: next minor' => ['~1.2.3', '1.3.0', false],
            'tilde three parts: below' => ['~1.2.3', '1.2.2', false],
            'tilde one part' => ['~1', '1.9.9', true],
            'tilde one part: next major' => ['~1', '2.0.0', false],
            'spaces around the range' => [' ^1.0 ', '1.4', true],
        ];
    }

    #[DataProvider('cases')]
    public function test_a_version_against_a_range(string $range, string $version, bool $expected): void
    {
        $this->assertSame($expected, ModuleApiRange::satisfies($range, $version));
    }

    /** @return array<string, array{string}> */
    public static function badRanges(): array
    {
        return ['empty' => [''], 'words' => ['latest'], 'operator' => ['>=1.0'], 'wildcard' => ['1.*'], 'pre-release' => ['^1.0-beta'], 'four parts' => ['1.2.3.4'], 'or' => ['^1.0 || ^2.0'], 'bare caret' => ['^']];
    }

    #[DataProvider('badRanges')]
    public function test_text_that_is_not_a_range_is_refused(string $range): void
    {
        $this->assertFalse(ModuleApiRange::isValid($range));
        $this->expectException(InvalidArgumentException::class);
        ModuleApiRange::satisfies($range, '1.0');
    }

    public function test_a_version_that_is_not_a_version_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ModuleApiRange::satisfies('^1.0', 'one');
    }

    public function test_valid_ranges_are_valid(): void
    {
        foreach (['^1.0', '~1.2', '~1.2.3', '1.0', '1.0.0', '^0.0.1'] as $range) {
            $this->assertTrue(ModuleApiRange::isValid($range), $range);
        }
    }
}
