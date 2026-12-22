<?php

/**
 * @file plugins/importexport/csv/CSVImportPlugin.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CSVImportPlugin
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief CSV import plugin
 */

namespace APP\plugins\importexport\csv;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\importexport\csv\classes\commands\IssueCommand;
use APP\plugins\importexport\csv\classes\commands\UserCommand;
use APP\plugins\importexport\csv\classes\exceptions\CsvColumnsException;
use APP\plugins\importexport\csv\classes\exceptions\ZipExtractionException;
use APP\plugins\importexport\csv\classes\forms\CsvImportForm;
use APP\plugins\importexport\csv\classes\forms\CsvStandardizeForm;
use APP\plugins\importexport\csv\classes\handlers\CsvColumnStandardizer;
use APP\plugins\importexport\csv\classes\handlers\ZipExtractor;
use APP\plugins\importexport\csv\classes\store\ImportResultStore;
use APP\template\TemplateManager;
use PKP\config\Config;
use PKP\core\PKPApplication;
use PKP\core\PKPRequest;
use PKP\file\TemporaryFileManager;
use PKP\plugins\ImportExportPlugin;
use PKP\user\User;

class CSVImportPlugin extends ImportExportPlugin
{

    /** Which command is the tool using from CLI. Currently supports "issues" or "users" */
    private string $command;

    private string $username;

    private User $user;

    private string $sourceDir;

    private bool $sendWelcomeEmail = false;

    public bool $isResultManaged = false;

    public string $result = '';

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
		$isInstalled = !!Config::getVar('general', 'installed');
		$isUpgrading = defined('RUNNING_UPGRADE');

        if (!$isInstalled || $isUpgrading) {
            return $success;
        }

        if ($success && $this->getEnabled()) {
            $this->addLocaleData();
        }

