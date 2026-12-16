<?php

/**
 * @file plugins/importexport/csv/classes/processors/GalleyProcessor.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class GalleyProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Processes the article galley data into the database.
 */

namespace APP\plugins\importexport\csv\classes\processors;

use APP\facades\Repo;
use APP\plugins\importexport\csv\shared\processors\GalleyProcessor as SharedGalleyProcessor;
use APP\publication\Publication;
use PKP\config\Config;
use PKP\file\FileManager;
use PKP\services\PKPFileService;

class GalleyProcessor extends SharedGalleyProcessor
{
    /**
    * Copy galleys from base publication to new versioned publication
    * This replicates the behavior in OJS core's Repository::version() method
    * A row that adds a locale to the base publication itself copies nothing, so its galleys are not duplicated.
    */
   public static function copyGalleysFromBasePublication(
        Publication $basePublication,
        Publication $newPublication,
        FileManager $fileManager,
        string $format,
        PKPFileService $fileService
    ): void
    {
        if ($basePublication->getId() === $newPublication->getId()) {
            return;
        }

        $galleys = $basePublication->getData('galleys');

        if (!empty($galleys)) {
            foreach ($galleys as $galley) {
                $newGalley = clone $galley;
                $newGalley->setData('id', null);
                $newGalley->setData('publicationId', $newPublication->getId());
                $newGalley->setData('submissionFileId', null);

                $newGalleyId = Repo::galley()->add($newGalley);

                $originalSubmissionFileId = $galley->getData('submissionFileId');
                if ($originalSubmissionFileId) {
                    $originalSubmissionFile = Repo::submissionFile()->get($originalSubmissionFileId);

                    if ($originalSubmissionFile) {
                        $newSubmissionFile = clone $originalSubmissionFile;
                        $newSubmissionFile->setData('id', null);
                        $newSubmissionFile->setData('assocId', $newGalleyId);

                        $oldFileId = $originalSubmissionFile->getData('fileId');
                        $oldFile = app()->get('file')->get($oldFileId);

                        $submission = Repo::submission()->get($newPublication->getData('submissionId'));
                        $extension = $fileManager->parseFileExtension($oldFile->path);
                        $submissionDir = sprintf($format, $submission->getData('contextId'), $submission->getId());

                        $newFileId = $fileService->add(
                            Config::getVar('files', 'files_dir') . '/' . $oldFile->path,
                            $submissionDir . '/' . uniqid() . '.' . $extension
                        );

                        $newSubmissionFile->setData('fileId', $newFileId);
                        $newSubmissionFileId = Repo::submissionFile()->add($newSubmissionFile);

                        $newGalley = Repo::galley()->get($newGalleyId);
                        Repo::galley()->edit($newGalley, ['submissionFileId' => $newSubmissionFileId]);
                    }
                }
            }
        }
    }
}
