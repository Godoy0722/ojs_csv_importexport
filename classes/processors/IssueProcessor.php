<?php

/**
 * @file plugins/importexport/csv/classes/processors/IssueProcessor.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the issue data into the database.
 */

namespace APP\plugins\importexport\csv\classes\processors;

use APP\facades\Repo;
use APP\file\IssueFileManager;
use APP\file\PublicFileManager;
use APP\issue\Issue;
use APP\issue\IssueFile;
use APP\issue\IssueFileDAO;
use APP\issue\IssueGalleyDAO;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\exceptions\RowValidationException;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\core\Core;
use PKP\core\PKPString;
use PKP\db\DAORegistry;
use Illuminate\Support\Facades\DB;

class IssueProcessor
{
    /**
	 * Processes data for the Issue. If there's no issue registered, a new one will be created and attached
	 * to the submission.
	 */
	public static function process(int $journalId, object $data, ?Publication $basePublication = null, bool $published = true): Issue
    {
        if (!is_null($basePublication)) {
            $hasIssueData = !empty($data->issueVolume)
                || !empty($data->issueNumber)
                || !empty($data->issueYear)
                || !empty($data->issueTitle);

            if (!$hasIssueData) {
                $issueId = $basePublication->getData('issueId');
                if (!empty($issueId)) {
                    $issue = Repo::issue()->getByBestId($issueId, $journalId);
                    if ($issue) return $issue;
                }
            }
        }

        $issue = CachedEntities::getCachedIssue($data, $journalId);

        if (is_null($issue)) {
            $sanitizedIssueDescription = PKPString::stripUnsafeHtml($data->issueDescription ?? '');

            $issue = Repo::issue()->newDataObject();

            $issue->setJournalId($journalId);

            $issue->setShowVolume(!empty($data->issueVolume));
            $issue->setShowNumber(!empty($data->issueNumber));
            $issue->setShowYear(!empty($data->issueYear));
            $issue->setShowTitle(!empty($data->issueTitle));
            $issue->setPublished($published);
            $issue->setDatePublished(!empty($data->issuePublicationDate) ? $data->issuePublicationDate : null);
            $issue->setDescription($sanitizedIssueDescription, $data->locale);
            $issue->setAccessStatus(Issue::ISSUE_ACCESS_OPEN);
            $issue->setData('locale', $data->locale);
            $issue->stampModified();

            if (!empty($data->issueVolume)) {
                $issue->setVolume($data->issueVolume);
            }

            if (!empty($data->issueNumber)) {
                $issue->setNumber($data->issueNumber);
            }

            if (!empty($data->issueYear)) {
                $issue->setYear($data->issueYear);
            }

            if (!empty($data->issueTitle)) {
                $issue->setTitle($data->issueTitle, $data->locale);
            }

            $issueId = Repo::issue()->add($issue);
            $issue = Repo::issue()->get($issueId);
            $issue->setPublished($published);
        } else {
            $changed = false;
            if (!empty($data->issueTitle) && empty($issue->getShowTitle())) {
                $issue->setShowTitle(1);
                $changed = true;
            }
            if ($published && !$issue->getPublished()) {
                $issue->setPublished(true);
                $changed = true;
            }
            if ($changed) {
                Repo::issue()->edit($issue, []);
            }
        }

        return $issue;
	}

    /**
     * Sets the issue cover image for the row locale, named as the issue form names it.
     * A cover the issue already has in that locale is kept.
     *
     * @throws RowValidationException
     */
    public static function processCoverImage(Issue $issue, object $data, int $journalId, string $sourceDir): void
    {
        if (empty($data->issueCoverImage) || $issue->getCoverImage($data->locale)) {
            return;
        }

        $extension = mb_strtolower(pathinfo($data->issueCoverImage, PATHINFO_EXTENSION));
        $coverImageName = 'cover_issue_' . $issue->getId() . '_' . $data->locale . '.' . $extension;

        $publicFileManager = new PublicFileManager();
        if (!$publicFileManager->copyContextFile($journalId, "{$sourceDir}/{$data->issueCoverImage}", $coverImageName)) {
            throw new RowValidationException(__('plugins.importexport.csv.erroWhileSavingBookCoverImage', [
                'filename' => $data->issueCoverImage,
            ]));
        }

        $issue->setCoverImage($coverImageName, $data->locale);
        Repo::issue()->edit($issue, []);
    }

