<?php

/**
 * @file plugins/importexport/csv/classes/commands/IssueCommand.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class IssueCommand
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Handles the issue import when the user uses the issue command
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Commands;

import('lib.pkp.classes.submission.SubmissionFile');
import('lib.pkp.classes.file.FileManager');
import('plugins.importexport.csv.classes.exceptions.RowValidationException');
import('plugins.importexport.csv.classes.exceptions.CsvEncodingException');

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;
use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedEntities;
use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\CsvEncodingException;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\CSVFileHandler;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\DryModeCurrentIssue;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\DryModeFileTracker;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\DryModeReporter;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\ArticleSequenceProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\AuthorsProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\CategoriesProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\CurrentPublicationSelector;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\FundersProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\GalleyProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\HtmlGalleyProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\IssueProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\KeywordsProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\PublicationProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\SectionsProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\StatisticsProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\SubjectsProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\SubmissionFileProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Processors\SubmissionProcessor;
use PKP\Plugins\ImportExport\CSV\Classes\Validations\InvalidRowValidations;
use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\RowValidationException;
use PKP\Plugins\ImportExport\CSV\Classes\Validations\RequiredIssueHeaders;
use Illuminate\Database\Capsule\Manager as Capsule;

class IssueCommand
{
    /**
     * Expected row size for a CSV based on the command passed as argument
     *
     * @var int
     */
    private $_expectedRowSize;

    /**
     * The folder containing all CSV files that the command must go through
     *
     * @var string
     */
    private $_sourceDir;

    /** @var int */
    private $_processedRows;

    /** @var int */
    private $_failedRows;

    /** @var array<string, bool> */
    private $_failedIdentifiers = [];

    /** @var array<string, bool> DOIs already accepted in this run, keyed by normalized DOI */
    private $_importedDois = [];

    /** @var array<string, array> Where each imported DOI belongs (journalPath, submissionId, publicationId), keyed by DOI */
    private $_doiPublications = [];

    /** @var \PublicFileManager */
    private $_publicFileManager;

    /** @var \FileManager */
    private $_fileManager;

    /** @var \PKPFileService */
    private $_fileService;

    /** @var \User */
    private $_user;

    /**
     * The file directory array map used by the application.
     *
     * @var string[]
     */
    private $_dirNames;

    /** @var string */
    private $_format;

    /** @var array */
    private $_processedIssues;

    /** @var array issueId => [publicationId => true], in CSV row order */
    private $_importedPublicationIds;

    /**
     * Array to track processed preprints by identifier, version, and locale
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
    private $_processedPublications;

    /** @var bool */
    private $_dryMode;

    /** @var DryModeCurrentIssue */
    private $_dryModeCurrentIssue;

    /** @var DryModeFileTracker|null */
    private $_dryModeFileTracker;

    /** @var string|null */
    private $_currentJournalPath;

    /** @var string */
    private $_currentFileBasename = '';

    /**
     * @param string $sourceDir
     * @param \User $user
     * @param bool $dryMode
     * @param string|null $currentJournalPath
     */
    public function __construct($sourceDir, $user, $dryMode = false, $currentJournalPath = null)
    {
        import('plugins.importexport.csv.classes.validations.RequiredIssueHeaders');
        $this->_expectedRowSize = count(RequiredIssueHeaders::$issueHeaders);
        $this->_sourceDir = $sourceDir;
        $this->_user = $user;
        $this->_dryMode = $dryMode;
        $this->_currentJournalPath = $currentJournalPath;
        import('plugins.importexport.csv.classes.handlers.DryModeCurrentIssue');
        $this->_dryModeCurrentIssue = new DryModeCurrentIssue();
        $this->_processedIssues = [];
        $this->_importedPublicationIds = [];
        $this->_processedPublications = [];
    }

    /**
     * @return array
     */
    public function run()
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

        foreach (new \DirectoryIterator($this->_sourceDir) as $fileInfo) {
            if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'csv') {
                continue;
            }

            // Skip error output files generated by previous import runs.
            if (strpos($fileInfo->getBasename(), 'invalid_') === 0) {
                continue;
            }

            $filePath = $fileInfo->getPathname();
            $basename = $fileInfo->getBasename();
            try {
                $file = CSVFileHandler::createReadableCSVFile($filePath);
            } catch (CsvEncodingException $e) {
                echo $e->getMessage() . "\n";
                $results['perFile'][] = [
                    'filename' => $basename,
                    'rows' => 0,
                    'successful' => 0,
                    'created' => 0,
                    'updated' => 0,
                    'failed' => 1,
                    'errors' => [['row' => 0, 'reason' => $e->getMessage()]],
                    'invalidFile' => null,
                ];
                $results['filesProcessed']++;
                $results['failedRows']++;
                continue;
            }

            $this->_currentFileBasename = $basename;
            $invalidCsvFile = null;

            $this->_processedRows = 0;
            $this->_failedRows = 0;
            $this->_failedIdentifiers = [];
            $fileFailedRows = [];

            if ($this->_dryMode) {
                import('plugins.importexport.csv.classes.handlers.DryModeFileTracker');
                $this->_dryModeFileTracker = new DryModeFileTracker();
                Capsule::connection()->statement('SET FOREIGN_KEY_CHECKS=0');
                Capsule::connection()->beginTransaction();
            }

            foreach ($file as $index => $fields) {
                if (!$index || empty(array_filter($fields))) {
                    continue; // Skip headers or end of file
                }

                ++$this->_processedRows;

                Capsule::connection()->beginTransaction();
                try {
                    InvalidRowValidations::validateRowContainAllFields($fields, $this->_expectedRowSize);
                    $data = (object) array_combine(
                        RequiredIssueHeaders::$issueHeaders,
                        array_pad(array_map('trim', $fields), $this->_expectedRowSize, null)
                    );

                    $data->resolvedStatus = InvalidRowValidations::resolveSubmissionStatus(isset($data->submissionStatus) ? $data->submissionStatus : null);
                    $storedStatus = $this->_storedStatusForExtraLocale($data);
                    if ($storedStatus !== null) {
                        $data->resolvedStatus = $storedStatus;
                    }
                    $rowIsPublished = (int) $data->resolvedStatus === STATUS_PUBLISHED;

                    if (
                        !empty($data->versionIdentifier)
                        && !empty($data->version)
                        && !isset($this->_processedPublications[$data->versionIdentifier])
                        && isset($this->_failedIdentifiers[$data->versionIdentifier])
                    ) {
                        throw new RowValidationException(
                            __('plugins.importexport.csv.baseRowFailedForIdentifier', [
                            'identifier' => $data->versionIdentifier,
                            ])
                        );
                    }

                    InvalidRowValidations::validateRowHasAllRequiredFields($data, function($row) {
                        return RequiredIssueHeaders::missingRequiredFields($row, $this->_processedPublications);
                    });

                    InvalidRowValidations::validateAuthorEmails($data->authors ?? null);
                    InvalidRowValidations::validateArticleVersioningFields($data);

                    if (!empty($data->versionIdentifier)) {
                        InvalidRowValidations::validateNoDuplicateVersion($data, $this->_processedPublications);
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
                            $this->_sourceDir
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
                        InvalidRowValidations::validateSubmissionFiles($data->submissionFiles, $this->_sourceDir);
                    }

                    if ($data->references) {
                        InvalidRowValidations::validateReferencesFile($data->references, $this->_sourceDir);
                    }

                    if (!RequiredIssueHeaders::isMultiVersionOrLocale($data, $this->_processedPublications)) {
                        InvalidRowValidations::validateSectionFields($data);
                    }

                    $fileUploadUser = $this->_user;
                    $csvUser = null;
                    $usedDefaultUser = false;

                    if (!empty($data->username)) {
                        $csvUser = CachedEntities::getCachedUserByUsername($data->username, true);
                        $csvUser ? $fileUploadUser = $csvUser : $usedDefaultUser = true;
                    }

                    $hasValidCsvUser = !empty($data->username) && !$usedDefaultUser && isset($csvUser);

                    $journal = CachedEntities::getCachedJournal($data->journalPath);
                    $contextName = __('context.context');
                    InvalidRowValidations::validateJournalIsValid($journal, $data->journalPath);
                    if ($this->_dryMode) {
                        $this->_dryModeCurrentIssue->noteJournal((int) $journal->getId(), $data->journalPath);
                    }

                    InvalidRowValidations::validateDoiNotDuplicate(
                        $data->doi ?? null,
                        CachedEntities::getExistingDois($journal->getId()),
                        $this->_importedDois
                    );

                    if ($this->_currentJournalPath !== null && $data->journalPath !== $this->_currentJournalPath) {
                        throw new RowValidationException(__('plugins.importexport.csv.contextPathMismatch', [
                            'contextColumn' => 'journalPath',
                            'context' => $contextName,
                            'csvContextPath' => $data->journalPath,
                            'currentContextPath' => $this->_currentJournalPath,
                            ]));
                    }
                    InvalidRowValidations::validateJournalLocale($journal, $data->locale);

                    if ($data->galleyFilenames) {
                        InvalidRowValidations::validateArticleGalleys(
                            $data->galleyFilenames,
                            $data->galleyLabels,
                            $data->galleyLocales ?? '',
                            $this->_sourceDir,
                            $journal
                        );
                    }

                    if ($data->htmlGalley) {
                        InvalidRowValidations::validateHtmlGalleys(
                            $data->htmlGalley,
                            $data->htmlGalleyLocale ?? '',
                            $this->_sourceDir,
                            $journal
                        );
                    }

                    if ($data->issueGalleyFilenames) {
                        InvalidRowValidations::validateIssueGalleys($data->issueGalleyFilenames, $data->issueGalleyLabels, $this->_sourceDir);
                    }

                    if ($data->issueCoverImage) {
                        InvalidRowValidations::validateCoverImageIsValid($data->issueCoverImage, $this->_sourceDir);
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

                    $this->_initializeStaticVariables();

                    if ($data->coverImageFilename) {
                        InvalidRowValidations::validateCoverImageIsValid($data->coverImageFilename, $this->_sourceDir);

                        $sanitizedCoverImageName = str_replace([' ', '_', ':'], '-', mb_strtolower($data->coverImageFilename));
                        $sanitizedCoverImageName = \PKPString::regexp_replace('/[^a-z0-9\.\-]+/', '', $sanitizedCoverImageName);
                        $coverImageUploadName = uniqid() . '-' . basename($sanitizedCoverImageName);

                        $destFilePath = $this->_publicFileManager->getContextFilesPath($journal->getId()) . '/' . $coverImageUploadName;
                        $srcFilePath = "{$this->_sourceDir}/{$data->coverImageFilename}";
                        $bookCoverImageSaved = $this->_fileManager->copyFile($srcFilePath, $destFilePath);

                        if (!$bookCoverImageSaved) {
                            throw new RowValidationException(__('plugins.importexport.csv.erroWhileSavingBookCoverImage', [
                                'filename' => $data->coverImageFilename,
                            ]));
                        }

                        if ($this->_dryModeFileTracker) {
                            $this->_dryModeFileTracker->trackPublicFile($destFilePath);
                        }
                    }

                    import('plugins.importexport.csv.classes.processors.SubmissionProcessor');
                    import('plugins.importexport.csv.classes.processors.PublicationProcessor');

                    $existingSubmission = null; /** @var null|\Submission */
                    $basePublication = null; /** @var null|\Publication */
                    $isMultiLocaleImport = false;

                    if (
                        !empty($data->versionIdentifier)
                        && InvalidRowValidations::versionExistsInAnyLocale($data, $this->_processedPublications)
                    ) {
                        $version = (int)$data->version;
                        $versionData = $this->_processedPublications[$data->versionIdentifier][$version];

                        $firstLocaleData = reset($versionData);
                        $existingSubmission = $firstLocaleData['submission'];
                        $basePublication = $firstLocaleData['publication'];

                        if (!isset($versionData[$data->locale])) {
                            $isMultiLocaleImport = true;
                        }
                    } elseif (!empty($data->versionIdentifier) && isset($this->_processedPublications[$data->versionIdentifier])) {
                        // Handle new version (not multi-locale)
                        $versions = $this->_processedPublications[$data->versionIdentifier];
                        $lastVersion = end($versions);
                        $lastVersionData = reset($lastVersion);
                        $existingSubmission = $lastVersionData['submission'];
                        $basePublication = $lastVersionData['publication'];
                    }

                    if ($isMultiLocaleImport) {
                        $submission = $existingSubmission;
                        $publication = $basePublication;

                        $publication = PublicationProcessor::processMultiLocalePublication($publication, $data);
                    } elseif ($existingSubmission && $basePublication) {
                        // New version import
                        $submission = $existingSubmission;
                        $publication = PublicationProcessor::createPublicationVersion($basePublication, $data);

                        $publication = PublicationProcessor::processVersionedPublication($publication, $data, $basePublication, $this->_sourceDir);
                        if (empty($data->galleyFilenames)) {
                            PublicationProcessor::copyGalleysFromBasePublication($publication, $basePublication);
                        }
                    } else {
                        // New submission import
                        $submission = SubmissionProcessor::process($journal->getId(), $data);
                        $publication = PublicationProcessor::process($submission, $data, $this->_sourceDir);
                    }

                    InvalidRowValidations::validatePublicationWasSuccessfullyCreated($publication);

                    // Array to store each galley ID to its respective galley file
                    $galleyIds = [];
                    $galleyMetadata = [];
                    if ($data->galleyFilenames) {
                        foreach (array_map('trim', explode(';', $data->galleyFilenames)) as $galleyFile) {
                            $galleyFileId = $this->_saveSubmissionFile(
                                $galleyFile,
                                $journal->getId(),
                                $submission->getId(),
                                'plugins.importexport.csv.errorWhileSavingSubmissionGalley',
                                ['galley' => $galleyFile]
                            );
                            $galleyIds[] = ['file' => $galleyFile, 'id' => $galleyFileId];
                        }

                        // Now, process the submission file for all article galleys
                        $galleyLabelsArray = array_map('trim', explode(';', $data->galleyLabels));
                        $galleyLocalesArray = InvalidRowValidations::resolveGalleyLocales(
                            $data->galleyLocales ?? null,
                            $data->galleyFilenames,
                            $data->locale
                        );
                        $count = min(count($galleyIds), count($galleyLabelsArray));
                        for($i = 0; $i < $count; $i++) {
                            $galleyItem = $galleyIds[$i];
                            $galleyLabel = $galleyLabelsArray[$i];

                            $galleyMetadata[] = $this->_handleGalley(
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

                    if ($data->htmlGalley) {
                        import('plugins.importexport.csv.classes.processors.HtmlGalleyProcessor');
                        $htmlGalleyFiles = array_values(
                            array_filter(
                                array_map('trim', explode(';', $data->htmlGalley)),
                                function($f) { return $f !== ''; }
                            ));

                        $htmlFile = $htmlGalleyFiles[0];
                        $dependentFiles = array_slice($htmlGalleyFiles, 1);

                        $htmlFileId = $this->_saveSubmissionFile(
                            $htmlFile,
                            $journal->getId(),
                            $submission->getId(),
                            'plugins.importexport.csv.errorWhileSavingHtmlGalley',
                            ['filename' => $htmlFile]
                        );

                        HtmlGalleyProcessor::setFileMimetype($htmlFileId, 'text/html');

                        $htmlGalleyLocale = InvalidRowValidations::resolveHtmlGalleyLocale(
                            $data->htmlGalleyLocale ?? null,
                            $data->locale
                        );
                        $htmlGalleyMeta = $this->_handleGalley(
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
                        $submissionDir = sprintf($this->_format, $journal->getId(), $submission->getId());

                        if (!empty($dependentFiles)) {
                            HtmlGalleyProcessor::createDependentFiles(
                                $dependentFiles,
                                $htmlGalleyMeta['submissionFileId'],
                                $this->_sourceDir,
                                $submissionDir,
                                $data,
                                $submission->getId(),
                                $genreId,
                                $fileUploadUser,
                                $this->_fileService
                            );
                        }
                    }

                    // Process supplementary files
                    if ($data->suppFilenames) {
                        $suppIds = [];

                        foreach (array_map('trim', explode(';', $data->suppFilenames)) as $suppFile) {
                            $suppFileId = $this->_saveSubmissionFile(
                                $suppFile,
                                $journal->getId(),
                                $submission->getId(),
                                'plugins.importexport.csv.errorWhileSavingSupplementaryFile',
                                ['file' => $suppFile]
                            );
                            $suppIds[] = ['file' => $suppFile, 'id' => $suppFileId];
                        }

                        // Get supplementary genre for supplementary files
                        $genreDao = CachedDaos::getGenreDao();
                        $supplementaryGenres = $genreDao->getBySupplementaryAndContextId(true, $journal->getId())->toArray();
                        $suppGenreId = !empty($supplementaryGenres) ? $supplementaryGenres[0]->getId() : $genreId;

                        $suppDescriptionsArray = !empty($data->suppDescriptions)
                            ? array_map('trim', explode(';', $data->suppDescriptions))
                            : [];

                        $suppLabelsArray = array_map('trim', explode(';', $data->suppLabels));
                        for($i = 0; $i < count($suppLabelsArray); $i++) {
                            $suppItem = $suppIds[$i];
                            $suppLabel = $suppLabelsArray[$i];
                            $suppDescription = $suppDescriptionsArray[$i] ?? null;

                            $this->_handleGalley(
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

                    if (!$this->_dryMode && !empty($data->submissionFiles)) {
                        foreach (array_map('trim', explode(';', $data->submissionFiles)) as $submissionFile) {
                            if ($submissionFile === '') {
                                continue;
                            }

                            $submissionFileId = $this->_saveSubmissionFile(
                                $submissionFile,
                                $journal->getId(),
                                $submission->getId(),
                                'plugins.importexport.csv.invalidGalleyFile',
                                ['filename' => $submissionFile]
                            );
                            SubmissionFileProcessor::processPrivate(
                                $data->locale,
                                $fileUploadUser->getId(),
                                $submission->getId(),
                                $this->_sourceDir . '/' . $submissionFile,
                                $genreId,
                                $submissionFileId
                            );
                        }
                    }

                    import('plugins.importexport.csv.classes.processors.StatisticsProcessor');
                    if ($rowIsPublished && !empty($data->articleViews) && (int)$data->articleViews > 0) {
                        StatisticsProcessor::insertSubmissionViews(
                            $submission->getId(),
                            $journal->getId(),
                            (int)$data->articleViews
                        );
                    }

                    if ($rowIsPublished && !empty($data->galleyViews) && !empty($galleyMetadata)) {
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

                    import('plugins.importexport.csv.classes.processors.AuthorsProcessor');
                    import('plugins.importexport.csv.classes.processors.KeywordsProcessor');
                    import('plugins.importexport.csv.classes.processors.SubjectsProcessor');

                    if ($isMultiLocaleImport) {
                        if ($hasValidCsvUser) {
                            AuthorsProcessor::updateUsernameAuthorLocale($csvUser, $publication, $data->locale);
                        }

                        AuthorsProcessor::processMultiLocale($data, $journal->getContactEmail(), $submission->getId(), $publication, $userGroupId);
                        KeywordsProcessor::processMultiLocale($data, $publication->getId());
                        SubjectsProcessor::processMultiLocale($data, $publication->getId());

						import('plugins.importexport.csv.classes.processors.FundersProcessor');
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

						import('plugins.importexport.csv.classes.processors.FundersProcessor');
						FundersProcessor::process($data, $submission, $journal->getId(), $basePublication);
                        PublicationProcessor::processSupportingAgencies($data, $publication, $basePublication);
                    }

                    if ($data->coverage || ($basePublication && !$data->coverage)) {
                        if (!empty($data->coverage)) {
                            PublicationProcessor::updateCoverage($publication, $data->coverage, $data->locale);
                        } elseif ($basePublication && $basePublication->getLocalizedData('coverage', $data->locale)) {
                            PublicationProcessor::updateCoverage($publication, $basePublication->getLocalizedData('coverage', $data->locale), $data->locale);
                        }
                    }

                    import('plugins.importexport.csv.classes.processors.SectionsProcessor');
                    $section = SectionsProcessor::process($data, $journal->getId(), $basePublication);
                    PublicationProcessor::updateSectionId($publication, $section->getId());

                    import('plugins.importexport.csv.classes.processors.IssueProcessor');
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

                    if (!$this->_dryMode) {
                        IssueProcessor::processGalleys($issue, $data, $this->_sourceDir);
                        IssueProcessor::processCoverImage($issue, $data, $journal->getId(), $this->_sourceDir);
                    }

                    PublicationProcessor::updateIssueId($publication, $issue->getId());

                    if ($data->coverImageFilename) {
                        PublicationProcessor::updateCoverImage($publication, $data, $coverImageUploadName);
                    } elseif ($basePublication && $basePublication->getLocalizedData('coverImage', $data->locale)) {
                        PublicationProcessor::updatePublicationAttribute($publication, 'coverImage', $basePublication->getData('coverImage'));
                    }

                    import('plugins.importexport.csv.classes.processors.CategoriesProcessor');
                    if ($data->categories || $basePublication) {
                        if ($isMultiLocaleImport) {
                            CategoriesProcessor::processMultiLocale($data->categories, $data->locale, $journal->getId(), $publication->getId());
                        } elseif ($existingSubmission && $basePublication) {
                            CategoriesProcessor::processForVersion($data->categories, $data->locale, $journal->getId(), $publication->getId(), $basePublication);
                        } else {
                            CategoriesProcessor::process($data->categories, $data->locale, $journal->getId(), $publication->getId());
                        }
                    }

                    if (!empty($data->versionIdentifier)) {
                        $this->_trackProcessedArticle($data, $submission, $publication);
                    }

                    $issueKey = $journal->getId() . '_' . $issue->getId();
                    if (!isset($this->_processedIssues[$issueKey])) {
                        $this->_processedIssues[$issueKey] = [
                            'issue' => $issue,
                            'journalId' => $journal->getId(),
                            'data' => $data
                        ];
                    } else {
                        // Keep the latest instance: later edits through an older one would drop
                        // settings added since, such as another locale's title or cover image.
                        $this->_processedIssues[$issueKey]['issue'] = $issue;
                    }

                    if (!empty(trim($data->doi ?? ''))) {
                        $normalizedDoi = InvalidRowValidations::normalizeVorDoi($data->doi);
                        if ($normalizedDoi !== null) {
                            $this->_importedDois[$normalizedDoi] = true;
                        }
                    }

                    $this->_trackDoiPublication($data, $journal->getPath(), $submission, $publication);

                    if ($this->_dryMode) {
                        $this->_dryModeCurrentIssue->remember($issue, (int) $journal->getId(), $createdByImport);
                    }
                    Capsule::connection()->commit();
                    $this->_importedPublicationIds[$issue->getId()][$publication->getId()] = true;
                } catch (RowValidationException $e) {
                    Capsule::connection()->rollBack();
                    $this->_recordFailedRow($invalidCsvFile, $fields, $e->getMessage(), $fileFailedRows);
                    continue;
                } catch (\Throwable $e) {
                    Capsule::connection()->rollBack();
                    $message = __('plugins.importexport.csv.rowImportFailed', ['message' => $e->getMessage()]);
                    $this->_recordFailedRow($invalidCsvFile, $fields, $message, $fileFailedRows);
                    continue;
                }
            }

            import('plugins.importexport.csv.classes.processors.IssueProcessor');
            IssueProcessor::fillMissingIssueDates($this->_processedIssues);

            if ($this->_dryMode) {
                $passed = $this->_processedRows - $this->_failedRows;

                import('plugins.importexport.csv.classes.handlers.DryModeReporter');
                DryModeReporter::printFileHeader($basename);

                if (!empty($fileFailedRows)) {
                    DryModeReporter::printTableHeader();

                    foreach ($fileFailedRows as $failedRow) {
                        DryModeReporter::printFailedRow($failedRow['row'], $failedRow['reason']);
                    }
                }

                DryModeReporter::printFileSummary($passed, $this->_failedRows, $this->_processedRows);
                $totalFiles++;
                $totalPassed += $passed;
                $totalFailed += $this->_failedRows;

                $this->_initializeStaticVariables();
                if ($this->_dryModeFileTracker) {
                    $this->_dryModeFileTracker->cleanup($this->_fileService);
                    $this->_dryModeFileTracker = null;
                }

                Capsule::connection()->rollBack();
                Capsule::connection()->statement('SET FOREIGN_KEY_CHECKS=1');
                CachedEntities::reset();
                $this->_processedIssues = [];
                $this->_processedPublications = [];
            }

            echo __('plugins.importexport.csv.submissionFileProcessFinished', [
                'filename' => $fileInfo->getFilename(),
                'processedRows' => $this->_processedRows,
                'failedRows' => $this->_failedRows,
                ]) . "\n";

            if (!$this->_failedRows) {
                @unlink($this->_sourceDir . '/' . "invalid_{$basename}");
            }

            $successful = $this->_processedRows - $this->_failedRows;
            $invalidFilename = "invalid_{$basename}";
            $results['perFile'][] = [
                'filename' => $basename,
                'rows' => $this->_processedRows,
                'successful' => $successful,
                'created' => $successful,
                'updated' => 0,
                'failed' => $this->_failedRows,
                'errors' => $fileFailedRows,
                'invalidFile' => ($this->_failedRows > 0 && is_file($this->_sourceDir . '/' . $invalidFilename))
                    ? $invalidFilename
                    : null,
            ];

            $results['filesProcessed']++;
            $results['totalRows'] += $this->_processedRows;
            $results['successfulRows'] += $successful;
            $results['createdRows'] += $successful;
            $results['failedRows'] += $this->_failedRows;
        }

        if ($this->_dryMode) {
            import('plugins.importexport.csv.classes.handlers.DryModeReporter');
            DryModeReporter::printGrandTotal($totalFiles, $totalPassed, $totalFailed);
            $results['currentIssues'] = $this->_dryModeCurrentIssue->reports($this->_currentJournalPath);
            DryModeReporter::printCurrentIssues(array_column($results['currentIssues'], 'message'));
            $results['doiUrlCount'] = count($this->_doiPublications);
            echo ($this->_doiPublications
                ? __('plugins.importexport.csv.doiUrlFile.dryMode', ['directory' => $this->_sourceDir, 'count' => $results['doiUrlCount']])
                : __('plugins.importexport.csv.doiUrlFile.dryModeNone')) . "\n";
            $results['exitCode'] = $totalFailed > 0 ? 1 : 0;

            return $results;
        }

        PublicationProcessor::syncCoverImagesForProcessedArticles($this->_processedPublications);
        $this->_setCurrentVersionsForProcessedArticles();

        import('plugins.importexport.csv.classes.processors.ArticleSequenceProcessor');
        ArticleSequenceProcessor::apply($this->_importedPublicationIds);

        import('plugins.importexport.csv.classes.processors.IssueProcessor');
        IssueProcessor::reorderImportedIssues($this->_processedIssues);

        $this->_rebuildSearchIndex();

        $results['doiUrlCount'] = count($this->_doiPublications);
        $results['doiUrlFile'] = $this->_doiPublications ? $this->_writeDoiUrlFile() : null;
        if (!$this->_doiPublications) {
            echo __('plugins.importexport.csv.doiUrlFile.none') . "\n";
        } elseif (!$results['doiUrlFile']) {
            echo __('plugins.importexport.csv.doiUrlFile.notWritable', ['directory' => $this->_sourceDir]) . "\n";
        } else {
            echo __('plugins.importexport.csv.doiUrlFile.created', ['filePath' => $this->_sourceDir . '/' . $results['doiUrlFile'], 'count' => $results['doiUrlCount']]) . "\n";
        }

        $results['exitCode'] = $results['failedRows'] > 0 ? 1 : 0;
        return $results;
    }

    /**
     * @param \SplFileObject|null $invalidCsvFile
     * @param array $fields
     * @param string $reason
     * @param array $fileFailedRows
     */
    private function _recordFailedRow(&$invalidCsvFile, $fields, $reason, &$fileFailedRows)
    {
        $failedIdentifier = $fields[2] ?? null;

        if (!empty($failedIdentifier)) {
            $this->_failedIdentifiers[$failedIdentifier] = true;
        }

        if ($invalidCsvFile === null) {
            $invalidCsvFile = CSVFileHandler::createCSVFileInvalidRows(
                $this->_sourceDir,
                'invalid_' . $this->_currentFileBasename,
                RequiredIssueHeaders::$issueHeaders
            );
        }

        CSVFileHandler::processFailedRow($invalidCsvFile, $fields, $this->_expectedRowSize, $reason, $this->_failedRows);
        $fileFailedRows[] = ['row' => $this->_processedRows + 1, 'reason' => $reason];
    }

    /**
     * Insert static data that will be used for the submission processing
     */
    private function _initializeStaticVariables(): void
    {
        $this->_dirNames ??= \Application::getFileDirectories();
        $this->_format ??= trim($this->_dirNames['context'], '/') . '/%d/' . trim($this->_dirNames['submission'], '/') . '/%d';
        $this->_fileManager ??= new \FileManager();
        $this->_publicFileManager ??= new \PublicFileManager();
        $this->_fileService ??= \Services::get('file');
    }

    /**
     * Save a submission file. If an error occurred, the method will delete the submission already saved
     * and return null.
     *
     * @param string $filePath
     * @param int $journalId
     * @param int $submissionId
     * @param \SplFileObject $invalidCsvFile
     * @param string $reason
     * @param array $fieldsList
     * @param array $fileFailedRows
     *
     * @return int|null
     */
    private function _saveSubmissionFile($filePath, $journalId, $submissionId, $errorKey, $errorParams = [])
    {
        try {
            $extension = $this->_fileManager->parseFileExtension($filePath);
            $submissionDir = sprintf($this->_format, $journalId, $submissionId);
            $completePath = "{$this->_sourceDir}/{$filePath}";
            $fileId = $this->_fileService->add($completePath, $submissionDir . '/' . uniqid() . '.' . $extension);

            if ($this->_dryModeFileTracker) {
                $this->_dryModeFileTracker->trackFileServiceId($fileId);
                $this->_dryModeFileTracker->trackSubmissionDir($submissionDir);
            }

            return $fileId;
        } catch (\Exception $e) {
            $submissionDao = CachedDaos::getSubmissionDao();
            $submissionDao->deleteById($submissionId);

            $errorParams['message'] = $e->getMessage();
            throw new RowValidationException(__($errorKey, $errorParams));
        }
    }

    /**
     * Process data for primary and supplementary galleys.
     *
     * @param array $item
     * @param object $data
     * @param int $submissionId
     * @param int $genreId
     * @param string $label
     * @param int $publicationId
     * @param \User $fileUploadUser
     * @param ?string $description
     *
     * @return array
     */
    private function _handleGalley($item, $data, $submissionId, $genreId, $label, $publicationId, $fileUploadUser, $description = null, $locale = null)
    {
        $galleyCompletePath = "{$this->_sourceDir}/{$item['file']}";
        $galleyExtension = $this->_fileManager->parseFileExtension($galleyCompletePath);
        $locale = $locale ?? $data->locale;

        import('plugins.importexport.csv.classes.processors.SubmissionFileProcessor');
        $file = SubmissionFileProcessor::process(
            $locale,
            $fileUploadUser->getId(),
            $submissionId,
            $galleyCompletePath,
            $genreId,
            $item['id'],
            $description
        );

        // Now that we have the submission file ID, it's time to process the galley itself.
        import('plugins.importexport.csv.classes.processors.GalleyProcessor');
        $galleyId = GalleyProcessor::process($file->getId(), $data, $label, $publicationId, $galleyExtension, $locale);
        SubmissionFileProcessor::updateAssocInfo($file, $galleyId);

        return [
            'galleyId' => $galleyId,
            'submissionFileId' => $file->getId(),
            'filename' => $item['file'],
        ];
    }

    /**
     * Tracks a processed preprint for version management
     *
     * @param object $data - The CSV row
     * @param \Submission $submission
     * @param \Publication $publication
     *
     * @return void
     */
    private function _trackProcessedArticle($data, $submission, $publication)
    {
        $identifier = $data->versionIdentifier;
        $version = (int)$data->version;
        $locale = $data->locale;

        if (!isset($this->_processedPublications[$identifier])) {
            $this->_processedPublications[$identifier] = [];
        }

        if (!isset($this->_processedPublications[$identifier][$version])) {
            $this->_processedPublications[$identifier][$version] = [];
        }

        $this->_processedPublications[$identifier][$version][$locale] = [
            'data' => $data,
            'submission' => $submission,
            'publication' => $publication
        ];
    }

    /**
     * Remembers the article version an imported DOI belongs to, for the DOI URL file.
     * The import stores the CSV value in publication_settings, so that is the DOI to list.
     *
     * @param object $data
     * @param string $journalPath
     * @param \Submission $submission
     * @param \Publication $publication
     *
     * @return void
     */
    private function _trackDoiPublication($data, $journalPath, $submission, $publication)
    {
        $doi = trim($data->doi ?? '');
        if ($doi === '') {
            return;
        }

        $this->_doiPublications[$doi] = [
            'journalPath' => $journalPath,
            'submissionId' => $submission->getId(),
            'publicationId' => $publication->getId(),
        ];
    }

    /**
     * Points a DOI at the page of the version it belongs to, so older versions get their own
     * version page. The host comes from the web request, or from base_url in config.inc.php
     * on the command line.
     *
     * @param string $journalPath
     * @param \Submission $submission
     * @param int $publicationId
     *
     * @return string
     */
    private function _articleUrl($journalPath, $submission, $publicationId)
    {
        $path = [$submission->getBestId()];
        if ($publicationId !== (int) $submission->getData('currentPublicationId')) {
            array_push($path, 'version', $publicationId);
        }

        $request = \Application::get()->getRequest();
        $dispatcher = $request->getDispatcher() ?? \Application::get()->getDispatcher();
        return $dispatcher->url($request, ROUTE_PAGE, $journalPath, 'article', 'view', $path);
    }

    /**
     * Writes one "DOI,URL" line per DOI next to the imported CSV files. The .txt extension
     * keeps the next import from reading it as an issues CSV.
     *
     * @return string|null The file name, or null when the directory is not writable
     */
    private function _writeDoiUrlFile()
    {
        if (!is_writable($this->_sourceDir)) {
            return null;
        }

        $fileName = 'doi_urls_' . date('Y-m-d_His') . '.txt';
        $file = fopen($this->_sourceDir . '/' . $fileName, 'w');
        foreach ($this->_doiPublications as $doi => $doiPublication) {
            $submission = \Services::get('submission')->get($doiPublication['submissionId']);
            $url = $this->_articleUrl($doiPublication['journalPath'], $submission, (int) $doiPublication['publicationId']);
            fputcsv($file, [$doi, $url], ',', '"', '');
        }
        fclose($file);
        return $fileName;
    }

    /**
     * Imported articles are never published through the publication service, so OJS does not
     * index them. Do what tools/rebuildSearchIndex.php does. OJS 3.3 cannot rebuild a single
     * journal, so the whole site is re-indexed.
     *
     * @return void
     */
    private function _rebuildSearchIndex()
    {
        if (empty($this->_processedIssues)) {
            return;
        }

        \Application::getSubmissionSearchIndex()->rebuildIndex(true);
    }

    /**
     * Set the highest version as current for each processed preprint identifier
     *
     * @return void
     */
    private function _setCurrentVersionsForProcessedArticles()
    {
        import('plugins.importexport.csv.classes.processors.CurrentPublicationSelector');

        foreach ($this->_processedPublications as $versions) {
            CurrentPublicationSelector::apply($versions);
        }
    }

    /**
     * A later locale row keeps the status stored by the first row of that version.
     *
     * @param object $data
     * @return int|null
     */
    private function _storedStatusForExtraLocale($data)
    {
        if (empty($data->versionIdentifier) || empty($data->version)) {
            return null;
        }

        $version = (int) $data->version;
        if (!isset($this->_processedPublications[$data->versionIdentifier][$version])) {
            return null;
        }

        $locales = $this->_processedPublications[$data->versionIdentifier][$version];
        if (isset($locales[$data->locale])) {
            return null;
        }

        $first = reset($locales);
        if (empty($first['publication'])) {
            return null;
        }

        return (int) $first['publication']->getData('status');
    }
}
