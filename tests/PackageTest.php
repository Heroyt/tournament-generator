<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
final class PackageTest extends TestCase
{
    public function testNeedsNothingButPhp() : void {
        $json = file_get_contents(__DIR__ . '/../composer.json');
        self::assertIsString($json);

        $package = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertIsArray($package['require']);

        self::assertSame(['php'], array_keys($package['require']));
    }
}
