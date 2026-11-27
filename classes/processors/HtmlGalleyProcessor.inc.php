<?php

/**
 * @file plugins/importexport/csv/classes/processors/HtmlGalleyProcessor.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class HtmlGalleyProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes HTML galley data with dependent files into the database.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

import('lib.pkp.classes.submission.SubmissionFile');

use Illuminate\Database\Capsule\Manager as Capsule;
use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;

class HtmlGalleyProcessor
{
    /**
     * @param string $fileId
     * @param string $mimetype
     *
     * @return void
     */
    public static function setFileMimetype($fileId, $mimetype)
    {
        Capsule::table('files')
            ->where('file_id', (int) $fileId)
            ->update(['mimetype' => $mimetype]);
    }

    /**
     * Create dependent submission files linked to an HTML galley's primary submission file.
     *
     * @param array $dependentFiles
     * @param int $parentSubmissionFileId
     * @param string $sourceDir
     * @param string $destinationDir
     * @param object $data
     * @param int $submissionId
     * @param int $genreId
     * @param \User $fileUploadUser
     * @param \PKPFileService $fileService
     *
     * @return int[]
     */
    public static function createDependentFiles(
        $dependentFiles,
        $parentSubmissionFileId,
        $sourceDir,
        $destinationDir,
        $data,
        $submissionId,
        $genreId,
        $fileUploadUser,
        $fileService
    ) {
        $dependentFileIds = [];
        $submissionFileDao = CachedDaos::getSubmissionFileDao();

        foreach ($dependentFiles as $dependentFile) {
            $sourcePath = "{$sourceDir}/{$dependentFile}";
            $extension = pathinfo($dependentFile, PATHINFO_EXTENSION);
            $destPath = $destinationDir . '/' . uniqid() . '.' . $extension;

            try {
                $fileId = $fileService->add($sourcePath, $destPath);
                $mimetype = self::getMimetypeForDependentFile($sourcePath, $dependentFile);
                self::setFileMimetype($fileId, $mimetype);
            } catch (\Exception $e) {
                foreach ($dependentFileIds as $createdFileId) {
                    try {
                        $fileService->delete($createdFileId);
                    } catch (\Exception $cleanupError) {
                        error_log('Failed to cleanup dependent file ' . $createdFileId . ': ' . $cleanupError->getMessage());
                    }
                }
                throw new \Exception(__('plugins.importexport.csv.errorWhileSavingHtmlDependentFile', [
                    'filename' => $dependentFile,
                    'message' => $e->getMessage(),
                ]));
            }

            /** @var \SubmissionFile $submissionFile */
            $submissionFile = $submissionFileDao->newDataObject();
            $submissionFile->setData('submissionId', $submissionId);
            $submissionFile->setData('uploaderUserId', $fileUploadUser->getId());
            $submissionFile->setData('fileId', $fileId);
            $submissionFile->setData('genreId', $genreId);
            $submissionFile->setData('fileStage', SUBMISSION_FILE_DEPENDENT);
            $submissionFile->setData('assocType', ASSOC_TYPE_SUBMISSION_FILE);
            $submissionFile->setData('assocId', $parentSubmissionFileId);
            $submissionFile->setData('createdAt', \Core::getCurrentDate());
            $submissionFile->setData('updatedAt', \Core::getCurrentDate());
            $submissionFile->setData('mimetype', $mimetype);
            $submissionFile->setData('locale', $data->locale);
            $submissionFile->setData('name', pathinfo($dependentFile, PATHINFO_BASENAME), $data->locale);
            $submissionFile->setDirectSalesPrice(0);
            $submissionFile->setSalesType('openAccess');

            $dependentFileId = $submissionFileDao->insertObject($submissionFile);
            $dependentFileIds[] = $dependentFileId;
        }

        return $dependentFileIds;
    }

    /**
     * @param string $sourcePath
     * @param string $filename
     *
     * @return string
     */
    protected static function getMimetypeForDependentFile($sourcePath, $filename)
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $map = [
            'css' => 'text/css',
            'html' => 'text/html',
            'htm' => 'text/html',
            'js' => 'application/javascript',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
        ];

        if (isset($map[$extension])) {
            return $map[$extension];
        }

        $detected = \PKPString::mime_content_type($sourcePath);
        return $detected ?: 'application/octet-stream';
    }
}
