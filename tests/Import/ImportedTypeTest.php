<?php

declare(strict_types=1);

namespace Import;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use TournamentGenerator\Import\Importer;
use TournamentGenerator\Import\InvalidImportDataException;
use TournamentGenerator\Preset\SingleElimination;

/**
 * @internal
 *
 * @coversNothing
 */
class ImportedTypeTest extends TestCase
{
    public function testPresetIsCreated() : void {
        $imported = Importer::import(['tournament' => ['type' => SingleElimination::class, 'name' => 'Cup']]);

        self::assertInstanceOf(SingleElimination::class, $imported);
    }

    public function testForeignClassIsRefused() : void {
        $this->expectException(InvalidImportDataException::class);
        $this->expectExceptionMessage('Unknown tournament type');

        Importer::import(['tournament' => ['type' => ArrayObject::class, 'name' => 'Cup']]);
    }

    public function testUnknownClassIsRefused() : void {
        $this->expectException(InvalidImportDataException::class);
        $this->expectExceptionMessage('Unknown tournament type');

        Importer::import(['tournament' => ['type' => 'Missing\Tournament', 'name' => 'Cup']]);
    }
}