    /**
     * Adds the row's issue galleys in the row locale. A galley the issue already has
     * with the same label and locale is kept, so rows repeating the issue columns add it once.
     *
     * @throws RowValidationException
     */
    public static function processGalleys(Issue $issue, object $data, string $sourceDir): void
    {
        if (empty($data->issueGalleyFilenames)) {
            return;
        }

        $issueGalleyDao = DAORegistry::getDAO('IssueGalleyDAO'); /** @var IssueGalleyDAO $issueGalleyDao */
        $issueFileDao = DAORegistry::getDAO('IssueFileDAO'); /** @var IssueFileDAO $issueFileDao */
        $issueFileManager = new IssueFileManager($issue->getId());
        $publicFilesDir = $issueFileManager->getFilesDir() . $issueFileManager->contentTypeToPath(IssueFile::ISSUE_FILE_PUBLIC) . '/';

        $existingGalleys = [];
        foreach ($issueGalleyDao->getByIssueId($issue->getId()) as $galley) {
            $existingGalleys[$galley->getLocale() . '|' . $galley->getLabel()] = true;
        }

        $filenames = array_map('trim', explode(';', $data->issueGalleyFilenames));
        $labels = array_map('trim', explode(';', $data->issueGalleyLabels));

        foreach ($filenames as $index => $filename) {
            $label = $labels[$index];
            $galleyKey = $data->locale . '|' . $label;
            if (isset($existingGalleys[$galleyKey])) {
                continue;
            }

            $sourcePath = "{$sourceDir}/{$filename}";
            $originalFileName = basename($filename);

            $issueFile = $issueFileDao->newDataObject();
            $issueFile->setIssueId($issue->getId());
            $issueFile->setDateUploaded(Core::getCurrentDate());
            $issueFile->setDateModified(Core::getCurrentDate());
            $issueFile->setServerFileName('');
            $issueFile->setFileType(PKPString::mime_content_type($sourcePath));
            $issueFile->setFileSize(filesize($sourcePath));
            $issueFile->setOriginalFileName($originalFileName);
            $issueFile->setContentType(IssueFile::ISSUE_FILE_PUBLIC);
            $issueFileDao->insertObject($issueFile);

            $serverFileName = $issue->getId() . '-' . $issueFile->getId() . '-'
                . $issueFileManager->contentTypeToAbbrev(IssueFile::ISSUE_FILE_PUBLIC) . '.'
                . $issueFileManager->parseFileExtension($originalFileName);

            if (!$issueFileManager->copyFile($sourcePath, $publicFilesDir . $serverFileName)) {
                throw new RowValidationException(__('plugins.importexport.csv.errorWhileSavingIssueGalley', [
                    'filename' => $filename,
                ]));
            }

            $issueFile->setServerFileName($serverFileName);
            $issueFileDao->updateObject($issueFile);

            $galley = $issueGalleyDao->newDataObject();
            $galley->setIssueId($issue->getId());
            $galley->setLocale($data->locale);
            $galley->setLabel($label);
            $galley->setFileId($issueFile->getId());
            $galley->setSequence($issueGalleyDao->getNextGalleySequence($issue->getId()));
            $issueGalleyDao->insertObject($galley);

            $existingGalleys[$galleyKey] = true;
        }
    }

    /**
     * Sets issue publication dates for issues imported without issuePublicationDate,
     * using the most recent datePublished among their articles.
     */
    public static function fillMissingIssueDates(array $processedIssues): void
    {
        foreach ($processedIssues as $processedIssue) {
            /** @var Issue $issue */
            $issue = $processedIssue['issue'];

            if (!empty($issue->getDatePublished())) {
                continue;
            }

            $result = DB::table('publications as p')
                ->join('publication_settings as ps', 'ps.publication_id', '=', 'p.publication_id')
                ->where('ps.setting_name', 'issueId')
                ->where('ps.setting_value', (string) $issue->getId())
                ->where('p.status', Submission::STATUS_PUBLISHED)
                ->max('p.date_published');

            $issue->setDatePublished($result ?: Core::getCurrentDate());
            Repo::issue()->edit($issue, []);
        }
    }

    /**
     * Process multi-locale issue data (adds new locale to existing issue)
     * This method updates an existing issue with data in a new locale
     */
    public static function processMultiLocale(Issue $issue, object $data): Issue
    {
        if (!empty($data->issueTitle)) {
            $issue->setTitle($data->issueTitle, $data->locale);
            $issue->setShowTitle(1);
        }

        if (!empty($data->issueDescription)) {
            $sanitizedIssueDescription = PKPString::stripUnsafeHtml($data->issueDescription);
            $issue->setDescription($sanitizedIssueDescription, $data->locale);
        }

        // Keep the cached instance in sync, so later edits through it do not drop this locale.
        Repo::issue()->edit($issue, []);

        return $issue;
    }

