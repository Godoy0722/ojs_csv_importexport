<?php

/**
 * @file plugins/importexport/csv/CSVImportPlugin.inc.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CSVImportPlugin
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief CSV import plugin
 */

namespace PKP\Plugins\ImportExport\CSV;

import('lib.pkp.classes.plugins.ImportExportPlugin');

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;
use PKP\Plugins\ImportExport\CSV\Classes\Commands\IssueCommand;
use PKP\Plugins\ImportExport\CSV\Classes\Commands\UserCommand;
use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\CsvColumnsException;
use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\ZipExtractionException;
use PKP\Plugins\ImportExport\CSV\Classes\Forms\CsvImportForm;
use PKP\Plugins\ImportExport\CSV\Classes\Forms\CsvStandardizeForm;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\CsvColumnStandardizer;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\ZipExtractor;
use PKP\Plugins\ImportExport\CSV\Classes\Store\ImportResultStore;

class CSVImportPlugin extends \ImportExportPlugin
{

    /**
	 * Which command is the tool using from CLI. Currently supports "issues" or "users"
	 *
	 * @var string
	 */
    private $_command;

    /**
	 * Username passed as parameter from CLI
	 *
	 * @var string
	 */
    private $_username;

    /**
	 * User registered on system to perform the CLI command
	 *
	 * @var \User
	 */
    private $_user;

    /**
	 * The folder containing all CSV files that the command must go through
	 *
	 * @var string
	 */
    private $_sourceDir;

