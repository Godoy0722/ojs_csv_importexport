<?php

/**
 * @file plugins/importexport/csv/classes/processors/SectionsProcessor.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SectionsProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the section data into the database.
 */

namespace APP\plugins\importexport\csv\classes\processors;

use APP\facades\Repo;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\shared\processors\SectionsProcessor as SharedSectionsProcessor;
use APP\publication\Publication;

class SectionsProcessor extends SharedSectionsProcessor
{
	public static function process(object $data, int $journalId, Publication $publication, ?Publication $basePublication = null): void
    {
        if (empty($data->sectionTitle) && empty($data->sectionAbbrev) && !is_null($basePublication)) {
            $baseSectionId = $basePublication->getData('sectionId');
            $locale = $basePublication->getData('locale');

            if (!is_null($baseSectionId)) {
                $section = CachedEntities::getCachedSectionById($baseSectionId, $journalId, $locale);

                if (!is_null($section)) {
                    PublicationProcessor::updateSectionId($publication, $section->getId());
                    return;
                }
            }
        }

        if (empty($data->sectionTitle) && empty($data->sectionAbbrev)) {
            return;
        }

        $section = CachedEntities::getCachedSection($data->sectionTitle, $data->sectionAbbrev, $data->locale, $journalId);

        if (is_null($section)) {
            $section = CachedEntities::getCachedSectionToTranslate($data->sectionAbbrev, $data->locale, $journalId);

            if (!is_null($section)) {
                static::addSectionLocale($section, $data);
            }
        }

		if (!is_null($section)) {
            PublicationProcessor::updateSectionId($publication, $section->getId());
			return;
		}

        static::newSectionToPublication($data, $journalId, $publication);
	}

    /**
     * Override shared method to skip setPath() which doesn't exist in OJS Section.
     */
    public static function newSectionToPublication(object $data, int $contextId, Publication $publication): void
    {
        // A row may carry only sectionAbbrev; the abbreviation then names the section as well.
        $sectionTitle = trim($data->sectionTitle ?? '') ?: trim($data->sectionAbbrev ?? '');

        if ($sectionTitle === '') {
            return;
        }

        $sectionAbbrev = static::resolveSectionAbbrev(
            $sectionTitle,
            (string) ($data->sectionAbbrev ?? ''),
            $contextId,
            $data->locale
        );

        $section = Repo::section()->newDataObject();

        $section->setContextId($contextId);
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

        $sectionId = Repo::section()->add($section);

        $createdSection = Repo::section()->get($sectionId, $contextId);
        CachedEntities::indexSection($createdSection, $contextId);

        PublicationProcessor::updateSectionId($publication, $sectionId);
    }
}
