<?php

/**
 * @file plugins/importexport/csv/classes/validations/RequiredIssueHeaders.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RequiredIssueHeaders
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Class to validate headers in the issue CSV files
 */

namespace APP\plugins\importexport\csv\classes\validations;

class RequiredIssueHeaders
{
    static $issueHeaders = [
        'journalPath',
        'locale',
		'versionIdentifier',
		'version',
        'articleTitle',
        'articleSubtitle',
        'articleAbstract',
        'authors',
        'keywords',
        'subjects',
        'coverage',
        'categories',
        'doi',
        'coverImageFilename',
        'coverImageAltText',
        'submissionFiles',
        'galleyFilenames',
        'galleyLabels',
        'galleyLocales',
        'galleyViews',
        'htmlGalley',
        'htmlGalleyLocale',
        'suppFilenames',
        'suppLabels',
        'suppDescriptions',
        'sectionTitle',
        'sectionAbbrev',
        'issueTitle',
        'issueVolume',
        'issueNumber',
        'issueYear',
        'issueDescription',
        'issueGalleyFilenames',
        'issueGalleyLabels',
        'issueCoverImage',
        'issuePublicationDate',
        'submissionStatus',
        'datePublished',
        'startPage',
        'endPage',
		'copyrightYear',
		'copyrightHolder',
		'licenseUrl',
		'references',
		'username',
		'funders',
		'supportingAgencies',
		'articleViews',
    ];

    static $issueRequiredHeaders = [
        'journalPath',
        'locale',
        'articleTitle',
        'authors',
        'datePublished',
    ];

    public static function validateRowHasAllFields(array $row): bool
    {
        return count($row) === count(self::$issueHeaders);
    }

    /**
     * Later versions, and an extra locale of a version already imported in this run,
     * inherit metadata from the base row. Required-field rules do not apply to them.
     */
    public static function isMultiVersionOrLocale(object $row, array $processedArticles = []): bool
    {
        if (!empty($row->version) && !empty($row->versionIdentifier) && (int) $row->version > 1) {
            return true;
        }

        if (!empty($row->versionIdentifier) && !empty($row->version)) {
            $identifier = $row->versionIdentifier;
            $version = (int) $row->version;

            if (isset($processedArticles[$identifier][$version]) && !empty($processedArticles[$identifier][$version])) {
                return !isset($processedArticles[$identifier][$version][$row->locale]);
            }
        }

        return false;
    }

    /**
     * @return string[] Required column names that are empty on this row
     */
    public static function missingRequiredFields(object $row, array $processedArticles = []): array
    {
        if (self::isMultiVersionOrLocale($row, $processedArticles)) {
            return [];
        }

        $missing = [];
        foreach (self::$issueRequiredHeaders as $requiredHeader) {
            if (!$row->{$requiredHeader}) {
                $missing[] = $requiredHeader;
            }
        }

        return $missing;
    }

    public static function validateRowHasAllRequiredFields(object $row, array $processedArticles = []): bool
    {
        return self::missingRequiredFields($row, $processedArticles) === [];
    }
}
