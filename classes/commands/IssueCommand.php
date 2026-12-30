<?php

/**
 * @file plugins/importexport/csv/classes/commands/IssueCommand.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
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
use APP\facades\Repo;
use APP\file\PublicFileManager;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedDaos;
use APP\plugins\importexport\csv\classes\handlers\DryModeCurrentIssue;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\shared\processors\CurrentPublicationSelector;
use APP\plugins\importexport\csv\classes\processors\ArticleSequenceProcessor;
use APP\plugins\importexport\csv\classes\processors\GalleyProcessor;
use APP\plugins\importexport\csv\classes\processors\IssueProcessor;
use APP\plugins\importexport\csv\classes\processors\PublicationProcessor;
use APP\plugins\importexport\csv\classes\processors\SectionsProcessor;
use APP\plugins\importexport\csv\classes\processors\SubmissionProcessor;
use APP\plugins\importexport\csv\classes\validations\InvalidRowValidations;
use APP\plugins\importexport\csv\classes\validations\RequiredIssueHeaders;
use APP\plugins\importexport\csv\shared\exceptions\CsvEncodingException;
use APP\plugins\importexport\csv\shared\exceptions\RowValidationException;
use APP\plugins\importexport\csv\shared\handlers\CSVFileHandler;
use APP\plugins\importexport\csv\shared\handlers\DryModeReporter;
use APP\plugins\importexport\csv\shared\processors\AuthorsProcessor;
use APP\plugins\importexport\csv\shared\processors\CategoriesProcessor;
use APP\plugins\importexport\csv\shared\processors\FundersProcessor;
use APP\plugins\importexport\csv\shared\processors\KeywordsProcessor;
use APP\plugins\importexport\csv\shared\processors\StatisticsProcessor;
use APP\plugins\importexport\csv\shared\processors\SubjectsProcessor;
use APP\plugins\importexport\csv\shared\processors\HtmlGalleyProcessor;
use APP\plugins\importexport\csv\shared\processors\SubmissionFileProcessor;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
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

    /** @var array Track failed identifiers for cascaded failure detection */
    private array $failedIdentifiers;

    /** @var array<string,bool> DOIs imported during this run for deduplication */
    private array $importedDois;

    /** @var array<string,array{journalPath: string, submissionId: int, publicationId: int}> Where each imported DOI belongs, keyed by DOI */
    private array $doiPublications;

    private bool $dryMode;

    /** @var string|null Current journal path from GUI context. When set, rows with a different journalPath are rejected. */
    private ?string $currentJournalPath;

    private DryModeCurrentIssue $dryModeCurrentIssue;

    public function __construct(string $sourceDir, User $user, bool $dryMode = false, ?string $currentJournalPath = null)
    {
        $this->expectedRowSize = count(RequiredIssueHeaders::$issueHeaders);
        $this->sourceDir = $sourceDir;
        $this->user = $user;
        $this->dryMode = $dryMode;
        $this->currentJournalPath = $currentJournalPath;
        $this->processedIssues = [];
        $this->importedPublicationIds = [];
        $this->processedArticles = [];
        $this->failedIdentifiers = [];
        $this->importedDois = [];
        $this->doiPublications = [];
        $this->dryModeCurrentIssue = new DryModeCurrentIssue();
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

            if (is_null($file)) {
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
                    InvalidRowValidations::validateRowContainAllFields($fields, $this->expectedRowSize);

                    $data = (object) array_combine(
                        RequiredIssueHeaders::$issueHeaders,
                        array_pad(array_map('trim', $fields), $this->expectedRowSize, null)
                    );

                    $data->resolvedStatus = InvalidRowValidations::resolveSubmissionStatus($data->submissionStatus ?? null);
                    $storedStatus = $this->storedStatusForExtraLocale($data);
                    if ($storedStatus !== null) {
                        $data->resolvedStatus = $storedStatus;
                    }

                    if (
                        !empty($data->versionIdentifier)
                        && !empty($data->version)
                        && !isset($this->processedArticles[$data->versionIdentifier])
                        && isset($this->failedIdentifiers[$data->versionIdentifier])
                    ) {
                        throw new RowValidationException(
                            __('plugins.importexport.csv.baseRowFailedForIdentifier', [
                                'identifier' => $data->versionIdentifier,
                            ])
                        );
                    }

                    InvalidRowValidations::validateRowHasAllRequiredFieldsCommons($data, function ($row) {
                        return RequiredIssueHeaders::missingRequiredFields($row, $this->processedArticles);
                    });

                    InvalidRowValidations::validateContextVersioningFields($data);
                    InvalidRowValidations::validateAuthors($data->authors ?? null);

                    if (!empty($data->versionIdentifier)) {
                        InvalidRowValidations::validateNoDuplicateVersion($data, $this->processedArticles);
                    }

                    $hasIssueData = !empty(trim($data->issueTitle))
                                    || !empty(trim($data->issueVolume))
                                    || !empty(trim($data->issueNumber))
                                    || !empty(trim($data->issueYear));

                    if (empty($data->version) || (!empty($data->version) && (int)$data->version === 1)) {
                        if (!$hasIssueData) {
                            throw new RowValidationException(__('plugins.importexport.csv.atLeastOneIssueFieldRequired'));
                        }
                    }

                    // Subsequent versions and locales inherit the section from the base row.
                    if (!RequiredIssueHeaders::isMultiVersionOrLocale($data, $this->processedArticles)) {
                        InvalidRowValidations::validateSectionFields($data);
                    }

                    $rowIsPublished = (int) $data->resolvedStatus === Submission::STATUS_PUBLISHED;
                    if ($rowIsPublished) {
                        InvalidRowValidations::validateGalleyViews($data->galleyViews ?? null, $data->galleyLabels ?? null);
                        InvalidRowValidations::validatePublicationViews($data->articleViews ?? null, 'articleViews');
                    } else {
                        $data->articleViews = null;
                        $data->galleyViews = null;
                        $data->dateSubmitted = InvalidRowValidations::submissionDateFromPublicationCell($data->datePublished ?? null);
                    }
                    $data->datePublished = InvalidRowValidations::normalizePublicationDate(
                        (int) $data->resolvedStatus,
                        $data->datePublished ?? null
                    );
                    $data->issuePublicationDate = InvalidRowValidations::validateDateFormat($data->issuePublicationDate ?? null, 'issuePublicationDate', false);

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

                    if (!empty(trim((string) ($data->submissionFiles ?? '')))) {
                        InvalidRowValidations::validateSubmissionFiles($data->submissionFiles, $this->sourceDir);
                    }

                    if ($data->references) {
                        InvalidRowValidations::validateReferencesFile($data->references, $this->sourceDir);
                    }

                    if ($data->funders) {
                        InvalidRowValidations::validateFunders($data->funders);
                    }

                    $fileUploadUser = $this->user;
                    $csvUser = null;
                    $usedDefaultUser = false;
                    if (!empty($data->username)) {
                        $csvUser = CachedEntities::getCachedUserByUsername($data->username, true);
                        $csvUser ? $fileUploadUser = $csvUser : $usedDefaultUser = true;
                    }
                    $hasValidCsvUser = !empty($data->username) && !$usedDefaultUser && isset($csvUser);

                    $journal = CachedEntities::getCachedJournal($data->journalPath);
                    $contextName = __('context.context');

                    InvalidRowValidations::validateContextIsValid($journal, $data->journalPath, $contextName);
                    if ($this->dryMode) {
                        $this->dryModeCurrentIssue->noteJournal((int) $journal->getId(), $data->journalPath);
                    }

                    $existingDois = CachedEntities::getExistingDois($journal->getId());

                    if ($this->currentJournalPath !== null && $data->journalPath !== $this->currentJournalPath) {
                        throw new RowValidationException(
                            __('plugins.importexport.csv.contextPathMismatch', [
                                'contextColumn' => 'journalPath',
                                'context' => $contextName,
                                'csvContextPath' => $data->journalPath,
                                'currentContextPath' => $this->currentJournalPath,
                            ])
                        );
                    }
                    InvalidRowValidations::validateContextLocale($journal, $data->locale, $contextName);

                    if ($data->galleyFilenames) {
                        InvalidRowValidations::validatePublicationGalleys(
                            $data->galleyFilenames,
                            $data->galleyLabels,
                            $data->galleyLocales ?? '',
                            $this->sourceDir,
                            $journal,
                            $contextName
                        );
                    }

                    if ($data->htmlGalley) {
                        InvalidRowValidations::validateHtmlGalleys(
                            $data->htmlGalley,
                            $data->htmlGalleyLocale ?? '',
                            $this->sourceDir,
                            $journal,
                            $contextName
                        );
                    }

                    if ($data->issueGalleyFilenames) {
                        InvalidRowValidations::validateIssueGalleys($data->issueGalleyFilenames, $data->issueGalleyLabels, $this->sourceDir);
                    }

                    if ($data->issueCoverImage) {
                        InvalidRowValidations::validateCoverImageIsValid($data->issueCoverImage, $this->sourceDir);
                    }

                    $genreName = 'SUBMISSION';
                    $genreId = CachedEntities::getCachedGenreId($genreName, $journal->getId());

                    InvalidRowValidations::validateGenreIdValid($genreId, $genreName);

                    $userGroupId = CachedEntities::getCachedAuthorUserGroupId($data->journalPath, $journal->getId());

                    InvalidRowValidations::validateUserGroupId($userGroupId, $data->journalPath, $contextName);

                    if ($data->funders) {
                        InvalidRowValidations::validateFundingPluginEnabled($data->funders, $journal->getId(), $contextName);
                        InvalidRowValidations::validateFundersCrossrefRegistry($data->funders, $journal->getId());
                    }

                    InvalidRowValidations::validateDoiNotDuplicate(
                        $data->doi ?? null,
                        $existingDois,
                        $this->importedDois
                    );

                    $this->initializeStaticVariables();

                    $coverImageUploadName = null;
                    if ($data->coverImageFilename) {
                        InvalidRowValidations::validateCoverImageIsValid($data->coverImageFilename, $this->sourceDir);

                        if (!$this->dryMode) {
                            $sanitizedCoverImageName = str_replace([' ', '_', ':'], '-', mb_strtolower($data->coverImageFilename));
                            $sanitizedCoverImageName = preg_replace('/[^a-z0-9\.\-]+/', '', $sanitizedCoverImageName);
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

                    if (!empty($data->versionIdentifier) &&
                        InvalidRowValidations::versionExistsInAnyLocale($data, $this->processedArticles)) {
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
                        // Reload it: the tracked object lacks its vocabularies and the texts of the locales added after it.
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
                        $publication = PublicationProcessor::process($submission, $data, $journal, $this->sourceDir);
                    }

                    if (!$publication) {
                        throw new RowValidationException(__('plugins.importexport.csv.errorWhileCreatingPublication'));
                    }

                    if (!$this->dryMode && $data->coverImageFilename) {
                        PublicationProcessor::updateCoverImage($publication, $data, $coverImageUploadName);
                    }

                    if (!$this->dryMode && $existingSubmission && $basePublication && !$data->galleyFilenames) {
                        GalleyProcessor::copyGalleysFromBasePublication(
                            $basePublication,
                            $publication,
                            $this->fileManager,
                            $this->format,
                            $this->fileService
                        );
                    }

                    // Array to store each galley ID to its respective galley file
                    $galleyIds = [];
                    $galleyMetadata = [];
                    if (!$this->dryMode && $data->galleyFilenames) {
                        foreach (array_map('trim', explode(';', $data->galleyFilenames)) as $galleyFile) {
                            $galleyFileId = $this->saveSubmissionFile(
                                $galleyFile,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.errorWhileSavingSubmissionGalley',
                                ['galley' => $galleyFile],
                            );

                            if (is_null($galleyFileId)) {
                                foreach($galleyIds as $galleyItem) {
                                    $this->fileService->delete($galleyItem['id']);
                                }

                                continue;
                            }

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
                            ['filename' => $htmlFile],
                        );

                        if (is_null($htmlFileId)) {
                            foreach ($galleyIds as $galleyItem) {
                                $this->fileService->delete($galleyItem['id']);
                            }
                            continue;
                        }

                        $htmlGalleyLabel = 'HTML';
                        $htmlGalleyLocale = InvalidRowValidations::resolveHtmlGalleyLocale(
                            $data->htmlGalleyLocale ?? null,
                            $data->locale
                        );
                        $htmlGalleyMeta = $this->handleGalley(
                            ['file' => $htmlFile, 'id' => $htmlFileId],
                            $data,
                            $submission->getId(),
                            $genreId,
                            $htmlGalleyLabel,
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

                    if (!$this->dryMode && $data->suppFilenames) {
                        $genreDao = CachedDaos::getGenreDao();
                        $supplementaryGenres = $genreDao->getBySupplementaryAndContextId(true, $journal->getId())->toArray();
                        $suppGenreId = !empty($supplementaryGenres) ? $supplementaryGenres[0]->getId() : $genreId;
                        $suppIds = [];

                        foreach (array_map('trim', explode(';', $data->suppFilenames)) as $suppFile) {
                            $suppFileId = $this->saveSubmissionFile(
                                $suppFile,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.errorWhileSavingSupplementaryFile',
                                ['file' => $suppFile],
                            );

                            if (is_null($suppFileId)) {
                                foreach($galleyIds as $galleyItem) {
                                    $this->fileService->delete($galleyItem['id']);
                                }

                                foreach($suppIds as $suppItem) {
                                    $this->fileService->delete($suppItem['id']);
                                }

                                continue;
                            }

                            $suppIds[] = ['file' => $suppFile, 'id' => $suppFileId];
                        }

                        $suppDescriptionsArray = !empty($data->suppDescriptions)
                            ? array_map('trim', explode(';', $data->suppDescriptions))
                            : [];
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

                    if (!$this->dryMode && !empty(trim((string) ($data->submissionFiles ?? '')))) {
                        foreach (array_map('trim', explode(';', $data->submissionFiles)) as $submissionFilename) {
                            if ($submissionFilename === '') {
                                continue;
                            }

                            $privateFileId = $this->saveSubmissionFile(
                                $submissionFilename,
                                $journal->getId(),
                                $submission,
                                'plugins.importexport.csv.invalidGalleyFile',
                                ['filename' => $submissionFilename],
                            );

                            SubmissionFileProcessor::processPrivate(
                                $data->locale,
                                $fileUploadUser->getId(),
                                $submission->getId(),
                                "{$this->sourceDir}/{$submissionFilename}",
                                $genreId,
                                $privateFileId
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

                    if ($isMultiLocaleImport) {
                        // For multi-locale imports, update existing publication with new locale data
                        if ($hasValidCsvUser) {
                            AuthorsProcessor::updateUsernameAuthorLocale($csvUser, $publication, $data->locale);
                        }
                        AuthorsProcessor::processMultiLocale($data, $journal->getContactEmail(), $submission->getId(), $publication, $userGroupId);
                        KeywordsProcessor::processMultiLocale($data, $publication);
                        SubjectsProcessor::processMultiLocale($data, $publication);
                        FundersProcessor::processMultiLocale($data, $submission, $journal->getId());
                        PublicationProcessor::processSupportingAgenciesMultiLocale($data, $publication);
                    } else {
                        $usernameAuthorAdded = false;
                        if ($hasValidCsvUser && (!empty($data->authors) || is_null($basePublication))) {
                            AuthorsProcessor::addAuthorFromUser($csvUser, $submission, $publication, $journal, $userGroupId);
                            $usernameAuthorAdded = true;
                        }

                        AuthorsProcessor::process($data, $journal->getContactEmail(), $submission->getId(), $publication, $userGroupId, $basePublication, $usernameAuthorAdded ? $csvUser : null);
                        KeywordsProcessor::process($data, $publication, $basePublication);
                        SubjectsProcessor::process($data, $publication, $basePublication);
                        FundersProcessor::process($data, $submission, $journal->getId(), $basePublication);
                        PublicationProcessor::processSupportingAgencies($data, $publication, $basePublication);
                    }

                    if (
                        ((!empty($data->version) && (int) $data->version === 1) || empty($data->version))
                        && $data->coverage
                    ) {
                        PublicationProcessor::updateCoverage($publication, $data->coverage, $data->locale);
                    }

                    SectionsProcessor::process($data, $journal->getId(), $publication, $basePublication);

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
                        : IssueProcessor::process($journal->getId(), $data, $issueIsPublished);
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

                    // Refresh publication to retrieve all its data correctly
                    $publication = Repo::publication()->get($publication->getId());

                    if (!empty($data->versionIdentifier)) {
                        $this->trackProcessedArticle($data, $submission, $publication);
                    }

                    DB::commit();

                    $this->importedPublicationIds[$issue->getId()][$publication->getId()] = true;

                    if ($this->dryMode) {
                        $this->dryModeCurrentIssue->remember($issue, (int) $journal->getId(), $createdByImport);
                    }

                    if (!empty(trim($data->doi ?? ''))) {
                        $normalizedDoi = InvalidRowValidations::normalizeVorDoi($data->doi);
                        if ($normalizedDoi !== null) {
                            $this->importedDois[$normalizedDoi] = true;
                        }
                    }

                    $this->trackDoiPublication($data, $journal->getPath(), $submission, $publication);
                } catch (RowValidationException $e) {
                    DB::rollBack();
                    $failedIdentifier = $fields[2] ?? null;
                    if (!empty($failedIdentifier)) {
                        $this->failedIdentifiers[$failedIdentifier] = true;
                    }

                    if (is_null($invalidCsvFile)) {
                        $invalidCsvFile = CSVFileHandler::createCSVFileInvalidRows(
                            $this->sourceDir,
                            "invalid_{$basename}",
                            RequiredIssueHeaders::$issueHeaders
                        );
                        if (is_null($invalidCsvFile)) {
                            continue 2;
                        }
                    }

                    CSVFileHandler::processFailedRow(
                        $invalidCsvFile,
                        $fields,
                        $this->expectedRowSize,
                        $e->getMessage(),
                        $this->failedRows
                    );
                    if ($this->dryMode) {
                        $fileFailedRows[] = ['row' => $this->processedRows + 1, 'reason' => $e->getMessage()];
                    }

                    continue;
                } catch (\Throwable $e) {
                    DB::rollBack();

                    $failedIdentifier = $fields[2] ?? null;
                    if (!empty($failedIdentifier)) {
                        $this->failedIdentifiers[$failedIdentifier] = true;
                    }

                    if (is_null($invalidCsvFile)) {
                        $invalidCsvFile = CSVFileHandler::createCSVFileInvalidRows(
                            $this->sourceDir,
                            "invalid_{$basename}",
                            RequiredIssueHeaders::$issueHeaders
                        );
                        if (is_null($invalidCsvFile)) {
                            continue 2;
                        }
                    }

                    $message = __('plugins.importexport.csv.rowImportFailed', ['message' => $e->getMessage()]);

                    CSVFileHandler::processFailedRow(
                        $invalidCsvFile,
                        $fields,
                        $this->expectedRowSize,
                        $message,
                        $this->failedRows
                    );
                    if ($this->dryMode) {
                        $fileFailedRows[] = ['row' => $this->processedRows + 1, 'reason' => $message];
                    }

                    continue;
                }
            }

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
                $totalFailed += $this->failedRows;

                DB::rollBack();
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
                CachedEntities::reset();
                $this->processedArticles = [];
                $this->failedIdentifiers = [];
            }

            echo __('plugins.importexport.csv.submissionFileProcessFinished', [
                'filename' => $fileInfo->getFilename(),
                'processedRows' => $this->processedRows,
                'failedRows' => $this->failedRows,
            ]) . "\n";

            $fileResult = [
                'filename' => $basename,
                'rows' => $this->processedRows,
                'successful' => $this->processedRows - $this->failedRows,
                'failed' => $this->failedRows,
                'errors' => $fileFailedRows,
                'invalidFile' => $this->failedRows > 0 ? "invalid_{$basename}" : null,
            ];
            $results['perFile'][] = $fileResult;
            $results['filesProcessed']++;
            $results['totalRows'] += $this->processedRows;
            $results['successfulRows'] += $this->processedRows - $this->failedRows;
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
        $this->fileService ??= app()->get('file');
    }

    /**
     * Save a submission file. If an error occurred, the method will delete the submission already saved
     * and return null.
     *
     * $errorParams may include a message placeholder. The caught exception text is added as message.
     */
    private function saveSubmissionFile(
        string $filePath,
        int $journalId,
        Submission $submission,
        string $errorKey,
        array $errorParams = [],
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
     * Imported articles are never published through Repo::publication()->publish(), so OJS does not
     * index them. Do what tools/rebuildSearchIndex.php does, once for each journal that received rows.
     */
    /**
     * Remembers the article version an imported DOI belongs to, for the DOI URL file.
     */
    private function trackDoiPublication(object $data, string $journalPath, Submission $submission, Publication $publication): void
    {
        $doi = $publication->getDoi();
        if (trim($data->doi ?? '') === '' || !$doi) {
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
        return $dispatcher->url($request, Application::ROUTE_PAGE, $journalPath, 'article', 'view', $path, urlLocaleForPage: '');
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

    private function rebuildSearchIndexForImportedJournals(): void
    {
        $journalIds = array_unique(array_column($this->processedIssues, 'journalId'));
        $searchIndex = Application::getSubmissionSearchIndex();
        foreach ($journalIds as $journalId) {
            $searchIndex->rebuildIndex(true, Application::getContextDAO()->getById($journalId));
        }
    }

   /**
    * Point each multi-version article at the OJS current publication.
    */
   private function setCurrentVersionsForProcessedArticles(): void
   {
        foreach ($this->processedArticles as $versions) {
            CurrentPublicationSelector::apply($versions);
        }
    }

    /**
     * A later locale of a version already imported in this run keeps the status
     * from the row that created that version.
     */
    private function storedStatusForExtraLocale(object $data): ?int
    {
        if (empty($data->versionIdentifier) || empty($data->version)) {
            return null;
        }

        $version = (int) $data->version;
        $locales = $this->processedArticles[$data->versionIdentifier][$version] ?? null;
        if (!is_array($locales) || isset($locales[$data->locale]) || $locales === []) {
            return null;
        }

        $first = reset($locales);

        return (int) $first['publication']->getData('status');
    }
}
