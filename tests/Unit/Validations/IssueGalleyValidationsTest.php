<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Validations/IssueGalleyValidationsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueGalleyValidationsTest
 *
 * @brief Tests for the issueGalleyFilenames and issueGalleyLabels validation
 */

namespace APP\plugins\importexport\csv\tests\Unit\Validations;

use APP\plugins\importexport\csv\classes\validations\InvalidRowValidations;
use APP\plugins\importexport\csv\classes\validations\RequiredIssueHeaders;
use APP\plugins\importexport\csv\shared\exceptions\RowValidationException;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(InvalidRowValidations::class)]
class IssueGalleyValidationsTest extends BaseTestCase
{
    private string $sourceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceDir = sys_get_temp_dir() . '/csv_issue_galley_tests_' . uniqid();
        mkdir($this->sourceDir);
        file_put_contents($this->sourceDir . '/issue.pdf', 'dummy');
        file_put_contents($this->sourceDir . '/issue.epub', 'dummy');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->sourceDir . '/*'));
        rmdir($this->sourceDir);

        parent::tearDown();
    }

    public function testIssueColumnsSitWithTheIssueFields(): void
    {
        $headers = RequiredIssueHeaders::$issueHeaders;
        $descriptionIndex = array_search('issueDescription', $headers, true);

        $this->assertSame(
            ['issueGalleyFilenames', 'issueGalleyLabels', 'issueCoverImage', 'issuePublicationDate'],
            array_slice($headers, $descriptionIndex + 1, 4)
        );
    }

    public function testMatchingFilesAndLabelsAreValid(): void
    {
        $this->expectNotToPerformAssertions();

        InvalidRowValidations::validateIssueGalleys('issue.pdf; issue.epub', 'PDF; EPUB', $this->sourceDir);
    }

    public static function invalidLabelsProvider(): array
    {
        return [
            'labels missing' => ['issue.pdf', ''],
            'fewer labels' => ['issue.pdf;issue.epub', 'PDF'],
            'more labels' => ['issue.pdf', 'PDF;EPUB'],
            'empty label' => ['issue.pdf;issue.epub', 'PDF;'],
        ];
    }

    #[DataProvider('invalidLabelsProvider')]
    public function testEachFileNeedsALabel(string $filenames, string $labels): void
    {
        $this->expectException(RowValidationException::class);

        InvalidRowValidations::validateIssueGalleys($filenames, $labels, $this->sourceDir);
    }

    public function testMissingFileIsRejected(): void
    {
        $this->expectException(RowValidationException::class);

        InvalidRowValidations::validateIssueGalleys('issue.pdf;missing.pdf', 'PDF;Other', $this->sourceDir);
    }

    public function testFileOutsideTheSourceDirIsRejected(): void
    {
        $this->expectException(RowValidationException::class);

        InvalidRowValidations::validateIssueGalleys('../outside.pdf', 'PDF', $this->sourceDir);
    }
}
