<?php

/**
 * @file plugins/importexport/csv/classes/processors/PublicationProcessor.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the publication data into the database.
 */

namespace APP\plugins\importexport\csv\classes\processors;

use APP\facades\Repo;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedDaos;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;

class PublicationProcessor
{
    /**
     * Create a temporary Publication without association with Submission.
     * This Publication will be used to create the Submission and then updated.
     */
    public static function createInitialPublication(object $data): Publication
    {
        $publication = Repo::publication()->newDataObject();

        $version = !empty($data->version) ? (int)$data->version : 1;
        $status = (int) ($data->resolvedStatus ?? Submission::STATUS_PUBLISHED);
        $publication->setData('version', $version);
        $publication->setData('status', $status);
        if ($status === Submission::STATUS_PUBLISHED) {
            $publication->setData('datePublished', $data->datePublished);
        }
        $publication->setData('title', $data->articleTitle, $data->locale);

        return $publication;
    }

    /** Update the Publication with all necessary data after the Submission is created. */
    public static function process(
        Submission $submission,
        object $data,
        string $sourceDir,
        ?Publication $publication = null
    ): Publication {
        /** @var Publication */
        $submissionPublication = $publication ?? $submission->getCurrentPublication();

        if (!empty($data->articleSubtitle)) {
            $submissionPublication->setData('subtitle', $data->articleSubtitle, $data->locale);
        }

        if (!empty($data->articleAbstract)) {
            $submissionPublication->setData('abstract', $data->articleAbstract, $data->locale);
        }

        if (!empty($data->startPage) && !empty($data->endPage)) {
            $submissionPublication->setData('pages', "{$data->startPage}-{$data->endPage}");
        } elseif (!empty($data->startPage)) {
            $submissionPublication->setData('pages', $data->startPage);
        }

        if (!empty($data->references)) {
            $referencesString = static::getReferencesContent($data->references, $sourceDir);

            if (!empty($referencesString)) {
                $submissionPublication->setData('citationsRaw', $referencesString);
            }
        }

        if (!empty($data->copyrightHolder)) {
            $submissionPublication->setData('copyrightHolder', $data->copyrightHolder, $data->locale);
        }

        if (!empty($data->copyrightYear)) {
            $submissionPublication->setData('copyrightYear', $data->copyrightYear);
        }

        if (!empty($data->licenseUrl)) {
            $submissionPublication->setData('licenseUrl', $data->licenseUrl);
        }

        Repo::publication()->dao->update($submissionPublication);

        if (!empty($data->doi)) {
            static::storePublicationDoi($submissionPublication, $data->doi);
        }

        return $submissionPublication;
    }

    public static function updatePrimaryContactId(Publication $publication, int $authorId)
    {
        static::updatePublicationAttribute($publication, 'primaryContactId', $authorId);
    }

    public static function updateCoverage(Publication $publication, string $coverage, string $locale)
    {
        static::updatePublicationAttribute($publication, 'coverage', $coverage, $locale);
    }

    public static function updateCoverImage(Publication $publication, object $data, string $uploadName)
    {
        $coverImage = [
            'dateUploaded' => date('Y-m-d H:i:s'),
            'uploadName' => $uploadName,
            'altText' => $data->coverImageAltText ?? '',
        ];

        $localizedCoverImage['coverImage'] = [];
        $localizedCoverImage['coverImage'][$data->locale] = $coverImage;

        $newPublication = Repo::publication()->newDataObject(array_merge($publication->_data, $localizedCoverImage));
        $newPublication->stampModified();
        Repo::publication()->dao->update($newPublication, $publication);

        return Repo::publication()->get($publication->getId());
    }

    public static function updateIssueId(Publication $publication, int $issueId)
    {
        static::updatePublicationAttribute($publication, 'issueId', $issueId);
    }

    public static function updateSectionId(Publication $publication, int $sectionId)
    {
        static::updatePublicationAttribute($publication, 'sectionId', $sectionId);
    }

    static function updatePublicationAttribute(Publication $publication, string $attribute, mixed $data, ?string $locale = null)
    {
        $publication->setData($attribute, $data, $locale);
        Repo::publication()->dao->update($publication);
    }

    /**
     * Writes the article DOI into publication_settings. dao->update() drops
     * pub-id::doi when that property is not on the publication schema.
     */
    public static function storePublicationDoi(Publication $publication, string $doi): void
    {
        $doi = trim($doi);
        if ($doi === '') {
            return;
        }

        $publication->setData('pub-id::doi', $doi);
        DB::table('publication_settings')->updateOrInsert(
            [
                'publication_id' => (int) $publication->getId(),
                'locale' => '',
                'setting_name' => 'pub-id::doi',
            ],
            [
                'setting_value' => $doi,
            ]
        );
    }

