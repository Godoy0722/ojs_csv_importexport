<?php

/**
 * @file plugins/importexport/csv/classes/handlers/CsvColumnStandardizer.inc.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CsvColumnStandardizer
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Writes a copy of a CSV with the columns the import expects, in its order. The import maps
 *        rows onto its header list by position, so extra, missing or reordered columns would land
 *        in the wrong fields.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Handlers;

import('plugins.importexport.csv.classes.exceptions.CsvColumnsException');
import('plugins.importexport.csv.classes.validations.RequiredIssueHeaders');
import('plugins.importexport.csv.classes.validations.RequiredUserHeaders');

use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\CsvColumnsException;
use PKP\Plugins\ImportExport\CSV\Classes\Validations\RequiredIssueHeaders;
use PKP\Plugins\ImportExport\CSV\Classes\Validations\RequiredUserHeaders;

class CsvColumnStandardizer
{
    private const MAX_LISTED_LINES = 20;

    /** @var string[] */
    private $standardHeaders;

    /** @var string[] */
    private $requiredHeaders;

    public function __construct(array $standardHeaders, array $requiredHeaders)
    {
        $this->standardHeaders = $standardHeaders;
        $this->requiredHeaders = $requiredHeaders;
    }

    /**
     * @return array<string, self> Keyed by import type
     */
    public static function byImportType(): array
    {
        return [
            'issues' => new self(RequiredIssueHeaders::$issueHeaders, RequiredIssueHeaders::$issueRequiredHeaders),
            'users' => new self(RequiredUserHeaders::$userHeaders, RequiredUserHeaders::$userRequiredHeaders),
        ];
    }

    /**
     * Missing columns are added empty and unknown ones dropped. Missing required columns are also listed
     * in "missingRequired", because the import rejects rows until they are filled in.
     *
     * @return array{
     *     changed: bool,
     *     reordered: bool,
     *     removed: string[],
     *     added: string[],
     *     missingRequired: string[],
     *     removedWithData: string[]
     * }
     *
     * @throws CsvColumnsException before anything is written
     */
    public function standardize(string $csvPath, string $outputPath): array
    {
        [$header, $rows] = $this->readCsv($csvPath);
        $this->validate($header, $rows);

        $columnIndex = array_flip($header);
        $removed = array_values(array_diff($header, $this->standardHeaders));
        $removedWithData = array_values(array_filter($removed, function (string $column) use ($rows, $columnIndex) {
            foreach ($rows as $fields) {
                if (trim($fields[$columnIndex[$column]]) !== '') {
                    return true;
                }
            }
            return false;
        }));
        $keptPositions = array_map(fn (string $column) => $columnIndex[$column], array_values(array_intersect($this->standardHeaders, $header)));
        $sortedPositions = $keptPositions;
        sort($sortedPositions);

        $this->write($outputPath, $rows, $columnIndex);

        return [
            'changed' => $header !== $this->standardHeaders,
            'reordered' => $keptPositions !== $sortedPositions,
            'removed' => $removed,
            'added' => array_values(array_diff($this->standardHeaders, $header)),
            'missingRequired' => array_values(array_diff($this->requiredHeaders, $header)),
            'removedWithData' => $removedWithData,
        ];
    }

    /**
     * @return array{0: string[], 1: array<int, string[]>} The header, and the non-blank rows keyed by line number
     */
    private function readCsv(string $path): array
    {
        $handle = is_file($path) ? fopen($path, 'r') : false;
        if (!$handle) {
            throw new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.unreadable.title'),
                __('plugins.importexport.csv.standardize.error.unreadable', ['file' => $path])
            );
        }

        $header = null;
        $rows = [];
        $line = 0;
        while (($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            ++$line;
            if ($header === null) {
                $fields[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $fields[0]);
                $header = array_map('trim', $fields);
                continue;
            }
            if (!array_filter($fields, fn ($value) => trim((string) $value) !== '')) {
                continue;
            }
            $rows[$line] = $fields;
        }
        fclose($handle);

        if ($header === null) {
            throw new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.empty.title'),
                __('plugins.importexport.csv.standardize.error.empty')
            );
        }

        return [$header, $rows];
    }

    private function validate(array $header, array $rows): void
    {
        $duplicates = array_keys(array_filter(array_count_values($header), fn (int $count) => $count > 1));
        if ($duplicates) {
            throw new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.duplicateColumns.title'),
                __('plugins.importexport.csv.standardize.error.duplicateColumns', ['columns' => implode(', ', $duplicates)]),
                __('plugins.importexport.csv.standardize.error.duplicateColumns.hint')
            );
        }

        $misalignedLines = array_keys(array_filter($rows, fn (array $fields) => count($fields) !== count($header)));
        if ($misalignedLines) {
            $lines = implode(', ', array_slice($misalignedLines, 0, self::MAX_LISTED_LINES));
            if (count($misalignedLines) > self::MAX_LISTED_LINES) {
                $lines = __('plugins.importexport.csv.standardize.error.misalignedRows.more', [
                    'lines' => $lines,
                    'count' => count($misalignedLines) - self::MAX_LISTED_LINES,
                ]);
            }
            throw new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.misalignedRows.title'),
                __('plugins.importexport.csv.standardize.error.misalignedRows', ['columnCount' => count($header), 'lines' => $lines]),
                __('plugins.importexport.csv.standardize.error.misalignedRows.hint')
            );
        }
    }

    private function write(string $path, array $rows, array $columnIndex): void
    {
        $file = @fopen($path, 'w');
        if (!$file) {
            throw new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.notWritable.title'),
                __('plugins.importexport.csv.standardize.error.notWritable', ['file' => $path]),
                __('plugins.importexport.csv.standardize.error.notWritable.hint')
            );
        }
        fputcsv($file, $this->standardHeaders, ',', '"', '');
        foreach ($rows as $fields) {
            fputcsv($file, array_map(fn (string $column) => isset($columnIndex[$column]) ? $fields[$columnIndex[$column]] : '', $this->standardHeaders), ',', '"', '');
        }
        fclose($file);
    }
}
