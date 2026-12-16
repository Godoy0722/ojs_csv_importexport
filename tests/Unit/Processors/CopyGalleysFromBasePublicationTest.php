<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Processors/CopyGalleysFromBasePublicationTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CopyGalleysFromBasePublicationTest
 *
 * @brief Tests for copying galleys onto a new version, and never onto the base publication itself.
 */

namespace APP\plugins\importexport\csv\tests\Unit\Processors;

use APP\plugins\importexport\csv\classes\processors\GalleyProcessor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use APP\plugins\importexport\csv\shared\tests\Fixtures\MockFactory;
use APP\publication\Publication;
use Mockery;
use PKP\file\FileManager;
use PKP\galley\Galley;
use PKP\services\PKPFileService;

class CopyGalleysFromBasePublicationTest extends BaseTestCase
{
    private array $addedGalleys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->addedGalleys = [];
        $galleyRepoMock = $this->mockGalleyRepository();
        $galleyRepoMock->shouldReceive('add')->andReturnUsing(function (Galley $galley) {
            $this->addedGalleys[] = $galley;
            return 100 + count($this->addedGalleys);
        });
    }

    public function testExtraLocaleRowDoesNotDuplicateGalleysOfItsOwnPublication(): void
    {
        $basePublication = $this->publicationWithGalleys(10, [$this->galley('PDF', 'it')]);
        $sameRowPublication = $this->publicationWithGalleys(10, [$this->galley('PDF', 'it')]);

        $this->copy($basePublication, $sameRowPublication);

        $this->assertSame([], $this->addedGalleys);
    }

    public function testExtraLocaleRowDoesNotDuplicateSeveralGalleys(): void
    {
        $publication = $this->publicationWithGalleys(10, [
            $this->galley('PDF', 'it'),
            $this->galley('PDF', 'en'),
            $this->galley('HTML', 'it'),
        ]);

        $this->copy($publication, $publication);

        $this->assertSame([], $this->addedGalleys);
    }

    public function testNewVersionCopiesEveryGalleyOfTheBasePublication(): void
    {
        $basePublication = $this->publicationWithGalleys(10, [
            $this->galley('PDF', 'it'),
            $this->galley('PDF', 'en'),
        ]);
        $newVersion = MockFactory::publication()->withId(11)->build();

        $this->copy($basePublication, $newVersion);

        $this->assertCount(2, $this->addedGalleys);
        $this->assertSame([11, 11], array_map(fn (Galley $galley) => $galley->getData('publicationId'), $this->addedGalleys));
        $this->assertSame(['it', 'en'], array_map(fn (Galley $galley) => $galley->getLocale(), $this->addedGalleys));
    }

    public function testNewVersionOfPublicationWithoutGalleysCopiesNothing(): void
    {
        $basePublication = MockFactory::publication()->withId(10)->build();
        $newVersion = MockFactory::publication()->withId(11)->build();

        $this->copy($basePublication, $newVersion);

        $this->assertSame([], $this->addedGalleys);
    }

    private function copy(Publication $basePublication, Publication $newPublication): void
    {
        GalleyProcessor::copyGalleysFromBasePublication(
            $basePublication,
            $newPublication,
            Mockery::mock(FileManager::class),
            'contexts/%d/submissions/%d',
            Mockery::mock(PKPFileService::class)
        );
    }

    private function publicationWithGalleys(int $id, array $galleys): Publication
    {
        $publication = MockFactory::publication()->withId($id)->build();
        $publication->setData('galleys', collect($galleys));
        return $publication;
    }

    private function galley(string $label, string $locale): Galley
    {
        $galley = new Galley();
        $galley->setData('publicationId', 10);
        $galley->setLabel($label);
        $galley->setLocale($locale);
        return $galley;
    }
}
