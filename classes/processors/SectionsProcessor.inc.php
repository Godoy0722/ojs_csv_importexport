<?php

/**
 * @file plugins/importexport/csv/classes/processors/SectionsProcessor.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SectionsProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the section data into the database.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;
use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedEntities;

class SectionsProcessor
{
    public static function abbrevBaseFromSectionTitle($sectionTitle)
    {
        return mb_strtoupper(mb_substr(trim($sectionTitle), 0, 3));
    }

    /**
     * @param string[] $existingAbbrevs
     */
    public static function generateUniqueSectionAbbrevFromTitle($sectionTitle, array $existingAbbrevs)
    {
        $base = self::abbrevBaseFromSectionTitle($sectionTitle);
        $existing = [];
        foreach ($existingAbbrevs as $abbrev) {
            $existing[mb_strtoupper(trim($abbrev))] = true;
        }

        $candidate = $base;
        $suffix = 0;
        while (isset($existing[$candidate])) {
            $suffix++;
            $candidate = $base . '_' . $suffix;
        }

        return $candidate;
    }

    public static function resolveSectionAbbrev($sectionTitle, $sectionAbbrevFromCsv, $contextId, $locale)
    {
        $sectionAbbrevFromCsv = trim($sectionAbbrevFromCsv);
        if ($sectionAbbrevFromCsv !== '') {
            return mb_strtoupper($sectionAbbrevFromCsv);
        }

        $existingAbbrevs = [];
        $sectionDao = CachedDaos::getSectionDao();
        $sections = $sectionDao->getByContextId($contextId)->toArray();

        foreach ($sections as $section) {
            $abbrev = $section->getAbbrev($locale);
            if (is_string($abbrev) && $abbrev !== '') {
                $existingAbbrevs[] = $abbrev;
            }
        }

        return self::generateUniqueSectionAbbrevFromTitle($sectionTitle, $existingAbbrevs);
    }

    /**
	 * Processes data for Sections
	 *
	 * @param object $data
	 * @param int $journalId
	 * @param ?\Publication $basePublication
	 *
	 * @return \Section
	 */
	public static function process($data, $journalId, $basePublication = null)
    {
		if (empty($data->sectionTitle) && empty($data->sectionAbbrev) && !is_null($basePublication)) {
            $baseSectionId = $basePublication->getData('sectionId');
            $locale = $basePublication->getData('locale');

            $section = CachedEntities::getCachedSectionById($baseSectionId, $journalId, $locale);

            if (!is_null($section)) {
                return $section;
            }
        }

        $section = CachedEntities::getCachedSection($data->sectionTitle, $data->sectionAbbrev, $data->locale, $journalId);

		if (!is_null($section)) {
			return $section;
		}

        $section = CachedEntities::getCachedSectionToTranslate((string) $data->sectionAbbrev, $data->locale, $journalId);

        if (!is_null($section)) {
            self::addSectionLocale($section, $data);
            return $section;
        }

        $sectionTitle = trim($data->sectionTitle ?? '') ?: trim($data->sectionAbbrev ?? '');
        $sectionAbbrev = self::resolveSectionAbbrev(
            $sectionTitle,
            (string) ($data->sectionAbbrev ?? ''),
            $journalId,
            $data->locale
        );

        $sectionDao = CachedDaos::getSectionDao();

		/** @var \Section $section */
		$section = $sectionDao->newDataObject();
		$section->setContextId($journalId);
		$section->setSequence(REALLY_BIG_NUMBER);
		$section->setEditorRestricted(false);
		$section->setMetaIndexed(true);
		$section->setMetaReviewed(true);
		$section->setAbstractsNotRequired(false);
		$section->setAbstractWordCount(REALLY_BIG_NUMBER);
		$section->setHideTitle(false);
		$section->setHideAuthor(false);
		$section->setIsInactive(false);
		$section->setTitle($sectionTitle, $data->locale);
		$section->setAbbrev($sectionAbbrev, $data->locale);
		$section->setIdentifyType('', $data->locale);
		$section->setPolicy('', $data->locale);

		$sectionDao->insertObject($section);

        return $section;
	}

    /**
     * Adds the row's locale to a section created by a row in another locale with the same sectionAbbrev.
     *
     * @param \Section $section
     * @param object $data
     */
    public static function addSectionLocale($section, $data)
    {
        $sectionAbbrev = mb_strtoupper(trim($data->sectionAbbrev ?? ''));

        $section->setTitle(trim($data->sectionTitle ?? '') ?: $sectionAbbrev, $data->locale);
        $section->setAbbrev($sectionAbbrev, $data->locale);

        CachedDaos::getSectionDao()->updateObject($section);
    }
}
