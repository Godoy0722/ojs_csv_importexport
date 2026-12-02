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

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;
use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedEntities;
use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\RowValidationException;

class IssueProcessor
{
	/**
	 * Processes data for the Issue. If there's no issue registered, a new one will be created and attached
	 * to the submission.
	 *
	 * @param int $journalId
	 * @param object $data
	 * @param ?\Publication $basePublication
	 *
	 * @return \Issue
	 */
	public static function process($journalId, $data, $basePublication = null, $published = true)
    {
        if (!is_null($basePublication)) {
            $hasIssueData = !empty($data->issueVolume)
                || !empty($data->issueNumber)
                || !empty($data->issueYear)
                || !empty($data->issueTitle);

            if (!$hasIssueData) {
                $issueId = $basePublication->getData('issueId');
                if (!empty($issueId)) {
                    $issueDao = CachedDaos::getIssueDao();
                    $issue = $issueDao->getById($issueId, $journalId);
                    if ($issue) {
                        return $issue;
                    }
                }
            }
        }

        $issue = CachedEntities::getCachedIssue($data, $journalId);

        if(is_null($issue)) {
            $issueDao = CachedDaos::getIssueDao();
            $sanitizedIssueDescription = \PKPString::stripUnsafeHtml($data->issueDescription);

			/** @var \Issue $issue */
            $issue = $issueDao->newDataObject();
            $issue->setJournalId($journalId);

            $issue->setShowVolume(!empty($data->issueVolume));
            $issue->setShowNumber(!empty($data->issueNumber));
            $issue->setShowYear(!empty($data->issueYear));
            $issue->setShowTitle(!empty($data->issueTitle));
            $issue->setPublished($published);
            // A null date published flags the issue to have its date defined from its articles
            // at the end of the CSV file processing.
            $issue->setDatePublished(!empty($data->issuePublicationDate) ? $data->issuePublicationDate : null);
            $issue->setDescription($sanitizedIssueDescription, $data->locale);
            $issue->setAccessStatus(ISSUE_ACCESS_OPEN);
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

            $issueDao->insertObject($issue);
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
                CachedDaos::getIssueDao()->updateObject($issue);
            }
        }

