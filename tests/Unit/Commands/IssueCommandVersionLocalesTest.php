<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Commands/IssueCommandVersionLocalesTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueCommandVersionLocalesTest
 *
 * @brief A later version of an article keeps the texts of every language of the version before it
 */

namespace APP\plugins\importexport\csv\tests\Unit\Commands;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\commands\IssueCommand;
use APP\plugins\importexport\csv\classes\validations\RequiredIssueHeaders;
use APP\plugins\importexport\csv\shared\handlers\ZipExtractor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use APP\publication\Publication;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\plugins\Hook;
use PKP\security\Role;
use PKP\user\User;

#[CoversClass(IssueCommand::class)]
class IssueCommandVersionLocalesTest extends BaseTestCase
{
    private const LOCALIZED_FIELDS = ['title', 'subtitle', 'abstract', 'coverage', 'copyrightHolder', 'keywords', 'subjects', 'supportingAgencies'];

    private string $sourceDir;
    private string $journalPath;
    private User $admin;
    private int $lastPublicationId;

    protected function setUp(): void
    {
        parent::setUp();

        $journalDao = Application::getContextDAO();
        $journal = $journalDao->getAll()->next();
        $admin = Repo::user()->getCollector()->filterByRoleIds([Role::ROLE_ID_SITE_ADMIN])->getMany()->first();
        if (!$journal || !$admin) {
            $this->markTestSkipped('Needs an install with a journal and a site administrator.');
        }

        $this->admin = $admin;
        $this->journalPath = $journal->getPath();
        $this->sourceDir = sys_get_temp_dir() . '/csv_version_locales_test_' . bin2hex(random_bytes(8));
        mkdir($this->sourceDir);
        $this->mockRequest(userId: $admin->getId());
        Hook::add('ArticleSearchIndex::rebuildIndex', fn () => Hook::ABORT);

        DB::beginTransaction();
        $journal->setData('supportedSubmissionLocales', ['en', 'pt_BR']);
        $journalDao->updateObject($journal);
        $this->lastPublicationId = (int) DB::table('publications')->max('publication_id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        Hook::clear('ArticleSearchIndex::rebuildIndex');
        CachedEntities::reset();
        ZipExtractor::deleteDirectory($this->sourceDir);
        parent::tearDown();
    }

    /** @return array<string,string> The text columns of a row, each value ending in the given suffix */
    private function texts(string $suffix): array
    {
        return [
            'articleTitle' => "Title {$suffix}", 'articleSubtitle' => "Subtitle {$suffix}", 'articleAbstract' => "<p>Abstract {$suffix}</p>",
            'coverage' => "Coverage {$suffix}", 'copyrightHolder' => "Holder {$suffix}", 'keywords' => "Keyword {$suffix}",
            'subjects' => "Subject {$suffix}", 'supportingAgencies' => "Agency {$suffix}",
        ];
    }

    /** @return Publication[] The imported versions, oldest first */
    private function import(array $rows): array
    {
        $commonColumns = [
            'journalPath' => $this->journalPath, 'locale' => 'en', 'versionIdentifier' => 'a', 'authors' => 'Ana,Silva,ana@example.org,,',
            'sectionTitle' => 'Articles', 'sectionAbbrev' => 'ART', 'issueTitle' => 'Test issue', 'issueVolume' => '987', 'issueNumber' => '1',
            'issueYear' => '2024', 'datePublished' => '2024-01-15',
        ];

        $csv = fopen("{$this->sourceDir}/articles.csv", 'w');
        fputcsv($csv, RequiredIssueHeaders::$issueHeaders, escape: '');
        foreach ($rows as $row) {
            fputcsv($csv, array_merge(array_fill_keys(RequiredIssueHeaders::$issueHeaders, ''), $commonColumns, $row), escape: '');
        }
        fclose($csv);

        ob_start();
        $result = (new IssueCommand($this->sourceDir, $this->admin))->run();
        ob_end_clean();
        $this->assertSame(0, $result['failedRows']);

        return DB::table('publications')
            ->where('publication_id', '>', $this->lastPublicationId)
            ->orderBy('version')
            ->pluck('publication_id')
            ->map(fn (int $publicationId) => Repo::publication()->get($publicationId))
            ->all();
    }

    /** @return array<string,array> The stored texts by field and locale */
    private function storedTexts(Publication $publication): array
    {
        $texts = [];
        foreach (self::LOCALIZED_FIELDS as $field) {
            $texts[$field] = array_map(
                fn ($value) => is_array($value) ? array_column($value, 'name') : $value,
                array_filter($publication->getData($field) ?? [])
            );
            ksort($texts[$field]);
        }
        return $texts;
    }

    public function testVersionInheritsTheTextsOfEveryLanguage(): void
    {
        [$first, $second, $third] = $this->import([
            ['version' => '1'] + $this->texts('en'),
            ['version' => '1', 'locale' => 'pt_BR'] + $this->texts('pt'),
            ['version' => '2', 'articleTitle' => 'Second'],
            ['version' => '3', 'articleTitle' => 'Third'],
        ]);

        $expected = $this->storedTexts($first);
        foreach ($expected as $field => $texts) {
            $this->assertSame(['en', 'pt_BR'], array_keys($texts), $field);
        }

        $expected['title']['en'] = 'Second';
        $this->assertSame($expected, $this->storedTexts($second));
        $expected['title']['en'] = 'Third';
        $this->assertSame($expected, $this->storedTexts($third));
    }

    public function testVersionReplacesOnlyTheTextsOfItsOwnLanguage(): void
    {
        [$first, $second] = $this->import([
            ['version' => '1'] + $this->texts('en'),
            ['version' => '1', 'locale' => 'pt_BR'] + $this->texts('pt'),
            ['version' => '2'] + $this->texts('en 2'),
        ]);

        $expected = $this->storedTexts($first);
        foreach ($expected as $field => $texts) {
            $expected[$field]['en'] = str_replace(' en', ' en 2', $texts['en']);
        }
        $this->assertSame($expected, $this->storedTexts($second));
    }

    public function testEmptyFieldsOfAVersionInANewLanguageAreNotFilledWithAnotherLanguage(): void
    {
        [$first, $second] = $this->import([
            ['version' => '1'] + $this->texts('en'),
            ['version' => '2', 'locale' => 'pt_BR', 'articleTitle' => 'Segunda'],
        ]);

        $expected = $this->storedTexts($first);
        $expected['title']['pt_BR'] = 'Segunda';
        $this->assertSame($expected, $this->storedTexts($second));
    }
}
