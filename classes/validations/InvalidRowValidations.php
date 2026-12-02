<?php

/**
 * @file plugins/importexport/csv/classes/validations/InvalidRowValidations.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class InvalidRowValidations
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Class to validate all necessary requirements for a CSV row to be valid
 */

namespace APP\plugins\importexport\csv\classes\validations;

use APP\plugins\importexport\csv\shared\exceptions\RowValidationException;
use APP\plugins\importexport\csv\shared\validations\InvalidRowValidations as SharedInvalidRowValidations;
use APP\subscription\SubscriptionType;

class InvalidRowValidations extends SharedInvalidRowValidations
{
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
            static::validatePathWithinSourceDir($filename, $sourceDir);
            if (!is_readable("{$sourceDir}/{$filename}")) {
                throw new RowValidationException(__('plugins.importexport.csv.invalidIssueGalleyFile', ['filename' => $filename]));
            }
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
}
