<?php

/**
 * @file plugins/importexport/csv/classes/processors/KeywordsProcessor.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class KeywordsProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the keywords data into the database.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;

class KeywordsProcessor
{
    /**
	 * Processes data for Keywords
	 *
	 * @param object $data
	 * @param int $publicationId
	 * @param \Publication $basePublication
	 *
	 * @return void
	 */
	public static function process($data, $publicationId, $basePublication)
    {
        $keywords = PublicationProcessor::mergeVocabulary('keywords', $data, $basePublication);
        if (!$keywords) {
            return;
        }

        CachedDaos::getSubmissionKeywordDao()->insertKeywords($keywords, $publicationId);
    }

	/**
     * Process keywords for multi-locale import (adds keywords in new locale)
	 *
	 * @param object $data
	 * @param int $publicationId
	 *
	 * @return void
     */
    public static function processMultiLocale($data, $publicationId)
    {
        if (empty($data->keywords)) {
            return; // No new keywords to add
        }

        if (!CachedDaos::getPublicationDao()->getById($publicationId)) {
            return;
        }

        $newKeywords = [$data->locale => array_map('trim', explode(';', $data->keywords))];

        $submissionKeywordDao = CachedDaos::getSubmissionKeywordDao();
        $submissionKeywordDao->insertKeywords($newKeywords, $publicationId, false);
    }
}
