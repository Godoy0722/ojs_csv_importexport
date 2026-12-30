<?php

/**
 * @file plugins/importexport/csv/classes/commands/IssueCommand.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueCommand
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Handles the issue import when the user uses the issue command
 */

namespace APP\plugins\importexport\csv\classes\commands;

use APP\core\Application;
use APP\core\Services;
use APP\facades\Repo;
use APP\file\PublicFileManager;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedDaos;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\exceptions\CsvEncodingException;
use APP\plugins\importexport\csv\classes\exceptions\RowValidationException;
use APP\plugins\importexport\csv\classes\handlers\CSVFileHandler;
use APP\plugins\importexport\csv\classes\handlers\DryModeCurrentIssue;
use APP\plugins\importexport\csv\classes\handlers\DryModeReporter;
use APP\plugins\importexport\csv\classes\processors\ArticleSequenceProcessor;
use APP\plugins\importexport\csv\classes\processors\AuthorsProcessor;
use APP\plugins\importexport\csv\classes\processors\CategoriesProcessor;
use APP\plugins\importexport\csv\classes\processors\CurrentPublicationSelector;
use APP\plugins\importexport\csv\classes\processors\FundersProcessor;
use APP\plugins\importexport\csv\classes\processors\GalleyProcessor;
use APP\plugins\importexport\csv\classes\processors\HtmlGalleyProcessor;
use APP\plugins\importexport\csv\classes\processors\IssueProcessor;
use APP\plugins\importexport\csv\classes\processors\KeywordsProcessor;
use APP\plugins\importexport\csv\classes\processors\PublicationProcessor;
use APP\plugins\importexport\csv\classes\processors\SectionsProcessor;
use APP\plugins\importexport\csv\classes\processors\StatisticsProcessor;
use APP\plugins\importexport\csv\classes\processors\SubjectsProcessor;
use APP\plugins\importexport\csv\classes\processors\SubmissionFileProcessor;
use APP\plugins\importexport\csv\classes\processors\SubmissionProcessor;
use APP\plugins\importexport\csv\classes\validations\InvalidRowValidations;
use APP\plugins\importexport\csv\classes\validations\RequiredIssueHeaders;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\PKPString;
use PKP\file\FileManager;
use PKP\services\PKPFileService;
use PKP\user\User;

class IssueCommand
{
    /** Expected row size for a CSV based on the command passed as argument */
    private int $expectedRowSize;

    /** The folder containing all CSV files that the command must go through */
    private string $sourceDir;

    private int $processedRows;

    private int $failedRows;

    private PublicFileManager $publicFileManager;

    private FileManager $fileManager;

    private PKPFileService $fileService;

    private User $user;

    /**
     * The file directory array map used by the application.
     *
     * @var string[]
     */
    private array $dirNames;

    private string $format;

    private array $processedIssues;

    /** @var array<int, array<int, true>> issueId => [publicationId => true], in CSV row order */
    private array $importedPublicationIds;

    /**
     * Array to track processed articles by identifier, version, and locale
     * Structure: [
     *     'identifier' => [
     *         'version1' => [
     *             'locale1' => [
     *                 'data' => csv_row,
     *                 'publication' => Publication,
     *                 'submission' => Submission
     *             ],
     *             'locale2' => [
     *                 'data' => csv_row,
     *                 'publication' => Publication,
     *                 'submission' => Submission
     *             ]
     *         ],
     *         'version2' => [
     *             'locale1' => [
     *                 'data' => csv_row,
     *                 'publication' => Publication,
     *                 'submission' => Submission
     *             ]
     *         ]
     *     ]
     * ]
     *
     * @var array
     */
    private array $processedArticles;

    /** @var array<string,bool> Version identifiers whose base row failed in this run */
    private array $failedIdentifiers;

    /** @var array<string,bool> DOIs already accepted in this run, keyed by normalized DOI */
    private array $importedDois;

    /** @var array<string,array{journalPath: string, submissionId: int, publicationId: int}> Where each imported DOI belongs, keyed by DOI */
    private array $doiPublications;

    /** Validates the CSV files without persisting anything when true. */
    private bool $dryMode;

    private DryModeCurrentIssue $dryModeCurrentIssue;

    private ?string $currentJournalPath;

    public function __construct(string $sourceDir, User $user, bool $dryMode = false, ?string $currentJournalPath = null)
    {
        $this->expectedRowSize = count(RequiredIssueHeaders::$issueHeaders);
        $this->sourceDir = $sourceDir;
        $this->user = $user;
        $this->dryMode = $dryMode;
        $this->currentJournalPath = $currentJournalPath;
        $this->dryModeCurrentIssue = new DryModeCurrentIssue();
        $this->processedIssues = [];
        $this->importedPublicationIds = [];
        $this->processedArticles = [];
        $this->failedIdentifiers = [];
        $this->importedDois = [];
        $this->doiPublications = [];
    }