    /**
     * Create a new publication version manually to avoid CLI context dependency
     * This is a simplified version of Repo::publication()->version() without context dependencies
     */
    public static function createPublicationVersion(Publication $basePublication, object $data): Publication
    {
        $newPublication = clone $basePublication;
        $newPublication->setData('id', null);
        $status = (int) ($data->resolvedStatus ?? Submission::STATUS_PUBLISHED);
        $newPublication->setData('datePublished', null);
        $newPublication->setData('status', $status);
        $newPublication->setData('version', (int)$data->version);
        $newPublication->stampModified();

        $publicationId = Repo::publication()->dao->insert($newPublication);
        $newPublication = Repo::publication()->get($publicationId);

        // Clear authors from the cloned publication to avoid duplicates
        $newPublication->setData('authors', []);
        $newPublication->setData('primaryContactId', null);
        Repo::publication()->dao->update($newPublication);

        $citationsRaw = $basePublication->getData('citationsRaw');
        if (!empty($citationsRaw)) {
            $newPublication->setData('citationsRaw', (string)$citationsRaw);
            $oldPublication = Repo::publication()->get($publicationId);

            Repo::publication()->dao->update($newPublication, $oldPublication);

            $newPublication = Repo::publication()->get($publicationId);
        }

        return $newPublication;
    }

    /**
     * Process a versioned publication with CSV data
     * This method processes a publication that was created through OPS versioning mechanism
     * OPS versioning already copied all data from base version, we only update what changed
     */
    public static function processVersionedPublication(
        Publication $publication,
        object $data,
        Publication $basePublication,
        string $sourceDir
    ): Publication {
        // Update version and status
        $status = (int) ($data->resolvedStatus ?? Submission::STATUS_PUBLISHED);
        static::updatePublicationAttribute($publication, 'version', (int)$data->version);
        static::updatePublicationAttribute($publication, 'status', $status);

        $datePublished = $status === Submission::STATUS_PUBLISHED
            ? (!empty($data->datePublished) ? $data->datePublished : $basePublication->getData('datePublished'))
            : null;
        static::updatePublicationAttribute($publication, 'datePublished', $datePublished);

        // An empty field keeps what the new version inherited, and is never filled with the text of another locale.
        $localizedFields = [
            'title' => 'articleTitle',
            'subtitle' => 'articleSubtitle',
            'abstract' => 'articleAbstract',
            'coverage' => 'coverage',
            'copyrightHolder' => 'copyrightHolder',
        ];

        foreach ($localizedFields as $field => $csvField) {
            if (!empty($data->{$csvField})) {
                static::updatePublicationAttribute($publication, $field, $data->{$csvField}, $data->locale);
            }
        }

        $nonLocalizedFields = ['copyrightYear', 'licenseUrl'];

        foreach ($nonLocalizedFields as $nonLocaleField) {
            if (!empty($data->{$nonLocaleField})) {
                static::updatePublicationAttribute($publication, $nonLocaleField, $data->{$nonLocaleField});
            } elseif ($basePublication->getData($nonLocaleField)) {
                static::updatePublicationAttribute($publication, $nonLocaleField, $basePublication->getData($nonLocaleField));
            }
        }

        if (!empty($data->doi)) {
            static::storePublicationDoi($publication, $data->doi);
        }

        if (!empty($data->references)) {
            $referencesString = static::getReferencesContent($data->references, $sourceDir);

            if (!empty($referencesString)) {
                $publication->setData('citationsRaw', $referencesString);
            }
        } elseif (!empty($basePublication->getData('citationsRaw'))) {
            $citationsRaw = (string)$basePublication->getData('citationsRaw');
            $publication->setData('citationsRaw', $citationsRaw);
        }

        return $publication;
    }

    /**
     * Process multi-locale publication data (adds new locale to existing publication)
     * This method updates an existing publication with data in a new locale
     */
    public static function processMultiLocalePublication(Publication $publication, object $data): Publication
    {
        $localizedFields = [
            'title' => 'articleTitle',
            'subtitle' => 'articleSubtitle',
            'abstract' => 'articleAbstract',
            'coverage' => 'coverage',
            'copyrightHolder' => 'copyrightHolder',
        ];

        foreach ($localizedFields as $field => $csvField) {
            if (!empty($data->{$csvField})) {
                static::updatePublicationAttribute($publication, $field, $data->{$csvField}, $data->locale);
            }
        }

        // Handle non-localized fields (only update if provided in CSV)
        $nonLocalizedFields = ['copyrightYear', 'licenseUrl'];

        foreach ($nonLocalizedFields as $nonLocaleField) {
            if (!empty($data->{$nonLocaleField})) {
                static::updatePublicationAttribute($publication, $nonLocaleField, $data->{$nonLocaleField});
            }
        }

        if (!empty($data->doi) && empty($publication->getData('pub-id::doi'))) {
            static::storePublicationDoi($publication, $data->doi);
        }

        return Repo::publication()->get($publication->getId()) ?? $publication;
    }