    /**
     * Reorder all issues in each journal according to specified criteria:
     * 1. Year (most recent to oldest)
     * 2. Volume (biggest to lowest)
     * 3. Number (biggest to lowest)
     * 4. Fallback to datePublished (most recent to oldest) if issue info is missing
     */
    public static function reorderImportedIssues(array $processedIssues): void
    {
        if (empty($processedIssues)) {
            return;
        }

        $importedIssueIdsByJournal = [];
        foreach ($processedIssues as $processedIssue) {
            $journalId = $processedIssue['journalId'];
            $issueId = $processedIssue['issue']->getId();
            $importedIssueIdsByJournal[$journalId][$issueId] = true;
        }

        foreach ($importedIssueIdsByJournal as $journalId => $importedIssueIds) {
            static::reorderAllIssuesForJournal($journalId, $importedIssueIds);
        }
    }

    /**
     * Reorder all issues for a specific journal (not just imported ones).
     *
     * @param array<int, true> $importedIssueIds Issue ids created or updated by this import
     */
    public static function reorderAllIssuesForJournal(int $journalId, array $importedIssueIds = []): void
    {
        $issueDao = Repo::issue()->dao;

        // Get all published issues for this journal using the Collector pattern
        $collector = Repo::issue()->getCollector()
            ->filterByContextIds([$journalId])
            ->filterByPublished(true);

        $allIssues = $collector->getMany()->toArray();

        if (empty($allIssues)) {
            return;
        }

        usort($allIssues, [static::class, 'compareIssuesForOrder']);

        // Apply custom ordering to all issues
        $sequence = 1;
        foreach ($allIssues as $issue) {
            $issueDao->moveCustomIssueOrder($journalId, $issue->getId(), $sequence);
            $sequence++;
        }

        // Same decision a dry-run reports: the first issue, unless that would
        // replace a journal issue that was published later.
        $selected = static::currentIssueFromSorted($allIssues, $importedIssueIds, null);
        if ($selected !== null) {
            Repo::issue()->updateCurrent($journalId, $selected);
        }

        // Resequence to ensure proper ordering
        $issueDao->resequenceCustomIssueOrders($journalId);
    }

    /**
     * Issue that would be current after import.
     *
     * The list must already include published journal issues and issues that
     * this import would add. When the import would not change the current
     * issue, the journal's existing current issue is returned.
     *
     * @param Issue[] $issues
     * @param array<int, true> $importedIssueIds
     */
    public static function selectCurrentIssue(array $issues, array $importedIssueIds, ?Issue $existingCurrent): ?Issue
    {
        if ($issues === []) {
            return $existingCurrent;
        }

        usort($issues, [static::class, 'compareIssuesForOrder']);

        return static::currentIssueFromSorted($issues, $importedIssueIds, $existingCurrent);
    }

    /**
     * @param Issue[] $sortedIssues Most recent first
     * @param array<int, true> $importedIssueIds
     */
    public static function currentIssueFromSorted(array $sortedIssues, array $importedIssueIds, ?Issue $existingCurrent): ?Issue
    {
        if ($sortedIssues === []) {
            return $existingCurrent;
        }

        $candidate = $sortedIssues[0];
        if (static::importedIssueWouldReplaceNewerExisting($candidate, $sortedIssues, $importedIssueIds)) {
            return $existingCurrent;
        }

        return $candidate;
    }

    /**
     * Year, then volume, then number, then publication date. Most recent first.
     */
    public static function compareIssuesForOrder(Issue $a, Issue $b): int
    {
        $yearA = static::extractNumericValue($a->getYear());
        $yearB = static::extractNumericValue($b->getYear());
        $volumeA = static::extractNumericValue($a->getVolume());
        $volumeB = static::extractNumericValue($b->getVolume());
        $numberA = static::extractNumericValue($a->getNumber());
        $numberB = static::extractNumericValue($b->getNumber());

        if ($yearA !== null && $yearB !== null) {
            if ($yearA !== $yearB) {
                return $yearB <=> $yearA;
            }
        } elseif ($yearA !== null) {
            return -1;
        } elseif ($yearB !== null) {
            return 1;
        }

        if ($volumeA !== null && $volumeB !== null) {
            if ($volumeA !== $volumeB) {
                return $volumeB <=> $volumeA;
            }
        } elseif ($volumeA !== null) {
            return -1;
        } elseif ($volumeB !== null) {
            return 1;
        }

        if ($numberA !== null && $numberB !== null) {
            if ($numberA !== $numberB) {
                return $numberB <=> $numberA;
            }
        } elseif ($numberA !== null) {
            return -1;
        } elseif ($numberB !== null) {
            return 1;
        }

        $dateA = $a->getDatePublished();
        $dateB = $b->getDatePublished();

        if ($dateA && $dateB) {
            return strcmp($dateB, $dateA);
        } elseif ($dateA) {
            return -1;
        } elseif ($dateB) {
            return 1;
        }

        return 0;
    }

