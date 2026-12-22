<?php

/**
 * @file plugins/importexport/csv/classes/exceptions/CsvColumnsException.inc.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CsvColumnsException
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief A CSV whose columns can't be standardized. Raised before anything is written.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Exceptions;

class CsvColumnsException extends \Exception
{
    /** @var string */
    public $title;

    /** @var string */
    public $hint;

    /**
     * @param string $title
     * @param string $explanation
     * @param string $hint
     */
    public function __construct($title, $explanation, $hint = '')
    {
        parent::__construct($explanation);
        $this->title = $title;
        $this->hint = $hint;
    }
}