    public function run(): array
    {
        $totalFiles = 0;
        $totalPassed = 0;
        $totalFailed = 0;
        $results = [
            'filesProcessed' => 0,
            'totalRows' => 0,
            'successfulRows' => 0,
            'createdRows' => 0,
            'updatedRows' => 0,
            'failedRows' => 0,
            'perFile' => [],
        ];

        foreach (new \DirectoryIterator($this->sourceDir) as $fileInfo) {
            if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'csv') {
                continue;
            }

            $basename = $fileInfo->getBasename();

            // Skip invalid_*.csv files created by previous failed imports
            if (str_starts_with($basename, 'invalid_')) {
                continue;
            }

            $filePath = $fileInfo->getPathname();
            try {
                $file = CSVFileHandler::createReadableCSVFile($filePath);
            } catch (CsvEncodingException $e) {
                echo $e->getMessage() . "\n";
                $results['perFile'][] = [
                    'filename' => $basename,
                    'rows' => 0,
                    'successful' => 0,
                    'failed' => 1,
                    'errors' => [['row' => 0, 'reason' => $e->getMessage()]],
                    'invalidFile' => null,
                ];
                $results['filesProcessed']++;
                $results['failedRows']++;
                continue;
            }
            $invalidCsvFile = null;

            $this->processedRows = 0;
            $this->failedRows = 0;
            $fileFailedRows = [];

            if ($this->dryMode) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                DB::beginTransaction();
            }