    /**
     * Label used in the dry-run report. Shows whichever of volume, number,
     * year, and title the issue actually has.
     */
    public static function describeIssue(Issue $issue): string
    {
        $parts = [];
        if (!empty($issue->getVolume())) {
            $parts[] = __('issue.vol') . ' ' . $issue->getVolume();
        }
        if (!empty($issue->getNumber())) {
            $parts[] = __('issue.no') . ' ' . $issue->getNumber();
        }
        if (!empty($issue->getYear())) {
            $year = (string) $issue->getYear();
            $parts[] = $parts === [] ? $year : '(' . $year . ')';
        }

        $title = static::issueTitle($issue);
        if ($title !== '') {
            if ($parts !== []) {
                $parts[array_key_last($parts)] .= ':';
            }
            $parts[] = $title;
        }

        return $parts === [] ? '' : implode(' ', $parts);
    }

    /** Title stored on the issue, without asking the request for a locale. */
    public static function issueTitle(Issue $issue): string
    {
        $locale = $issue->getData('locale');
        $title = is_string($locale) ? $issue->getData('title', $locale) : null;
        if (is_string($title) && $title !== '') {
            return $title;
        }

        $titles = $issue->getData('title');
        $first = is_array($titles) ? reset($titles) : $titles;

        return is_string($first) ? $first : '';
    }

    /**
     * True when the issue that would become current came from this import,
     * and an issue already in the journal was published later.
     *
     * @param Issue[] $allIssues
     * @param array<int, true> $importedIssueIds
     */
    private static function importedIssueWouldReplaceNewerExisting(Issue $candidate, array $allIssues, array $importedIssueIds): bool
    {
        if ($importedIssueIds === [] || !isset($importedIssueIds[$candidate->getId()])) {
            return false;
        }

        $latestImported = null;
        $latestExisting = null;

        foreach ($allIssues as $issue) {
            $date = static::normalizePublishedDate($issue->getDatePublished());
            if ($date === null) {
                continue;
            }

            if (isset($importedIssueIds[$issue->getId()])) {
                if ($latestImported === null || strcmp($date, $latestImported) > 0) {
                    $latestImported = $date;
                }
                continue;
            }

            if ($latestExisting === null || strcmp($date, $latestExisting) > 0) {
                $latestExisting = $date;
            }
        }

        if ($latestExisting === null) {
            return false;
        }

        if ($latestImported === null) {
            return true;
        }

        return strcmp($latestExisting, $latestImported) > 0;
    }

    /**
     * Compare publication dates on their YYYY-MM-DD[ HH:MM:SS] prefix.
     */
    private static function normalizePublishedDate($date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        $date = substr((string) $date, 0, 19);
        return $date === '' ? null : $date;
    }

    /**
     * Extract numeric value from a field, handling various input types
     *
     * @param mixed $value
     * @return int|null
     */
    public static function extractNumericValue($value)
    {
        if (empty($value)) {
            return null;
        }

        $numValue = is_numeric($value) ? (int)$value : (int)trim($value);
        return ($numValue > 0) ? $numValue : null;
    }

    /**
     * Extract date value for comparison, preferring CSV data over issue data
     *
     * @param string|null $csvDate
     * @param string|null $issueDate
     * @return string|null
     */
    public static function extractDateValue($csvDate, $issueDate)
    {
        if (!empty($csvDate)) {
            $date = trim($csvDate);
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
                return $date;
            }
        }

        // Fallback to issue date
        if (!empty($issueDate)) {
            return $issueDate;
        }

        return null;
    }

    /**
     * Get the current maximum sequence value for a journal's custom issue orders
     *
     * @param int $journalId
     * @return int
     */
    public static function getCurrentMaxSequence(int $journalId): int
    {
        $maxSequence = DB::table('custom_issue_orders')
            ->where('journal_id', '=', $journalId)
            ->max('seq');

        return $maxSequence ? (int)$maxSequence : 0;
    }
}