        return $issue;
	}

	/**
     * Process multi-locale issue data (adds new locale to existing issue)
     * This method updates an existing issue with data in a new locale
	 *
	 * @param \Issue $issue
	 * @param object $data
	 *
	 * @return \Issue
     */
    public static function processMultiLocale($issue, $data)
    {
        if (!empty($data->issueTitle)) {
            $issue->setTitle($data->issueTitle, $data->locale);
            $issue->setShowTitle(1);
        }

        if (!empty($data->issueDescription)) {
            $sanitizedIssueDescription = \PKPString::stripUnsafeHtml($data->issueDescription);
            $issue->setDescription($sanitizedIssueDescription, $data->locale);
        }

		// Keep the cached instance in sync, so later edits through it do not drop this locale.
		CachedDaos::getIssueDao()->updateObject($issue);
        return $issue;
    }

	/**
	 * Sets the issue cover image for the row locale, named as the issue form names it.
	 * A cover the issue already has in that locale is kept.
	 *
	 * @param \Issue $issue
	 * @param object $data
	 * @param int $journalId
	 * @param string $sourceDir
	 *
	 * @throws RowValidationException
	 */
	public static function processCoverImage($issue, $data, $journalId, $sourceDir)
	{
		if (empty($data->issueCoverImage) || $issue->getCoverImage($data->locale)) {
			return;
		}

		$extension = mb_strtolower(pathinfo($data->issueCoverImage, PATHINFO_EXTENSION));
		$coverImageName = 'cover_issue_' . $issue->getId() . '_' . $data->locale . '.' . $extension;

		import('classes.file.PublicFileManager');
		$publicFileManager = new \PublicFileManager();
		if (!$publicFileManager->copyContextFile($journalId, "{$sourceDir}/{$data->issueCoverImage}", $coverImageName)) {
			throw new RowValidationException(__('plugins.importexport.csv.erroWhileSavingBookCoverImage', [
				'filename' => $data->issueCoverImage,
			]));
		}

		$issue->setCoverImage($coverImageName, $data->locale);
		CachedDaos::getIssueDao()->updateObject($issue);
	}

	/**
	 * Adds the row's issue galleys in the row locale. A galley the issue already has
	 * with the same label and locale is kept, so rows repeating the issue columns add it once.
	 *
	 * @param \Issue $issue
	 * @param object $data
	 * @param string $sourceDir
	 *
	 * @throws RowValidationException
	 */
	public static function processGalleys($issue, $data, $sourceDir)
	{
		if (empty($data->issueGalleyFilenames)) {
			return;
		}

		import('classes.file.IssueFileManager');
		$issueGalleyDao = \DAORegistry::getDAO('IssueGalleyDAO'); /** @var \IssueGalleyDAO $issueGalleyDao */
		$issueFileDao = \DAORegistry::getDAO('IssueFileDAO'); /** @var \IssueFileDAO $issueFileDao */
		$issueFileManager = new \IssueFileManager($issue->getId());
		$publicFilesDir = $issueFileManager->getFilesDir() . $issueFileManager->contentTypeToPath(ISSUE_FILE_PUBLIC) . '/';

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
			$issueFile->setDateUploaded(\Core::getCurrentDate());
			$issueFile->setDateModified(\Core::getCurrentDate());
			$issueFile->setServerFileName('');
			$issueFile->setFileType(\PKPString::mime_content_type($sourcePath));
			$issueFile->setFileSize(filesize($sourcePath));
			$issueFile->setOriginalFileName($originalFileName);
			$issueFile->setContentType(ISSUE_FILE_PUBLIC);
			$issueFileDao->insertObject($issueFile);

			$serverFileName = $issue->getId() . '-' . $issueFile->getId() . '-'
				. $issueFileManager->contentTypeToAbbrev(ISSUE_FILE_PUBLIC) . '.'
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
     * Defines the date published for every processed issue imported without the issuePublicationDate
     * column filled, using the most recent date published among its articles.
	 *
	 * @param array $processedIssues
	 *
	 * @return void
     */
    public static function fillMissingIssueDates($processedIssues)
    {
        $issueDao = CachedDaos::getIssueDao();

        foreach ($processedIssues as $processedIssue) {
            /** @var \Issue $issue */
            $issue = $processedIssue['issue'];

            if (!empty($issue->getDatePublished())) {
                continue;
            }

            $result = $issueDao->retrieve(
                'SELECT MAX(p.date_published) AS max_date
                    FROM publications p
                    INNER JOIN publication_settings ps ON (ps.publication_id = p.publication_id)
                    WHERE ps.setting_name = \'issueId\' AND ps.setting_value = ? AND p.status = ?',
                [(string) $issue->getId(), STATUS_PUBLISHED]
            );

            $row = $result->current();

            $issue->setDatePublished(($row && $row->max_date) ? $row->max_date : \Core::getCurrentDate());
            $issueDao->updateObject($issue);
        }
    }

	/**
     * Reorder all issues in each journal according to specified criteria:
     * 1. Year (most recent to oldest)
     * 2. Volume (biggest to lowest)
     * 3. Number (biggest to lowest)
     * 4. Fallback to datePublished (most recent to oldest) if issue info is missing
	 *
	 * @param array $processedIssues
	 *
	 * @return void
     */
    public static function reorderImportedIssues($processedIssues)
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
            self::reorderAllIssuesForJournal($journalId, $importedIssueIds);
        }
    }

    /**
     * Reorder all issues for a specific journal (not just imported ones)
	 *
	 * @param int $journalId
	 * @param array<int, true> $importedIssueIds Issue ids created or updated by this import
	 *
	 * @return void
     */
    public static function reorderAllIssuesForJournal($journalId, array $importedIssueIds = [])
    {
        $issueDao = CachedDaos::getIssueDao();

        $publishedIssues = $issueDao->getPublishedIssues($journalId);
        $allIssues = $publishedIssues->toArray();

        if (empty($allIssues)) {
            return;
        }

        usort($allIssues, [self::class, 'compareIssuesForOrder']);

        $issueDao->deleteCustomIssueOrdering($journalId);

        $sequence = 1;
        foreach ($allIssues as $issue) {
            $issueDao->insertCustomIssueOrder($journalId, $issue->getId(), $sequence);
            $sequence++;
        }

        // Same decision a dry-run reports: the first issue, unless that would
        // replace a journal issue that was published later.
        $selected = self::currentIssueFromSorted($allIssues, $importedIssueIds, null);
        if ($selected !== null) {
            $issueDao->update(
                'UPDATE issues SET current = 0 WHERE journal_id = ? AND current = 1',
                [(int) $journalId]
            );
            $issueDao->update(
                'UPDATE issues SET current = 1 WHERE issue_id = ?',
                [(int) $selected->getId()]
            );
        }
        $issueDao->resequenceCustomIssueOrders($journalId);
        $issueDao->flushCache();
    }

    /**
     * Issue that would be current after import.
     *
     * The list must already include published journal issues and issues that
     * this import would add. When the import would not change the current
     * issue, the journal's existing current issue is returned.
     *
     * @param \Issue[] $issues
     * @param array<int, true> $importedIssueIds
     * @param \Issue|null $existingCurrent
     *
     * @return \Issue|null
     */
    public static function selectCurrentIssue(array $issues, array $importedIssueIds, $existingCurrent)
    {
        if ($issues === []) {
            return $existingCurrent;
        }

        usort($issues, [self::class, 'compareIssuesForOrder']);

        return self::currentIssueFromSorted($issues, $importedIssueIds, $existingCurrent);
    }

    /**
     * @param \Issue[] $sortedIssues Most recent first
     * @param array<int, true> $importedIssueIds
     * @param \Issue|null $existingCurrent
     *
     * @return \Issue|null
     */
    public static function currentIssueFromSorted(array $sortedIssues, array $importedIssueIds, $existingCurrent)
    {
        if ($sortedIssues === []) {
            return $existingCurrent;
        }

        $candidate = $sortedIssues[0];
        if (self::importedIssueWouldReplaceNewerExisting($candidate, $sortedIssues, $importedIssueIds)) {
            return $existingCurrent;
        }

        return $candidate;
    }

    /**
     * Year, then volume, then number, then publication date. Most recent first.
     *
     * @param \Issue $a
     * @param \Issue $b
     *
     * @return int
     */
    public static function compareIssuesForOrder($a, $b)
    {
        $yearA = self::extractNumericValue($a->getYear());
        $yearB = self::extractNumericValue($b->getYear());
        $volumeA = self::extractNumericValue($a->getVolume());
        $volumeB = self::extractNumericValue($b->getVolume());
        $numberA = self::extractNumericValue($a->getNumber());
        $numberB = self::extractNumericValue($b->getNumber());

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
     *
     * @param \Issue $issue
     *
     * @return string
     */
    public static function describeIssue($issue)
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

        $title = self::issueTitle($issue);
        if ($title !== '') {
            if ($parts !== []) {
                $parts[array_key_last($parts)] .= ':';
            }
            $parts[] = $title;
        }

        return $parts === [] ? '' : implode(' ', $parts);
    }

    /**
     * Title stored on the issue, without asking the request for a locale.
     *
     * @param \Issue $issue
     *
     * @return string
     */
    public static function issueTitle($issue)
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
     * @param \Issue $candidate
     * @param \Issue[] $allIssues
     * @param array<int, true> $importedIssueIds
     *
     * @return bool
     */
    private static function importedIssueWouldReplaceNewerExisting($candidate, array $allIssues, array $importedIssueIds)
    {
        if ($importedIssueIds === [] || !isset($importedIssueIds[$candidate->getId()])) {
            return false;
        }

        $latestImported = null;
        $latestExisting = null;

        foreach ($allIssues as $issue) {
            $date = self::normalizePublishedDate($issue->getDatePublished());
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
     *
     * @param string|null $date
     *
     * @return string|null
     */
    private static function normalizePublishedDate($date)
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
     */
    public static function getCurrentMaxSequence(int $journalId): int
    {
        $issueDao = CachedDaos::getIssueDao();
        $result = $issueDao->retrieve(
            'SELECT MAX(seq) AS max_seq FROM custom_issue_orders WHERE journal_id = ?',
            [(int) $journalId]
        );

        $row = $result->current();
        return ($row && $row->max_seq) ? (int) $row->max_seq : 0;
    }
}
