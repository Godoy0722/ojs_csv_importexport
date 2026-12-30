<?php

/**
 * @file plugins/importexport/csv/classes/validations/InvalidRowValidations.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class InvalidRowValidations
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Class to validate all necessary requirements for a CSV row to be valid
 */

namespace APP\plugins\importexport\csv\classes\validations;

use APP\journal\Journal;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\exceptions\RowValidationException;
use APP\submission\Submission;
use APP\plugins\importexport\csv\classes\processors\AuthorsProcessor;
use APP\plugins\importexport\csv\classes\processors\FundersProcessor;
use APP\publication\Publication;
use APP\subscription\SubscriptionType;
use PKP\validation\ValidatorEmail;

class InvalidRowValidations
{

    /** @var string[] */
    static array $coverImageAllowedTypes = ['gif', 'jpg', 'png', 'webp'];

    /**
     * Validates that a resolved file path stays within the source directory.
     *
     * @throws RowValidationException
     */
    public static function validatePathWithinSourceDir(string $filename, string $sourceDir): string
    {
        $resolvedSourceDir = realpath($sourceDir);
        if ($resolvedSourceDir === false) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidSourceDir'));
        }

        $hasNullByte = str_contains($filename, "\0");
        $hasTraversal = preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $filename) === 1;
        $isAbsolute = preg_match('#^([a-zA-Z]:)?[\\\\/]#', $filename) === 1;

        if ($hasNullByte || $hasTraversal || $isAbsolute) {
            throw new RowValidationException(__('plugins.importexport.csv.filePathEscapesSourceDir', ['filename' => $filename]));
        }

        $candidatePath = "{$resolvedSourceDir}/{$filename}";
        $resolvedPath = realpath($candidatePath);

        if ($resolvedPath !== false && !str_starts_with($resolvedPath, $resolvedSourceDir . DIRECTORY_SEPARATOR)) {
            throw new RowValidationException(__('plugins.importexport.csv.filePathEscapesSourceDir', ['filename' => $filename]));
        }

        return $resolvedPath !== false ? $resolvedPath : $candidatePath;
    }

    /**
     * Words only. An empty cell is published.
     *
     * @throws RowValidationException
     */
    public static function resolveSubmissionStatus(?string $status): int
    {
        $status = strtolower(trim((string) $status));

        return match ($status) {
            '', 'published' => Submission::STATUS_PUBLISHED,
            'queued' => Submission::STATUS_QUEUED,
            'scheduled' => Submission::STATUS_SCHEDULED,
            default => throw new RowValidationException(__('plugins.importexport.csv.invalidSubmissionStatus')),
        };
    }

    /**
     * A published row keeps a valid publication date. A queued or scheduled row
     * stores no publication date. A filled cell on those rows is kept separately
     * as the submission date.
     *
     * @throws RowValidationException
     */
    public static function normalizePublicationDate(int $status, ?string $date): ?string
    {
        if ($status !== Submission::STATUS_PUBLISHED) {
            return null;
        }

        return static::validateDateFormat($date ?? '', 'datePublished', true);
    }

    /**
     * Validates the publication date and the view counts, which only a published row stores.
     * On a queued or scheduled row, the date becomes the submission date and the view counts are ignored.
     *
     * @throws RowValidationException
     */
    public static function validateDateAndViews(object $data): void
    {
        $status = (int) $data->resolvedStatus;
        $csvDate = $data->datePublished ?? null;
        $data->datePublished = static::normalizePublicationDate($status, $csvDate);

        if ($status !== Submission::STATUS_PUBLISHED) {
            $data->dateSubmitted = static::submissionDateFromPublicationCell($csvDate);
            $data->articleViews = null;
            $data->galleyViews = null;
            return;
        }

        static::validateGalleyViews($data->galleyViews ?? null, $data->galleyLabels ?? null);
        static::validatePublicationViews($data->articleViews ?? null, 'articleViews');
    }

    /**
     * The datePublished cell of a queued or scheduled row, used only as dateSubmitted.
     *
     * @throws RowValidationException
     */
    public static function submissionDateFromPublicationCell(?string $date): ?string
    {
        return static::validateDateFormat($date, 'datePublished', false);
    }

    /**
     * Private submission files, separated by semicolons.
     *
     * @throws RowValidationException
     */
    public static function validateSubmissionFiles(string $filenames, string $sourceDir): void
    {
        foreach (array_map('trim', explode(';', $filenames)) as $filename) {
            if ($filename === '') {
                continue;
            }

            static::validatePathWithinSourceDir($filename, $sourceDir);
            if (!is_readable("{$sourceDir}/{$filename}")) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidSubmissionFile', ['filename' => $filename]));
            }
        }
    }

    /**
     * Validates whether the CSV row has the same number of columns as the header list for this import type.
     *
     * @throws RowValidationException
     */
    public static function validateRowContainAllFields(array $fields, array $expectedHeaders): void
    {
        $fieldCount = count($fields);
        $expectedSize = count($expectedHeaders);

        if ($fieldCount < $expectedSize) {
            throw new RowValidationException(__('plugins.importexport.csv.rowDoesntContainAllFields', [
                'count' => $fieldCount,
                'expected' => $expectedSize,
            ]));
        }

        if ($fieldCount > $expectedSize) {
            throw new RowValidationException(__('plugins.importexport.csv.rowContainsTooManyFields', [
                'count' => $fieldCount,
                'expected' => $expectedSize,
            ]));
        }
    }

    /**
     * Validates whether the CSV row contains all required fields.
     *
     * @throws RowValidationException
     */
    public static function validateRowHasAllRequiredFields(object $data, callable $requiredFieldsValidation): void
    {
        $missingFields = $requiredFieldsValidation($data);

        if ($missingFields !== []) {
            throw new RowValidationException(__('plugins.importexport.csv.verifyRequiredFieldsForThisRow', [
                'fields' => implode(', ', $missingFields),
            ]));
        }
    }

    /**
     * Validates the article cover image.
     *
     * @throws RowValidationException
     */
    public static function validateCoverImageIsValid(string $coverImageFilename, string $sourceDir): void
    {
        static::validatePathWithinSourceDir($coverImageFilename, $sourceDir);
        $articleCoverImagePath = "{$sourceDir}/{$coverImageFilename}";

        if (!is_readable($articleCoverImagePath)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidBookCoverImage', [
                'filename' => $coverImageFilename,
            ]));
        }

        $coverImgExtension = pathinfo(mb_strtolower($coverImageFilename), PATHINFO_EXTENSION);

        if (!in_array($coverImgExtension, static::$coverImageAllowedTypes)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidFileExtension', [
                'filename' => $coverImageFilename,
                'extension' => $coverImgExtension,
            ]));
        }
    }

    /**
     * Perform all necessary validations for article galleys.
     *
     * @throws RowValidationException
     */
    public static function validateArticleGalleys(string $galleyFilenames, string $galleyLabels, ?string $galleyLocales, string $sourceDir, Journal $journal): void
    {
        $galleyFilenamesArray = array_map('trim', explode(';', $galleyFilenames));
        $galleyLabelsArray = array_map('trim', explode(';', $galleyLabels));

        if (count($galleyFilenamesArray) !== count($galleyLabelsArray)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfLabelsAndGalleys', [
                'fileCount' => count($galleyFilenamesArray),
                'labelCount' => count($galleyLabelsArray),
            ]));
        }

        if (trim((string) $galleyLocales) !== '') {
            $galleyLocalesArray = array_map('trim', explode(';', $galleyLocales));

            if (count($galleyFilenamesArray) !== count($galleyLocalesArray)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfLocalesAndGalleys', [
                    'fileCount' => count($galleyFilenamesArray),
                    'localeCount' => count($galleyLocalesArray),
                ]));
            }

            foreach($galleyLocalesArray as $galleyLocale) {
                static::validateJournalLocale($journal, $galleyLocale);
            }
        }

        foreach($galleyFilenamesArray as $galleyFilename) {
            static::validatePathWithinSourceDir($galleyFilename, $sourceDir);
            $galleyPath = "{$sourceDir}/{$galleyFilename}";
            if (!is_readable($galleyPath)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidGalleyFile', ['filename' => $galleyFilename]));
            }
        }
    }

    /**
     * Locales aligned with galleyFilenames. An empty galleyLocales value repeats the row locale.
     *
     * @return string[]
     */
    public static function resolveGalleyLocales(?string $galleyLocales, string $galleyFilenames, string $locale): array
    {
        $galleyFilenamesArray = array_map('trim', explode(';', $galleyFilenames));

        if (trim((string) $galleyLocales) === '') {
            return array_fill(0, count($galleyFilenamesArray), $locale);
        }

        return array_map('trim', explode(';', $galleyLocales));
    }

    /**
     * Perform all necessary validations for HTML galleys.
     *
     * @throws RowValidationException
     */
    public static function validateHtmlGalleys(?string $htmlGalley, ?string $htmlGalleyLocale, string $sourceDir, Journal $journal): void
    {
        if (empty(trim($htmlGalley ?? ''))) {
            return;
        }

        $htmlGalleyFiles = array_filter(array_map('trim', explode(';', $htmlGalley)), fn($f) => $f !== '');

        if (empty($htmlGalleyFiles)) {
            return;
        }

        $firstFile = $htmlGalleyFiles[0];
        $firstExtension = mb_strtolower(pathinfo($firstFile, PATHINFO_EXTENSION));

        if (!in_array($firstExtension, ['html', 'htm'])) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidHtmlGalleyFirstFile', ['filename' => $firstFile]));
        }

        if (trim((string) $htmlGalleyLocale) !== '') {
            $htmlGalleyLocales = array_map('trim', explode(';', $htmlGalleyLocale));

            if (count($htmlGalleyLocales) !== 1) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfLocalesAndHtmlGalleys', [
                    'count' => count($htmlGalleyLocales),
                ]));
            }

            static::validateJournalLocale($journal, $htmlGalleyLocales[0]);
        }

        foreach ($htmlGalleyFiles as $file) {
            static::validatePathWithinSourceDir($file, $sourceDir);
            $filePath = "{$sourceDir}/{$file}";
            if (!is_readable($filePath)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidHtmlGalleyFile', ['filename' => $file]));
            }
        }
    }

    /**
     * Locale for the HTML galley. An empty value uses the row locale.
     * Dependent files are not galleys and do not receive their own locale.
     */
    public static function resolveHtmlGalleyLocale(?string $htmlGalleyLocale, string $locale): string
    {
        if (trim((string) $htmlGalleyLocale) === '') {
            return $locale;
        }

        return trim(explode(';', $htmlGalleyLocale)[0]);
    }

    /**
     * Perform all necessary validations for supplementary files.
     *
     * @throws RowValidationException
     */
    public static function validateSupplementaryFiles(string $suppFilenames, string $suppLabels, string $sourceDir): void
    {
        $suppFilenamesArray = array_map('trim', explode(';', $suppFilenames));
        $suppLabelsArray = array_map('trim', explode(';', $suppLabels));

        if (count($suppFilenamesArray) !== count($suppLabelsArray)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfLabelsAndSupplementaryFiles', [
                'fileCount' => count($suppFilenamesArray),
                'labelCount' => count($suppLabelsArray),
            ]));
        }

        foreach($suppFilenamesArray as $suppFilename) {
            static::validatePathWithinSourceDir($suppFilename, $sourceDir);
            $suppPath = "{$sourceDir}/{$suppFilename}";
            if (!is_readable($suppPath)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidSupplementaryFile', ['filename' => $suppFilename]));
            }
        }
    }

    /**
     * Validates the supplementary descriptions count.
     *
     * @throws RowValidationException
     */
    public static function validateSupplementaryDescriptions(string $suppFilenames, string $suppLabels, ?string $suppDescriptions): void
    {
        if (empty($suppDescriptions)) {
            return; // descriptions are optional
        }

        $suppFilenamesArray = array_map('trim', explode(';', $suppFilenames));
        $suppLabelsArray = array_map('trim', explode(';', $suppLabels));
        $suppDescriptionsArray = array_map('trim', explode(';', $suppDescriptions));

        if (
            count($suppDescriptionsArray) !== count($suppFilenamesArray) ||
            count($suppDescriptionsArray) !== count($suppLabelsArray)
        ) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfDescriptionsAndSupplementaryFiles', [
                'descriptionCount' => count($suppDescriptionsArray),
                'fileCount' => count($suppFilenamesArray),
            ]));
        }
    }

    /**
     * Validates whether the journal is valid for the CSV row.
     *
     * @throws RowValidationException
     */
    public static function validateJournalIsValid(?Journal $journal, string $journalPath): void
    {
        if (!$journal) {
            throw new RowValidationException(__('plugins.importexport.csv.unknownJournal', ['journalPath' => $journalPath]));
        }
    }

    /**
     * Validates if the journal supports the locale provided in the CSV row.
     *
     * @throws RowValidationException
     */
    public static function validateJournalLocale(Journal $journal, string $locale): void
    {
        $supportedLocales = $journal->getSupportedSubmissionLocales();
        if (!is_array($supportedLocales) || count($supportedLocales) < 1) {
            $supportedLocales = [$journal->getPrimaryLocale()];
        }

        if (!in_array($locale, $supportedLocales)) {
            throw new RowValidationException(__('plugins.importexport.csv.unknownLocale', ['locale' => $locale]));
        }
    }

    /**
     * Validates if a genre exists for the name provided in the CSV row.
     *
     * @throws RowValidationException
     */
    public static function validateGenreIdValid(?int $genreId, string $genreName): void
    {
        if (!$genreId) {
            throw new RowValidationException(__('plugins.importexport.csv.noGenre', ['genreName' => $genreName]));
        }
    }

    /**
     * Validates if the user group ID is valid.
     *
     * @throws RowValidationException
     */
    public static function validateUserGroupId(?int $userGroupId, string $journalPath): void
    {
        if (!$userGroupId) {
            throw new RowValidationException(__('plugins.importexport.csv.noAuthorGroup', ['journal' => $journalPath]));
        }
    }

    /**
     * Validates if all user groups are valid.
     *
     * @throws RowValidationException
     */
    public static function validateAllUserGroupsAreValid(array $roles, int $journalId, string $locale): void
    {
        $userGroups = CachedEntities::getCachedUserGroupsByJournalId($journalId);

        foreach ($roles as $role) {
            $matchingGroups = array_filter($userGroups, function($userGroup) use ($role, $locale) {
                return mb_strtolower($userGroup->getName($locale)) === mb_strtolower($role);
            });

            if (count($matchingGroups) === 0) {
                throw new RowValidationException(__('plugins.importexport.csv.roleDoesntExist', ['role' => $role]));
            }
        }
    }

    /**
     * Validates the email of a user row.
     *
     * @throws RowValidationException
     */
    public static function validateEmail(string $email): void
    {
        if (!(new ValidatorEmail())->isValid($email)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidEmail', ['email' => $email]));
        }
    }

    /**
     * Validates whether a user already exists with the given username.
     *
     * @throws RowValidationException
     */
    public static function validateUserAlreadyExistsWithThisUsername(string $username): void
    {
        $existingUserByUsername = CachedEntities::getCachedUserByUsername($username);
        if (!is_null($existingUserByUsername)) {
            throw new RowValidationException(__('plugins.importexport.csv.userAlreadyExistsWithUsername', ['username' => $username]));
        }
    }

    /**
     * Issue galleys need one non-empty label per file, and every file must exist in the source directory.
     *
     * @throws RowValidationException
     */
    public static function validateIssueGalleys(string $issueGalleyFilenames, ?string $issueGalleyLabels, string $sourceDir): void
    {
        $filenames = array_map('trim', explode(';', $issueGalleyFilenames));
        $labels = array_map('trim', explode(';', (string) $issueGalleyLabels));

        if (count($filenames) !== count($labels) || in_array('', $labels, true)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfIssueGalleyLabels', [
                'fileCount' => count($filenames),
                'labelCount' => count(array_filter($labels, fn (string $label) => $label !== '')),
            ]));
        }

        foreach ($filenames as $filename) {
            self::validatePathWithinSourceDir($filename, $sourceDir);
            if (!is_readable("{$sourceDir}/{$filename}")) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidIssueGalleyFile', ['filename' => $filename]));
            }
        }
    }

    /**
     * Validates that subscription fields are all provided when any one is present.
     *
     * @throws RowValidationException
     */
    public static function validateSubscriptionFields(object $data): void
    {
        $missingSubscriptionFields = RequiredUserHeaders::missingSubscriptionFields($data);
        if ($missingSubscriptionFields !== []) {
            throw new RowValidationException(__('plugins.importexport.csv.missingSubscriptionFields', [
                'email' => $data->email,
                'fields' => implode(', ', $missingSubscriptionFields),
            ]));
        }
    }

    /**
     * Validates if the subscription dates are valid.
     *
     * @throws RowValidationException
     */
    public static function validateSubscriptionDates(string $startDate, string $endDate, ?string $dateFormat = 'Y-m-d'): void
    {
        $startDateObj = \DateTime::createFromFormat($dateFormat, $startDate);
        if (!$startDateObj) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidStartDate', ['date' => $startDate]));
        }

        $endDateObj = \DateTime::createFromFormat($dateFormat, $endDate);
        if (!$endDateObj) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidEndDate', ['date' => $endDate]));
        }

        if ($endDateObj <= $startDateObj) {
            throw new RowValidationException(__('plugins.importexport.csv.endDateBeforeStartDate'));
        }
    }

    /**
     * Validates if the subscription type is valid.
     *
     * @throws RowValidationException
     */
    public static function validateSubscriptionType(?SubscriptionType $subscriptionType, int $subscriptionTypeId): void
    {
        if (!$subscriptionType) {
            throw new RowValidationException(__('plugins.importexport.csv.subscriptionTypeDoesntExist', ['subscriptionTypeId' => $subscriptionTypeId]));
        }
    }

    /**
     * Validates article versioning fields.
     *
     * @throws RowValidationException
     */
    public static function validateArticleVersioningFields(object $data): void
    {
        if (!empty($data->versionIdentifier) && empty($data->version)) {
            throw new RowValidationException(__('plugins.importexport.csv.versionRequiredWhenIdentifierProvided'));
        }

        if (!empty($data->version)) {
            if (!is_numeric($data->version) || (int)$data->version < 1) {
                throw new RowValidationException(__('plugins.importexport.csv.versionMustBePositiveInteger'));
            }
        }
    }

    /**
     * Validates that no duplicate version exists for the same article identifier,
     * version, and locale combination in the current import session.
     *
     * @throws RowValidationException
     */
    public static function validateNoDuplicateVersion(object $data, array $processedArticles): void
    {
        $identifier = $data->versionIdentifier;
        $version = (int)$data->version;
        $locale = $data->locale;

        if (isset($processedArticles[$identifier][$version][$locale])) {
            throw new RowValidationException(__('plugins.importexport.csv.duplicateArticleVersionLocaleFound', [
                'identifier' => $identifier,
                'version' => $version,
                'locale' => $locale
            ]));
        }
    }

    /**
     * Checks if a version exists in any locale (used for multi-locale imports)
     */
    public static function versionExistsInAnyLocale(object $data, array $processedArticles): bool
    {
        $identifier = $data->versionIdentifier;
        $version = (int)$data->version;

        return isset($processedArticles[$identifier][$version]) &&
               !empty($processedArticles[$identifier][$version]);
    }

    /**
     * Validates the references file.
     *
     * @throws RowValidationException
     */
    public static function validateReferencesFile(?string $referencesFilename, string $sourceDir): void
    {
        if (empty($referencesFilename)) {
            return; // References file is optional
        }

        static::validatePathWithinSourceDir($referencesFilename, $sourceDir);
        $referencesFilePath = "{$sourceDir}/{$referencesFilename}";

        if (!is_readable($referencesFilePath)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidReferencesFile', ['filename' => $referencesFilename]));
        }

        $extension = pathinfo(mb_strtolower($referencesFilename), PATHINFO_EXTENSION);
        if ($extension !== 'txt') {
            throw new RowValidationException(__('plugins.importexport.csv.invalidReferencesFileExtension'));
        }
    }

    /**
     * Validates the galleyViews field.
     *
     * @throws RowValidationException
     */
    public static function validateGalleyViews(?string $galleyViews, ?string $galleyLabels): void
    {
        if (empty($galleyViews)) {
            return;
        }

        if (empty($galleyLabels)) {
            throw new RowValidationException(__('plugins.importexport.csv.galleyViewsWithoutGalleys'));
        }

        $galleyViewsArray = array_map('trim', explode(';', $galleyViews));
        $galleyLabelsArray = array_map('trim', explode(';', $galleyLabels));

        if (count($galleyViewsArray) !== count($galleyLabelsArray)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidNumberOfGalleyViews'));
        }

        foreach ($galleyViewsArray as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            if (!ctype_digit($value)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidGalleyViewValue', ['value' => $value]));
            }
        }
    }

    /**
     * Validates the publicationViews field. Must be empty or a non-negative integer.
     *
     * @throws RowValidationException
     */
    public static function validatePublicationViews(?string $submissionViews, string $fieldName): void
    {
        if (empty($submissionViews)) {
            return;
        }

        if (!ctype_digit($submissionViews)) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidSubmissionViews', ['fieldName' => $fieldName]));
        }
    }

    /**
     * Validates the funders string format.
     *
     * @throws RowValidationException
     */
    public static function validateFunders(?string $fundersString): void
    {
        if (empty($fundersString)) {
            return;
        }

        $fundersArray = array_map('trim', explode(';', $fundersString));

        foreach ($fundersArray as $index => $funderString) {
            if (empty($funderString)) {
                continue;
            }

            $funderParts = array_map('trim', explode(',', $funderString));
            $funderName = $funderParts[0] ?? '';

            if (empty($funderName)) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidFunderFormat', ['index' => $index + 1]));
            }
        }
    }

    /**
     * Validates that the Funding plugin is enabled when funders data is provided.
     *
     * @throws RowValidationException
     */
    public static function validateFundingPluginEnabled(?string $fundersString, int $contextId, string $contextMessage): void
    {
        if (empty($fundersString)) {
            return;
        }

        if (!FundersProcessor::isFundingPluginEnabled($contextId)) {
            throw new RowValidationException(__('plugins.importexport.csv.fundingPluginNotEnabled', ['context' => $contextMessage]));
        }
    }

    /**
     * Validates that all funders have valid Crossref registry identifications.
     *
     * @throws RowValidationException
     */
    public static function validateFundersCrossrefRegistry(?string $fundersString, int $contextId): void
    {
        if (empty($fundersString)) {
            return;
        }

        if (!FundersProcessor::isCrossrefValidationEnabled($contextId)) {
            return;
        }

        $fundersArray = array_map('trim', explode(';', $fundersString));

        foreach ($fundersArray as $index => $funderString) {
            if (empty($funderString)) {
                continue;
            }

            $funderParts = array_map('trim', explode(',', $funderString));
            $funderName = $funderParts[0] ?? '';
            $funderIdentification = $funderParts[1] ?? '';

            if (empty($funderName)) {
                continue;
            }

            if (!empty($funderIdentification)) {
                $hasCrossrefDoi = preg_match('/https?:\/\/(dx\.)?doi\.org\/10\.13039\//i', $funderIdentification);
                if (!$hasCrossrefDoi) {
                    throw new RowValidationException(__('plugins.importexport.csv.funderNotInCrossrefRegistry', [
                        'funderName' => $funderName,
                        'index' => $index + 1,
                    ]));
                }
            } else {
                throw new RowValidationException(__('plugins.importexport.csv.funderMissingCrossrefId', [
                    'funderName' => $funderName,
                    'index' => $index + 1,
                ]));
            }
        }
    }

    /**
     * Validates that the row identifies a section.
     * sectionTitle and sectionAbbrev form a group: at least one of them must be filled.
     *
     * @throws RowValidationException
     */
    public static function validateSectionFields(object $data): void
    {
        $sectionTitle = trim($data->sectionTitle ?? '');
        $sectionAbbrev = trim($data->sectionAbbrev ?? '');

        if ($sectionTitle === '' && $sectionAbbrev === '') {
            throw new RowValidationException(__('plugins.importexport.csv.incompleteSectionFields'));
        }
    }

    /**
     * Validates if the publication was successfully retrieved or created.
     *
     * @throws RowValidationException
     */
    public static function validatePublicationWasSuccessfullyCreated(?Publication $publication): void
    {
        if (!$publication) {
            throw new RowValidationException(__('plugins.importexport.csv.errorWhileCreatingPublication'));
        }
    }

    /**
     * Accepts Y-m-d, or d/m/Y which is converted to Y-m-d.
     * Empty values pass only when the field is optional.
     *
     * @throws RowValidationException
     */
    public static function validateDateFormat(?string $date, string $fieldName, bool $required = true): ?string
    {
        $date = trim((string) $date);

        if ($date === '') {
            if ($required) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidDateFormat', ['fieldName' => $fieldName]));
            }

            return null;
        }

        $normalized = static::convertCsvDate($date);
        if ($normalized === null) {
            throw new RowValidationException(__('plugins.importexport.csv.invalidDateFormat', ['fieldName' => $fieldName]));
        }

        return $normalized;
    }

    /**
     * Converts a CSV date to Y-m-d. Accepts Y-m-d and d/m/Y.
     */
    private static function convertCsvDate(string $date): ?string
    {
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            $dateObj = \DateTime::createFromFormat('!' . $format, $date);
            $errors = \DateTime::getLastErrors();
            $hasErrors = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);

            if ($dateObj && !$hasErrors) {
                return $dateObj->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * Normalizes a DOI to the https://doi.org/ URL form.
     */
    public static function normalizeVorDoi(?string $vorDoi): ?string
    {
        if (empty($vorDoi)) {
            return null;
        }

        $vorDoi = trim($vorDoi);

        if (preg_match('/^https?:\/\/(dx\.)?doi\.org\/10\.\d{4,}(\.\d+)*\/\S+$/i', $vorDoi)) {
            return preg_replace('/^https?:\/\/(dx\.)?doi\.org\//i', 'https://doi.org/', $vorDoi);
        }

        if (preg_match('/^doi:(10\.\d{4,}(\.\d+)*\/\S+)$/i', $vorDoi, $matches)) {
            return 'https://doi.org/' . $matches[1];
        }

        if (preg_match('/^10\.\d{4,}(\.\d+)*\/\S+$/', $vorDoi)) {
            return 'https://doi.org/' . $vorDoi;
        }

        return null;
    }

    /**
     * Rejects a DOI that already exists in the journal or earlier in this import.
     * Empty DOIs and values that cannot be normalized are ignored.
     *
     * @param array<string,bool> $existingDois
     * @param array<string,bool> $importedDois
     *
     * @throws RowValidationException
     */
    public static function validateDoiNotDuplicate(?string $doi, array $existingDois, array $importedDois): void
    {
        if (empty(trim($doi ?? ''))) {
            return;
        }

        $normalized = static::normalizeVorDoi($doi);
        if ($normalized === null) {
            return;
        }

        if (isset($importedDois[$normalized]) || isset($existingDois[$normalized])) {
            throw new RowValidationException(__('plugins.importexport.csv.duplicateDoi', ['doi' => $doi]));
        }
    }

    /**
     * Validates captured author emails (third subfield). Empty emails are allowed
     * and later fall back to the journal contact email.
     *
     * Uses the same PKP ValidatorEmail / email_or_localhost rule as author forms
     * and the author schema.
     *
     * @throws RowValidationException
     */
    public static function validateAuthorEmails(?string $authors): void
    {
        if ($authors === null || trim($authors) === '') {
            return;
        }

        $emailValidator = new ValidatorEmail();

        foreach (AuthorsProcessor::splitAuthorEntries($authors) as $index => $authorString) {
            if (trim($authorString) === '') {
                continue;
            }

            $parts = AuthorsProcessor::parseAuthorSubfields($authorString);
            $capturedEmail = $parts['emailAddress'];

            if ($capturedEmail === '') {
                continue;
            }

            if (!$emailValidator->isValid($capturedEmail)) {
                $authorName = trim($parts['givenName'] . ' ' . $parts['familyName']);

                throw new RowValidationException(__('plugins.importexport.csv.invalidAuthorEmail', [
                    'email' => $capturedEmail,
                    'authorName' => $authorName !== '' ? $authorName : (string) ($index + 1),
                    'authorIndex' => $index + 1,
                ]));
            }
        }
    }
}