            foreach ($file as $index => $fields) {
                if (!$index || empty(array_filter($fields))) {
                    continue; // Skip headers or end of file
                }

                ++$this->processedRows;

                DB::beginTransaction();
                try {
                    InvalidRowValidations::validateRowContainAllFields($fields, RequiredIssueHeaders::$issueHeaders);

                    $data = (object) array_combine(
                        RequiredIssueHeaders::$issueHeaders,
                        array_pad(array_map('trim', $fields), $this->expectedRowSize, null)
                    );

                    $data->resolvedStatus = InvalidRowValidations::resolveSubmissionStatus($data->submissionStatus ?? null);
                    $storedStatus = $this->storedStatusForExtraLocale($data);
                    if ($storedStatus !== null) {
                        $data->resolvedStatus = $storedStatus;
                    }
                    $rowIsPublished = (int) $data->resolvedStatus === Submission::STATUS_PUBLISHED;

                    if (
                        !empty($data->versionIdentifier)
                        && !empty($data->version)
                        && !isset($this->processedArticles[$data->versionIdentifier])
                        && isset($this->failedIdentifiers[$data->versionIdentifier])
                    ) {
                        throw new RowValidationException(__('plugins.importexport.csv.baseRowFailedForIdentifier', [
                            'identifier' => $data->versionIdentifier,
                        ]));
                    }

                    InvalidRowValidations::validateRowHasAllRequiredFields($data, function($row) {
                        return RequiredIssueHeaders::missingRequiredFields($row, $this->processedArticles);
                    });

                    InvalidRowValidations::validateAuthorEmails($data->authors ?? null);

                    InvalidRowValidations::validateArticleVersioningFields($data);

                    if (!empty($data->versionIdentifier)) {
                        InvalidRowValidations::validateNoDuplicateVersion($data, $this->processedArticles);
                    }

                    $hasIssueData = !empty(trim($data->issueTitle))
                                    || !empty(trim($data->issueVolume))
                                    || !empty(trim($data->issueNumber))
                                    || !empty(trim($data->issueYear));

                    if (empty($data->version) || (int)$data->version === 1) {
                        if (!$hasIssueData) {
                            throw new RowValidationException(__('plugins.importexport.csv.atLeastOneIssueFieldRequired'));
                        }
                    }

                    if ($rowIsPublished) {
                        $data->datePublished = InvalidRowValidations::validateDateFormat($data->datePublished ?? '', 'datePublished', true);
                        InvalidRowValidations::validateGalleyViews($data->galleyViews ?? null, $data->galleyLabels ?? null);
                        InvalidRowValidations::validatePublicationViews($data->articleViews ?? null, 'articleViews');
                    } else {
                        $data->dateSubmitted = InvalidRowValidations::submissionDateFromPublicationCell($data->datePublished ?? null);
                        $data->datePublished = null;
                        $data->articleViews = null;
                        $data->galleyViews = null;
                    }
                    $data->issuePublicationDate = InvalidRowValidations::validateDateFormat($data->issuePublicationDate ?? null, 'issuePublicationDate', false);

                    if ($data->funders) {
                        InvalidRowValidations::validateFunders($data->funders);
                    }

                    if ($data->suppFilenames) {
                        InvalidRowValidations::validateSupplementaryFiles(
                            $data->suppFilenames,
                            $data->suppLabels,
                            $this->sourceDir
                        );
                    }

                    if ($data->suppFilenames && !empty($data->suppDescriptions)) {
                        InvalidRowValidations::validateSupplementaryDescriptions(
                            $data->suppFilenames,
                            $data->suppLabels,
                            $data->suppDescriptions
                        );
                    }

                    if (!empty($data->submissionFiles)) {
                        InvalidRowValidations::validateSubmissionFiles($data->submissionFiles, $this->sourceDir);
                    }

                    if ($data->references) {
                        InvalidRowValidations::validateReferencesFile($data->references, $this->sourceDir);
                    }

                    if (!RequiredIssueHeaders::isMultiVersionOrLocale($data, $this->processedArticles)) {
                        InvalidRowValidations::validateSectionFields($data);
                    }

                    $fileUploadUser = $this->user;
                    $csvUser = null;
                    $usedDefaultUser = false;
                    if (!empty($data->username)) {
                        $csvUser = CachedEntities::getCachedUserByUsername($data->username);
                        if ($csvUser) {
                            $fileUploadUser = $csvUser;
                        } else {
                            $usedDefaultUser = true;
                        }
                    }
                    $hasValidCsvUser = !empty($data->username) && !$usedDefaultUser && isset($csvUser);

                    $journal = CachedEntities::getCachedJournal($data->journalPath);
                    $contextName = __('context.context');

                    InvalidRowValidations::validateJournalIsValid($journal, $data->journalPath);
                    if ($this->dryMode) {
                        $this->dryModeCurrentIssue->noteJournal((int) $journal->getId(), $data->journalPath);
                    }

                    InvalidRowValidations::validateDoiNotDuplicate(
                        $data->doi ?? null,
                        CachedEntities::getExistingDois($journal->getId()),
                        $this->importedDois
                    );

                    if ($this->currentJournalPath !== null && $data->journalPath !== $this->currentJournalPath) {
                        throw new RowValidationException(__('plugins.importexport.csv.contextPathMismatch', [
                            'contextColumn' => 'journalPath',
                            'context' => $contextName,
                            'csvContextPath' => $data->journalPath,
                            'currentContextPath' => $this->currentJournalPath,
                        ]));
                    }

                    InvalidRowValidations::validateJournalLocale($journal, $data->locale);

                    if ($data->galleyFilenames) {
                        InvalidRowValidations::validateArticleGalleys(
                            $data->galleyFilenames,
                            $data->galleyLabels,
                            $data->galleyLocales ?? '',
                            $this->sourceDir,
                            $journal
                        );
                    }

                    if ($data->htmlGalley) {
                        InvalidRowValidations::validateHtmlGalleys(
                            $data->htmlGalley,
                            $data->htmlGalleyLocale ?? '',
                            $this->sourceDir,
                            $journal
                        );
                    }

                    if ($data->issueGalleyFilenames) {
                        InvalidRowValidations::validateIssueGalleys($data->issueGalleyFilenames, $data->issueGalleyLabels, $this->sourceDir);
                    }

                    if ($data->issueCoverImage) {
                        InvalidRowValidations::validateCoverImageIsValid($data->issueCoverImage, $this->sourceDir);
                    }

                    // we need a Genre for the files.  Assume a key of SUBMISSION as a default.
                    $genreName = 'SUBMISSION';
                    $genreId = CachedEntities::getCachedGenreId($genreName, $journal->getId());

                    InvalidRowValidations::validateGenreIdValid($genreId, $genreName);

                    $userGroupId = CachedEntities::getCachedUserGroupId($data->journalPath, $journal->getId());

                    InvalidRowValidations::validateUserGroupId($userGroupId, $data->journalPath);

                    if ($data->funders) {
                        InvalidRowValidations::validateFundingPluginEnabled($data->funders, $journal->getId(), $contextName);
                        InvalidRowValidations::validateFundersCrossrefRegistry($data->funders, $journal->getId());
                    }

                    $this->initializeStaticVariables();

                    $coverImageUploadName = null;
                    if ($data->coverImageFilename) {
                        InvalidRowValidations::validateCoverImageIsValid($data->coverImageFilename, $this->sourceDir);

                        if (!$this->dryMode) {
                            $sanitizedCoverImageName = str_replace([' ', '_', ':'], '-', mb_strtolower($data->coverImageFilename));
                            $sanitizedCoverImageName = PKPString::regexp_replace('/[^a-z0-9\.\-]+/', '', $sanitizedCoverImageName);
                            $coverImageUploadName = uniqid() . '-' . basename($sanitizedCoverImageName);

                            $destFilePath = $this->publicFileManager->getContextFilesPath($journal->getId()) . '/' . $coverImageUploadName;
                            $srcFilePath = "{$this->sourceDir}/{$data->coverImageFilename}";
                            $bookCoverImageSaved = $this->fileManager->copyFile($srcFilePath, $destFilePath);

                            if (!$bookCoverImageSaved) {
                                throw new RowValidationException(__('plugins.importexport.csv.erroWhileSavingBookCoverImage', [
                                    'filename' => $data->coverImageFilename,
                                ]));
                            }
                        }
                    }

                    $existingSubmission = null; /** @var null|Submission */
                    $basePublication = null; /** @var null|Publication */
                    $isMultiLocaleImport = false;

                    if (
                        !empty($data->versionIdentifier)
                        && InvalidRowValidations::versionExistsInAnyLocale($data, $this->processedArticles)
                    ) {
                        $version = (int)$data->version;
                        $versionData = $this->processedArticles[$data->versionIdentifier][$version];

                        $firstLocaleData = reset($versionData);
                        $existingSubmission = $firstLocaleData['submission'];
                        $basePublication = $firstLocaleData['publication'];

                        if (!isset($versionData[$data->locale])) {
                            $isMultiLocaleImport = true;
                        }
                    } elseif (!empty($data->versionIdentifier) && isset($this->processedArticles[$data->versionIdentifier])) {
                        // Handle new version (not multi-locale)
                        $versions = $this->processedArticles[$data->versionIdentifier];
                        $lastVersion = end($versions);
                        $lastVersionData = reset($lastVersion);
                        $existingSubmission = $lastVersionData['submission'];
                        // Reload it: saving the tracked object removed its vocabularies.
                        $basePublication = Repo::publication()->get($lastVersionData['publication']->getId());
                    }

                    if ($isMultiLocaleImport) {
                        $submission = $existingSubmission;
                        $publication = $basePublication;

                        $publication = PublicationProcessor::processMultiLocalePublication($publication, $data);
                    } elseif ($existingSubmission && $basePublication) {
                        // New version import
                        $submission = $existingSubmission;
                        $publication = PublicationProcessor::createPublicationVersion($basePublication, $data);

                        $publication = PublicationProcessor::processVersionedPublication($publication, $data, $basePublication, $this->sourceDir);
                    } else {
                        // New submission import
                        $initialPublication = PublicationProcessor::createInitialPublication($data);
                        $submission = SubmissionProcessor::process($data, $initialPublication, $journal);
                        $publication = PublicationProcessor::process($submission, $data, $this->sourceDir);
                    }

                    InvalidRowValidations::validatePublicationWasSuccessfullyCreated($publication);

                    if (!$this->dryMode && $data->coverImageFilename) {
                        $publication = PublicationProcessor::updateCoverImage($publication, $data, $coverImageUploadName);
                    }

                    $galleyIds = [];
                    $galleyMetadata = [];
                    if (!$this->dryMode && $data->galleyFilenames) {
                        foreach (array_map('trim', explode(';', $data->galleyFilenames)) as $galleyFile) {
                            $galleyFileId = $this->saveSubmissionFile(
                                $galleyFile,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.errorWhileSavingSubmissionGalley',
                                ['galley' => $galleyFile]
                            );

                            $galleyIds[] = ['file' => $galleyFile, 'id' => $galleyFileId];
                        }

                        $galleyLabelsArray = array_map('trim', explode(';', $data->galleyLabels));
                        $galleyLocalesArray = InvalidRowValidations::resolveGalleyLocales(
                            $data->galleyLocales ?? null,
                            $data->galleyFilenames,
                            $data->locale
                        );
                        for($i = 0; $i < count($galleyLabelsArray); $i++) {
                            $galleyItem = $galleyIds[$i];
                            $galleyLabel = $galleyLabelsArray[$i];

                            $galleyMetadata[] = $this->handleGalley(
                                $galleyItem,
                                $data,
                                $submission->getId(),
                                $genreId,
                                $galleyLabel,
                                $publication->getId(),
                                $fileUploadUser,
                                null,
                                $galleyLocalesArray[$i] ?? null
                            );
                        }
                    } elseif (!$this->dryMode && $basePublication && !$isMultiLocaleImport) {
                        $this->cloneGalleysFromBasePublication($basePublication, $publication);
                    }

                    if (!$this->dryMode && $data->htmlGalley) {
                        $htmlGalleyFiles = array_values(array_filter(
                            array_map('trim', explode(';', $data->htmlGalley)),
                            fn(string $f) => $f !== ''
                        ));

                        $htmlFile = $htmlGalleyFiles[0];
                        $dependentFiles = array_slice($htmlGalleyFiles, 1);

                        $htmlFileId = $this->saveSubmissionFile(
                            $htmlFile,
                            $journal->getId(),
                            $submission,
                            'plugins.importexport.csv.errorWhileSavingHtmlGalley',
                            ['filename' => $htmlFile]
                        );

                        $htmlGalleyLocale = InvalidRowValidations::resolveHtmlGalleyLocale(
                            $data->htmlGalleyLocale ?? null,
                            $data->locale
                        );
                        $htmlGalleyMeta = $this->handleGalley(
                            ['file' => $htmlFile, 'id' => $htmlFileId],
                            $data,
                            $submission->getId(),
                            $genreId,
                            'HTML',
                            $publication->getId(),
                            $fileUploadUser,
                            null,
                            $htmlGalleyLocale
                        );

                        $galleyMetadata[] = $htmlGalleyMeta;

                        $submissionDir = sprintf($this->format, $journal->getId(), $submission->getId());

                        if (!empty($dependentFiles)) {
                            HtmlGalleyProcessor::createDependentFiles(
                                $dependentFiles,
                                $htmlGalleyMeta['submissionFileId'],
                                $this->sourceDir,
                                $submissionDir,
                                $data,
                                $submission->getId(),
                                $genreId,
                                $fileUploadUser,
                                $this->fileService
                            );
                        }
                    }

                    if (!$this->dryMode && !empty($data->submissionFiles)) {
                        foreach (array_map('trim', explode(';', $data->submissionFiles)) as $submissionFile) {
                            if ($submissionFile === '') {
                                continue;
                            }

                            $submissionFileId = $this->saveSubmissionFile(
                                $submissionFile,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.invalidGalleyFile',
                                ['filename' => $submissionFile]
                            );
                            SubmissionFileProcessor::processPrivate(
                                $data->locale,
                                $fileUploadUser->getId(),
                                $submission->getId(),
                                "{$this->sourceDir}/{$submissionFile}",
                                $genreId,
                                $submissionFileId
                            );
                        }
                    }

                    if ($rowIsPublished && !empty($data->articleViews) && (int)$data->articleViews > 0) {
                        StatisticsProcessor::insertSubmissionViews(
                            $submission->getId(),
                            $journal->getId(),
                            (int)$data->articleViews
                        );
                    }

                    if ($rowIsPublished && !$this->dryMode && !empty($data->galleyViews) && !empty($galleyMetadata)) {
                        $galleyViewsArray = explode(';', $data->galleyViews);
                        foreach ($galleyViewsArray as $idx => $views) {
                            $views = trim($views);
                            if ($views === '' || (int)$views === 0) {
                                continue;
                            }
                            if (isset($galleyMetadata[$idx])) {
                                $meta = $galleyMetadata[$idx];
                                StatisticsProcessor::insertGalleyViews(
                                    $submission->getId(),
                                    $journal->getId(),
                                    $meta['galleyId'],
                                    $meta['submissionFileId'],
                                    StatisticsProcessor::resolveFileType($meta['filename']),
                                    (int)$views
                                );
                            }
                        }
                    }

                    // Process supplementary files
                    if (!$this->dryMode && $data->suppFilenames) {
                        // Get supplementary genre for supplementary files
                        $genreDao = CachedDaos::getGenreDao();
                        $supplementaryGenres = $genreDao->getBySupplementaryAndContextId(true, $journal->getId())->toArray();
                        $suppGenreId = !empty($supplementaryGenres) ? $supplementaryGenres[0]->getId() : $genreId;
                        $suppDescriptionsArray = !empty($data->suppDescriptions)
                            ? array_map('trim', explode(';', $data->suppDescriptions))
                            : [];
                        $suppIds = [];

                        foreach (array_map('trim', explode(';', $data->suppFilenames)) as $suppFile) {
                            $suppFileId = $this->saveSubmissionFile(
                                $suppFile,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.errorWhileSavingSupplementaryFile',
                                ['file' => $suppFile]
                            );

                            $suppIds[] = ['file' => $suppFile, 'id' => $suppFileId];
                        }

                        $suppLabelsArray = array_map('trim', explode(';', $data->suppLabels));
                        for($i = 0; $i < count($suppLabelsArray); $i++) {
                            $suppItem = $suppIds[$i];
                            $suppLabel = $suppLabelsArray[$i];
                            $suppDescription = $suppDescriptionsArray[$i] ?? null;

                            $this->handleGalley(
                                $suppItem,
                                $data,
                                $submission->getId(),
                                $suppGenreId,
                                $suppLabel,
                                $publication->getId(),
                                $fileUploadUser,
                                $suppDescription
                            );
                        }
                    }

                    if ($isMultiLocaleImport) {
                        if ($hasValidCsvUser) {
                            AuthorsProcessor::updateUsernameAuthorLocale($csvUser, $publication, $data->locale);
                        }
                        AuthorsProcessor::processMultiLocale($data, $journal->getContactEmail(), $submission->getId(), $publication, $userGroupId);
                        KeywordsProcessor::processMultiLocale($data, $publication->getId());
                        SubjectsProcessor::processMultiLocale($data, $publication->getId());
                        // Saving a publication rewrites the vocabularies it holds, so take the ones just saved.
                        $publication = Repo::publication()->get($publication->getId());
                        FundersProcessor::processMultiLocale($data, $submission, $journal->getId());
                        PublicationProcessor::processSupportingAgenciesMultiLocale($data, $publication);
                    } else {
                        $usernameAuthorAdded = false;
                        if ($hasValidCsvUser && (!empty($data->authors) || is_null($basePublication))) {
                            AuthorsProcessor::addAuthorFromUser($csvUser, $submission, $publication, $journal, $userGroupId);
                            $usernameAuthorAdded = true;
                        }

                        AuthorsProcessor::process($data, $journal->getContactEmail(), $submission->getId(), $publication, $userGroupId, $basePublication, $usernameAuthorAdded ? $csvUser : null);
                        KeywordsProcessor::process($data, $publication->getId(), $basePublication);
                        SubjectsProcessor::process($data, $publication->getId(), $basePublication);
                        FundersProcessor::process($data, $submission, $journal->getId(), $basePublication);
                        PublicationProcessor::processSupportingAgencies($data, $publication, $basePublication);
                    }

                    if (
                        ((!empty($data->version) && (int) $data->version === 1) || empty($data->version))
                        && $data->coverage
                    ) {
                        PublicationProcessor::updateCoverage($publication, $data->coverage, $data->locale);
                    }

                    if ($isMultiLocaleImport && $data->coverage) {
                        PublicationProcessor::updateCoverage($publication, $data->coverage, $data->locale);
                    }

                    $section = SectionsProcessor::process($data, $journal->getId(), $basePublication);
                    if ($section) {
                        PublicationProcessor::updateSectionId($publication, $section->getId());
                    }

                    // An extra locale stays in the issue of the article it translates,
                    // even when its issue title is translated.
                    $baseIssueId = $isMultiLocaleImport ? (int) $publication->getData('issueId') : 0;
                    $existingIssue = $baseIssueId
                        ? CachedEntities::getCachedIssueById($baseIssueId, $journal->getId())
                        : CachedEntities::getCachedIssue($data, $journal->getId());
                    $createdByImport = $existingIssue === null;
                    $issueIsPublished = $rowIsPublished || ($existingIssue !== null && (bool) $existingIssue->getPublished());
                    $issue = $baseIssueId && $existingIssue
                        ? $existingIssue
                        : IssueProcessor::process($journal->getId(), $data, $basePublication, $issueIsPublished);
                    if ($isMultiLocaleImport) {
                        $issue = IssueProcessor::processMultiLocale($issue, $data);
                    }

                    if (!$this->dryMode) {
                        IssueProcessor::processGalleys($issue, $data, $this->sourceDir);
                        IssueProcessor::processCoverImage($issue, $data, $journal->getId(), $this->sourceDir);
                    }

                    PublicationProcessor::updateIssueId($publication, $issue->getId());

                    if ($data->categories || $basePublication) {
                        if ($isMultiLocaleImport) {
                            CategoriesProcessor::processMultiLocale($data->categories, $data->locale, $journal->getId(), $publication->getId());
                        } elseif ($existingSubmission && $basePublication) {
                            CategoriesProcessor::processForVersion($data->categories, $data->locale, $journal->getId(), $publication->getId(), $basePublication);
                        } else {
                            CategoriesProcessor::process($data->categories, $data->locale, $journal->getId(), $publication->getId());
                        }
                    }

                    $issueKey = $journal->getId() . '_' . $issue->getId();
                    if (!isset($this->processedIssues[$issueKey])) {
                        $this->processedIssues[$issueKey] = [
                            'issue' => $issue,
                            'journalId' => $journal->getId(),
                            'data' => $data
                        ];
                    } else {
                        // Keep the latest instance: later edits through an older one would drop
                        // settings added since, such as another locale's title or cover image.
                        $this->processedIssues[$issueKey]['issue'] = $issue;
                    }

                    if (!empty($data->versionIdentifier)) {
                        $this->trackProcessedArticle($data, $submission, $publication);
                    }

                    if (!empty(trim($data->doi ?? ''))) {
                        $normalizedDoi = InvalidRowValidations::normalizeVorDoi($data->doi);
                        if ($normalizedDoi !== null) {
                            $this->importedDois[$normalizedDoi] = true;
                        }
                    }

                    $this->trackDoiPublication($data, $journal->getPath(), $submission, $publication);

                    DB::commit();
                    $this->importedPublicationIds[$issue->getId()][$publication->getId()] = true;

                    if ($this->dryMode) {
                        $this->dryModeCurrentIssue->remember($issue, (int) $journal->getId(), $createdByImport);
                    }
                } catch (RowValidationException $e) {
                    DB::rollBack();
                    $failedIdentifier = isset($fields[2]) ? trim((string) $fields[2]) : '';
                    if ($failedIdentifier !== '') {
                        $this->failedIdentifiers[$failedIdentifier] = true;
                    }

                    if (is_null($invalidCsvFile)) {
                        $invalidCsvFile = CSVFileHandler::createCSVFileInvalidRows(
                            $this->sourceDir,
                            "invalid_{$basename}",
                            RequiredIssueHeaders::$issueHeaders
                        );
                    }

                    CSVFileHandler::processFailedRow(
                        $invalidCsvFile,
                        $fields,
                        $this->expectedRowSize,
                        $e->getMessage(),
                        $this->failedRows
                    );
                    $fileFailedRows[] = ['row' => $this->processedRows + 1, 'reason' => $e->getMessage()];

                    continue;
                } catch (\Throwable $e) {
                    DB::rollBack();
                    $failedIdentifier = isset($fields[2]) ? trim((string) $fields[2]) : '';
                    if ($failedIdentifier !== '') {
                        $this->failedIdentifiers[$failedIdentifier] = true;
                    }

                    if (is_null($invalidCsvFile)) {
                        $invalidCsvFile = CSVFileHandler::createCSVFileInvalidRows(
                            $this->sourceDir,
                            "invalid_{$basename}",
                            RequiredIssueHeaders::$issueHeaders
                        );
                    }

                    $message = __('plugins.importexport.csv.rowImportFailed', ['message' => $e->getMessage()]);

                    CSVFileHandler::processFailedRow(
                        $invalidCsvFile,
                        $fields,
                        $this->expectedRowSize,
                        $message,
                        $this->failedRows
                    );
                    $fileFailedRows[] = ['row' => $this->processedRows + 1, 'reason' => $message];

                    continue;
                }
            }

