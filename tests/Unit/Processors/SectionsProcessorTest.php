<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Processors/SectionsProcessorTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SectionsProcessorTest
 *
 * @brief Tests for placing a row's publication in a section, translating the section when its abbreviation is shared across locales.
 */

namespace APP\plugins\importexport\csv\tests\Unit\Processors;

use APP\plugins\importexport\csv\classes\processors\SectionsProcessor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use APP\publication\Publication;
use APP\section\Section;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SectionsProcessor::class)]
class SectionsProcessorTest extends BaseTestCase
{
    private Section $italianSection;
    private MockInterface $sectionRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->italianSection = $this->createMockSection(['id' => 5, 'title' => 'Note e contributi', 'abbrev' => 'NOT', 'locale' => 'it']);
        $this->sectionRepository = $this->mockSectionRepository();
        $this->sectionRepository->shouldReceive('getCollector')
            ->andReturnUsing(fn () => $this->createMockSectionCollector([$this->italianSection]));
    }

    /**
     * Same article, same sectionAbbrev, another locale: the section gets the translated title instead of being duplicated.
     */
    public function testRowInAnotherLocaleWithTheSameAbbrevTranslatesTheSection(): void
    {
        $this->sectionRepository->shouldReceive('edit')->once();
        $this->sectionRepository->shouldNotReceive('add');
        $publication = new Publication();

        SectionsProcessor::process($this->row('Notes and contributions', 'NOT', 'en'), 1, $publication);

        $this->assertSame(5, $publication->getData('sectionId'));
        $this->assertSame('Notes and contributions', $this->italianSection->getTitle('en'));
        $this->assertSame('NOT', $this->italianSection->getAbbrev('en'));
        $this->assertSame('Note e contributi', $this->italianSection->getTitle('it'));
    }

    /**
     * Once translated, later rows in either locale find the section without saving it again.
     */
    public function testTranslatedSectionIsFoundByLaterRowsOfBothLocales(): void
    {
        $this->sectionRepository->shouldReceive('edit')->once();
        $this->sectionRepository->shouldNotReceive('add');

        SectionsProcessor::process($this->row('Notes and contributions', 'NOT', 'en'), 1, new Publication());

        foreach ([['Notes and contributions', 'en'], ['Note e contributi', 'it']] as [$title, $locale]) {
            $publication = new Publication();
            SectionsProcessor::process($this->row($title, 'NOT', $locale), 1, $publication);
            $this->assertSame(5, $publication->getData('sectionId'));
        }
    }

    public function testRowInTheSectionLocaleIsPlacedWithoutTranslating(): void
    {
        $this->sectionRepository->shouldNotReceive('edit');
        $this->sectionRepository->shouldNotReceive('add');
        $publication = new Publication();

        SectionsProcessor::process($this->row('Note e contributi', 'NOT', 'it'), 1, $publication);

        $this->assertSame(5, $publication->getData('sectionId'));
        $this->assertNull($this->italianSection->getTitle('en'));
    }

    /**
     * A different abbreviation is a different section, even when the title looks like a translation.
     */
    public function testRowInAnotherLocaleWithAnotherAbbrevCreatesItsOwnSection(): void
    {
        $this->expectNewSection(8);
        $publication = new Publication();

        SectionsProcessor::process($this->row('Notes and contributions', 'NAC', 'en'), 1, $publication);

        $this->assertSame(8, $publication->getData('sectionId'));
        $this->assertNull($this->italianSection->getTitle('en'));
    }

    /**
     * Without an abbreviation the row cannot be tied to a section of another locale.
     */
    public function testRowInAnotherLocaleWithoutAbbrevCreatesItsOwnSection(): void
    {
        $this->expectNewSection(8);
        $publication = new Publication();

        SectionsProcessor::process($this->row('Notes and contributions', '', 'en'), 1, $publication);

        $this->assertSame(8, $publication->getData('sectionId'));
        $this->assertNull($this->italianSection->getTitle('en'));
    }

    /**
     * A section already titled in the row's locale under another title keeps that title; the row gets its own section.
     */
    public function testSectionAlreadyTitledInTheRowLocaleIsNotOverwritten(): void
    {
        $this->italianSection->setTitle('Notes', 'en');
        $this->italianSection->setAbbrev('NOT', 'en');
        $this->expectNewSection(8);
        $publication = new Publication();

        SectionsProcessor::process($this->row('Notes and contributions', 'NOT', 'en'), 1, $publication);

        $this->assertSame(8, $publication->getData('sectionId'));
        $this->assertSame('Notes', $this->italianSection->getTitle('en'));
    }

    private function expectNewSection(int $id): void
    {
        $this->sectionRepository->shouldNotReceive('edit');
        $this->sectionRepository->shouldReceive('add')->once()->andReturn($id);
        $this->sectionRepository->shouldReceive('get')->with($id, 1)
            ->andReturn($this->createMockSection(['id' => $id, 'title' => 'Notes and contributions', 'abbrev' => 'NAC']));
    }

    private function row(string $sectionTitle, string $sectionAbbrev, string $locale): object
    {
        return (object) ['sectionTitle' => $sectionTitle, 'sectionAbbrev' => $sectionAbbrev, 'locale' => $locale];
    }
}