        return $success;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.importexport.csv.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.importexport.csv.description');
    }

    /**
     * @copydoc Plugin::getName()
     */
    public function getName()
    {
        return 'CSVImportPlugin';
    }

    /**
     * @copydoc ImportExportPlugin::display()
     *
     * @param array $args
     * @param PKPRequest $request
     */
    public function display($args, $request)
    {
        parent::display($args, $request);

        $op = array_shift($args);
        if ($op === null) {
            $op = '';
        }

        switch ($op) {
            case 'index':
            case '':
                $this->displayImportForm($request);
                break;
            case 'import':
                $this->handleImport($request);
                break;
            case 'standardize':
                $this->handleStandardize($request);
                break;
            case 'downloadInvalidCsv':
                $this->handleDownloadInvalidCsv($request);
                break;
            case 'cleanup':
                $this->handleCleanup($request);
                break;
            default:
                fatalError('Invalid operation.');
        }

        if ($this->isResultManaged) {
            if ($this->result !== '') {
                header('Content-Type: application/json');
                return $this->result;
            }

            return false;
        }
    }

    /**
     * @param PKPRequest $request
     */
    private function displayImportForm(PKPRequest $request): void
    {
        $templateMgr = TemplateManager::getManager($request);
        $context = $request->getContext();
        if (!$context) {
            fatalError('Context required.');
        }

        $uploadUrl = $request->getDispatcher()->url($request, Application::ROUTE_API, $context->getPath(), 'temporaryFiles');
        $form = new CsvImportForm(
            $request->getDispatcher()->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                null,
                'management',
                'importexport',
                ['plugin', $this->getName(), 'import']
            ),
            $uploadUrl
        );
        $standardizeForm = new CsvStandardizeForm(
            $request->getDispatcher()->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                null,
                'management',
                'importexport',
                ['plugin', $this->getName(), 'standardize']
            ),
            $uploadUrl
        );

        $templateMgr->setState([
            'components' => [
                'csvImport' => $form->getConfig(),
                FORM_CSV_STANDARDIZE => $standardizeForm->getConfig(),
            ],
        ]);

        $templateMgr->assign('pageComponent', 'ImportExportPage');

        $downloadBaseUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'management',
            'importexport',
            ['plugin', $this->getName(), 'downloadInvalidCsv']
        );
        $cleanupUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'management',
            'importexport',
            ['plugin', $this->getName(), 'cleanup']
        );

        $pluginUrl = $request->getBaseUrl() . '/' . $this->getPluginPath();
        $templateMgr->addJavaScript('csvImportResults', $pluginUrl . '/scripts/csvImportResults.js', [
            'contexts' => ['backend'],
            'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
        ]);
        $templateMgr->addJavaScript('csvStandardizeResults', $pluginUrl . '/scripts/csvStandardizeResults.js', [
            'contexts' => ['backend'],
            'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
        ]);

        $templateMgr->assign('csvImportPluginConfig', json_encode([
            'formId' => FORM_CSV_IMPORT,
            'downloadBaseUrl' => $downloadBaseUrl,
            'cleanupUrl' => $cleanupUrl,
            'labels' => [
                'dryModeTitle' => __('plugins.importexport.csv.results.dryModeTitle'),
                'importCompleteTitle' => __('plugins.importexport.csv.results.importCompleteTitle'),
                'importType' => __('plugins.importexport.csv.results.importType'),
                'filesProcessed' => __('plugins.importexport.csv.results.filesProcessed'),
                'totalRows' => __('plugins.importexport.csv.results.totalRows'),
                'successfulRows' => __('plugins.importexport.csv.results.successfulRows'),
                'createdRows' => __('plugins.importexport.csv.results.createdRows'),
                'updatedRows' => __('plugins.importexport.csv.results.updatedRows'),
                'failedRows' => __('plugins.importexport.csv.results.failedRows'),
                'updatedUsersSection' => __('plugins.importexport.csv.results.updatedUsersSection'),
                'updatedUsersExplanation' => __('plugins.importexport.csv.results.updatedUsersExplanation'),
                'invalidFiles' => __('plugins.importexport.csv.results.invalidFiles'),
                'introIssues' => __('plugins.importexport.csv.results.intro.issues'),
                'introIssuesDryMode' => __('plugins.importexport.csv.results.intro.issues.dryMode'),
                'introUsers' => __('plugins.importexport.csv.results.intro.users'),
                'introUsersDryMode' => __('plugins.importexport.csv.results.intro.users.dryMode'),
                'legend' => __('plugins.importexport.csv.results.legend'),
                'invalidFilesHint' => __('plugins.importexport.csv.results.invalidFilesHint'),
                'importing' => __('plugins.importexport.csv.form.importing'),
                'imported' => __('plugins.importexport.csv.form.imported'),
            ],
        ]));

        $templateMgr->assign('csvStandardizeConfig', json_encode([
            'formId' => FORM_CSV_STANDARDIZE,
            'labels' => [
                'downloaded' => __('plugins.importexport.csv.standardize.downloaded'),
                'alreadyMatch' => __('plugins.importexport.csv.standardize.alreadyMatchCopy'),
                'importType' => __('plugins.importexport.csv.results.importType'),
                'reordered' => __('plugins.importexport.csv.standardize.reordered'),
                'removed' => __('plugins.importexport.csv.standardize.removed'),
                'added' => __('plugins.importexport.csv.standardize.added'),
                'none' => __('common.none'),
                'removedWithData' => __('plugins.importexport.csv.standardize.removedWithData'),
                'missingRequiredTitle' => __('plugins.importexport.csv.standardize.missingRequired.title'),
                'missingRequired' => __('plugins.importexport.csv.standardize.missingRequired'),
                'missingRequiredHint' => __('plugins.importexport.csv.standardize.missingRequired.hint'),
            ],
        ]));

        $templateMgr->display($this->getTemplateResource('settingsForm.tpl'));
    }

    /**
     * @param array $data
     * @param int $statusCode
     */
    private function resolveTemporaryFileId(PKPRequest $request, string $fieldName = 'importFile'): ?int
    {
        $importFile = $request->getUserVar($fieldName);

        if (is_array($importFile) && !empty($importFile['temporaryFileId'])) {
            return (int) $importFile['temporaryFileId'];
        }

        if (is_object($importFile) && isset($importFile->temporaryFileId)) {
            return (int) $importFile->temporaryFileId;
        }

        if (is_numeric($importFile)) {
            return (int) $importFile;
        }

        if (is_string($importFile) && $importFile !== '') {
            $decoded = json_decode($importFile, true);
            if (is_array($decoded) && !empty($decoded['temporaryFileId'])) {
                return (int) $decoded['temporaryFileId'];
            }
        }

        $temporaryFileId = $request->getUserVar('temporaryFileId');

        return $temporaryFileId ? (int) $temporaryFileId : null;
    }

    private function sendJsonResponse(array $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        try {
            $this->result = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            error_log('CSV import: failed to encode JSON response: ' . $e->getMessage());
            $this->result = json_encode(
                ['errorMessage' => __('plugins.importexport.csv.uploadFailed')],
                JSON_THROW_ON_ERROR
            );
            http_response_code(500);
        }
        $this->isResultManaged = true;
    }

    /**
     * @param PKPRequest $request
     */
    private function handleImport(PKPRequest $request): void
    {
        $user = $request->getUser();
        $importType = $request->getUserVar('importType');
        $dryMode = $this->getCheckboxValue($request, 'dryMode');
        $sendWelcomeEmail = $this->getCheckboxValue($request, 'sendWelcomeEmail');

        if (!in_array($importType, ['issues', 'users'])) {
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.invalidImportType', ['importType' => $importType])], 400);
            return;
        }

        $temporaryFileId = $this->resolveTemporaryFileId($request);
        $temporaryFileManager = new TemporaryFileManager();
        $temporaryFile = $temporaryFileId
            ? $temporaryFileManager->getFile($temporaryFileId, $user->getId())
            : null;

        if (!$temporaryFile) {
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.uploadFailed')], 400);
            return;
        }

        try {
            set_time_limit(1200);

            $filePath = $temporaryFile->getFilePath();
            $originalFileName = $temporaryFile->getOriginalFileName();

            if (ZipExtractor::isZipArchive($filePath, $originalFileName)) {
                $extractor = new ZipExtractor();
                $extractDir = $extractor->extract($filePath);
                $sourceDir = ZipExtractor::resolveSourceDir($extractDir);
            } else {
                $sourceDir = sys_get_temp_dir() . '/csv_import_' . bin2hex(random_bytes(16));
                mkdir($sourceDir, 0700, true);
                copy($filePath, $sourceDir . '/' . $originalFileName);
            }

            ob_start();
            $context = $request->getContext();
            $currentJournalPath = $context ? $context->getPath() : null;

            if ($importType === 'issues') {
                $result = (new IssueCommand($sourceDir, $user, $dryMode, $currentJournalPath))->run();
            } else {
                $result = (new UserCommand($sourceDir, $user, $sendWelcomeEmail, $dryMode, $currentJournalPath))->run();
            }
            ob_get_clean();

            $uuid = bin2hex(random_bytes(16));
            $storeDir = sys_get_temp_dir() . '/csv_import_results';
            $store = new ImportResultStore($storeDir);

            $invalidFiles = [];
            foreach ($result['perFile'] as $fileResult) {
                if (
                    !empty($fileResult['invalidFile'])
                    && is_file($sourceDir . '/' . $fileResult['invalidFile'])
                ) {
                    $invalidFiles[] = $fileResult['invalidFile'];
                }
            }

            $store->save($uuid, [
                'status' => $result['failedRows'] > 0 ? 'partial' : 'success',
                'importType' => $importType,
                'rowsProcessed' => $result['totalRows'],
                'rowsFailed' => $result['failedRows'],
                'perFileResults' => $invalidFiles,
                'sourceDir' => $sourceDir,
            ]);

            $createdRows = (int) ($result['createdRows'] ?? 0);
            $updatedRows = (int) ($result['updatedRows'] ?? 0);
            if (!isset($result['createdRows'], $result['updatedRows'])) {
                $createdRows = 0;
                $updatedRows = 0;
                foreach ($result['perFile'] as $fileResult) {
                    $fileUpdated = (int) ($fileResult['updated'] ?? 0);
                    $fileSuccessful = (int) ($fileResult['successful'] ?? 0);
                    $createdRows += (int) ($fileResult['created'] ?? ($fileSuccessful - $fileUpdated));
                    $updatedRows += $fileUpdated;
                }
            }

            $this->sendJsonResponse([
                'uuid' => $uuid,
                'resultImportType' => $importType,
                'resultDryMode' => $dryMode,
                'resultFilesProcessed' => (int) $result['filesProcessed'],
                'resultTotalRows' => (int) $result['totalRows'],
                'resultSuccessfulRows' => (int) $result['successfulRows'],
                'resultCreatedRows' => $createdRows,
                'resultUpdatedRows' => $updatedRows,
                'resultFailedRows' => (int) $result['failedRows'],
                'resultInvalidFiles' => $invalidFiles,
                'resultPerFile' => $result['perFile'],
                'resultCurrentIssues' => $dryMode ? ($result['currentIssues'] ?? []) : [],
                'resultDoiUrlMessage' => $importType === 'issues' ? $this->doiUrlFileMessage($result, $dryMode) : null,
                'resultDoiUrlFile' => empty($result['doiUrlFile']) ? null : [
                    'name' => $result['doiUrlFile'],
                    'content' => file_get_contents($sourceDir . '/' . $result['doiUrlFile']),
                ],
                'resultWarning' => (int) $result['filesProcessed'] === 0
                    ? __('plugins.importexport.csv.results.noCsvFilesFound')
                    : null,
            ]);
        } catch (ZipExtractionException $e) {
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.zipExtractionFailed', ['reason' => $e->getMessage()])], 400);
        }
    }

    /**
     * Sends the standardized CSV base64-encoded, so a file in any encoding reaches the browser byte for byte.
     */
    private function handleStandardize(PKPRequest $request): void
    {
        $userId = $request->getUser()->getId();
        $importType = $request->getUserVar('importType');

        $standardizer = CsvColumnStandardizer::byImportType()[$importType] ?? null;
        if (!$standardizer) {
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.invalidImportType', ['importType' => $importType])], 400);
            return;
        }
        $temporaryFileId = $this->resolveTemporaryFileId($request, 'csvFile');
        $temporaryFileManager = new TemporaryFileManager();
        $temporaryFile = $temporaryFileId ? $temporaryFileManager->getFile($temporaryFileId, $userId) : null;

        if (!$temporaryFile) {
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.uploadFailed')], 400);
            return;
        }

        $fileName = $temporaryFile->getOriginalFileName();
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
            $temporaryFileManager->deleteById($temporaryFileId, $userId);
            $this->sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.standardize.form.notCsv', ['fileName' => $fileName])], 400);
            return;
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'csv_standardize_');
        try {
            $standardization = $standardizer->standardize($temporaryFile->getFilePath(), $outputPath);
            $response = $standardization + [
                'importTypeLabel' => __('plugins.importexport.csv.form.importType.' . $importType),
                'fileName' => pathinfo($fileName, PATHINFO_FILENAME) . '_standardized.csv',
                'csv' => base64_encode(file_get_contents($outputPath)),
            ];
        } catch (CsvColumnsException $e) {
            $response = ['error' => ['title' => $e->title, 'message' => $e->getMessage(), 'hint' => $e->hint]];
        } finally {
            unlink($outputPath);
        }

        $this->sendJsonResponse($response);
    }

    private function doiUrlFileMessage(array $result, bool $dryMode): string
    {
        $count = $result['doiUrlCount'];
        return match (true) {
            $dryMode && $count > 0 => __('plugins.importexport.csv.doiUrlFile.dryModeDownload', ['count' => $count]),
            $dryMode => __('plugins.importexport.csv.doiUrlFile.dryModeNone'),
            !empty($result['doiUrlFile']) => __('plugins.importexport.csv.doiUrlFile.downloaded', ['fileName' => $result['doiUrlFile'], 'count' => $count]),
            default => __('plugins.importexport.csv.doiUrlFile.none'),
        };
    }

    /**
     * @param PKPRequest $request
     */
    private function handleDownloadInvalidCsv(PKPRequest $request): void
    {
        $uuid = $request->getUserVar('uuid');
        $filename = basename($request->getUserVar('filename') ?: '');

        if (empty($filename) || empty($uuid)) {
            $request->getDispatcher()->handle404();
            return;
        }

        $store = new ImportResultStore(sys_get_temp_dir() . '/csv_import_results');
        $result = $store->get($uuid);

        if ($result === null) {
            $request->getDispatcher()->handle404();
            return;
        }

        $invalidFiles = $result['perFileResults'] ?? [];
        if (!in_array($filename, $invalidFiles)) {
            $request->getDispatcher()->handle404();
            return;
        }

        $sourceDir = $result['sourceDir'] ?? '';
        $sourceDirReal = $sourceDir ? realpath($sourceDir) : false;
        $tempRealPath = realpath(sys_get_temp_dir());

        if (!$sourceDirReal || !$tempRealPath || !str_starts_with($sourceDirReal, $tempRealPath . DIRECTORY_SEPARATOR)) {
            $request->getDispatcher()->handle404();
            return;
        }

        $filePath = $sourceDirReal . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($filePath)) {
            $request->getDispatcher()->handle404();
            return;
        }

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        readfile($filePath);
    }

    /**
     * @param PKPRequest $request
     */
    private function handleCleanup(PKPRequest $request): void
    {
        $uuid = $request->getUserVar('uuid');
        if (empty($uuid)) {
            $this->sendJsonResponse(['cleaned' => false], 400);
            return;
        }

        $store = new ImportResultStore(sys_get_temp_dir() . '/csv_import_results');
        $result = $store->get($uuid);

        if ($result !== null) {
            $sourceDir = $result['sourceDir'] ?? '';
            $tempRealPath = realpath(sys_get_temp_dir());
            $sourceRealPath = $sourceDir ? realpath($sourceDir) : false;
            if ($sourceRealPath && $tempRealPath && str_starts_with($sourceRealPath, $tempRealPath . DIRECTORY_SEPARATOR)) {
                ZipExtractor::deleteDirectory($sourceDir);
            }

            $store->delete($uuid);
        }

        $this->sendJsonResponse(['cleaned' => true]);
    }

    /**
     * @param PKPRequest $request
     * @param string $name
     */
    private function getCheckboxValue(PKPRequest $request, string $name): bool
    {
        $value = $request->getUserVar($name);
        if (is_array($value)) {
            return !empty($value);
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @copydoc PKPImportExportPlugin::usage
     */
    public function usage($scriptName)
    {
        echo __('plugins.importexport.csv.cliUsage', [
            'scriptName' => $scriptName,
            'pluginName' => $this->getName()
        ]) . "\n\n";
        echo __('plugins.importexport.csv.cliUsage.examples', [
            'scriptName' => $scriptName,
            'pluginName' => $this->getName()
        ]) . "\n\n";
    }

    /**
     * @see PKPImportExportPlugin::executeCLI()
     */
    public function executeCLI($scriptName, &$args)
    {
        $startTime = microtime(true);

        $dryModeKey = array_search('--dry-mode', $args);
        $dryMode = $dryModeKey !== false;
        if ($dryMode) {
            unset($args[$dryModeKey]);
            $args = array_values($args);
        }

        $this->command = array_shift($args);
		$this->username = array_shift($args);
        $this->sourceDir = array_shift($args);
        $this->sendWelcomeEmail = array_shift($args) ?? false;

        if (! in_array($this->command, ['issues', 'users']) || !$this->sourceDir || !$this->username) {
			$this->usage($scriptName);
			exit(1);
		}

        if (! is_dir($this->sourceDir)) {
            echo __('plugins.importexport.csv.unknownSourceDir', ['sourceDir' => $this->sourceDir]) . "\n";
            exit(1);
        }

		$this->validateUser();

        switch ($this->command) {
            case 'issues':
				$result = (new IssueCommand($this->sourceDir, $this->user, $dryMode))->run();
                break;
            case 'users':
                $result = (new UserCommand($this->sourceDir, $this->user, $this->sendWelcomeEmail, $dryMode))->run();
                break;
            default:
                throw new \InvalidArgumentException("Comando inválido: {$this->command}");
        }

        $exitCode = $result['exitCode'] ?? ($result['failedRows'] > 0 ? 1 : 0);

		$endTime = microtime(true);
		$executionTime = $endTime - $startTime;
		echo "Executed in: " . number_format($executionTime, 2) . " seconds\n";

        exit($exitCode);
    }

	private function validateUser()
    {
		$this->user = Repo::user()->getByUsername($this->username);
		if (!$this->user) {
			echo __('plugins.importexport.csv.unknownUser', ['username' => $this->username]) . "\n";
			exit(1);
		}
	}
}