    /**
     * Process references from a file and add them to the publication
     */
    public static function getReferencesContent(string $referencesFilename, string $sourceDir): string|false
    {
        $referencesFilePath = "{$sourceDir}/{$referencesFilename}";
        return file_get_contents($referencesFilePath);
    }

    public static function processSupportingAgencies(object $data, Publication $publication, ?Publication $basePublication = null): void
    {
        $supportingAgencies = static::mergeVocabulary('supportingAgencies', $data, $basePublication);
        if (!$supportingAgencies) {
            return;
        }

        static::updatePublicationAttribute($publication, 'supportingAgencies', $supportingAgencies);
    }

    /**
     * Read a vocabulary column (keywords, subjects, supporting agencies) on top of the base publication's entries.
     * The row replaces only the entries of its own locale, and only when its column is filled.
     *
     * @return array<string,array> Entries by locale
     */
    public static function mergeVocabulary(string $vocabulary, object $data, ?Publication $basePublication): array
    {
        $isFilled = fn ($entry) => !is_null($entry) && $entry !== '';

        $entriesByLocale = array_map(
            fn (array $entries) => array_values(array_filter($entries, $isFilled)),
            $basePublication?->getData($vocabulary) ?? []
        );

        $rowEntries = array_values(array_filter(array_map('trim', explode(';', $data->{$vocabulary} ?? '')), $isFilled));
        if ($rowEntries) {
            $entriesByLocale[$data->locale] = $rowEntries;
        }

        return array_filter($entriesByLocale);
    }

    public static function processSupportingAgenciesMultiLocale(object $data, Publication $publication): void
    {
        if (empty($data->supportingAgencies)) {
            return;
        }

        $existingAgencies = $publication->getData('supportingAgencies') ?? [];
        $newAgencies = array_map('trim', explode(';', $data->supportingAgencies));
        $existingAgencies[$data->locale] = $newAgencies;

        static::updatePublicationAttribute($publication, 'supportingAgencies', $existingAgencies);
    }

    /**
     * Copy a publication cover image onto every locale that does not have one.
     */
    public static function syncCoverImagesForProcessedArticles(array $processedArticles): void
    {
        foreach ($processedArticles as $versions) {
            foreach ($versions as $localeData) {
                $firstLocaleData = reset($localeData);
                $publication = $firstLocaleData['publication'];
                $publicationId = $publication->getId();

                $serverId = Repo::submission()->get($publication->getData('submissionId'))->getData('contextId');
                $serverDao = CachedDaos::getJournalDao();
                $server = $serverDao->getById($serverId);
                if (!$server) {
                    continue;
                }
                $defaultLocale = $server->getPrimaryLocale();

                $coverImageSettings = DB::table('publication_settings')
                    ->where('publication_id', $publicationId)
                    ->where('setting_name', 'coverImage')
                    ->get();

                if ($coverImageSettings->isEmpty()) {
                    continue;
                }

                $coverImagesByLocale = [];
                foreach ($coverImageSettings as $setting) {
                    if (empty($setting->setting_value)) {
                        continue;
                    }

                    $coverImageData = json_decode($setting->setting_value, true);
                    if (!empty($coverImageData)) {
                        $coverImagesByLocale[$setting->locale] = $coverImageData;
                    }
                }

                if (empty($coverImagesByLocale)) {
                    continue;
                }

                $sourceCoverImage = null;

                if (isset($coverImagesByLocale[$defaultLocale])) {
                    $sourceCoverImage = $coverImagesByLocale[$defaultLocale];
                } else {
                    foreach ($coverImagesByLocale as $coverImageData) {
                        if (!empty($coverImageData) && isset($coverImageData['uploadName'])) {
                            $sourceCoverImage = $coverImageData;
                            break;
                        }
                    }
                }

                if (!$sourceCoverImage) {
                    continue;
                }

                $allPublicationLocales = DB::table('publication_settings')
                    ->where('publication_id', $publicationId)
                    ->whereNotNull('locale')
                    ->whereNot('locale', '')
                    ->distinct()
                    ->pluck('locale')
                    ->toArray();

                foreach ($allPublicationLocales as $locale) {
                    if (isset($coverImagesByLocale[$locale])) {
                        continue;
                    }

                    $reloadedPublication = Repo::publication()->get($publicationId);
                    if ($reloadedPublication) {
                        static::updatePublicationAttribute($reloadedPublication, 'coverImage', $sourceCoverImage, $locale);
                    }
                }
            }
        }
    }
}
