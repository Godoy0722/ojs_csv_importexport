<?php

/**
 * @file plugins/importexport/csv/classes/forms/CsvStandardizeForm.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CsvStandardizeForm
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Form that uploads one CSV so its columns can be standardized.
 */

namespace APP\plugins\importexport\csv\classes\forms;

use PKP\components\forms\FieldSelect;
use PKP\components\forms\FieldUpload;
use PKP\components\forms\FormComponent;
use PKP\facades\Locale;

define('FORM_CSV_STANDARDIZE', 'csvStandardize');

class CsvStandardizeForm extends FormComponent
{
    /** @copydoc FormComponent::$id */
    public $id = FORM_CSV_STANDARDIZE;

    /** @copydoc FormComponent::$method */
    public $method = 'POST';

    /**
     * @param string $action Form submission URL
     * @param string $uploadUrl Temporary file upload API URL
     */
    public function __construct($action, $uploadUrl)
    {
        $this->action = $action;
        $primaryLocale = Locale::getPrimaryLocale();
        $allLocales = Locale::getFormattedDisplayNames();
        $this->locales = [[
            'key' => $primaryLocale,
            'label' => $allLocales[$primaryLocale] ?? $primaryLocale,
        ]];

        $this
            ->addPage(['id' => 'default', 'submitButton' => ['label' => __('plugins.importexport.csv.standardize.form.submitButton')]])
            ->addGroup(['id' => 'default', 'pageId' => 'default'])
            ->addField(new FieldUpload('csvFile', [
                'label' => __('plugins.importexport.csv.standardize.form.csvFile'),
                'description' => __('plugins.importexport.csv.standardize.form.csvFile.description'),
                'isRequired' => true,
                'groupId' => 'default',
                'options' => [
                    'url' => $uploadUrl,
                    'acceptedFiles' => '.csv',
                ],
            ]))
            ->addField(new FieldSelect('importType', [
                'label' => __('plugins.importexport.csv.form.importType'),
                'isRequired' => true,
                'groupId' => 'default',
                'options' => [
                    ['value' => 'issues', 'label' => __('plugins.importexport.csv.form.importType.issues')],
                    ['value' => 'users', 'label' => __('plugins.importexport.csv.form.importType.users')],
                ],
                'value' => 'issues',
            ]));
    }
}
