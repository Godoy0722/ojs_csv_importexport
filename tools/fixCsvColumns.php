<?php

/**
 * @file plugins/importexport/csv/tools/fixCsvColumns.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Rewrites a CSV in place so its columns match what the issue or user import expects.
 *
 * Usage: php plugins/importexport/csv/tools/fixCsvColumns.php <issues|users> <csvFile>
 */

require dirname(__FILE__, 5) . '/tools/bootstrap.php';

use APP\plugins\importexport\csv\classes\handlers\CsvColumnStandardizer;
use APP\plugins\importexport\csv\shared\tools\FixCsvColumnsTool;

(new FixCsvColumnsTool($argv ?? [], CsvColumnStandardizer::byImportType()))->execute();
