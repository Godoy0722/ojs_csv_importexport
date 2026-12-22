<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Commands/IssueCommandDoiUrlFileTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueCommandDoiUrlFileTest
 *
 * @brief Imports example articles and checks that every URL in the DOI URL file opens the article version that has the DOI.
 */

namespace APP\plugins\importexport\csv\tests\Unit\Commands;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\commands\IssueCommand;
use APP\plugins\importexport\csv\classes\validations\RequiredIssueHeaders;
use APP\plugins\importexport\csv\shared\handlers\ZipExtractor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\security\Role;

#[CoversClass(IssueCommand::class)]
class IssueCommandDoiUrlFileTest extends BaseTestCase
{
    /** Columns that name files; emptied so the import writes nothing outside the database */
    private const FILE_COLUMNS = [
        'coverImageFilename', 'submissionFiles', 'galleyFilenames', 'galleyLabels', 'galleyLocales', 'galleyViews',
        'htmlGalley', 'htmlGalleyLocale', 'suppFilenames', 'suppLabels', 'suppDescriptions',
        'issueGalleyFilenames', 'issueGalleyLabels', 'issueCoverImage', 'references',
    ];

    private string $sourceDir;

    /** @var array<int, array<string, string>> */
    private array $csvRows;

    /** @var array IssueCommand::run() summary */
    private array $result;

    protected function setUp(): void
    {
        parent::setUp();

        $journal = Application::getContextDAO()->getAll()->next();
        $admin = Repo::user()->getCollector()->filterByRoleIds([Role::ROLE_ID_SITE_ADMIN])->getMany()->first();
        if (!$journal || !$admin) {
            $this->markTestSkipped('Needs an install with a journal and a site administrator.');
        }

        $this->sourceDir = sys_get_temp_dir() . '/csv_doi_url_test_' . bin2hex(random_bytes(8));
        mkdir($this->sourceDir);
        $this->csvRows = $this->writeExampleCsv($journal->getPath());

        $this->mockRequest(userId: $admin->getId());
        DB::beginTransaction();
        ob_start();
        $this->result = (new IssueCommand($this->sourceDir, $admin))->run();
        ob_end_clean();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        CachedEntities::reset();
        ZipExtractor::deleteDirectory($this->sourceDir);
        parent::tearDown();
    }

    public function testFileListsEveryCsvDoiOnce(): void
    {
        $this->assertSame(0, $this->result['failedRows']);
        $csvDois = array_values(array_unique(array_filter(array_column($this->csvRows, 'doi'))));

        $this->assertSame($csvDois, array_keys($this->readDoiUrlFile()));
        $this->assertSame(count($csvDois), $this->result['doiUrlCount']);
    }

    public function testEachUrlOpensTheArticleVersionWithItsDoi(): void
    {
        foreach ($this->readDoiUrlFile() as $doi => $url) {
            $this->assertSame(1, preg_match('#/article/view/(\d+)(?:/version/(\d+))?$#', $url, $matches), $url);

            $submission = Repo::submission()->get((int) $matches[1]);
            $publicationId = isset($matches[2]) ? (int) $matches[2] : $submission->getData('currentPublicationId');
            $publication = Repo::publication()->get($publicationId);

            $this->assertSame($submission->getId(), $publication->getData('submissionId'), $url);
            $this->assertSame($doi, $publication->getDoi(), $url);

            $csvRow = $this->csvRows[array_search($doi, array_column($this->csvRows, 'doi'))];
            $this->assertSame($csvRow['version'], (string) $publication->getData('version'), $doi);
            // A version row without a title keeps the title of the version before it
            if ($csvRow['articleTitle'] !== '') {
                $this->assertSame($csvRow['articleTitle'], $publication->getLocalizedTitle($csvRow['locale']), $doi);
            }
        }
    }

    public function testOnlyOlderVersionsGetAVersionUrl(): void
    {
        foreach ($this->readDoiUrlFile() as $doi => $url) {
            $csvRow = $this->csvRows[array_search($doi, array_column($this->csvRows, 'doi'))];
            $latestVersion = max(array_column(
                array_filter($this->csvRows, fn (array $row) => $row['versionIdentifier'] === $csvRow['versionIdentifier']),
                'version'
            ));

            $this->assertSame($csvRow['version'] !== $latestVersion, str_contains($url, '/version/'), $url);
        }
    }

    /**
     * @return array<int, array<string, string>> The rows written, keyed by header
     */
    private function writeExampleCsv(string $journalPath): array
    {
        $example = fopen(dirname(__DIR__, 3) . '/examples/issues/single_locale_multi_version.csv', 'r');
        $headers = fgetcsv($example, escape: '');
        $this->assertSame(RequiredIssueHeaders::$issueHeaders, $headers);

        $csv = fopen($this->sourceDir . '/issues.csv', 'w');
        fputcsv($csv, $headers, escape: '');
        $runId = bin2hex(random_bytes(4));
        $rows = [];
        while (($fields = fgetcsv($example, escape: '')) !== false) {
            $row = array_combine($headers, $fields);
            $row['journalPath'] = $journalPath;
            // Unique per run, so the rows never match DOIs or articles already in the journal
            $row['versionIdentifier'] .= "-{$runId}";
            if ($row['doi'] !== '') {
                $row['doi'] .= ".{$runId}";
            }
            foreach (self::FILE_COLUMNS as $column) {
                $row[$column] = '';
            }
            fputcsv($csv, $row, escape: '');
            $rows[] = $row;
        }
        fclose($example);
        fclose($csv);

        return $rows;
    }

    /**
     * @return array<string, string> URLs keyed by DOI, in file order
     */
    private function readDoiUrlFile(): array
    {
        $this->assertNotNull($this->result['doiUrlFile']);
        $lines = [];
        $file = fopen($this->sourceDir . '/' . $this->result['doiUrlFile'], 'r');
        while (($fields = fgetcsv($file, escape: '')) !== false) {
            $this->assertCount(2, $fields);
            $lines[$fields[0]] = $fields[1];
        }
        fclose($file);

        return $lines;
    }
}