    /**
	 * Whether to send welcome email to the user
	 *
	 * @var bool
	 */
    private $_sendWelcomeEmail = false;

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
		$isInstalled = !!\Config::getVar('general', 'installed');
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
     * @param \PKPRequest $request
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
                return $this->_displayImportForm($request);
            case 'import':
                return $this->_handleImport($request);
            case 'standardize':
                return $this->_handleStandardize($request);
            case 'downloadInvalidCsv':
                return $this->_handleDownloadInvalidCsv($request);
            case 'cleanup':
                return $this->_handleCleanup($request);
            default:
                fatalError('Invalid operation.');
        }
    }

    /**
     * @param \PKPRequest $request
     */
    private function _displayImportForm($request)
    {
        $templateMgr = \TemplateManager::getManager($request);
        $context = $request->getContext();
        if (!$context) {
            fatalError('Context required.');
        }

        import('plugins.importexport.csv.classes.forms.CsvImportForm');
        import('plugins.importexport.csv.classes.forms.CsvStandardizeForm');

        $uploadUrl = $request->getDispatcher()->url($request, ROUTE_API, $context->getPath(), 'temporaryFiles');
        $form = new CsvImportForm(
            $request->getDispatcher()->url(
                $request,
                ROUTE_PAGE,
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
                ROUTE_PAGE,
                null,
                'management',
                'importexport',
                ['plugin', $this->getName(), 'standardize']
            ),
            $uploadUrl
        );

        $templateMgr->setConstants(['FORM_CSV_IMPORT', 'FORM_CSV_STANDARDIZE']);

        $existingComponents = $templateMgr->getState('components') ?? [];
        $templateMgr->setState([
            'components' => array_merge($existingComponents, [
                FORM_CSV_IMPORT => $form->getConfig(),
                FORM_CSV_STANDARDIZE => $standardizeForm->getConfig(),
            ]),
        ]);

        $templateMgr->assign('pageComponent', 'ImportExportPage');

        $downloadBaseUrl = $request->getDispatcher()->url(
            $request,
            ROUTE_PAGE,
            null,
            'management',
            'importexport',
            ['plugin', $this->getName(), 'downloadInvalidCsv']
        );
        $cleanupUrl = $request->getDispatcher()->url(
            $request,
            ROUTE_PAGE,
            null,
            'management',
            'importexport',
            ['plugin', $this->getName(), 'cleanup']
        );

        $pluginPathUrl = $request->getBaseUrl() . '/' . $this->getPluginPath();
        $templateMgr->addStyleSheet('csvImportResults', $pluginPathUrl . '/styles/csvImportResults.css', [
            'contexts' => ['backend'],
            'priority' => STYLE_SEQUENCE_LAST,
        ]);
        $templateMgr->addJavaScript(
            'csvImportPluginConfig',
            'window.csvImportPluginConfig = ' . json_encode([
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
            ], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) . ';',
            [
                'contexts' => ['backend'],
                'inline' => true,
                'priority' => STYLE_SEQUENCE_LATE,
            ]
        );
        $templateMgr->addJavaScript('csvImportResults', $pluginPathUrl . '/scripts/csvImportResults.js', [
            'contexts' => ['backend'],
            'priority' => STYLE_SEQUENCE_LAST,
        ]);
        $templateMgr->addJavaScript(
            'csvStandardizePluginConfig',
            'window.csvStandardizePluginConfig = ' . json_encode([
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
            ], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) . ';',
            [
                'contexts' => ['backend'],
                'inline' => true,
                'priority' => STYLE_SEQUENCE_LATE,
            ]
        );
        $templateMgr->addJavaScript('csvStandardizeResults', $pluginPathUrl . '/scripts/csvStandardizeResults.js', [
            'contexts' => ['backend'],
            'priority' => STYLE_SEQUENCE_LAST,
        ]);

        $templateMgr->display($this->getTemplateResource('settingsForm.tpl'));
    }

    /**
     * @param array $data
     * @param int $statusCode
     */
    /**
     * @param \PKPRequest $request
     * @param string $fieldName
     * @return int|null
     */
    private function _resolveTemporaryFileId($request, $fieldName = 'importFile')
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

    private function _sendJsonResponse($data, $statusCode = 200)
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        $json = json_encode($this->_utf8ize($data), JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = json_encode($this->_utf8ize($data), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }
        echo $json === false ? '{"errorMessage":"Failed to encode import results."}' : $json;
        exit;
    }

    /**
     * Convert nested strings to UTF-8 so json_encode does not return false
     * (common with Windows-1252 CSV/ZIP filenames).
     *
     * @param mixed $value
     * @return mixed
     */
    private function _utf8ize($value)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$this->_utf8ize($key)] = $this->_utf8ize($item);
            }
            return $out;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (preg_match('//u', $value)) {
            return $value;
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
            if ($converted !== false && $converted !== '') {
                return $converted;
            }
        }
        return utf8_encode($value);
    }

    /**
     * @param \PKPRequest $request
     */
    private function _handleImport($request)
    {
        $user = $request->getUser();
        $importType = $request->getUserVar('importType');
        $dryMode = $this->_getCheckboxValue($request, 'dryMode');
        $sendWelcomeEmail = $this->_getCheckboxValue($request, 'sendWelcomeEmail');

        if (!in_array($importType, ['issues', 'users'])) {
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.invalidImportType', ['importType' => $importType])], 400);
            return;
        }

        $temporaryFileId = $this->_resolveTemporaryFileId($request);

        import('lib.pkp.classes.file.TemporaryFileManager');
        $temporaryFileManager = new \TemporaryFileManager();
        $temporaryFile = $temporaryFileId
            ? $temporaryFileManager->getFile($temporaryFileId, $user->getId())
            : null;

        if (!$temporaryFile) {
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.uploadFailed')], 400);
            return;
        }

        try {
            set_time_limit(1200);

            import('lib.pkp.classes.services.PKPSchemaService');
            import('plugins.importexport.csv.classes.cachedAttributes.CachedDaos');
            import('plugins.importexport.csv.classes.handlers.CSVFileHandler');
            import('plugins.importexport.csv.classes.validations.InvalidRowValidations');
            import('plugins.importexport.csv.classes.cachedAttributes.CachedEntities');

            import('plugins.importexport.csv.classes.handlers.ZipExtractor');
            import('plugins.importexport.csv.classes.exceptions.ZipExtractionException');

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
                import('plugins.importexport.csv.classes.commands.IssueCommand');
                $result = (new IssueCommand($sourceDir, $user, $dryMode, $currentJournalPath))->run();
            } else {
                import('plugins.importexport.csv.classes.commands.UserCommand');
                $result = (new UserCommand($sourceDir, $user, $sendWelcomeEmail, $dryMode, $currentJournalPath))->run();
            }
            ob_get_clean();

            $uuid = bin2hex(random_bytes(16));
            $storeDir = sys_get_temp_dir() . '/csv_import_results';
            import('plugins.importexport.csv.classes.store.ImportResultStore');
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

            $createdRows = (int) (isset($result['createdRows']) ? $result['createdRows'] : 0);
            $updatedRows = (int) (isset($result['updatedRows']) ? $result['updatedRows'] : 0);
            if (!isset($result['createdRows'], $result['updatedRows'])) {
                $createdRows = 0;
                $updatedRows = 0;
                foreach ($result['perFile'] as $fileResult) {
                    $fileUpdated = (int) (isset($fileResult['updated']) ? $fileResult['updated'] : 0);
                    $fileSuccessful = (int) (isset($fileResult['successful']) ? $fileResult['successful'] : 0);
                    $createdRows += (int) (isset($fileResult['created']) ? $fileResult['created'] : ($fileSuccessful - $fileUpdated));
                    $updatedRows += $fileUpdated;
                }
            }

            $this->_sendJsonResponse([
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
                'resultCurrentIssues' => $dryMode ? (isset($result['currentIssues']) ? $result['currentIssues'] : []) : [],
                'resultDoiUrlMessage' => $importType === 'issues' ? $this->_doiUrlFileMessage($result, $dryMode) : null,
                'resultDoiUrlFile' => empty($result['doiUrlFile']) ? null : [
                    'name' => $result['doiUrlFile'],
                    'content' => file_get_contents($sourceDir . '/' . $result['doiUrlFile']),
                ],
                'resultWarning' => (int) $result['filesProcessed'] === 0
                    ? __('plugins.importexport.csv.results.noCsvFilesFound')
                    : null,
            ]);
        } catch (ZipExtractionException $e) {
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.zipExtractionFailed', ['reason' => $e->getMessage()])], 400);
        }
    }

    /**
     * Sends the standardized CSV base64-encoded, so a file in any encoding reaches the browser byte for byte.
     *
     * @param \PKPRequest $request
     */
    private function _handleStandardize($request)
    {
        import('plugins.importexport.csv.classes.handlers.CsvColumnStandardizer');

        $userId = $request->getUser()->getId();
        $importType = $request->getUserVar('importType');

        $standardizer = CsvColumnStandardizer::byImportType()[$importType] ?? null;
        if (!$standardizer) {
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.invalidImportType', ['importType' => $importType])], 400);
            return;
        }

        $temporaryFileId = $this->_resolveTemporaryFileId($request, 'csvFile');

        import('lib.pkp.classes.file.TemporaryFileManager');
        $temporaryFileManager = new \TemporaryFileManager();
        $temporaryFile = $temporaryFileId ? $temporaryFileManager->getFile($temporaryFileId, $userId) : null;

        if (!$temporaryFile) {
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.uploadFailed')], 400);
            return;
        }

        $fileName = $temporaryFile->getOriginalFileName();
        if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
            $temporaryFileManager->deleteById($temporaryFileId, $userId);
            $this->_sendJsonResponse(['errorMessage' => __('plugins.importexport.csv.standardize.form.notCsv', ['fileName' => $fileName])], 400);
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

        $this->_sendJsonResponse($response);
    }

    /**
     * @param array $result IssueCommand::run() summary
     * @param bool $dryMode
     *
     * @return string
     */
    private function _doiUrlFileMessage($result, $dryMode)
    {
        $count = $result['doiUrlCount'];
        if ($dryMode) {
            return $count > 0
                ? __('plugins.importexport.csv.doiUrlFile.dryModeDownload', ['count' => $count])
                : __('plugins.importexport.csv.doiUrlFile.dryModeNone');
        }
        if (!empty($result['doiUrlFile'])) {
            return __('plugins.importexport.csv.doiUrlFile.downloaded', ['fileName' => $result['doiUrlFile'], 'count' => $count]);
        }

        return __('plugins.importexport.csv.doiUrlFile.none');
    }

    /**
     * @param \PKPRequest $request
     */
    private function _handleDownloadInvalidCsv($request)
    {
        $uuid = $request->getUserVar('uuid');
        $filename = basename($request->getUserVar('filename') ?: '');

        if (empty($filename) || empty($uuid)) {
            fatalError('Invalid request.');
        }

        import('plugins.importexport.csv.classes.store.ImportResultStore');
        $store = new ImportResultStore(sys_get_temp_dir() . '/csv_import_results');
        $result = $store->get($uuid);

        if ($result === null) {
            fatalError('Result not found.');
        }

        $invalidFiles = $result['perFileResults'] ?? [];
        if (!in_array($filename, $invalidFiles)) {
            fatalError('File not found.');
        }

        $sourceDir = $result['sourceDir'] ?? '';
        $sourceDirReal = $sourceDir ? realpath($sourceDir) : false;
        $tempRealPath = realpath(sys_get_temp_dir());

        if (!$sourceDirReal || !$tempRealPath || strpos($sourceDirReal, $tempRealPath . DIRECTORY_SEPARATOR) !== 0) {
            fatalError('Invalid file path.');
        }

        $filePath = $sourceDirReal . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($filePath)) {
            fatalError('File not found.');
        }

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        readfile($filePath);
    }

    /**
     * @param \PKPRequest $request
     */
    private function _handleCleanup($request)
    {
        $uuid = $request->getUserVar('uuid');
        if (empty($uuid)) {
            $this->_sendJsonResponse(['cleaned' => false], 400);
            return;
        }

        import('plugins.importexport.csv.classes.store.ImportResultStore');
        $store = new ImportResultStore(sys_get_temp_dir() . '/csv_import_results');
        $result = $store->get($uuid);

        if ($result !== null) {
            $sourceDir = $result['sourceDir'] ?? '';
            $tempRealPath = realpath(sys_get_temp_dir());
            $sourceRealPath = $sourceDir ? realpath($sourceDir) : false;
            if ($sourceRealPath && $tempRealPath && strpos($sourceRealPath, $tempRealPath . DIRECTORY_SEPARATOR) === 0) {
                import('plugins.importexport.csv.classes.handlers.ZipExtractor');
                ZipExtractor::deleteDirectory($sourceDir);
            }

            $store->delete($uuid);
        }

        $this->_sendJsonResponse(['cleaned' => true]);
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
        $this->_sendWelcomeEmail = false;

        $key = array_search('--sendWelcomeEmail', $args);
        if ($key !== false) {
            $this->_sendWelcomeEmail = true;
            unset($args[$key]);
            $args = array_values($args);
        }

        $dryMode = false;
        $key = array_search('--dry-mode', $args);
        if ($key !== false) {
            $dryMode = true;
            unset($args[$key]);
            $args = array_values($args);
        }

        $this->_command = array_shift($args);
		$this->_username = array_shift($args);
        $this->_sourceDir = array_shift($args);

        if (!$this->_sendWelcomeEmail && !empty($args)) {
            $maybeSendWelcomeEmail = array_shift($args);
            $this->_sendWelcomeEmail = filter_var($maybeSendWelcomeEmail, FILTER_VALIDATE_BOOLEAN);
        }

        if (! in_array($this->_command, ['issues', 'users']) || !$this->_sourceDir || !$this->_username) {
			$this->usage($scriptName);
			exit(1);
		}

        if (! is_dir($this->_sourceDir)) {
            echo __('plugins.importexport.csv.unknownSourceDir', ['sourceDir' => $this->_sourceDir]) . "\n";
            exit(1);
        }

        import('lib.pkp.classes.services.PKPSchemaService');
		import('plugins.importexport.csv.classes.cachedAttributes.CachedDaos');
		$this->_validateUser();
		import('plugins.importexport.csv.classes.handlers.CSVFileHandler');
		import('plugins.importexport.csv.classes.validations.InvalidRowValidations');
		import('plugins.importexport.csv.classes.cachedAttributes.CachedEntities');

        switch ($this->_command) {
            case 'issues':
				import('plugins.importexport.csv.classes.commands.IssueCommand');
				$result = (new IssueCommand($this->_sourceDir, $this->_user, $dryMode))->run();
                break;
            case 'users':
				import('plugins.importexport.csv.classes.commands.UserCommand');
                $result = (new UserCommand($this->_sourceDir, $this->_user, $this->_sendWelcomeEmail, $dryMode))->run();
                break;
            default:
                throw new \InvalidArgumentException("Comando inválido: {$this->_command}");
        }

        $exitCode = $result['exitCode'] ?? ($result['failedRows'] > 0 ? 1 : 0);

		$endTime = microtime(true);
		$executionTime = $endTime - $startTime;
		echo __('plugins.importexport.csv.ExecutedInNSeconds', ['seconds' => number_format($executionTime, 2)]);

        exit($exitCode);
    }

    /**
	 * Retrieve and validate the User by username
	 *
	 * @return void
	 */
	private function _validateUser()
    {
		$this->_user = $this->_getUser();
		if (!$this->_user) {
			echo __('plugins.importexport.csv.unknownUser', ['username' => $this->_username]) . "\n";
			exit(1);
		}
	}

    /**
	 * Retrives an user by username or null if not found
	 *
	 * @return \User|null
	 */
	private function _getUser()
    {
		/** @var \UserDAO */
		$userDao = CachedDaos::getUserDao();
		return $userDao->getByUsername($this->_username);
	}

    /**
     * @param \PKPRequest $request
     * @param string $name
     * @return bool
     */
    private function _getCheckboxValue($request, $name)
    {
        $value = $request->getUserVar($name);
        if (is_array($value)) {
            return !empty($value);
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