            $totalFailed += $this->failedRows;

            if ($this->dryMode) {
                $passed = $this->processedRows - $this->failedRows;
                DryModeReporter::printFileHeader($basename);
                if (!empty($fileFailedRows)) {
                    DryModeReporter::printTableHeader();
                    foreach ($fileFailedRows as $failedRow) {
                        DryModeReporter::printFailedRow($failedRow['row'], $failedRow['reason']);
                    }
                }
                DryModeReporter::printFileSummary($passed, $this->failedRows, $this->processedRows);
                $totalFiles++;
                $totalPassed += $passed;

                DB::rollBack();
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
                CachedEntities::reset();
                $this->processedIssues = [];
                $this->processedArticles = [];
                $this->failedIdentifiers = [];
            }

            echo __('plugins.importexport.csv.submissionFileProcessFinished', [
                'filename' => $fileInfo->getFilename(),
                'processedRows' => $this->processedRows,
                'failedRows' => $this->failedRows,
            ]) . "\n";

            $successful = $this->processedRows - $this->failedRows;
            $invalidFilename = "invalid_{$basename}";
            $results['perFile'][] = [
                'filename' => $basename,
                'rows' => $this->processedRows,
                'successful' => $successful,
                'created' => $successful,
                'updated' => 0,
                'failed' => $this->failedRows,
                'errors' => $fileFailedRows,
                'invalidFile' => ($this->failedRows > 0 && is_file($this->sourceDir . '/' . $invalidFilename))
                    ? $invalidFilename
                    : null,
            ];
            $results['filesProcessed']++;
            $results['totalRows'] += $this->processedRows;
            $results['successfulRows'] += $successful;
            $results['createdRows'] += $successful;
            $results['failedRows'] += $this->failedRows;
        }

        if ($this->dryMode) {
            DryModeReporter::printGrandTotal($totalFiles, $totalPassed, $totalFailed);
            $results['currentIssues'] = $this->dryModeCurrentIssue->reports($this->currentJournalPath);
            DryModeReporter::printCurrentIssues(array_column($results['currentIssues'], 'message'));
            $results['doiUrlCount'] = count($this->doiPublications);
            echo ($this->doiPublications
                ? __('plugins.importexport.csv.doiUrlFile.dryMode', ['directory' => $this->sourceDir, 'count' => $results['doiUrlCount']])
                : __('plugins.importexport.csv.doiUrlFile.dryModeNone')) . "\n";

            $results['exitCode'] = $totalFailed > 0 ? 1 : 0;
            return $results;
        }

        PublicationProcessor::syncCoverImagesForProcessedArticles($this->processedArticles);
        $this->setCurrentVersionsForProcessedArticles();
        ArticleSequenceProcessor::apply($this->importedPublicationIds);

        IssueProcessor::fillMissingIssueDates($this->processedIssues);
        IssueProcessor::reorderImportedIssues($this->processedIssues);

        $this->rebuildSearchIndexForImportedJournals();

        $results['doiUrlCount'] = count($this->doiPublications);
        $results['doiUrlFile'] = $this->doiPublications ? $this->writeDoiUrlFile() : null;
        echo match (true) {
            !$this->doiPublications => __('plugins.importexport.csv.doiUrlFile.none'),
            !$results['doiUrlFile'] => __('plugins.importexport.csv.doiUrlFile.notWritable', ['directory' => $this->sourceDir]),
            default => __('plugins.importexport.csv.doiUrlFile.created', ['filePath' => $this->sourceDir . '/' . $results['doiUrlFile'], 'count' => $results['doiUrlCount']]),
        } . "\n";

        $results['exitCode'] = $results['failedRows'] > 0 ? 1 : 0;
        return $results;
    }

    /** Insert static data that will be used for the submission processing */
    private function initializeStaticVariables(): void
    {
        $this->dirNames ??= Application::getFileDirectories();
        $this->format ??= trim($this->dirNames['context'], '/') . '/%d/' . trim($this->dirNames['submission'], '/') . '/%d';
        $this->fileManager ??= new FileManager();
        $this->publicFileManager ??= new PublicFileManager();
        $this->fileService ??= Services::get('file');
    }

    /**
     * Save a submission file. If an error occurred, the method will delete the submission already saved.
     *
     * @throws RowValidationException
     */
    private function saveSubmissionFile(
        string $filePath,
        int $journalId,
        Submission $submission,
        string $errorKey,
        array $errorParams = []
    ): ?int
    {
        try {
            $extension = $this->fileManager->parseFileExtension($filePath);
            $submissionDir = sprintf($this->format, $journalId, $submission->getId());
            $completePath = "{$this->sourceDir}/{$filePath}";

            return $this->fileService->add($completePath, $submissionDir . '/' . uniqid() . '.' . $extension);
        } catch (\Exception $e) {
            Repo::submission()->delete($submission);

            $errorParams['message'] = $e->getMessage();
            throw new RowValidationException(__($errorKey, $errorParams));
        }
    }

    /** Process data for the galley submission file and galley into the database. */
    private function handleGalley(
        array $item,
        object $data,
        int $submissionId,
        int $genreId,
        string $label,
        int $publicationId,
        User $fileUploadUser,
        ?string $description = null,
        ?string $locale = null
    ): array
    {
        $galleyCompletePath = "{$this->sourceDir}/{$item['file']}";
        $galleyExtension = $this->fileManager->parseFileExtension($galleyCompletePath);
        $locale = $locale ?? $data->locale;

        $submissionFile = SubmissionFileProcessor::process(
            $locale,
            $fileUploadUser->getId(),
            $submissionId,
            $galleyCompletePath,
            $genreId,
            $item['id'],
            $description
        );

        $galleyId = GalleyProcessor::process($submissionFile->getId(), $data, $label, $publicationId, $galleyExtension, $locale);
        SubmissionFileProcessor::updateAssocInfo($submissionFile, $galleyId);

        return [
            'galleyId' => $galleyId,
            'submissionFileId' => $submissionFile->getId(),
            'filename' => $item['file'],
        ];
    }

    /**
    * Tracks a processed article for version management
    */
    private function trackProcessedArticle(object $data, Submission $submission, Publication $publication): void
    {
        $identifier = $data->versionIdentifier;
        $version = (int)$data->version;
        $locale = $data->locale;

        if (!isset($this->processedArticles[$identifier])) {
            $this->processedArticles[$identifier] = [];
        }

        if (!isset($this->processedArticles[$identifier][$version])) {
            $this->processedArticles[$identifier][$version] = [];
        }

        $this->processedArticles[$identifier][$version][$locale] = [
            'data' => $data,
            'submission' => $submission,
            'publication' => $publication
        ];
    }

    /**
     * Remembers the article version an imported DOI belongs to, for the DOI URL file.
     * The import stores the CSV value in publication_settings, so that is the DOI to list.
     */
    private function trackDoiPublication(object $data, string $journalPath, Submission $submission, Publication $publication): void
    {
        $doi = trim($data->doi ?? '');
        if ($doi === '') {
            return;
        }

        $this->doiPublications[$doi] = [
            'journalPath' => $journalPath,
            'submissionId' => $submission->getId(),
            'publicationId' => $publication->getId(),
        ];
    }

    /**
     * Points a DOI at the page of the version it belongs to, so older versions get their own
     * version page. The host comes from the web request, or from base_url in config.inc.php
     * on the command line.
     */
    private function articleUrl(string $journalPath, Submission $submission, int $publicationId): string
    {
        $path = [$submission->getBestId()];
        if ($publicationId !== $submission->getData('currentPublicationId')) {
            array_push($path, 'version', $publicationId);
        }

        $request = Application::get()->getRequest();
        $dispatcher = $request->getDispatcher() ?? Application::get()->getDispatcher();
        return $dispatcher->url($request, Application::ROUTE_PAGE, $journalPath, 'article', 'view', $path);
    }

    /**
     * Writes one "DOI,URL" line per DOI next to the imported CSV files. The .txt extension
     * keeps the next import from reading it as an issues CSV.
     *
     * @return string|null The file name, or null when the directory is not writable
     */
    private function writeDoiUrlFile(): ?string
    {
        if (!is_writable($this->sourceDir)) {
            return null;
        }

        $fileName = 'doi_urls_' . date('Y-m-d_His') . '.txt';
        $file = fopen($this->sourceDir . '/' . $fileName, 'w');
        foreach ($this->doiPublications as $doi => $doiPublication) {
            $submission = Repo::submission()->get($doiPublication['submissionId']);
            $url = $this->articleUrl($doiPublication['journalPath'], $submission, $doiPublication['publicationId']);
            fputcsv($file, [$doi, $url], escape: '');
        }
        fclose($file);
        return $fileName;
    }

    /**
     * Imported articles are never published through Repo::publication()->publish(), so OJS does not
     * index them. Do what tools/rebuildSearchIndex.php does, once for each journal that received rows.
     */
    private function rebuildSearchIndexForImportedJournals(): void
    {
        $journalIds = array_unique(array_column($this->processedIssues, 'journalId'));
        $searchIndex = Application::getSubmissionSearchIndex();
        foreach ($journalIds as $journalId) {
            $searchIndex->rebuildIndex(true, Application::getContextDAO()->getById($journalId));
        }
    }

    /**
    * Set the highest version as current for each processed article identifier
    */
   private function setCurrentVersionsForProcessedArticles(): void
   {
        foreach ($this->processedArticles as $versions) {
            CurrentPublicationSelector::apply($versions);
        }
    }

    /**
     * A later locale row keeps the status stored by the first row of that version.
     */
    private function storedStatusForExtraLocale(object $data): ?int
    {
        if (empty($data->versionIdentifier) || empty($data->version)) {
            return null;
        }

        $version = (int) $data->version;
        $locales = $this->processedArticles[$data->versionIdentifier][$version] ?? null;
        if (!is_array($locales) || isset($locales[$data->locale])) {
            return null;
        }

        $first = reset($locales);
        $publication = $first['publication'] ?? null;
        if (!$publication instanceof Publication) {
            return null;
        }

        return (int) $publication->getData('status');
    }

    /**
     * Clone galleys from base publication to versioned publication
     */
    private function cloneGalleysFromBasePublication(Publication $basePublication, Publication $newPublication): void
    {
        $baseGalleys = Repo::galley()->getCollector()
            ->filterByPublicationIds([$basePublication->getId()])
            ->getMany()
            ->toArray();

        if (empty($baseGalleys)) {
            return;
        }

        foreach ($baseGalleys as $baseGalley) {
            $newGalley = clone $baseGalley;
            $newGalley->setData('id', null);
            $newGalley->setData('publicationId', $newPublication->getId());

            // Clone the submission file associated with the galley
            $baseSubmissionFileId = $baseGalley->getData('submissionFileId');
            if ($baseSubmissionFileId) {
                $baseSubmissionFile = Repo::submissionFile()->get($baseSubmissionFileId);
                if ($baseSubmissionFile) {
                    $newSubmissionFile = clone $baseSubmissionFile;
                    $newSubmissionFile->setData('id', null);
                    $newSubmissionFileId = Repo::submissionFile()->add($newSubmissionFile);
                    $newGalley->setData('submissionFileId', $newSubmissionFileId);
                }
            }

            $newGalleyId = Repo::galley()->add($newGalley);

            // Update the submission file's assoc info to point to the new galley
            if (isset($newSubmissionFileId)) {
                $newSubmissionFile = Repo::submissionFile()->get($newSubmissionFileId);
                if ($newSubmissionFile) {
                    SubmissionFileProcessor::updateAssocInfo($newSubmissionFile, $newGalleyId);
                }
            }
        }
    }
}
